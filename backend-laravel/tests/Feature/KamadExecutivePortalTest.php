<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\LocalInstallationIdentity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class KamadExecutivePortalTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.testing_bypass' => true]);
        $this->tenant = Tenant::factory()->create();
        $this->setTenantContext();

        LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => hash('sha256', 'test-public-key'),
            'registered_domain' => 'kamad-portal.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
        ]);

        SchoolProfile::create([
            'name' => 'Madrasah Kamad Portal Test',
            'nsm' => '918273645120',
            'npsn' => '91827364',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_kamad_can_login_and_open_executive_dashboard(): void
    {
        $kamad = $this->userWithRole('KAMAD');

        $this->post('/login', [
            'identifier' => $kamad->username,
            'password' => 'StrongPass!123',
        ])->assertRedirect(route('kamad.dashboard'));

        $this->get(route('kamad.dashboard'))->assertOk();
    }

    public function test_kamad_cannot_open_admin_or_teacher_portals(): void
    {
        $kamad = $this->userWithRole('KAMAD');

        $this->actingAs($kamad)->get('/admin/dashboard')->assertForbidden();
        $this->actingAs($kamad)->get('/guru/dashboard')->assertForbidden();
    }

    public function test_teacher_and_student_cannot_open_kamad_portal(): void
    {
        foreach (['GURU', 'SISWA'] as $roleName) {
            $user = $this->userWithRole($roleName);

            $this->actingAs($user)
                ->get(route('kamad.dashboard'))
                ->assertForbidden();
        }
    }

    private function setTenantContext(): void
    {
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $this->tenant->id);
        $this->app->instance(TenantContext::class, $context);
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::query()->updateOrCreate(
            ['name' => $roleName],
            ['label' => match ($roleName) {
                'KAMAD' => 'Kepala Madrasah',
                'GURU' => 'Guru / Pengajar',
                default => 'Siswa / Peserta Ujian',
            }]
        );

        if ($roleName === 'KAMAD') {
            $executivePermission = Permission::query()->updateOrCreate(
                ['name' => 'executive.dashboard'],
                ['label' => 'Akses Dashboard Eksekutif']
            );
            $reportPermission = Permission::query()->updateOrCreate(
                ['name' => 'report.view'],
                ['label' => 'Lihat Laporan dan Analisis']
            );
            $role->permissions()->sync([$executivePermission->id, $reportPermission->id]);
        }

        $suffix = strtolower($roleName);
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Test ' . $roleName,
            'username' => 'test-' . $suffix,
            'email' => $suffix . '@example.test',
            'password' => Hash::make('StrongPass!123'),
            'is_active' => true,
        ]);
        $user->roles()->sync([$role->id]);

        return $user;
    }
}
