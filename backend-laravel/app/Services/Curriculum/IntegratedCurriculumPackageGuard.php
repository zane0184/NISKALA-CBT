<?php

namespace App\\Services\\Curriculum;

use App\\Models\\CurriculumReferenceSource;
use App\\Models\\MultiCurriculumStructure;
use App\\Models\\TenantCurriculumRegistration;
use Illuminate\\Support\\Collection;
use Throwable;

class IntegratedCurriculumPackageGuard
{
    private const REQUIRED_NODES = [
        'PANCA_CINTA' => [
            'CINTA_ALLAH_RASUL', 'CINTA_ILMU', 'CINTA_LINGKUNGAN',
            'CINTA_DIRI_SESAMA', 'CINTA_TANAH_AIR',
        ],
        'PM_PRINCIPLE' => ['MEMULIAKAN', 'BERKESADARAN', 'BERMAKNA', 'MENGGEMBIRAKAN'],
        'PM_OLAH' => ['OLAH_PIKIR', 'OLAH_HATI', 'OLAH_RASA', 'OLAH_RAGA'],
        'PM_FRAMEWORK' => [
            'PRAKTIK_PEDAGOGIS', 'LINGKUNGAN_PEMBELAJARAN',
            'KEMITRAAN_PEMBELAJARAN', 'PEMANFAATAN_DIGITAL',
        ],
        'DIMENSI_PROFIL_LULUSAN' => [
            'KEIMANAN_KETAKWAAN', 'KEWARGAAN', 'PENALARAN_KRITIS', 'KREATIVITAS',
            'KOLABORASI', 'KEMANDIRIAN', 'KESEHATAN', 'KOMUNIKASI',
        ],
    ];

    public function activeIntegratedRegistrations(string $tenantId): Collection
    {
        return TenantCurriculumRegistration::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'ACTIVE')
            ->with(['version.curriculum', 'version.source', 'owner'])
            ->get()
            ->filter(fn (TenantCurriculumRegistration $registration): bool => $this->supportsIntegratedPackage($registration))
            ->values();
    }

    public function resolveUniqueActiveRegistration(string $tenantId): ?TenantCurriculumRegistration
    {
        $registrations = $this->activeIntegratedRegistrations($tenantId);

        return $registrations->count() === 1 ? $registrations->first() : null;
    }

    public function supportsIntegratedPackage(TenantCurriculumRegistration $registration): bool
    {
        $registration->loadMissing(['version.curriculum', 'version.source', 'owner']);
        $version = $registration->version;
        $curriculum = $version?->curriculum;
        $versionSource = $version?->source;

        if ($registration->status !== 'ACTIVE'
            || !$version
            || $version->status !== 'ACTIVE'
            || !$version->is_official
            || $version->is_editable
            || strtoupper((string) $curriculum?->code) !== 'KURIKULUM_MERDEKA'
            || !$versionSource
            || !$this->sourceIsUsable($versionSource)) {
            return false;
        }

        $nodes = MultiCurriculumStructure::query()
            ->where('tenant_id', (string) $registration->curriculum_owner_id)
            ->where('multi_curriculum_version_id', (string) $registration->multi_curriculum_version_id)
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->where('is_editable', false)
            ->whereIn('node_type', array_keys(self::REQUIRED_NODES))
            ->with('source')
            ->get()
            ->groupBy('node_type');

        foreach (self::REQUIRED_NODES as $nodeType => $requiredCodes) {
            $actual = $nodes->get($nodeType, collect())
                ->filter(fn (MultiCurriculumStructure $node): bool => $node->source
                    && (string) $node->source->tenant_id === (string) $registration->curriculum_owner_id
                    && $this->sourceIsUsable($node->source))
                ->pluck('code')
                ->map(fn ($code): string => strtoupper((string) $code))
                ->unique()
                ->values()
                ->all();

            sort($actual);
            sort($requiredCodes);

            if ($actual !== $requiredCodes) {
                return false;
            }
        }

        return true;
    }

    private function sourceIsUsable(CurriculumReferenceSource $source): bool
    {
        if ($source->verification_status === 'METADATA_VERIFIED') {
            return true;
        }

        if ($source->verification_status !== 'ARTIFACT_CHECKSUM_VERIFIED') {
            return false;
        }

        try {
            app(OfficialCpArtifactVerifier::class)->verify($source);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
