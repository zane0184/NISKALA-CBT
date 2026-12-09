<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\TestCase;

class SanctumDeploymentStatefulDomainsTest extends TestCase
{
    public function test_only_active_cbt_deployment_origins_are_stateful(): void
    {
        $statefulDomains = config('sanctum.stateful');

        $this->assertContains('niskala.min15jakarta.sch.id', $statefulDomains);
        $this->assertContains('niskala.min15jakarta.sch.id:443', $statefulDomains);

        foreach ([
            'https://niskala.min15jakarta.sch.id',
            'https://niskala.min15jakarta.sch.id:443',
        ] as $origin) {
            $request = Request::create(
                $origin.'/api/v1/exams/1/attempts',
                'POST',
                [],
                [],
                [],
                [
                    'HTTP_HOST' => 'niskala.min15jakarta.sch.id',
                    'HTTP_ORIGIN' => $origin,
                    'HTTP_REFERER' => $origin.'/exams/1',
                ],
            );

            $this->assertTrue(
                EnsureFrontendRequestsAreStateful::fromFrontend($request),
                'Expected active CBT deployment origin to be stateful: '.$origin,
            );
        }

        foreach ([
            'https://min15jakarta.sch.id',
            'https://rdmdigital.id',
            'https://example.test',
        ] as $origin) {
            $host = parse_url($origin, PHP_URL_HOST);
            $this->assertNotContains($host, $statefulDomains);

            $request = Request::create(
                'https://niskala.min15jakarta.sch.id/api/v1/exams/1/attempts',
                'POST',
                [],
                [],
                [],
                [
                    'HTTP_HOST' => 'niskala.min15jakarta.sch.id',
                    'HTTP_ORIGIN' => $origin,
                    'HTTP_REFERER' => $origin.'/exams/1',
                ],
            );

            $this->assertFalse(
                EnsureFrontendRequestsAreStateful::fromFrontend($request),
                'Expected non-CBT origin to be rejected: '.$origin,
            );
        }
    }
}
