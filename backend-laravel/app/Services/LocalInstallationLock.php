<?php

namespace App\Services;

use App\Models\LocalInstallationIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class LocalInstallationLock
{
    /**
     * Lock and validate the single local installation identity.
     *
     * Call this inside the same DB transaction as the profile/branding write.
     * All local profile and branding writers must acquire this lock before
     * locking SchoolProfile or the legacy Tenant compatibility row.
     */
    public function lockIdentity(): LocalInstallationIdentity
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Local installation identity lock must be acquired inside a database transaction.');
        }

        if (!Schema::hasTable('local_installation_identities')) {
            throw new RuntimeException('Local installation identity table is unavailable; local write halted.');
        }

        $identities = LocalInstallationIdentity::withoutGlobalScopes()
            ->lockForUpdate()
            ->limit(2)
            ->get(['id', 'tenant_id', 'installation_id', 'product_code']);

        if ($identities->count() !== 1) {
            throw new RuntimeException(sprintf(
                'Expected exactly one local installation identity; found %d. Local write halted.',
                $identities->count()
            ));
        }

        /** @var LocalInstallationIdentity $identity */
        $identity = $identities->first();
        $expectedProductCode = (string) config('license.product_code', 'CBT-MI');

        if (
            !Str::isUuid((string) $identity->tenant_id)
            || !Str::isUuid((string) $identity->installation_id)
            || (string) $identity->product_code !== $expectedProductCode
        ) {
            throw new RuntimeException('Local installation identity is invalid or belongs to another product; local write halted.');
        }

        return $identity;
    }
}
