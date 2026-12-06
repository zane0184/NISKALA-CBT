<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\TenantProfileManagement;
use App\Models\LocalInstallationIdentity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SchoolTimezoneConfigurationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['license.testing_bypass' => true, 'app.timezone' => SchoolProfile::TIMEZONE_WIB]);
        date_default_timezone_set(SchoolProfile::TIMEZONE_WIB);
    }

    protected function tearDown(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');

        parent::tearDown();
    }

    public function test_admin_can_save_wita_and_wit_on_local_school_profile(): void
    {
        [$profile, $admin] = $this->createLocalAdmin();
        $this->actingAs($admin);

        foreach ([SchoolProfile::TIMEZONE_WITA, SchoolProfile::TIMEZONE_WIT] as $timezone) {
            Livewire::test(TenantProfileManagement::class)
                ->set('timezone', $timezone)
                ->call('save')
                ->assertHasNoErrors();

            $this->assertDatabaseHas('school_profiles', [
                'id' => $profile->id,
                'timezone' => $timezone,
            ]);
            $this->assertSame($timezone, config('app.timezone'));
            $this->assertSame($timezone, date_default_timezone_get());
        }

        $this->assertSame('WITA', SchoolProfile::timezoneShortLabel(SchoolProfile::TIMEZONE_WITA));
        $this->assertSame('WIT', SchoolProfile::timezoneShortLabel(SchoolProfile::TIMEZONE_WIT));
        $this->assertSame('WIB', SchoolProfile::timezoneShortLabel());
    }

    public function test_admin_cannot_save_timezone_outside_indonesia_allowlist(): void
    {
        [$profile, $admin] = $this->createLocalAdmin();
        $this->actingAs($admin);

        foreach (['America/New_York', 'UTC'] as $timezone) {
            Livewire::test(TenantProfileManagement::class)
                ->set('timezone', $timezone)
                ->call('save')
                ->assertHasErrors(['timezone']);

            $this->assertDatabaseHas('school_profiles', [
                'id' => $profile->id,
                'timezone' => SchoolProfile::TIMEZONE_WIB,
            ]);
        }
    }

    public function test_application_boot_reads_active_school_timezone_for_next_request(): void
    {
        [$profile] = $this->createLocalAdmin();
        $profile->update(['timezone' => SchoolProfile::TIMEZONE_WITA]);

        config(['app.timezone' => SchoolProfile::TIMEZONE_WIB]);
        date_default_timezone_set(SchoolProfile::TIMEZONE_WIB);

        // A fresh Laravel request boots providers again; invoke the provider boot
        // hook to exercise that bootstrap path after the local profile is persisted.
        (new AppServiceProvider($this->app))->boot();

        $this->assertSame(SchoolProfile::TIMEZONE_WITA, config('app.timezone'));
        $this->assertSame(SchoolProfile::TIMEZONE_WITA, date_default_timezone_get());
    }

    /**
     * @return array{0: SchoolProfile, 1: User}
     */
    private function createLocalAdmin(): array
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Zona Waktu',
            'code' => 'MI-TIMEZONE-TEST',
            'nsm' => '555555555555',
            'npsn' => '55555555',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji Zona Waktu',
            'status' => 'ACTIVE',
        ]);

        $profile = SchoolProfile::create([
            'name' => 'Madrasah Zona Waktu',
            'nsm' => '555555555555',
            'npsn' => '55555555',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji Zona Waktu',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
            'timezone' => SchoolProfile::TIMEZONE_WIB,
        ]);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'timezone-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'timezone.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $role = Role::query()->firstOrCreate(
            ['name' => 'ADMIN_MADRASAH'],
            ['label' => 'Admin Madrasah', 'guard_name' => 'web']
        );
        $permission = Permission::query()->firstOrCreate(
            ['name' => 'tenant.manage'],
            ['label' => 'Kelola profil madrasah', 'guard_name' => 'web']
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return [$profile, $user];
    }
}
