<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\SystemTenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class KamadExecutivePortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(['active.user', 'license']);
        $this->seed(SystemTenantSeeder::class);
        app(TenantContext::class)->setTenantId(Tenant::SYSTEM_TENANT_ID);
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

    private function userWithRole(string $roleName): User
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['label' => match ($roleName) {
                'KAMAD' => 'Kepala Madrasah',
                'GURU' => 'Guru / Pengajar',
                default => 'Siswa / Peserta Ujian',
            }, 'guard_name' => 'web']
        );

        if ($roleName === 'KAMAD') {
            $permission = Permission::query()->firstOrCreate(
                ['name' => 'executive.dashboard'],
                ['label' => 'Akses Dashboard Eksekutif']
            );
            $role->permissions()->sync([$permission->id, Permission::query()->firstOrCreate(
                ['name' => 'report.view'],
                ['label' => 'Lihat Laporan dan Analisis']
            )->id]);
        }

        $suffix = strtolower($roleName);
        $user = User::factory()->create([
            'tenant_id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'Test '.$roleName,
            'username' => 'test-'.$suffix,
            'email' => $suffix.'@example.test',
            'password' => Hash::make('StrongPass!123'),
            'is_active' => true,
        ]);
        $user->roles()->sync([$role->id]);

        return $user;
    }
}
