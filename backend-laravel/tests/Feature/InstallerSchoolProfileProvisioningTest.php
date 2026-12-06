<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Services\InstallerService;
use App\Services\InstallerStateStore;
use App\Services\RolePermissionBootstrapper;
use App\Services\TenantAcademicBootstrapper;
use Database\Seeders\CurriculumReferenceSourceSeeder;
use Database\Seeders\CurriculumRegistryBootstrapSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class InstallerSchoolProfileProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private string $originalStoragePath;
    private string $temporaryStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalStoragePath = storage_path();
        $this->temporaryStoragePath = sys_get_temp_dir() . '/cbt-installer-school-profile-' . Str::uuid();
        File::ensureDirectoryExists($this->temporaryStoragePath);
        $this->app->useStoragePath($this->temporaryStoragePath);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        $this->app->useStoragePath($this->originalStoragePath);
        File::deleteDirectory($this->temporaryStoragePath);

        parent::tearDown();
    }

    public function test_new_installation_creates_school_profile_atomically_with_legacy_profile(): void
    {
        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Registry',
            'code' => Tenant::SYSTEM_TENANT_CODE,
            'status' => 'ACTIVE',
        ]);

        $placeholder = Tenant::create([
            'id' => '4bdcd455-86ee-4ecb-9225-83799b29de1',
            'name' => 'Default Local Madrasah',
            'code' => 'DEFAULT_LOCAL',
            'status' => 'ACTIVE',
        ]);

        $stateStore = app(InstallerStateStore::class);
        $permissionBootstrapper = Mockery::mock(RolePermissionBootstrapper::class);
        $permissionBootstrapper->shouldReceive('bootstrap')->once();

        // The bootstrapper is final; exercise the real bootstrap contract
        // against the disposable official registry fixtures instead of mocking it.
        $this->seed([
            CurriculumReferenceSourceSeeder::class,
            CurriculumRegistryBootstrapSeeder::class,
        ]);
        $academicBootstrapper = new TenantAcademicBootstrapper();

        $installer = new InstallerService($stateStore, $permissionBootstrapper, $academicBootstrapper);

        $reflection = new \ReflectionClass($installer);
        $params = $reflection->getMethod('currentDatabaseParams')->invoke($installer);
        $databaseFingerprint = $reflection->getMethod('databaseFingerprint')->invoke($installer, $params);

        $stateStore->write([
            'state' => 'SCHEMA_READY',
            'db_fingerprint' => $databaseFingerprint,
        ]);

        $context = app(TenantContext::class);
        $context->setTenantId(null);

        $result = $installer->createInitialDataAndAdmin([
            'madrasah_name' => 'Madrasah Profil Lokal',
            'madrasah_code' => 'MI-PROFILE-LOCAL',
            'admin_name' => 'Admin Pengujian',
            'admin_username' => 'admin.profile.test',
            'admin_email' => 'admin.profile@example.test',
            'admin_password' => 'Secure-Test-Password-2026',
        ]);

        $this->assertTrue($result['success'], $result['message'] ?? 'Installer provisioning failed.');
        $this->assertSame(1, Tenant::query()->where('id', '!=', Tenant::SYSTEM_TENANT_ID)->count());
        $this->assertSame(1, SchoolProfile::query()->count());

        $tenant = Tenant::query()->whereKey($result['tenant_id'])->firstOrFail();
        $this->assertSame($placeholder->id, $tenant->id, 'The pristine placeholder UUID must be reused.');
        $this->assertSame('Madrasah Profil Lokal', $tenant->name);
        $this->assertSame('MI-PROFILE-LOCAL', $tenant->code);
        $profile = SchoolProfile::query()->sole();

        $this->assertSame($tenant->id, $profile->migration_source_id);
        $this->assertSame($tenant->name, $profile->name);
        $this->assertSame($tenant->nsm, $profile->nsm);
        $this->assertSame($tenant->npsn, $profile->npsn);
        $this->assertSame($tenant->address, $profile->address);
        $this->assertSame($tenant->logo_path, $profile->logo_path);
        $this->assertSame($tenant->document_logo_path, $profile->document_logo_path);
        $this->assertSame($tenant->favicon_path, $profile->favicon_path);
        $this->assertSame('ADMIN_CREATED', $stateStore->read()['state']);
    }
}
