<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

class InstallerAutoAppKeyTest extends TestCase
{
    public function test_install_redirects_to_authorization_when_runtime_app_key_starts_empty(): void
    {
        config(['app.key' => null]);

        (new AppServiceProvider($this->app))->register();

        $this->assertNotEmpty(config('app.key'));

        $this->get('/install')
            ->assertRedirect('/install/authorize');

        $this->get('/install/authorize')
            ->assertOk()
            ->assertSee('NISKALA-CBT');

        $this->assertSame('file', config('session.driver'));
        $this->assertSame('file', config('cache.default'));
        $this->assertSame('file', config('cache.stores.file.driver'));
        $this->assertSame(storage_path('framework/cache/data'), config('cache.stores.file.path'));
        $this->assertSame(\Illuminate\Cache\FileStore::class, get_class(app('cache')->store('file')->getStore()));
        $this->assertSame(storage_path('framework/sessions'), config('session.files'));
    }
}