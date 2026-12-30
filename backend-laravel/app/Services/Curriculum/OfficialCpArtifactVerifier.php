<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use App\Models\CurriculumReferenceSource;
use App\Support\RegulatoryCatalogManifest;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class OfficialCpArtifactVerifier
{
    public function verify(CurriculumReferenceSource $source): string
    {
        if (!in_array($source->verification_status, ['METADATA_VERIFIED', 'ARTIFACT_CHECKSUM_VERIFIED'], true)) {
            throw new RuntimeException('Sumber CP belum lolos verifikasi metadata atau sedang ditahan.');
        }

        $documentId = $source->metadata['regulatory_catalog_document_id'] ?? null;
        if (!is_string($documentId) || trim($documentId) === '') {
            throw new RuntimeException('Sumber CP belum memiliki pemetaan ID dokumen katalog resmi.');
        }

        $repositoryRoot = config('app.regulatory_catalog_repository_root');
        if (!is_string($repositoryRoot) || trim($repositoryRoot) === '') {
            $repositoryRoot = dirname(base_path());
        }
        $repositoryRoot = rtrim($repositoryRoot, DIRECTORY_SEPARATOR);
        $manifestPath = $repositoryRoot.DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'regulatory-catalog'.DIRECTORY_SEPARATOR.'manifest.json';
        if (!is_file($manifestPath) || !is_readable($manifestPath) || filesize($manifestPath) === 0) {
            throw new RuntimeException('Trusted regulatory catalog manifest tidak tersedia.');
        }
        try {
            $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Trusted regulatory catalog manifest tidak valid.', 0, $exception);
        }
        if (!is_array($manifest)) {
            throw new RuntimeException('Trusted regulatory catalog manifest tidak valid.');
        }

        return RegulatoryCatalogManifest::verifyDocument(
            $manifest,
            $documentId,
            $repositoryRoot,
            'OFFICIAL_INSTRUMENT'
        );
    }

    /**
     * Verification and persistence are one transaction. A DB failure rolls back
     * checksum/status/timestamp/actor together; no render path calls this method.
     */
    public function verifyAndPersist(CurriculumReferenceSource $source, string $verifiedBy): string
    {
        if (trim($verifiedBy) === '') {
            throw new RuntimeException('Verifier identity is required.');
        }

        return DB::transaction(function () use ($source, $verifiedBy): string {
            $locked = CurriculumReferenceSource::query()->lockForUpdate()->findOrFail($source->getKey());
            $digest = $this->verify($locked);
            $locked->forceFill([
                'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
                'checksum_sha256' => $digest,
                'verified_at' => now(),
                'verified_by' => $verifiedBy,
            ])->save();

            return $digest;
        }, 3);
    }
}
