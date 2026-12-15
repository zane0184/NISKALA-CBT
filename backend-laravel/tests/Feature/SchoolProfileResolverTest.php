<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\LocalInstallationIdentity;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SchoolProfileResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SchoolProfileResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_context_resolves_single_school_profile_from_installation_identity(): void
    {
        [$tenant, $identity] = $this->createInstallation();
        $profile = SchoolProfile::create([
            'name' => $tenant->name,
            'address' => $tenant->address,
            'nsm' => $tenant->nsm,
            'npsn' => $tenant->npsn,
            'phone' => $tenant->phone,
            'email' => $tenant->email,
            'logo_path' => $tenant->logo_path,
            'migration_source_id' => $tenant->id,
            'status' => 'ACTIVE',
        ]);

        $resolved = app(SchoolProfileResolver::class)->resolve();

        $this->assertNotNull($resolved);
        $this->assertSame($profile->id, $resolved->id);
        $this->assertSame('school_profile', $resolved->source);
        $this->assertFalse(property_exists($resolved, 'tenant_id'));
    }

    public function test_public_context_uses_explicit_legacy_fallback_when_profile_is_not_yet_backfilled(): void
    {
        [$tenant] = $this->createInstallation();

        $resolved = app(SchoolProfileResolver::class)->resolve();

        $this->assertNotNull($resolved);
        $this->assertSame($tenant->id, $resolved->id);
        $this->assertSame('legacy_fallback', $resolved->source);
    }

    public function test_resolver_fails_closed_when_multiple_active_profiles_exist(): void
    {
        $this->createInstallation();
        foreach (['First profile', 'Second profile'] as $name) {
            SchoolProfile::create(['name' => $name, 'status' => 'ACTIVE']);
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Multiple active local SchoolProfile');

        app(SchoolProfileResolver::class)->resolve();
    }

    public function test_resolver_uses_local_profile_as_source_of_truth_when_legacy_provenance_fields_drift(): void
    {
        [$tenant] = $this->createInstallation();
        $profile = SchoolProfile::create([
            'name' => 'Nama Lokal yang Berbeda',
            'short_name' => 'MI Lokal',
            'address' => 'Alamat Lokal',
            'nsm' => '333333333333',
            'npsn' => '76543210',
            'migration_source_id' => $tenant->id,
            'status' => 'ACTIVE',
        ]);

        $resolved = app(SchoolProfileResolver::class)->resolve();

        $this->assertNotNull($resolved);
        $this->assertSame($profile->id, $resolved->id);
        $this->assertSame('Nama Lokal yang Berbeda', $resolved->name);
        $this->assertSame('school_profile', $resolved->source);
    }

    public function test_resolver_does_not_auto_restore_soft_deleted_profile_or_fallback(): void
    {
        $this->createInstallation();
        $profile = SchoolProfile::create(['name' => 'Deleted school', 'status' => 'ACTIVE']);
        $profile->delete();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('soft-deleted SchoolProfile');

        app(SchoolProfileResolver::class)->resolve();
    }

    public function test_authenticated_user_context_does_not_reselect_local_school_profile(): void
    {
        [$tenant] = $this->createInstallation();
        $profile = SchoolProfile::create([
            'name' => $tenant->name,
            'address' => $tenant->address,
            'nsm' => $tenant->nsm,
            'npsn' => $tenant->npsn,
            'phone' => $tenant->phone,
            'email' => $tenant->email,
            'migration_source_id' => $tenant->id,
            'status' => 'ACTIVE',
        ]);

        $otherTenant = Tenant::create([
            'name' => 'Other Legacy Record',
            'code' => 'OTHER',
            'nsm' => '222222222222',
            'npsn' => '87654321',
            'status' => 'ACTIVE',
        ]);
        app(TenantContext::class)->setTenantId($otherTenant->id);
        $user = User::factory()->create(['tenant_id' => $otherTenant->id]);
        $this->actingAs($user);

        $resolved = app(SchoolProfileResolver::class)->resolve();

        $this->assertNotNull($resolved);
        $this->assertSame($profile->id, $resolved->id);
        $this->assertSame('school_profile', $resolved->source);
    }

    public function test_migration_source_id_is_provenance_not_an_installation_authorization_selector(): void
    {
        [$tenant] = $this->createInstallation();
        $profile = SchoolProfile::create([
            'name' => 'Local School Profile',
            'migration_source_id' => (string) Str::uuid(),
            'status' => 'ACTIVE',
        ]);

        $resolved = app(SchoolProfileResolver::class)->resolve();

        $this->assertNotNull($resolved);
        $this->assertSame($profile->id, $resolved->id);
        $this->assertSame('school_profile', $resolved->source);
    }

    private function createInstallation(): array
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Resolver Test',
            'code' => 'MI-RESOLVER',
            'nsm' => '111111111111',
            'npsn' => '12345678',
            'address' => 'Alamat Uji',
            'phone' => '021123456',
            'email' => 'uji@example.test',
            'logo_path' => null,
            'status' => 'ACTIVE',
        ]);

        $identity = LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'test-key-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        return [$tenant, $identity];
    }
}
