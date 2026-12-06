<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminStudentAttemptRecoveryAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_tenant_admin_with_attempt_recovery_permission_can_open_recovery_page(): void
    {
        config(['license.testing_bypass' => true]);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.attempt.recover', 'label' => 'Pemulihan Attempt']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $this->actingAs($admin);

        $this->get('/admin/dashboard')->assertOk()->assertSee('Pemulihan Attempt Siswa');
        $this->get('/admin/student-attempt-recovery')->assertOk();

        Livewire::test(\App\Livewire\Admin\StudentAttemptRecovery::class)
            ->assertSee('Reset Attempt / Login Ujian Siswa')
            ->assertSee('Kelas / Tingkat')
            ->assertSee('Rombongan Belajar (Rombel)')
            ->assertSee('Nama Siswa')
            ->assertSee('Reset Attempt Siswa');
    }

    public function test_admin_with_only_exam_manage_permission_cannot_open_recovery_page(): void
    {
        config(['license.testing_bypass' => true]);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.manage', 'label' => 'Kelola Ujian']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $this->actingAs($admin);

        $this->get('/admin/dashboard')->assertOk()->assertDontSee('Pemulihan Attempt Siswa');
        $this->get('/admin/student-attempt-recovery')->assertForbidden();
    }

    public function test_teacher_cannot_open_recovery_page_even_if_recovery_permission_is_misassigned(): void
    {
        config(['license.testing_bypass' => true]);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $teacher = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'exam.attempt.recover', 'label' => 'Pemulihan Attempt']);
        $role->permissions()->attach($permission->id);
        $teacher->roles()->attach($role->id);

        $this->actingAs($teacher);

        $this->get('/admin/student-attempt-recovery')->assertForbidden();
    }

    public function test_admin_with_multiple_roles_cannot_open_recovery_page(): void
    {
        config(['license.testing_bypass' => true]);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $adminRole = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $teacherRole = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'exam.attempt.recover', 'label' => 'Pemulihan Attempt']);
        $adminRole->permissions()->attach($permission->id);
        $admin->roles()->attach([$adminRole->id, $teacherRole->id]);

        $this->actingAs($admin);

        $this->get('/admin/student-attempt-recovery')->assertForbidden();
    }

    public function test_student_cannot_open_recovery_page(): void
    {
        config(['license.testing_bypass' => true]);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $student = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role = Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        $student->roles()->attach($role->id);

        $this->actingAs($student);

        $this->get('/admin/student-attempt-recovery')->assertForbidden();
    }
}
