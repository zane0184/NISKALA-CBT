<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\TestCase;

class SanctumDeploymentStatefulDomainsTest extends TestCase
{
    public function test_current_madrasah_host_is_stateful_with_reverse_proxy_ports(): void
    {
        foreach ([
            'madrasah-'.Str::uuid().'.test',
            'madrasah-'.Str::uuid().'.test',
        ] as $host) {
            $request = Request::create(
                'https://'.$host.'/api/v1/exams/1/attempts',
                'POST',
                [],
                [],
                [],
                [
                    'HTTP_HOST' => $host,
                    'HTTP_ORIGIN' => 'https://'.$host,
                ],
            );

            $this->app->instance('request', $request);
            $sanctum = require config_path('sanctum.php');
            config(['sanctum.stateful' => $sanctum['stateful']]);

            $this->assertContains($host, $sanctum['stateful']);
            $this->assertContains($host.':443', $sanctum['stateful']);
            $this->assertContains($host.':80', $sanctum['stateful']);
            $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
        }
    }

    public function test_third_party_origin_different_from_current_host_is_rejected(): void
    {
        $host = 'madrasah-'.Str::uuid().'.test';
        $attackerHost = 'attacker-'.Str::uuid().'.test';
        $request = Request::create(
            'https://'.$host.'/api/v1/exams/1/attempts',
            'POST',
            [],
            [],
            [],
            [
                'HTTP_HOST' => $host,
                'HTTP_ORIGIN' => 'https://'.$attackerHost,
            ],
        );

        $this->app->instance('request', $request);
        $sanctum = require config_path('sanctum.php');
        config(['sanctum.stateful' => $sanctum['stateful']]);

        $this->assertContains($host, $sanctum['stateful']);
        $this->assertNotContains($attackerHost, $sanctum['stateful']);
        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }
}
