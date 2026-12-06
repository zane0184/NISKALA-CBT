<?php

namespace Tests\Feature;

use App\Services\InstallerService;
use App\Services\InstallerStateStore;
use App\Services\RolePermissionBootstrapper;
use App\Services\TenantAcademicBootstrapper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

class InstallerFlowTest extends TestCase
{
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
}
