<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Services\InstallerService;
use App\Services\InstallerStateStore;
use App\Services\RolePermissionBootstrapper;
use App\Services\TenantAcademicBootstrapper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

class InstallerFlowTest extends TestCase
{
    use DatabaseTransactions;
    public function test_fresh_extract_bootstraps_env_key_and_file_backed_runtime_defaults(): void
    {
        $environmentPath = base_path('.env');
        $hadEnvironment = File::exists($environmentPath);
        $originalEnvironment = $hadEnvironment ? File::get($environmentPath) : null;
        $originalConfig = [
            'app.env' => config('app.env'),
            'app.key' => config('app.key'),
            'session.driver' => config('session.driver'),
            'cache.default' => config('cache.default'),
        ];

        try {
            if ($hadEnvironment) {
                $this->assertFalse(is_link($environmentPath), 'Test requires a regular .env file.');
                File::delete($environmentPath);
            }

            $service = app(InstallerService::class);
            $result = $service->bootstrapEnvironment();

            $this->assertTrue($result['success'], $result['message']);
            $this->assertFileExists($environmentPath);
            $environment = File::get($environmentPath);
            $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $environment);
            $this->assertMatchesRegularExpression('/^SESSION_DRIVER=file$/m', $environment);
            $this->assertMatchesRegularExpression('/^CACHE_STORE=file$/m', $environment);
            $this->assertMatchesRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\/=]+$/m', $environment);
            preg_match('/^APP_KEY=base64:([A-Za-z0-9+\/=]+)$/m', $environment, $matches);
            $this->assertSame(32, strlen(base64_decode($matches[1] ?? '', true) ?: ''));
            $this->assertSame('production', config('app.env'));
            $this->assertSame('file', config('session.driver'));
            $this->assertSame('file', config('cache.default'));
        } finally {
            if ($hadEnvironment && is_string($originalEnvironment)) {
                File::put($environmentPath, $originalEnvironment);
            } elseif (!$hadEnvironment) {
                File::delete($environmentPath);
            }

            config($originalConfig);
        }
    }

    public function test_first_install_entry_bootstraps_env_before_authorization_redirect(): void
    {
        $environmentPath = base_path('.env');
        $hadEnvironment = File::exists($environmentPath);
        $originalEnvironment = $hadEnvironment ? File::get($environmentPath) : null;
        $originalConfig = [
            'app.env' => config('app.env'),
            'app.key' => config('app.key'),
            'session.driver' => config('session.driver'),
            'cache.default' => config('cache.default'),
        ];

        try {
            if ($hadEnvironment) {
                $this->assertFalse(is_link($environmentPath), 'Test requires a regular .env file.');
                File::delete($environmentPath);
            }

            $response = $this->get('/install');

            $response->assertRedirect(route('installer.authorize.form'));
            $this->assertFileExists($environmentPath);
            $environment = File::get($environmentPath);
            $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $environment);
            $this->assertMatchesRegularExpression('/^SESSION_DRIVER=file$/m', $environment);
            $this->assertMatchesRegularExpression('/^CACHE_STORE=file$/m', $environment);
            $this->assertMatchesRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\\/=]+$/m', $environment);
            preg_match('/^APP_KEY=base64:([A-Za-z0-9+\\/=]+)$/m', $environment, $matches);
            $this->assertSame(32, strlen(base64_decode($matches[1] ?? '', true) ?: ''));
        } finally {
            if ($hadEnvironment && is_string($originalEnvironment)) {
                File::put($environmentPath, $originalEnvironment);
            } elseif (!$hadEnvironment) {
                File::delete($environmentPath);
            }

            config($originalConfig);
        }
    }


    public function test_pre_activation_step_five_retry_cleans_retired_roles_and_locks_installer(): void
    {
        $originalConfig = [
            'license.pre_activation_2026' => config('license.pre_activation_2026'),
            'app.installed' => config('app.installed'),
            'installer.bootstrap_token' => config('installer.bootstrap_token'),
        ];
        $lockPath = storage_path('installed.lock');
        $runtimePath = storage_path('app/private/installer-runtime.php');
        $hadLock = is_file($lockPath);
        $originalLock = $hadLock ? file_get_contents($lockPath) : null;
        $hadRuntime = is_file($runtimePath);
        $originalRuntime = $hadRuntime ? file_get_contents($runtimePath) : null;

        try {
            config([
                'license.pre_activation_2026' => true,
                'app.installed' => false,
                'installer.bootstrap_token' => 'installer-test-token',
            ]);

            $retiredRole = Role::firstOrCreate(['name' => 'PROKTOR'], ['label' => 'Proktor Lama']);
            $legacyPermission = Permission::firstOrCreate(
                ['name' => 'legacy.proctor.manage'],
                ['label' => 'Legacy proctor permission']
            );
            $retiredRole->permissions()->sync([$legacyPermission->id]);

            $state = [
                'state' => 'PRE_ACTIVATION_READY',
                'license_mode' => 'PRE_ACTIVATION_2026',
                'tenant_id' => 'tenant-test',
                'admin_id' => null,
                'installation_identity_id' => 'identity-test',
                'license_id' => null,
                'license_revision' => null,
                'pre_activation_issued_at' => now()->subDay()->toIso8601String(),
                'pre_activation_expires_at' => now()->addDays(30)->toIso8601String(),
            ];

            $stateStore = Mockery::mock(InstallerStateStore::class);
            $stateStore->shouldReceive('synchronized')
                ->once()
                ->andReturnUsing(fn (callable $callback) => $callback($state));
            $stateStore->shouldReceive('write')->twice();

            $auditService = Mockery::mock(\App\Services\AuditService::class);
            $auditService->shouldReceive('log')->once();
            $this->app->instance(\App\Services\AuditService::class, $auditService);

            Artisan::shouldReceive('call')
                ->once()
                ->with('config:clear')
                ->andReturn(0);

            $service = Mockery::mock(InstallerService::class, [
                $stateStore,
                app(RolePermissionBootstrapper::class),
                app(TenantAcademicBootstrapper::class),
            ])->makePartial();
            $service->shouldReceive('verifyInstallationPostconditions')
                ->once()
                ->with($state)
                ->andReturn([
                    'success' => true,
                    'migration_count' => 94,
                    'schema_fingerprint' => str_repeat('a', 64),
                ]);

            $this->assertTrue($service->lockInstaller());
            $this->assertFileExists($lockPath);
            $lock = json_decode((string) file_get_contents($lockPath), true);
            $this->assertSame('PRE_ACTIVATION_2026', $lock['license_mode'] ?? null);
            $this->assertSame('identity-test', $lock['installation_identity_id'] ?? null);
            $this->assertDatabaseMissing('roles', ['id' => $retiredRole->id]);

            $expectedRoles = ['ADMIN_MADRASAH', 'GURU', 'KAMAD', 'PENGAWAS_MADRASAH', 'SISWA'];
            $this->assertSame($expectedRoles, Role::query()->pluck('name')->sort()->values()->all());
            $this->assertTrue(Role::where('name', 'KAMAD')->first()->permissions()->exists());
            $this->assertTrue(Role::where('name', 'PENGAWAS_MADRASAH')->first()->permissions()->exists());
        } finally {
            if ($hadLock && is_string($originalLock)) {
                file_put_contents($lockPath, $originalLock);
            } elseif (is_file($lockPath)) {
                unlink($lockPath);
            }
            if ($hadRuntime && is_string($originalRuntime)) {
                file_put_contents($runtimePath, $originalRuntime);
            } elseif (is_file($runtimePath)) {
                unlink($runtimePath);
            }
            config($originalConfig);
        }
    }

    public function test_retry_after_partial_migration_wipes_database_before_restarting_migrations(): void
    {
        config([
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => 3306,
            'database.connections.mysql.database' => 'niskala_installer_retry_test',
            'database.connections.mysql.username' => 'installer_test',
            'database.connections.mysql.password' => '',
            'app.installed' => false,
        ]);

        $fingerprint = hash('sha256', json_encode([
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'niskala_installer_retry_test',
            'username' => 'installer_test',
        ], JSON_THROW_ON_ERROR));

        $stateStore = Mockery::mock(InstallerStateStore::class);
        $stateStore->shouldReceive('synchronized')
            ->once()
            ->andReturnUsing(fn (callable $callback) => $callback([
                'state' => 'SCHEMA_FAILED',
                'db_fingerprint' => $fingerprint,
            ]));
        $stateStore->shouldReceive('write')->twice();

        $service = Mockery::mock(InstallerService::class, [
            $stateStore,
            Mockery::mock(RolePermissionBootstrapper::class),
            app(TenantAcademicBootstrapper::class),
        ])->makePartial();
        $service->shouldReceive('checkRequirements')->once()->andReturn(['is_ready' => true]);
        $service->shouldReceive('isInstalled')->once()->andReturnFalse();
        $service->shouldReceive('inspectDatabase')->once()->andReturn([
            'success' => true,
            'is_empty' => false,
            'objects' => ['users', 'migrations'],
        ]);

        Artisan::shouldReceive('call')
            ->once()
            ->with('db:wipe', ['--force' => true, '--drop-views' => true])
            ->ordered()
            ->andReturn(0);
        Artisan::shouldReceive('call')
            ->once()
            ->with('migrate', ['--force' => true])
            ->ordered()
            ->andReturn(1);
        Artisan::shouldReceive('output')->twice()->andReturn('partial migration output');

        $result = $service->runMigrations();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Database parsial', $result['message']);
    }

    public function test_chunked_migration_endpoint_reports_progress_and_preserves_the_95_migration_five_role_contract(): void
    {
        $migrationFiles = glob(database_path('migrations/*.php')) ?: [];
        $this->assertCount(95, $migrationFiles);
        $this->assertSame(95, (int) \Illuminate\Support\Facades\DB::table('migrations')->count());

        $service = Mockery::mock(InstallerService::class);
        $service->shouldReceive('runMigrationBatch')->once()->with(0)->andReturn([
            'success' => true,
            'completed' => false,
            'processed_count' => 0,
            'total_count' => 95,
            'percentage' => 0,
            'next_batch' => 1,
            'message' => 'Database siap.',
        ]);
        $service->shouldReceive('runMigrationBatch')->once()->with(1)->andReturn([
            'success' => true,
            'completed' => true,
            'processed_count' => 95,
            'total_count' => 95,
            'percentage' => 100,
            'next_batch' => null,
            'redirect_url' => route('installer.admin'),
            'message' => 'Migrasi selesai.',
        ]);
        $this->app->instance(InstallerService::class, $service);

        $this->withoutMiddleware()
            ->postJson('/install/migrations/batch', ['batch' => 0])
            ->assertOk()
            ->assertJsonPath('completed', false)
            ->assertJsonPath('percentage', 0)
            ->assertJsonPath('next_batch', 1);

        $this->postJson('/install/migrations/batch', ['batch' => 1])
            ->assertOk()
            ->assertJsonPath('completed', true)
            ->assertJsonPath('processed_count', 95)
            ->assertJsonPath('total_count', 95)
            ->assertJsonPath('percentage', 100)
            ->assertJsonPath('redirect_url', route('installer.admin'));

        app(RolePermissionBootstrapper::class)->bootstrap();
        $this->assertSame(
            ['ADMIN_MADRASAH', 'GURU', 'KAMAD', 'PENGAWAS_MADRASAH', 'SISWA'],
            \App\Models\Role::query()->pluck('name')->sort()->values()->all()
        );
    }
}
