<?php

namespace App\Services;

use App\Data\School\ResolvedSchoolProfile;
use App\Models\LocalInstallationIdentity;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class SchoolProfileResolver
{
    public function resolve(): ?ResolvedSchoolProfile
    {
        if (!Schema::hasTable('local_installation_identities')) {
            return null;
        }

        $identities = LocalInstallationIdentity::withoutGlobalScopes()
            ->limit(2)
            ->get(['tenant_id', 'installation_id', 'product_code']);

        if ($identities->count() !== 1) {
            return null;
        }

        $identity = $identities->first();
        $installationId = (string) ($identity->installation_id ?? '');
        $expectedProductCode = (string) config('license.product_code', 'CBT-MI');

        // Installation identity is a licensing/installation binding, not an
        // operational tenant authorization boundary for local school profile.
        if (
            !Str::isUuid($installationId)
            || (string) ($identity->product_code ?? '') !== $expectedProductCode
        ) {
            return null;
        }

        if (!Schema::hasTable('school_profiles')) {
            return $this->legacyFallback((string) ($identity->tenant_id ?? ''));
        }

        $profiles = SchoolProfile::query()->limit(2)->get();
        if ($profiles->count() > 1) {
            throw new RuntimeException('Multiple active local SchoolProfile records; profile resolution halted.');
        }

        if ($profiles->isEmpty()) {
            if (SchoolProfile::withTrashed()->exists()) {
                throw new RuntimeException('Only soft-deleted SchoolProfile records exist; automatic fallback is blocked.');
            }

            return $this->legacyFallback((string) ($identity->tenant_id ?? ''));
        }

        /** @var SchoolProfile $profile */
        $profile = $profiles->first();
        if (strtoupper((string) $profile->status) !== 'ACTIVE') {
            throw new RuntimeException('Local SchoolProfile is not active; profile resolution halted.');
        }

        // migration_source_id is historical provenance only. SchoolProfile is
        // the local source of truth; legacy Tenant drift must not block reads.
        return $this->fromSchoolProfile($profile);
    }

    private function legacyFallback(string $legacyTenantId): ?ResolvedSchoolProfile
    {
        if (!Str::isUuid($legacyTenantId) || !Schema::hasTable('tenants')) {
            return null;
        }

        $legacyTenant = Tenant::query()->whereKey($legacyTenantId)->first();
        if (!$legacyTenant || $legacyTenant->id === Tenant::SYSTEM_TENANT_ID) {
            return null;
        }

        return $this->fromLegacyTenant($legacyTenant);
    }

    private function fromSchoolProfile(SchoolProfile $profile): ResolvedSchoolProfile
    {
        return new ResolvedSchoolProfile(
            (string) $profile->id,
            (string) $profile->name,
            $profile->short_name,
            $profile->address,
            $profile->nsm,
            $profile->npsn,
            $profile->phone,
            $profile->email,
            $profile->logo_path,
            $profile->document_logo_path,
            $profile->favicon_path,
            'school_profile',
        );
    }

    private function fromLegacyTenant(Tenant $tenant): ResolvedSchoolProfile
    {
        return new ResolvedSchoolProfile(
            (string) $tenant->id,
            (string) $tenant->name,
            $tenant->short_name,
            $tenant->address,
            $tenant->nsm,
            $tenant->npsn,
            $tenant->phone,
            $tenant->email,
            $tenant->logo_path,
            $tenant->document_logo_path,
            $tenant->favicon_path,
            'legacy_fallback',
        );
    }
}
