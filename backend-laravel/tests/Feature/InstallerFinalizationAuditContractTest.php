<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Data\Audit\AuditActor;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditService;
use App\Services\InstallerService;
use App\Services\InstallerStateStore;
use App\Services\RolePermissionBootstrapper;
use App\Services\TenantAcademicBootstrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class InstallerFinalizationAuditContractTest extends TestCase
{
    use RefreshDatabase;

    private string $originalStoragePath;
    private string $temporaryStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalStoragePath = storage_path();
        $this->temporaryStoragePath = sys_get_temp_dir() . '/cbt-installer-audit-' . Str::uuid();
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

    public function test_pre_activation_lock_records_installer_audit_and_commits_lock_artifacts(): void
    {
        [$tenant, $admin] = $this->createLocalAdmin();

        config([
            'license.pre_activation_2026' => true,
            'installer.bootstrap_token' => 'bootstrap-before-finalization',
            'app.installed' => false,
        ]);

        $identityId = (string) Str::uuid();
        $stateStore = app(InstallerStateStore::class);
        $stateStore->write($this->preActivationReadyState($tenant, $admin, $identityId));

        $installer = $this->mockInstallerWithSuccessfulPostconditions($stateStore);
        Artisan::shouldReceive('call')
            ->once()
            ->with('config:clear')
            ->andReturn(0);

        $this->assertTrue($installer->lockInstaller());

        $state = $stateStore->read();
        $this->assertSame('LOCKED', $state['state']);

        $lockPath = storage_path('installed.lock');
        $runtimePath = storage_path('app/private/installer-runtime.php');
        $this->assertFileExists($lockPath);
        $this->assertFileExists($runtimePath);
        $this->assertSame(['bootstrap_token' => null], require $runtimePath);
        $this->assertNull(config('installer.bootstrap_token'));
        $this->assertTrue((bool) config('app.installed'));

        $lock = json_decode(File::get($lockPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($identityId, $lock['installation_identity_id']);
        $this->assertSame('PRE_ACTIVATION_2026', $lock['license_mode']);
        $this->assertSame($tenant->id, $lock['tenant_id']);
        $this->assertSame($admin->id, $lock['admin_id']);

        $event = AuditLog::query()
            ->where('action', 'PRE_ACTIVATION_FINALIZED')
            ->where('entity_id', $identityId)
            ->sole();

        $this->assertSame('INSTALLER', $event->actor_type);
        $this->assertSame('CBT Installer', $event->actor_name_snapshot);
        $this->assertSame((string) $admin->id, (string) $event->user_id);
        $this->assertSame('LOCKED', $event->new_values['state'] ?? null);
        $this->assertSame('PRE_ACTIVATION_2026', $event->new_values['license_mode'] ?? null);
    }

    public function test_pre_activation_lock_rolls_back_runtime_and_lock_files_when_audit_write_fails(): void
    {
        [$tenant, $admin] = $this->createLocalAdmin();

        config([
            'license.pre_activation_2026' => true,
            'installer.bootstrap_token' => 'bootstrap-original',
            'app.installed' => false,
        ]);

        $identityId = (string) Str::uuid();
        $stateStore = app(InstallerStateStore::class);
        $stateStore->write($this->preActivationReadyState($tenant, $admin, $identityId));

        $runtimePath = storage_path('app/private/installer-runtime.php');
        File::ensureDirectoryExists(dirname($runtimePath));
        $originalRuntimeContents = "<?php\n\nreturn ['bootstrap_token' => 'preserved-runtime-token'];\n";
        File::put($runtimePath, $originalRuntimeContents);

        $auditService = Mockery::mock(AuditService::class);
        $auditService->shouldReceive('log')
            ->once()
            ->with(
                'PRE_ACTIVATION_FINALIZED',
                'installation',
                $identityId,
                Mockery::type('array'),
                Mockery::type('array'),
                Mockery::type(AuditActor::class)
            )
            ->andThrow(new RuntimeException('simulated audit persistence failure'));
        $this->app->instance(AuditService::class, $auditService);

        $installer = $this->mockInstallerWithSuccessfulPostconditions($stateStore);
        Artisan::shouldReceive('call')
            ->twice()
            ->with('config:clear')
            ->andReturn(0);

        $this->assertFalse($installer->lockInstaller());

        $this->assertSame('INSTALL_VERIFIED', $stateStore->read()['state']);
        $this->assertFileDoesNotExist(storage_path('installed.lock'));
        $this->assertSame($originalRuntimeContents, File::get($runtimePath));
        $this->assertFalse((bool) config('app.installed'));
        $this->assertSame('bootstrap-original', config('installer.bootstrap_token'));

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'PRE_ACTIVATION_FINALIZED',
            'entity_id' => $identityId,
        ]);
    }

    public function test_failed_postcondition_writes_private_diagnostic_without_secrets(): void
    {
        [$tenant, $admin] = $this->createLocalAdmin();
        config(['license.pre_activation_2026' => true, 'app.installed' => false]);
        $stateStore = app(InstallerStateStore::class);
        $stateStore->write($this->preActivationReadyState($tenant, $admin, (string) Str::uuid()));

        $installer = Mockery::mock(InstallerService::class, [
            $stateStore,
            app(RolePermissionBootstrapper::class),
            app(TenantAcademicBootstrapper::class),
        ])->makePartial();
        $installer->shouldReceive('verifyInstallationPostconditions')
            ->once()
            ->andReturn(['success' => false, 'failure_code' => 'INSTALL_MIGRATION_LEDGER_INCOMPLETE']);

        $this->assertFalse($installer->lockInstaller());
        $this->assertSame('INSTALL_MIGRATION_LEDGER_INCOMPLETE', $installer->lastFinalizationFailureCode());
        $diagnosticPath = storage_path('app/private/installer-diagnostics.log');
        $this->assertFileExists($diagnosticPath);
        $diagnostic = File::get($diagnosticPath);
        $this->assertStringContainsString('INSTALL_MIGRATION_LEDGER_INCOMPLETE', $diagnostic);
        $this->assertStringNotContainsString('bootstrap-before-finalization', $diagnostic);
        $this->assertStringNotContainsString((string) $admin->id, $diagnostic);
        $this->assertSame('PRE_ACTIVATION_READY', $stateStore->read()['state']);
        $this->assertFileDoesNotExist(storage_path('installed.lock'));
    }

    private function createLocalAdmin(): array
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);

        return [$tenant, $admin];
    }

    private function preActivationReadyState(Tenant $tenant, User $admin, string $identityId): array
    {
        return [
            'state' => 'PRE_ACTIVATION_READY',
            'license_mode' => 'PRE_ACTIVATION_2026',
            'tenant_id' => (string) $tenant->id,
            'admin_id' => (string) $admin->id,
            'installation_identity_id' => $identityId,
            'license_id' => 'pilot-license-contract-test',
            'license_revision' => 1,
            'pre_activation_issued_at' => now()->subDay()->toIso8601String(),
            'pre_activation_expires_at' => now()->addDays(90)->toIso8601String(),
        ];
    }

    private function mockInstallerWithSuccessfulPostconditions(InstallerStateStore $stateStore): InstallerService
    {
        $installer = Mockery::mock(InstallerService::class, [
            $stateStore,
            app(RolePermissionBootstrapper::class),
            app(TenantAcademicBootstrapper::class),
        ])->makePartial();

        $installer->shouldReceive('verifyInstallationPostconditions')
            ->once()
            ->with(Mockery::type('array'))
            ->andReturn([
                'success' => true,
                'migration_count' => 123,
                'schema_fingerprint' => str_repeat('a', 64),
            ]);

        return $installer;
    }
}
