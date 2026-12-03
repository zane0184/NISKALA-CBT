<?php

namespace Tests\Feature;

use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Services\BrandingAssetReferenceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandingAssetReferenceGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_reference_prevents_asset_from_being_considered_unreferenced(): void
    {
        $this->createTenant(['logo_path' => 'tenants/example/branding/logo.png']);

        $this->assertTrue(app(BrandingAssetReferenceGuard::class)->isReferenced('tenants/example/branding/logo.png'));
    }

    public function test_school_profile_reference_prevents_asset_deletion(): void
    {
        SchoolProfile::create([
            'name' => 'School Profile Guard',
            'logo_path' => 'tenants/example/branding/logo.png',
        ]);

        $this->assertTrue(app(BrandingAssetReferenceGuard::class)->isReferenced('tenants/example/branding/logo.png'));
    }

    public function test_soft_deleted_school_profile_still_retains_asset_reference(): void
    {
        $profile = SchoolProfile::create([
            'name' => 'Retained School Profile',
            'favicon_path' => 'tenants/example/branding/favicon.png',
        ]);
        $profile->delete();

        $this->assertTrue(app(BrandingAssetReferenceGuard::class)->isReferenced('tenants/example/branding/favicon.png'));
    }

    public function test_guard_returns_false_when_no_school_or_legacy_record_references_asset(): void
    {
        $this->createTenant();
        SchoolProfile::create(['name' => 'Unrelated School']);

        $this->assertFalse(app(BrandingAssetReferenceGuard::class)->isReferenced('tenants/example/branding/orphan.png'));
    }

    public function test_guard_checks_document_logo_and_favicon_columns(): void
    {
        $this->createTenant(['document_logo_path' => 'tenants/example/branding/document.png']);
        SchoolProfile::create([
            'name' => 'Favicon School',
            'favicon_path' => 'tenants/example/branding/favicon.png',
        ]);

        $guard = app(BrandingAssetReferenceGuard::class);

        $this->assertTrue($guard->isReferenced('tenants/example/branding/document.png'));
        $this->assertTrue($guard->isReferenced('tenants/example/branding/favicon.png'));
    }

    private function createTenant(array $overrides = []): Tenant
    {
        return Tenant::create(array_merge([
            'name' => 'Branding Guard Tenant',
            'code' => 'BRANDING-GUARD',
            'nsm' => '123456789012',
            'npsn' => '12345678',
            'status' => 'ACTIVE',
        ], $overrides));
    }
}
