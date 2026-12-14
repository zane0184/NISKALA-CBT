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

class TenantBrandingLocalReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_layout_branding_reads_local_profile_and_asset_without_authenticated_tenant_context(): void
    {
        $localTenant = $this->createTenant('MI-LOCAL-BRAND');
        $otherTenant = $this->createTenant('MI-OTHER-BRAND');

        LocalInstallationIdentity::create([
            'tenant_id' => $localTenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'local-brand-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'local.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        $profile = SchoolProfile::create([
            'name' => 'Madrasah Lokal',
            'short_name' => 'MI Lokal',
            'logo_path' => 'tenants/' . $localTenant->id . '/branding/logo.png',
            'status' => 'ACTIVE',
        ]);

        $localAsset = storage_path('app/public/' . $profile->logo_path);
        File::ensureDirectoryExists(dirname($localAsset));
        File::put($localAsset, 'local-branding-asset');

        $otherAssetPath = 'tenants/' . $otherTenant->id . '/branding/logo.png';
        $otherAsset = storage_path('app/public/' . $otherAssetPath);
        File::ensureDirectoryExists(dirname($otherAsset));
        File::put($otherAsset, 'other-branding-asset');

        $user = User::factory()->create(['tenant_id' => $otherTenant->id]);
        $this->actingAs($user);
        app(TenantContext::class)->setTenantId($otherTenant->id);

        $branding = app(TenantBrandingService::class);
        $resolved = $branding->currentSchoolProfile();

        $this->assertNotNull($resolved);
        $this->assertSame($profile->id, $resolved->id);
        $this->assertSame('Madrasah Lokal', $resolved->name);
        $this->assertSame('MI Lokal', $resolved->shortName);
        $this->assertSame(realpath($localAsset), $branding->localPath($profile->logo_path));
        $this->assertNotNull($branding->publicUrl($profile->logo_path));
        $this->assertNull($branding->localPath($otherAssetPath));

        File::deleteDirectory(storage_path('app/public/tenants/' . $localTenant->id));
        File::deleteDirectory(storage_path('app/public/tenants/' . $otherTenant->id));
    }

    private function createTenant(string $code): Tenant
    {
        return Tenant::create([
            'name' => $code,
            'code' => $code,
            'nsm' => (string) random_int(100000000000, 999999999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
        ]);
    }
}
