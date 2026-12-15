<?php

namespace Tests\Feature;

use App\Models\LocalInstallationIdentity;
use App\Models\Tenant;
use App\Services\LocalInstallationLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class LocalInstallationLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_locks_and_returns_the_single_valid_local_installation_identity(): void
    {
        $tenant = $this->createTenant();
        $identity = $this->createIdentity($tenant, (string) config('license.product_code', 'CBT-MI'));

        $locked = app(LocalInstallationLock::class)->lockIdentity();

        $this->assertSame($identity->id, $locked->id);
        $this->assertSame($tenant->id, $locked->tenant_id);
        $this->assertSame($identity->installation_id, $locked->installation_id);
    }

    public function test_it_fails_closed_when_no_local_installation_identity_exists(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected exactly one local installation identity; found 0');

        app(LocalInstallationLock::class)->lockIdentity();
    }

    public function test_it_fails_closed_when_multiple_local_installation_identities_exist(): void
    {
        $tenant = $this->createTenant();
        $this->createIdentity($tenant, (string) config('license.product_code', 'CBT-MI'));
        $this->createIdentity($tenant, 'OTHER-PRODUCT');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected exactly one local installation identity; found 2');

        app(LocalInstallationLock::class)->lockIdentity();
    }

    public function test_it_fails_closed_when_product_code_does_not_match_the_local_product(): void
    {
        $tenant = $this->createTenant();
        $this->createIdentity($tenant, 'OTHER-PRODUCT');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('belongs to another product');

        app(LocalInstallationLock::class)->lockIdentity();
    }

    private function createTenant(): Tenant
    {
        return Tenant::create([
            'name' => 'Madrasah Local Lock',
            'code' => 'MI-LOCAL-LOCK',
            'nsm' => (string) random_int(100000000000, 999999999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
        ]);
    }

    private function createIdentity(Tenant $tenant, string $productCode): LocalInstallationIdentity
    {
        return LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'local-lock-' . Str::random(10),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'local-lock.example.test',
            'product_code' => $productCode,
            'product_version' => '1.0.0',
        ]);
    }
}
