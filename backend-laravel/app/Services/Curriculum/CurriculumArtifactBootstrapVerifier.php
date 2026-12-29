<?php

namespace App\Services\Curriculum;

use App\Data\Audit\AuditActor;
use App\Models\CurriculumReferenceSource;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Throwable;

class CurriculumArtifactBootstrapVerifier
{
    public function verifyAndPromote(CurriculumReferenceSource $source): bool
    {
        try {
            return DB::transaction(function () use ($source): bool {
                $locked = CurriculumReferenceSource::query()
                    ->whereKey($source->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!in_array($locked->verification_status, ['METADATA_VERIFIED', 'ARTIFACT_CHECKSUM_VERIFIED'], true)) {
                    return false;
                }

                $manifestPath = $this->configuredArchivePath($locked);
                if ($locked->archive_path === null && $manifestPath !== null) {
                    $locked->archive_path = $manifestPath;
                }

                $digest = app(OfficialCpArtifactVerifier::class)->verify($locked);
                $alreadyVerified = $locked->verification_status === 'ARTIFACT_CHECKSUM_VERIFIED'
                    && is_string($locked->checksum_sha256)
                    && hash_equals(strtolower($locked->checksum_sha256), $digest);

                if ($alreadyVerified) {
                    if ($locked->isDirty('archive_path')) {
                        $locked->save();
                    }

                    return false;
                }

                $before = $locked->only([
                    'verification_status', 'checksum_sha256', 'archive_path', 'verified_at', 'verified_by',
                ]);
                $verifiedAt = now();
                $locked->forceFill([
                    'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
                    'checksum_sha256' => $digest,
                    'archive_path' => $locked->archive_path,
                    'verified_at' => $verifiedAt,
                    'verified_by' => null,
                    'metadata' => array_replace($locked->metadata ?? [], [
                        'artifact_checksum_verified' => true,
                        'checksum_sha256' => $digest,
                        'verification_actor' => 'SYSTEM_CURRICULUM_BOOTSTRAP',
                    ]),
                ])->save();

                app(AuditService::class)->log(
                    'CURRICULUM_CP_ARTIFACT_BOOTSTRAP_VERIFIED',
                    'CurriculumReferenceSource',
                    (string) $locked->id,
                    $before,
                    [
                        'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
                        'checksum_sha256' => $digest,
                        'archive_path' => $locked->archive_path,
                        'verified_at' => $verifiedAt->toISOString(),
                        'verified_by' => null,
                        'result' => 'SUCCESS',
                        'trigger' => 'CLEAN_INSTALL_CURRICULUM_BOOTSTRAP',
                    ],
                    AuditActor::system('NISKALA curriculum clean-install bootstrap')
                );

                return true;
            }, 3);
        } catch (Throwable) {
            // Missing/malformed manifest or artifact must never block installation
            // or promote metadata-only provenance.
            return false;
        }
    }

    private function configuredArchivePath(CurriculumReferenceSource $source): ?string
    {
        $json = config('app.curriculum_cp_trusted_manifest');
        if (!is_string($json) || trim($json) === '') {
            return null;
        }

        try {
            $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $identity = implode('|', [
            trim((string) $source->issuer),
            trim((string) $source->document_number),
            trim((string) $source->document_version),
        ]);
        $path = $manifest[$identity]['archive_path'] ?? null;

        return is_string($path) && trim($path) !== '' ? trim($path) : null;
    }
}
