<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Laravel\Sanctum\Sanctum;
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
                    'HTTP_X_FORWARDED_PROTO' => 'https',
                    'HTTP_X_FORWARDED_HOST' => $host,
                    'HTTP_X_FORWARDED_PORT' => '443',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
            );

            $request->setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
            $sanctum = require config_path('sanctum.php');
            config(['sanctum.stateful' => $sanctum['stateful']]);

            $this->assertContains(Sanctum::$currentRequestHostPlaceholder, $sanctum['stateful']);
            $this->assertSame($host, $request->getHttpHost());
            $this->assertTrue($request->isSecure());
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
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTP_X_FORWARDED_HOST' => $host,
                'HTTP_X_FORWARDED_PORT' => '443',
                'REMOTE_ADDR' => '127.0.0.1',
            ],
        );

        $request->setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
        $sanctum = require config_path('sanctum.php');
        config(['sanctum.stateful' => $sanctum['stateful']]);

        $this->assertContains(Sanctum::$currentRequestHostPlaceholder, $sanctum['stateful']);
        $this->assertNotContains($attackerHost, $sanctum['stateful']);
        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }
}
