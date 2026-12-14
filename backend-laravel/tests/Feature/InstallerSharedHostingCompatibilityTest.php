<?php

namespace Tests\Feature;

use App\Services\InstallerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

class InstallerSharedHostingCompatibilityTest extends TestCase
{
    public function test_shared_hosting_profile_is_non_blocking_when_redis_is_unavailable(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.redis.default.host' => '127.0.0.1',
            'database.redis.default.port' => 1,
            'database.redis.default.password' => null,
        ]);
        $this->app->instance('request', Request::create('https://localhost/install/requirements', 'GET'));

        $requirements = app(InstallerService::class)->checkRequirements();

        $this->assertContains($requirements['redis_status'], ['NOT_INSTALLED', 'UNREACHABLE']);
        $this->assertSame('SHARED_HOSTING', $requirements['hosting_profile']['profile']);
        $this->assertSame('file', $requirements['recommended_cache_store']);
        $this->assertSame('database', $requirements['recommended_queue_connection']);
        $this->assertStringContainsString('SEMI_ONLINE', $requirements['hosting_profile']['operational_recommendation']);
        $this->assertArrayHasKey('symlink_status', $requirements);
        $this->assertContains($requirements['symlink_status'], ['AVAILABLE', 'DISABLED']);

        $mandatoryRequirementsSatisfied = $requirements['php']['satisfied']
            && $requirements['extensions']['satisfied']
            && $requirements['permissions']['satisfied']
            && $requirements['environment']['https']
            && $requirements['app_key']['configured'];

        if ($mandatoryRequirementsSatisfied) {
            $this->assertTrue($requirements['is_ready'], 'Optional Redis/symlink diagnostics must not block a server that meets mandatory requirements.');
        } else {
            $this->assertFalse($requirements['is_ready']);
        }
    }

    public function test_avatar_storage_url_has_a_safe_laravel_fallback_without_a_public_symlink(): void
    {
        $namespace = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $filename = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb.jpg';
        $directory = storage_path('app/public/tenants/'.$namespace.'/avatars');
        File::ensureDirectoryExists($directory);

        $image = imagecreatetruecolor(1, 1);
        $avatarPath = $directory.'/'.$filename;
        imagejpeg($image, $avatarPath);
        imagedestroy($image);

        try {
            $this->get('/storage/tenants/'.$namespace.'/avatars/'.$filename)
                ->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg');

            $this->get('/storage/.env')->assertNotFound();
        } finally {
            File::deleteDirectory(storage_path('app/public/tenants/'.$namespace));
        }
    }

    public function test_requirements_page_renders_hosting_diagnostics_and_contextual_cpanel_guidance(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $requirements = app(InstallerService::class)->checkRequirements();
        $requirements['is_ready'] = false;
        $requirements['extensions']['list']['gd'] = false;
        $requirements['permissions']['list']['storage']['writable'] = false;

        $installer = Mockery::mock(InstallerService::class);
        $installer->shouldReceive('isInstalled')->once()->andReturnFalse();
        $installer->shouldReceive('checkRequirements')->once()->andReturn($requirements);
        $this->app->instance(InstallerService::class, $installer);

        $response = $this
            ->withServerVariables(['HTTPS' => 'on', 'SERVER_PORT' => 443])
            ->withSession(['installer.bootstrap_authorized_at' => now()->timestamp])
            ->get('/install/requirements');

        $response->assertOk()
            ->assertSee('Diagnostik Lingkungan Server')
            ->assertSee('Redis')
            ->assertSee('symlink()', false)
            ->assertSee('SEMI_ONLINE')
            ->assertSee('Panduan Perbaikan cPanel')
            ->assertSee('Select PHP Version')
            ->assertSee('775')
            ->assertSee('Jangan menggunakan permission 777');
    }
}
