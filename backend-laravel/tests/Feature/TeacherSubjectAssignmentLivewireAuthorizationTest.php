<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\TeacherSubjectAssignmentManagement;
use App\Livewire\Teacher\TeacherAssignmentsPage;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherSubjectAssignmentLivewireAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();

        parent::tearDown();
    }

    public function test_teacher_cannot_spoof_another_teacher_profile_when_creating_assignment(): void
    {
        $tenant = Tenant::factory()->create();
        $this->setTenantContext($tenant);

        $teacherRole = Role::firstOrCreate(['name' => 'GURU'], ['label' => 'Guru']);
        $teacher = User::factory()->create(['is_active' => true]);
        $teacher->roles()->attach($teacherRole->id);

        $teacherProfile = $this->teacherProfile(
            $teacher,
            '198801012010011201',
            'Guru Pemilik Akun'
        );

        $otherTeacher = User::factory()->create(['is_active' => true]);
        $otherTeacher->roles()->attach($teacherRole->id);
        $otherProfile = $this->teacherProfile(
            $otherTeacher,
            '198801012010011202',
            'Guru Lain'
        );

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create([
            'curriculum_id' => $curriculum->id,
            'code' => 'FASE_A',
            'name' => 'Fase A',
        ]);
        $grade = GradeLevel::factory()->create([
            'phase_id' => $phase->id,
            'level' => 1,
            'name' => 'Kelas 1',
        ]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create([
            'name' => 'Matematika',
            'status' => 'ACTIVE',
        ]);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'I-A',
            'status' => 'ACTIVE',
        ]);

        $this->actingAs($teacher);

        Livewire::test(TeacherAssignmentsPage::class)
            ->assertSee('Tahun Ajaran')
            ->assertSee('Rombel')
            ->assertSee('Semester')
            ->assertSee('Mata Pelajaran')
            ->set('selectedTeacherProfileId', $otherProfile->id)
            ->set('selectedAcademicYearId', $year->id)
            ->set('selectedSubjectIds', [$subject->id])
            ->set('selectedRombelId', $rombel->id)
            ->set('selectedSemesterId', $semester->id)
            ->set('startsAt', '2026-12-03T08:15')
            ->set('endsAt', '2027-06-30T15:45')
            ->call('createAssignment')
            ->assertHasNoErrors()
            ->assertDispatched('notify');

        $this->assertDatabaseHas('teacher_subject_assignments', [
            'tenant_id' => $tenant->id,
            'teacher_profile_id' => $teacherProfile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'created_by' => $teacher->id,
            'starts_at' => '2026-12-03 08:15:00',
            'ends_at' => '2027-06-30 15:45:00',
        ]);
        $this->assertDatabaseMissing('teacher_subject_assignments', [
            'tenant_id' => $tenant->id,
            'teacher_profile_id' => $otherProfile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
        ]);
    }

    public function test_admin_can_open_monitoring_page_but_cannot_create_or_delete_teacher_assignments(): void
    {
        $tenant = Tenant::factory()->create();
        $this->setTenantContext($tenant);

        $permission = Permission::firstOrCreate(
            ['name' => 'academic.manage'],
            ['label' => 'Kelola data akademik']
        );
        $adminRole = Role::firstOrCreate(
            ['name' => 'ADMIN_MADRASAH'],
            ['label' => 'Admin Madrasah']
        );
        $adminRole->permissions()->syncWithoutDetaching([$permission->id]);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach($adminRole->id);
        $this->actingAs($admin);

        Livewire::test(TeacherSubjectAssignmentManagement::class)
            ->assertOk()
            ->call('createAssignment')
            ->assertForbidden();

        Livewire::test(TeacherSubjectAssignmentManagement::class)
            ->call('deleteAssignment', (string) Str::uuid())
            ->assertForbidden();
    }

    private function setTenantContext(Tenant $tenant): void
    {
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);
    }

    private function teacherProfile(User $user, string $identifier, string $name): TeacherProfile
    {
        return TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'PNS',
            'nip' => $identifier,
            'nik' => null,
            'employee_identifier' => $identifier,
            'full_name' => $name,
        ]);
    }
}
