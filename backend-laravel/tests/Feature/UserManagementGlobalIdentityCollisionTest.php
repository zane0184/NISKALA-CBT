<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\UserManagement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class UserManagementGlobalIdentityCollisionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_manual_student_creation_rejects_nisn_already_used_by_legacy_tenant(): void
    {
        [$tenantA, $tenantB, $admin] = $this->createAdminAndSecondTenant();
        $context = app(TenantContext::class);
        $context->setTenantId($tenantB->id);
        $existingUser = User::factory()->create(['tenant_id' => $tenantB->id]);
        StudentProfile::create([
            'user_id' => $existingUser->id,
            'nis' => 'NIS-EXISTING',
            'nisn' => '0012345678',
            'full_name' => 'Siswa Existing',
        ]);

        $context->setTenantId($tenantA->id);
        Livewire::actingAs($admin)
            ->test(UserManagement::class)
            ->set('name', 'Siswa Baru')
            ->set('username', 'siswa.baru')
            ->set('email', 'siswa.baru@example.test')
            ->set('password', 'Secure-Password-2026')
            ->set('selectedRole', 'SISWA')
            ->set('nisn', '0012345678')
            ->call('createUser')
            ->assertHasErrors(['nisn']);

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('student_profiles', 1);
        $this->assertDatabaseMissing('users', ['username' => 'siswa.baru']);
    }

    public function test_unique_collision_at_profile_insert_rolls_back_user_role_profile_and_audit(): void
    {
        [$tenantA, $tenantB, $admin] = $this->createAdminAndSecondTenant();
        $context = app(TenantContext::class);
        $context->setTenantId($tenantB->id);
        $competingUser = User::factory()->create(['tenant_id' => $tenantB->id]);
        $context->setTenantId($tenantA->id);

        $injected = false;
        StudentProfile::creating(function (StudentProfile $profile) use (&$injected, $tenantB, $competingUser): void {
            if ($injected) {
                return;
            }
            $injected = true;

            // Deterministically create the conflicting row at the write boundary,
            // after User + role have been written inside the import transaction.
            DB::table('student_profiles')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $competingUser->id,
                'tenant_id' => $tenantB->id,
                'nis' => 'NIS-COMPETING',
                'nisn' => '0098765432',
                'full_name' => 'Siswa Competitor',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Livewire::actingAs($admin)
            ->test(UserManagement::class)
            ->set('name', 'Siswa Collision')
            ->set('username', 'siswa.collision')
            ->set('email', 'siswa.collision@example.test')
            ->set('password', 'Secure-Password-2026')
            ->set('selectedRole', 'SISWA')
            ->set('nisn', '0098765432')
            ->call('createUser')
            ->assertHasErrors(['nisn']);

        $this->assertTrue($injected, 'The deterministic duplicate-key collision hook must run.');
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('student_profiles', 0);
        $this->assertDatabaseCount('role_user', 1);
        $this->assertDatabaseMissing('users', ['username' => 'siswa.collision']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'USER_CREATED']);
    }

    private function createAdminAndSecondTenant(): array
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenantA->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['tenant_id' => $tenantA->id]);
        $adminRole = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'user.manage', 'label' => 'Manage Users']);
        $adminRole->permissions()->attach($permission->id);
        $admin->roles()->attach($adminRole->id);
        Role::create(['name' => 'SISWA', 'label' => 'Siswa']);

        return [$tenantA, $tenantB, $admin];
    }
}
