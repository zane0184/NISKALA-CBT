<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\LocalInstallationIdentity;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantBrandingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantBrandingReferenceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_delete_managed_preserves_asset_referenced_by_local_school_profile(): void
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Branding Test',
            'code' => 'MI-BRANDING-REF',
            'nsm' => '111122223333',
            'npsn' => '12344321',
            'status' => 'ACTIVE',
        ]);

        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);

        app(TenantContext::class)->setTenantId($tenant->id);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'branding-test-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        $relativePath = 'tenants/' . $tenant->id . '/branding/shared-logo.png';
        $absolutePath = storage_path('app/public/' . $relativePath);
        File::ensureDirectoryExists(dirname($absolutePath));

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
            true
        );
        $this->assertNotFalse($png);
        File::put($absolutePath, $png);

        // The legacy Tenant no longer points to the asset, but the additive
        // SchoolProfile backfill still references the same retained file.
        SchoolProfile::create([
            'name' => 'Madrasah Branding Test',
            'logo_path' => $relativePath,
            'status' => 'ACTIVE',
        ]);

        app(TenantBrandingService::class)->deleteManaged($relativePath, $tenant->id);

        $this->assertFileExists($absolutePath, 'A branding file still referenced by SchoolProfile must not be deleted.');
    }

    public function test_delete_managed_preserves_asset_referenced_by_soft_deleted_school_profile(): void
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Branding Retention Test',
            'code' => 'MI-BRANDING-RETAIN',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'status' => 'ACTIVE',
        ]);

        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAs($user);
        app(TenantContext::class)->setTenantId($tenant->id);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'branding-retain-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        $relativePath = 'tenants/' . $tenant->id . '/branding/retained-logo.png';
        $absolutePath = storage_path('app/public/' . $relativePath);
        File::ensureDirectoryExists(dirname($absolutePath));
        File::put($absolutePath, 'retained branding asset');

        $profile = SchoolProfile::create([
            'name' => 'Madrasah Branding Retention Test',
            'logo_path' => $relativePath,
            'status' => 'ACTIVE',
        ]);
        $profile->delete();

        app(TenantBrandingService::class)->deleteManaged($relativePath, $tenant->id);

        $this->assertSoftDeleted('school_profiles', ['id' => $profile->id]);
        $this->assertFileExists(
            $absolutePath,
            'A soft-deleted SchoolProfile remains part of the retained history and must keep its branding asset.'
        );
    }


    public function test_delete_managed_uses_local_identity_without_authenticated_user_context(): void
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Branding Local Delete',
            'code' => 'MI-BRANDING-LOCAL-DELETE',
            'nsm' => '111122223345',
            'npsn' => '12344333',
            'status' => 'ACTIVE',
        ]);
        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'branding-no-auth-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'branding-no-auth.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        $relativePath = 'tenants/' . $tenant->id . '/branding/orphan-logo.png';
        $absolutePath = storage_path('app/public/' . $relativePath);
        File::ensureDirectoryExists(dirname($absolutePath));
        File::put($absolutePath, 'unreferenced managed asset');

        app(TenantBrandingService::class)->deleteManaged($relativePath, $tenant->id);

        $this->assertFileDoesNotExist($absolutePath);
    }

}
