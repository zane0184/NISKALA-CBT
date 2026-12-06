<?php

namespace Tests\\Feature;

use App\\Contexts\\TenantContext;
use App\\Livewire\\Admin\\UserManagement;
use App\\Models\\Announcement;
use App\\Models\\LocalInstallationIdentity;
use App\\Models\\Role;
use App\\Models\\SchoolProfile;
use App\\Models\\Tenant;
use App\\Models\\User;
use App\\Services\\LoginIdentityResolver;
use App\\Services\\RolePermissionBootstrapper;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Hash;
use Illuminate\\Support\\Str;
use Livewire\\Livewire;
use Mockery;
use Spatie\\Permission\\PermissionRegistrar;
use Tests\\TestCase;

class PengawasMadrasahRolePortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        } finally {
            TenantContext::resetInstance();
            parent::tearDown();
        }
    }

    public function test_admin_can_create_pengawas_account_and_pengawas_can_use_executive_portal_only(): void
    {
        config(['license.testing_bypass' => true]);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => hash('sha256', 'test-public-key'),
            'registered_domain' => 'pengawas-portal.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
        ]);

        SchoolProfile::create([
            'name' => 'Madrasah Pengawas Portal Test',
            'nsm' => '918273645121',
            'npsn' => '91827365',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);

        foreach ([
            'ADMIN_MADRASAH' => 'Admin Madrasah',
            'PENGAWAS_MADRASAH' => 'Pengawas Madrasah',
            'GURU' => 'Guru / Pengajar',
            'SISWA' => 'Siswa / Peserta Ujian',
            'KAMAD' => 'Kepala Madrasah',
        ] as $name => $label) {
            Role::updateOrCreate(['name' => $name], ['label' => $label]);
        }

        // Apply the canonical role grants after every required role exists.
        app(RolePermissionBootstrapper::class)->bootstrap();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $adminRole = Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail();
        $pengawasRole = Role::query()->where('name', 'PENGAWAS_MADRASAH')->firstOrFail();

        $admin = User::create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'name' => 'Admin Uji',
            'username' => 'admin-uji',
            'email' => 'admin-uji@example.test',
            'password' => Hash::make('Password123!'),
        ]);
        $admin->roles()->sync([$adminRole->id]);

        Livewire::actingAs($admin)
            ->test(UserManagement::class)
            ->set('name', 'Pengawas Uji')
            ->set('username', 'pengawas-uji')
            ->set('email', 'pengawas-uji@example.test')
            ->set('password', 'Password123!')
            ->set('selectedRole', 'PENGAWAS_MADRASAH')
            ->call('createUser')
            ->assertHasNoErrors();

        $pengawas = User::query()->where('username', 'pengawas-uji')->firstOrFail();
        $this->assertTrue($pengawas->hasExactRole('PENGAWAS_MADRASAH'));
        $this->assertSame('Pengawas Madrasah', $pengawasRole->fresh()->label);
        $this->assertTrue($pengawasRole->fresh()->permissions()->where('name', 'executive.dashboard')->exists());
        $this->assertTrue($pengawasRole->fresh()->permissions()->where('name', 'report.view')->exists());
        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $pengawas->id]);
        $this->assertDatabaseMissing('student_profiles', ['user_id' => $pengawas->id]);

        $resolver = Mockery::mock(LoginIdentityResolver::class);
        $resolver->shouldReceive('resolve')->once()->with('pengawas-uji')->andReturn($pengawas);
        $this->app->instance(LoginIdentityResolver::class, $resolver);

        $this->post('/login', [
            'identifier' => 'pengawas-uji',
            'password' => 'Password123!',
        ])->assertRedirect(route('kamad.dashboard'));

        $this->get('/kamad/dashboard')
            ->assertOk()
            ->assertSee('Pengawas Madrasah');

        $this->post('/kamad/announcements', [
            'message' => 'Informasi running text dari Pengawas Madrasah',
            'target_audience' => Announcement::AUDIENCE_ALL,
            'is_active' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('announcements', [
            'message' => 'Informasi running text dari Pengawas Madrasah',
            'target_audience' => Announcement::AUDIENCE_ALL,
            'created_by' => $pengawas->id,
        ]);

        $this->get('/admin/dashboard')->assertForbidden();
        $this->get('/guru/dashboard')->assertForbidden();
    }
}
