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
use Illuminate\Support\Facades\DB;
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
    public function test_runtime_curriculum_candidate_scope_requires_exact_subject_grade_and_phase(): void
    {
        $resolver = app(\\App\\Services\\Questions\\CurriculumAutoMappingResolver::class);
        $method = new \\ReflectionMethod($resolver, 'candidateMatchesAssignmentScope');

        // Positive baseline: Matematika Kelas 4 belongs to Fase B.
        $matematikaKelas4 = ['grade_levels' => ['3', '4'], 'phase_code' => 'B'];
        $this->assertTrue($method->invoke($resolver, $matematikaKelas4, 'MATEMATIKA', 'MATEMATIKA', 4, 'B'));

        // Cross-subject, cross-grade, cross-phase and legacy metadata gaps fail closed.
        $this->assertFalse($method->invoke($resolver, $matematikaKelas4, 'BAHASA_INDONESIA', 'MATEMATIKA', 4, 'B'));
        $this->assertFalse($method->invoke($resolver, ['grade_level' => '5', 'phase_code' => 'C'], 'MATEMATIKA', 'MATEMATIKA', 4, 'B'));
        $this->assertFalse($method->invoke($resolver, ['grade_level' => '4', 'phase_code' => 'C'], 'MATEMATIKA', 'MATEMATIKA', 4, 'B'));
        $this->assertFalse($method->invoke($resolver, ['phase_code' => 'B'], 'MATEMATIKA', 'MATEMATIKA', 4, 'B'));
        $this->assertFalse($method->invoke($resolver, ['grade_level' => '4'], 'MATEMATIKA', 'MATEMATIKA', 4, 'B'));
    }

    public function test_teacher_can_create_and_edit_local_authored_cp_tp_atp_for_regular_subject_without_mutating_national_cp_registry(): void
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
            'full_name' => 'Guru Matematika Uji',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 4]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create(['academic_year_id' => $year->id, 'term' => 'GANJIL', 'is_active' => true]);
        $subject = Subject::factory()->create([
            'code' => 'MATEMATIKA',
            'name' => 'Matematika',
            'subject_category' => 'WAJIB',
        ]);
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
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonths(6),
            'created_by' => $user->id,
        ]);

        $this->actingAs($user);
        $service = app(\App\Services\TeacherPortal\LocalMulokCurriculumService::class);
        $cp = $service->createCpAnchor($assignment->id, 'CP-LOCAL-01', 'Capaian Lokal', 'Peserta didik memahami konsep dasar sesuai karakteristik mata pelajaran dan kelas.');
        $tp = $service->createTp($assignment->id, $cp->id, 'TP-LOCAL-01', 'Tujuan Lokal', 'Peserta didik mampu menjelaskan konsep dasar secara runtut dan tepat.');
        $atp = $service->createAtp($assignment->id, $tp->id, 'ATP-LOCAL-01', 'Alur Lokal', 'Peserta didik mengamati konsep dan menyusun catatan pembelajaran.', 1);

        $assessment = \App\Models\Assessment::create([
            'teacher_subject_assignment_id' => $assignment->id,
            'subject_id' => $subject->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'assessment_type' => 'SUMATIF',
            'title' => 'Uji Snapshot Kurikulum Lokal',
            'status' => 'ACTIVE',
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => null,
            'curriculum_version_id' => null,
            'curriculum_owner_id' => null,
            'assessment_taxonomy_owner_id' => null,
        ]);
        $exam = \App\Models\Exam::create([
            'assessment_id' => $assessment->id,
            'title' => 'Uji Snapshot Kurikulum Lokal',
            'status' => 'DRAFT',
            'duration_seconds' => 3600,
            'created_by' => $user->id,
        ]);
        $question = \App\Models\Question::create([
            'owner_type' => 'PERSONAL',
            'owner_user_id' => $user->id,
            'status' => 'PUBLISHED',
            'visibility' => 'PRIVATE',
            'subject_id' => $subject->id,
            'created_by' => $user->id,
        ]);
        $questionVersion = \App\Models\QuestionVersion::create([
            'question_id' => $question->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'ESSAY',
            'stem' => 'Jelaskan konsep yang dipelajari.',
            'explanation' => 'Rubrik penilaian.',
            'default_points' => 1,
            'status' => 'PUBLISHED',
            'is_current' => true,
            'created_by' => $user->id,
        ]);
        $snapshot = \App\Models\ExamQuestionSnapshot::query()->create([
            'exam_id' => $exam->id,
            'source_question_id' => $question->id,
            'source_question_version_id' => $questionVersion->id,
            'sequence' => 0,
            'points' => 1,
            'snapshot_stem' => 'Jelaskan konsep yang dipelajari.',
            'snapshot_explanation' => 'Rubrik penilaian.',
            'snapshot_options' => [],
            'snapshot_media' => [],
            'metadata' => ['question_type' => 'ESSAY'],
            'curriculum_context_snapshot' => [
                'cp_code' => $cp->code, 'cp_title' => $cp->metadata['title'],
                'tp_code' => $tp->code, 'tp_title' => $tp->title,
                'atp_code' => $atp->code, 'atp_title' => $atp->title,
            ],
        ]);

        $cp = $service->editCpAnchor($assignment->id, $cp->id, 'CP-LOCAL-01A', 'Capaian Lokal Diperbarui', 'Peserta didik menerapkan konsep dasar sesuai karakteristik mata pelajaran dan kelas.');
        $tp = $service->editOutcome($assignment->id, $tp->id, 'TP-LOCAL-01A', 'Tujuan Lokal Diperbarui', 'Peserta didik mampu menerapkan konsep dasar secara runtut dan tepat.');
        $atp = $service->editOutcome($assignment->id, $atp->id, 'ATP-LOCAL-01A', 'Alur Lokal Diperbarui', 'Peserta didik mengamati, mencatat, dan menjelaskan konsep pembelajaran.', 2);
        $snapshot->refresh();
        $this->assertSame('CP-LOCAL-01', data_get($snapshot->curriculum_context_snapshot, 'cp_code'));
        $this->assertSame('TP-LOCAL-01', data_get($snapshot->curriculum_context_snapshot, 'tp_code'));
        $this->assertSame('ATP-LOCAL-01', data_get($snapshot->curriculum_context_snapshot, 'atp_code'));

        // Align the assignment composite scope with the local outcome registration
        // before creating its structure mapping.
        $assignment->forceFill([
            'tenant_curriculum_registration_id' => $tp->tenant_curriculum_registration_id,
            'multi_curriculum_version_id' => $tp->multi_curriculum_version_id,
            'curriculum_owner_id' => $tp->curriculum_owner_id,
        ])->save();

        $mapping = \App\Models\LearningOutcomeStructureMapping::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_learning_outcome_id' => $tp->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'tenant_curriculum_registration_id' => $tp->tenant_curriculum_registration_id,
            'multi_curriculum_version_id' => $tp->multi_curriculum_version_id,
            'curriculum_owner_id' => $tenant->id,
            'multi_curriculum_structure_id' => $cp->multi_curriculum_structure_id,
            'mapping_role' => 'LOCAL_TEST',
            'weight' => 1,
            'created_by' => $user->id,
            'metadata' => ['test' => true],
        ]);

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
        $this->assertSame('Capaian Lokal Diperbarui', $cp->metadata['title']);
        $this->assertSame('Tujuan Lokal Diperbarui', $tp->title);
        $this->assertSame('Alur Lokal Diperbarui', $atp->title);
        $this->assertFalse((bool) $cp->is_official);
        $this->assertSame('LOCAL_AUTHORED', $cp->verification_status);

        $beforeCp = DB::table('multi_learning_outcomes')->where('id', $cp->id)->value('description');
        $beforeStructure = DB::table('multi_curriculum_structures')->where('id', $cp->multi_curriculum_structure_id)->value('title');
        $beforeTp = DB::table('tenant_learning_outcomes')->where('id', $tp->id)->value('title');
        $beforeMapping = DB::table('tenant_learning_outcome_structure_mappings')->where('id', $mapping->id)->value('weight');
        try {
            DB::transaction(function () use ($cp, $tp, $mapping): void {
                DB::table('multi_learning_outcomes')->where('id', $cp->id)->update(['description' => 'ROLLBACK']);
                DB::table('multi_curriculum_structures')->where('id', $cp->multi_curriculum_structure_id)->update(['title' => 'ROLLBACK']);
                DB::table('tenant_learning_outcomes')->where('id', $tp->id)->update(['title' => 'ROLLBACK']);
                DB::table('tenant_learning_outcome_structure_mappings')->where('id', $mapping->id)->update(['weight' => 0.5]);
                throw new \RuntimeException('force rollback');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('force rollback', $exception->getMessage());
        }
        $this->assertSame($beforeCp, DB::table('multi_learning_outcomes')->where('id', $cp->id)->value('description'));
        $this->assertSame($beforeStructure, DB::table('multi_curriculum_structures')->where('id', $cp->multi_curriculum_structure_id)->value('title'));
        $this->assertSame($beforeTp, DB::table('tenant_learning_outcomes')->where('id', $tp->id)->value('title'));
        $this->assertEquals($beforeMapping, DB::table('tenant_learning_outcome_structure_mappings')->where('id', $mapping->id)->value('weight'));
    }

}
