<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InstallerService;
use App\Services\InstallerStateStore;
use App\Services\RolePermissionBootstrapper;
use App\Services\TenantAcademicBootstrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class InstallerGlobalAccountIdentityCollisionTest extends TestCase
{
    use RefreshDatabase;

    private string $originalStoragePath;
    private string $temporaryStoragePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStoragePath = storage_path();
        $this->temporaryStoragePath = sys_get_temp_dir().'/cbt-installer-global-identity-'.Str::uuid();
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

    public function test_installer_rejects_username_owned_by_another_legacy_tenant_without_modifying_existing_account(): void
    {
        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Registry',
            'code' => Tenant::SYSTEM_TENANT_CODE,
            'status' => 'ACTIVE',
        ]);
        $existingTenant = Tenant::factory()->create();

        $context = new TenantContext();
        $context->setTenantId($existingTenant->id);
        $this->app->instance(TenantContext::class, $context);
        $existingUser = User::factory()->create([
            'tenant_id' => $existingTenant->id,
            'name' => 'Admin Existing',
            'username' => 'admin.collision',
            'email' => 'admin.existing@example.test',
            'password' => Hash::make('Existing-Password-2026'),
        ]);

        $stateStore = app(InstallerStateStore::class);
        $permissionBootstrapper = Mockery::mock(RolePermissionBootstrapper::class);
        $permissionBootstrapper->shouldNotReceive('bootstrap');
        $installer = new InstallerService(
            $stateStore,
            $permissionBootstrapper,
            new TenantAcademicBootstrapper()
        );

        $reflection = new \ReflectionClass($installer);
        $params = $reflection->getMethod('currentDatabaseParams')->invoke($installer);
        $fingerprint = $reflection->getMethod('databaseFingerprint')->invoke($installer, $params);
        $stateStore->write([
            'state' => 'SCHEMA_READY',
            'db_fingerprint' => $fingerprint,
        ]);

        $result = $installer->createInitialDataAndAdmin([
            'madrasah_name' => 'Madrasah Baru',
            'madrasah_code' => 'MI-NEW-INSTALL',
            'admin_name' => 'Admin Baru',
            'admin_username' => 'admin.collision',
            'admin_email' => 'admin.new@example.test',
            'admin_password' => 'New-Admin-Password-2026',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('tidak cocok atau tidak lengkap', $result['message']);
        $this->assertDatabaseCount('tenants', 2);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('school_profiles', 0);

        $existingUser->refresh();
        $this->assertSame('Admin Existing', $existingUser->name);
        $this->assertSame('admin.collision', $existingUser->username);
        $this->assertSame('admin.existing@example.test', $existingUser->email);
        $this->assertTrue(Hash::check('Existing-Password-2026', $existingUser->password));
    }
}
