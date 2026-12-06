<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

class InstallerAutoAppKeyTest extends TestCase
{
    public function test_install_page_is_accessible_when_runtime_app_key_starts_empty(): void
    {
        config(['app.key' => null]);

        (new AppServiceProvider($this->app))->boot();

        $this->assertNotEmpty(config('app.key'));

        $this->get('/install')->assertOk();
    }
}
