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
    }
}