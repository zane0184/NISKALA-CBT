<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\Curriculum;
use App\Models\Exam;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Security\TeacherAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherAccessNullableCurriculumIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_exact_teacher_assignment_allows_assessment_without_curriculum_registration(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create();
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'exam.manage', 'label' => 'Kelola Ujian']);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji Integrasi',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 5]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'Matematika']);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-A',
        ]);

        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);

        $assessment = Assessment::create([
            'teacher_subject_assignment_id' => $assignment->id,
            'subject_id' => $subject->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'assessment_type' => 'SUMATIF',
            'title' => 'Asesmen Uji Tanpa Kurikulum',
            'status' => 'ACTIVE',
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => null,
            'curriculum_version_id' => null,
            'curriculum_owner_id' => null,
            'assessment_taxonomy_owner_id' => null,
        ]);

        $this->assertTrue(TeacherAccess::canManageAssessment($user, $assessment));

        $exam = Exam::create([
            'assessment_id' => $assessment->id,
            'title' => 'Ujian Uji Tanpa Kurikulum',
            'status' => 'DRAFT',
            'duration_seconds' => 3600,
            'created_by' => $user->id,
        ]);

        $this->assertTrue(TeacherAccess::canManageExam($user, $exam));
        $this->assertTrue(
            TeacherAccess::constrainExamQuery(Exam::query(), $user)
                ->whereKey($exam->id)
                ->exists(),
            'Teacher exam visibility JOIN must match nullable curriculum metadata.'
        );
    }

    public function test_teacher_cannot_manage_assessment_with_different_assignment_scope(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create();
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900002',
            'employee_identifier' => '3174010101900002',
            'full_name' => 'Guru Uji Batas Penugasan',
        ]);

        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create(['academic_year_id' => $year->id, 'term' => 'GENAP', 'is_active' => true]);
        $subject = Subject::factory()->create(['name' => 'Bahasa Indonesia']);
        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 5]);
        $rombel = Rombel::factory()->create(['academic_year_id' => $year->id, 'grade_level_id' => $grade->id, 'name' => 'V-B']);

        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'created_by' => $user->id,
        ]);

        $assessment = (new Assessment())->forceFill([
            'tenant_id' => $tenant->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'subject_id' => $subject->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'tenant_curriculum_registration_id' => null,
            'curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);

        $assessment->subject_id = (string) \Illuminate\Support\Str::uuid();

        $this->assertFalse(TeacherAccess::canManageAssessment($user, $assessment));
    }
    public function test_teacher_can_create_local_mulok_cp_anchor_tp_and_atp_without_mutating_national_cp_registry(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'curriculum.manage', 'label' => 'Kelola kurikulum']);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900099',
            'employee_identifier' => '3174010101900099',
            'full_name' => 'Guru Mulok Uji',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 5]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create(['academic_year_id' => $year->id, 'term' => 'GANJIL', 'is_active' => true]);
        $subject = Subject::factory()->create([
            'code' => 'MULOK-BAHASA-DAERAH',
            'name' => 'Bahasa Daerah',
            'subject_category' => 'MULOK',
        ]);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-MULOK',
        ]);
        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonths(6),
            'created_by' => $user->id,
        ]);

        $this->actingAs($user);
        $service = app(\App\Services\TeacherPortal\LocalMulokCurriculumService::class);
        $cp = $service->createCpAnchor($assignment->id, 'CP-MULOK-01', 'Kearifan Lokal', 'Peserta didik mengenal dan melestarikan kearifan lokal di lingkungan sekitar.');
        $tp = $service->createTp($assignment->id, $cp->id, 'TP-MULOK-01', 'Mengenal Tradisi', 'Peserta didik mampu menjelaskan tradisi lokal secara runtut dan santun.');
        $atp = $service->createAtp($assignment->id, $tp->id, 'ATP-MULOK-01', 'Mengamati Tradisi', 'Peserta didik mengamati satu tradisi lokal dan mencatat unsur budayanya.', 1);

        $service->publish($tp->id);
        $service->publish($atp->id);

        $this->assertDatabaseHas('multi_learning_outcomes', [
            'id' => $cp->id,
            'tenant_id' => $tenant->id,
            'outcome_type' => 'CP',
            'is_official' => false,
            'is_editable' => true,
            'source_id' => null,
            'source_checksum' => null,
        ]);
        $this->assertDatabaseHas('tenant_learning_outcomes', [
            'id' => $tp->id,
            'parent_cp_id' => $cp->id,
            'outcome_type' => 'TP',
            'status' => 'PUBLISHED',
        ]);
        $this->assertDatabaseHas('tenant_learning_outcomes', [
            'id' => $atp->id,
            'parent_cp_id' => $cp->id,
            'parent_tp_id' => $tp->id,
            'outcome_type' => 'ATP',
            'status' => 'PUBLISHED',
        ]);
        $this->assertSame(0, \App\Models\MultiLearningOutcome::query()->where('is_official', true)->count());
    }

}
