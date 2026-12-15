<?php

namespace App\Services;

use App\Models\SchoolProfile;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class SchoolProfileBackfillService
{
    private const PROFILE_COLUMNS = [
        'name',
        'short_name',
        'level',
        'ownership_status',
        'nsm',
        'npsn',
        'address',
        'village',
        'district',
        'city',
        'province',
        'postal_code',
        'phone',
        'email',
        'website',
        'principal_name',
        'additional_info',
        'logo_path',
        'document_logo_path',
        'favicon_path',
        'status',
    ];

    /**
     * Inspect or copy the single legacy madrasah profile.
     *
     * Dry-run is the default. Apply must be explicitly requested by the caller.
     *
     * @return array{mode:string,result:string,source_id:string,profile_id:?string,fields:array<string,mixed>}
     */
    public function run(bool $apply = false): array
    {
        return DB::transaction(function () use ($apply): array {
            $tenants = Tenant::withTrashed()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $reservedById = $tenants->firstWhere('id', Tenant::SYSTEM_TENANT_ID);
            $reservedByCode = $tenants->firstWhere('code', Tenant::SYSTEM_TENANT_CODE);

            if (
                ($reservedById && $reservedById->code !== Tenant::SYSTEM_TENANT_CODE)
                || ($reservedByCode && $reservedByCode->id !== Tenant::SYSTEM_TENANT_ID)
                || ($reservedById && $reservedById->trashed())
                || ($reservedByCode && $reservedByCode->trashed())
            ) {
                throw new RuntimeException('Reserved SYSTEM tenant identity is inconsistent or soft-deleted; backfill halted.');
            }

            $candidates = $tenants->reject(
                fn (Tenant $tenant): bool => $tenant->id === Tenant::SYSTEM_TENANT_ID
                    && $tenant->code === Tenant::SYSTEM_TENANT_CODE
            );

            if ($candidates->count() !== 1) {
                throw new RuntimeException(sprintf(
                    'Expected exactly one non-system Tenant row; found %d. No profile was written.',
                    $candidates->count()
                ));
            }

            /** @var Tenant $source */
            $source = $candidates->first();

            if ($source->trashed()) {
                throw new RuntimeException('The only non-system Tenant candidate is soft-deleted; backfill halted.');
            }

            $fields = [];
            foreach (self::PROFILE_COLUMNS as $column) {
                $fields[$column] = $source->getAttribute($column);
            }

            $existingProfiles = SchoolProfile::withTrashed()
                ->lockForUpdate()
                ->limit(2)
                ->get();

            if ($existingProfiles->count() > 1) {
                throw new RuntimeException('Multiple local SchoolProfile records exist; explicit reconciliation is required before backfill.');
            }

            if ($existingProfiles->count() === 1) {
                /** @var SchoolProfile $existingProfile */
                $existingProfile = $existingProfiles->first();
                if ($existingProfile->trashed()) {
                    throw new RuntimeException('Existing local SchoolProfile is soft-deleted; restore/reconcile it explicitly before retrying backfill.');
                }
                if (strtoupper((string) $existingProfile->status) !== 'ACTIVE') {
                    throw new RuntimeException('Existing local SchoolProfile is not active; explicit reconciliation is required.');
                }
                if ((string) $existingProfile->migration_source_id !== (string) $source->id) {
                    throw new RuntimeException('Existing local SchoolProfile is not linked to the single legacy source; explicit reconciliation is required.');
                }

                // The local profile is authoritative after the first backfill.
                // Never compare it to or overwrite it from the legacy Tenant again.
                return [
                    'mode' => $apply ? 'apply' : 'dry-run',
                    'result' => 'already_migrated_noop',
                    'source_id' => $source->id,
                    'profile_id' => $existingProfile->id,
                    'fields' => $fields,
                ];
            }

            foreach (['nsm', 'npsn'] as $uniqueColumn) {
                $value = $fields[$uniqueColumn];
                if ($value !== null && SchoolProfile::withTrashed()->where($uniqueColumn, $value)->exists()) {
                    throw new RuntimeException("SchoolProfile {$uniqueColumn} conflict detected; no profile was written.");
                }
            }

            if (!$apply) {
                return [
                    'mode' => 'dry-run',
                    'result' => 'ready_to_apply',
                    'source_id' => $source->id,
                    'profile_id' => null,
                    'fields' => $fields,
                ];
            }

            $profile = new SchoolProfile();
            $profile->id = (string) Str::uuid();
            $profile->migration_source_id = $source->id;
            $profile->forceFill($fields);
            $profile->save();

            return [
                'mode' => 'apply',
                'result' => 'created',
                'source_id' => $source->id,
                'profile_id' => $profile->id,
                'fields' => $fields,
            ];
        }, 3);
    }

}
