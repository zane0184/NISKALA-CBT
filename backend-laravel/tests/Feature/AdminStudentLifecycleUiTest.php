<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\StudentLifecycleManager;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminStudentLifecycleUiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Role $studentRole;
    private string $sourceRombel;
    private string $sameYearTarget;
    private string $nextYearTarget;
    private array $studentIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['license.testing_bypass' => true]);
        $this->tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $this->tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $adminRole = Role::query()->firstOrCreate(['name' => 'ADMIN_MADRASAH'], ['label' => 'Admin Madrasah', 'guard_name' => 'web']);
        $this->studentRole = Role::query()->firstOrCreate(['name' => 'SISWA'], ['label' => 'Siswa', 'guard_name' => 'web']);
        $permission = Permission::create(['name' => 'academic.manage', 'label' => 'Kelola Akademik']);
        $adminRole->permissions()->attach($permission->id);
        $this->admin = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $this->admin->roles()->attach($adminRole->id);

        $yearA = $this->year('2026/2027');
        $yearB = $this->year('2027/2028');
        $curriculum = (string) Str::uuid();
        DB::table('curricula')->insert([
            'id' => $curriculum, 'tenant_id' => $this->tenant->id, 'name' => 'Kurikulum Uji',
            'status' => 'ACTIVE', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $phase = (string) Str::uuid();
        DB::table('phases')->insert([
            'id' => $phase, 'tenant_id' => $this->tenant->id, 'curriculum_id' => $curriculum,
            'name' => 'Fase A', 'code' => 'A', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $grade = (string) Str::uuid();
        DB::table('grade_levels')->insert([
            'id' => $grade, 'tenant_id' => $this->tenant->id, 'phase_id' => $phase,
            'name' => 'Kelas I', 'code' => '1', 'level' => 1, 'status' => 'ACTIVE',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->sourceRombel = $this->rombel($yearA, $grade, 'Rombel Asal');
        $this->sameYearTarget = $this->rombel($yearA, $grade, 'Rombel Tujuan');
        $this->nextYearTarget = $this->rombel($yearB, $grade, 'Rombel Tahun Depan');

        for ($i = 1; $i <= 3; $i++) {
            $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
            $user->roles()->attach($this->studentRole->id);
            $profileId = (string) Str::uuid();
            DB::table('student_profiles')->insert([
                'id' => $profileId, 'tenant_id' => $this->tenant->id, 'user_id' => $user->id,
                'nisn' => str_pad((string) (1234567890 + $i), 10, '0', STR_PAD_LEFT),
                'full_name' => 'Siswa Uji ' . $i, 'status' => 'ACTIVE',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('rombel_student')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id,
                'rombel_id' => $this->sourceRombel, 'student_id' => $profileId,
                'membership_status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->studentIds[] = $profileId;
        }
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_admin_can_open_lifecycle_page_and_non_admin_roles_are_denied(): void
    {
        $this->actingAs($this->admin)->get('/admin/student-lifecycle')
            ->assertOk()->assertSee('Kenaikan Kelas, Pindah Rombel & Alumni');

        foreach (['GURU', 'SISWA'] as $roleName) {
            $role = Role::query()->firstOrCreate(['name' => $roleName], ['label' => $roleName, 'guard_name' => 'web']);
            $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
            $user->roles()->attach($role->id);
            $this->actingAs($user)->get('/admin/student-lifecycle')->assertForbidden();
        }
    }

    public function test_livewire_actions_move_promote_and_update_student_lifecycle(): void
    {
        Livewire::actingAs($this->admin)->test(StudentLifecycleManager::class)
            ->set('tab', 'move')
            ->set('sourceRombelId', $this->sourceRombel)
            ->set('targetRombelId', $this->sameYearTarget)
            ->set('selectedStudentProfileIds', [$this->studentIds[0]])
            ->call('moveSelected')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('rombel_student', [
            'student_id' => $this->studentIds[0], 'rombel_id' => $this->sourceRombel, 'membership_status' => 'MOVED',
        ]);
        $this->assertDatabaseHas('rombel_student', [
            'student_id' => $this->studentIds[0], 'rombel_id' => $this->sameYearTarget, 'membership_status' => 'ACTIVE',
        ]);

        Livewire::actingAs($this->admin)->test(StudentLifecycleManager::class)
            ->set('tab', 'promote')
            ->set('sourceRombelId', $this->sourceRombel)
            ->set('targetRombelId', $this->nextYearTarget)
            ->set('selectedStudentProfileIds', [$this->studentIds[1]])
            ->call('promoteSelected')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('rombel_student', [
            'student_id' => $this->studentIds[1], 'rombel_id' => $this->nextYearTarget, 'membership_status' => 'ACTIVE',
        ]);

        Livewire::actingAs($this->admin)->test(StudentLifecycleManager::class)
            ->set('tab', 'lifecycle')
            ->set('targetStatus', 'GRADUATED')
            ->set('selectedStudentProfileIds', [$this->studentIds[2]])
            ->call('updateLifecycleStatus')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('student_profiles', ['id' => $this->studentIds[2], 'status' => 'GRADUATED']);
        $userId = DB::table('student_profiles')->where('id', $this->studentIds[2])->value('user_id');
        $this->assertDatabaseHas('users', ['id' => $userId, 'is_active' => 0]);
    }

    private function year(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('academic_years')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'name' => $name . '-' . Str::lower(Str::random(8)),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $id;
    }

    private function rombel(string $yearId, string $gradeId, string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('rombels')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'academic_year_id' => $yearId,
            'grade_level_id' => $gradeId, 'name' => $name, 'status' => 'ACTIVE',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return $id;
    }
}
