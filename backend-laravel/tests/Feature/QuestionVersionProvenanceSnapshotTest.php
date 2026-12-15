<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\ExamManagement;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentTaxonomyOption;
use App\Models\Curriculum;
use App\Models\Exam;
use App\Models\GradeLevel;
use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiLearningOutcome;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Models\QuestionVersionCurriculumMapping;
use App\Models\QuestionVersionStructureMapping;
use App\Models\QuestionVersionTenantOutcomeMapping;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantLearningOutcome;
use App\Models\User;
use App\Services\ExamSnapshotService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use Tests\TestCase;

#[Group('mysql-provenance')]
class QuestionVersionProvenanceSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_three_relational_provenance_sources_select_questions_and_are_captured_in_exam_snapshot(): void
    {
        $this->requireMySql8();
        $fixture = $this->makePinnedAssignmentFixture();
        $tenantId = (string) $fixture['tenant']->id;
        $assignment = $fixture['assignment'];

        $cpVersion = $this->makePublishedQuestionVersion($fixture, 'PROVENANCE-CP-01');
        QuestionVersionCurriculumMapping::create([
            'question_version_id' => $cpVersion->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'multi_curriculum_version_id' => $fixture['curriculumVersion']->id,
            'curriculum_owner_id' => $fixture['systemTenant']->id,
            'multi_learning_outcome_id' => $fixture['cp']->id,
            'academic_year_id' => $fixture['year']->id,
            'semester_id' => $fixture['semester']->id,
            'mapping_role' => 'CP',
            'created_by' => $fixture['user']->id,
        ]);

        $tenantOutcome = TenantLearningOutcome::create([
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'multi_curriculum_version_id' => $fixture['curriculumVersion']->id,
            'curriculum_owner_id' => $fixture['systemTenant']->id,
            'subject_id' => $fixture['subject']->id,
            'multi_curriculum_structure_id' => $fixture['structure']->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $fixture['year']->id,
            'semester_id' => $fixture['semester']->id,
            'parent_cp_id' => $fixture['cp']->id,
            'outcome_type' => 'TP',
            'code' => 'TP-PROVENANCE-01',
            'title' => 'Mengidentifikasi bilangan',
            'description' => 'Tujuan pembelajaran untuk pengujian provenance.',
            'sequence_number' => 1,
            'version_code' => '1',
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $fixture['user']->id,
        ]);

        $outcomeVersion = $this->makePublishedQuestionVersion($fixture, 'PROVENANCE-TP-01');
        QuestionVersionTenantOutcomeMapping::create([
            'question_version_id' => $outcomeVersion->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'multi_curriculum_version_id' => $fixture['curriculumVersion']->id,
            'curriculum_owner_id' => $fixture['systemTenant']->id,
            'tenant_learning_outcome_id' => $tenantOutcome->id,
            'academic_year_id' => $fixture['year']->id,
            'semester_id' => $fixture['semester']->id,
            'mapping_role' => 'TP_ATP',
            'created_by' => $fixture['user']->id,
        ]);

        $structureVersion = $this->makePublishedQuestionVersion($fixture, 'PROVENANCE-STRUCTURE-01');
        QuestionVersionStructureMapping::create([
            'question_version_id' => $structureVersion->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'multi_curriculum_version_id' => $fixture['curriculumVersion']->id,
            'curriculum_owner_id' => $fixture['systemTenant']->id,
            'multi_curriculum_structure_id' => $fixture['structure']->id,
            'academic_year_id' => $fixture['year']->id,
            'semester_id' => $fixture['semester']->id,
            'mapping_role' => 'FRAMEWORK',
            'created_by' => $fixture['user']->id,
        ]);

        // Metadata provenance remains a supported legacy path.
        $metadataVersion = $this->makePublishedQuestionVersion(
            $fixture,
            'PROVENANCE-METADATA-01',
            ['curriculum_mapping' => ['teacher_subject_assignment_id' => (string) $assignment->id]]
        );

        // A valid mapping attached to a different assignment must not leak into
        // the selected assignment's eligible question set.
        $otherRombel = Rombel::factory()->create([
            'academic_year_id' => $fixture['year']->id,
            'grade_level_id' => $fixture['grade']->id,
            'name' => 'V-B-PROVENANCE',
        ]);
        $otherAssignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $fixture['teacherProfile']->id,
            'subject_id' => $fixture['subject']->id,
            'rombel_id' => $otherRombel->id,
            'academic_year_id' => $fixture['year']->id,
            'semester_id' => $fixture['semester']->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $fixture['user']->id,
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'multi_curriculum_version_id' => $fixture['curriculumVersion']->id,
            'curriculum_owner_id' => $fixture['systemTenant']->id,
            'curriculum_context_snapshot' => $fixture['assignment']->curriculum_context_snapshot,
        ]);
        $wrongAssignmentVersion = $this->makePublishedQuestionVersion($fixture, 'PROVENANCE-WRONG-ASSIGNMENT-01');
        QuestionVersionStructureMapping::create([
            'question_version_id' => $wrongAssignmentVersion->id,
            'teacher_subject_assignment_id' => $otherAssignment->id,
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'multi_curriculum_version_id' => $fixture['curriculumVersion']->id,
            'curriculum_owner_id' => $fixture['systemTenant']->id,
            'multi_curriculum_structure_id' => $fixture['structure']->id,
            'academic_year_id' => $fixture['year']->id,
            'semester_id' => $fixture['semester']->id,
            'mapping_role' => 'FRAMEWORK',
            'created_by' => $fixture['user']->id,
        ]);

        $picker = app(ExamManagement::class);
        $eligibleMethod = new ReflectionMethod(ExamManagement::class, 'eligibleQuestionVersionsQuery');
        $eligibleMethod->setAccessible(true);
        $eligibleIds = $eligibleMethod->invoke($picker, $assignment)
            ->pluck('question_versions.id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $expectedIds = [
            (string) $cpVersion->id,
            (string) $outcomeVersion->id,
            (string) $structureVersion->id,
            (string) $metadataVersion->id,
        ];
        $this->assertEqualsCanonicalizing($expectedIds, $eligibleIds);
        $this->assertNotContains((string) $wrongAssignmentVersion->id, $eligibleIds);

        $taxonomy = $this->makeOfficialTaxonomy($fixture['systemTenant']->id);
        $assessment = Assessment::create([
            'teacher_subject_assignment_id' => $assignment->id,
            'subject_id' => $fixture['subject']->id,
            'academic_year_id' => $fixture['year']->id,
            'semester_id' => $fixture['semester']->id,
            'assessment_type' => 'SUMATIF',
            'title' => 'Asesmen Provenance Relasional',
            'activity_name' => 'Uji provenance',
            'assessment_origin' => 'INTERNAL',
            'status' => 'ACTIVE',
            'created_by' => $fixture['user']->id,
            'assessment_function_option_id' => $taxonomy['FUNCTION']->id,
            'assessment_scope_option_id' => $taxonomy['SCOPE']->id,
            'instrument_type_option_id' => $taxonomy['INSTRUMENT']->id,
            'delivery_mode_option_id' => $taxonomy['DELIVERY_MODE']->id,
            'assessment_taxonomy_owner_id' => $fixture['systemTenant']->id,
            'tenant_curriculum_registration_id' => $fixture['registration']->id,
            'curriculum_version_id' => $fixture['curriculumVersion']->id,
            'curriculum_owner_id' => $fixture['systemTenant']->id,
            'curriculum_context_snapshot' => ['source' => 'provenance-test'],
        ]);

        $exam = Exam::create([
            'assessment_id' => $assessment->id,
            'title' => 'Ujian Provenance Relasional',
            'status' => 'DRAFT',
            'duration_seconds' => 3600,
            'start_at' => now()->addDay(),
            'end_at' => now()->addDays(2),
            'created_by' => $fixture['user']->id,
        ]);

        app(ExamSnapshotService::class)->createSnapshots($exam, $eligibleIds);

        $snapshots = $exam->fresh()->snapshots()->get()->keyBy('source_question_version_id');
        $this->assertCount(4, $snapshots);
        $this->assertArrayHasKey((string) $cpVersion->id, $snapshots->all());
        $this->assertArrayHasKey((string) $outcomeVersion->id, $snapshots->all());
        $this->assertArrayHasKey((string) $structureVersion->id, $snapshots->all());
        $this->assertArrayHasKey((string) $metadataVersion->id, $snapshots->all());
        $this->assertArrayNotHasKey((string) $wrongAssignmentVersion->id, $snapshots->all());

        $cpContext = $snapshots[(string) $cpVersion->id]->curriculum_context_snapshot;
        $this->assertSame('MAPPED', $cpContext['mapping_status']);
        $this->assertSame((string) $fixture['cp']->id, (string) $cpContext['cp'][0]['id']);

        $outcomeContext = $snapshots[(string) $outcomeVersion->id]->curriculum_context_snapshot;
        $this->assertSame('MAPPED', $outcomeContext['mapping_status']);
        $this->assertSame((string) $tenantOutcome->id, (string) $outcomeContext['tp_atp'][0]['id']);

        $structureContext = $snapshots[(string) $structureVersion->id]->curriculum_context_snapshot;
        $this->assertSame('MAPPED', $structureContext['mapping_status']);
        $this->assertSame((string) $fixture['structure']->id, (string) $structureContext['framework'][0]['id']);

        $metadataContext = $snapshots[(string) $metadataVersion->id]->curriculum_context_snapshot;
        $this->assertSame('NOT_MAPPED', $metadataContext['mapping_status']);
        $this->assertSame((string) $assignment->id, (string) $metadataContext['assignment_id']);
        $this->assertSame((string) $fixture['registration']->id, (string) $metadataContext['curriculum_registration_id']);
    }

    public function test_mapping_foreign_key_rejects_question_version_from_another_tenant(): void
    {
        $this->requireMySql8();
        $fixture = $this->makePinnedAssignmentFixture();
        $otherTenant = Tenant::factory()->create();

        $version = $this->makePublishedQuestionVersion($fixture, 'PROVENANCE-CROSS-TENANT-01');

        try {
            DB::table('question_version_structure_mappings')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $otherTenant->id,
                'question_version_id' => $version->id,
                'teacher_subject_assignment_id' => $fixture['assignment']->id,
                'tenant_curriculum_registration_id' => $fixture['registration']->id,
                'multi_curriculum_version_id' => $fixture['curriculumVersion']->id,
                'curriculum_owner_id' => $fixture['systemTenant']->id,
                'multi_curriculum_structure_id' => $fixture['structure']->id,
                'mapping_role' => 'FRAMEWORK',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Cross-tenant mapping insert unexpectedly succeeded.');
        } catch (QueryException $exception) {
            $this->assertDatabaseMissing('question_version_structure_mappings', [
                'question_version_id' => $version->id,
                'tenant_id' => $otherTenant->id,
            ]);
        }
    }

    private function requireMySql8(): void
    {
        $this->assertSame('mysql', DB::getDriverName(), 'This provenance integration test requires the MySQL 8 CI database.');
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringContainsString('8.', $version, 'This provenance integration test requires MySQL 8.');
    }

    private function makePinnedAssignmentFixture(): array
    {
        $systemTenant = Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::factory()->create();

        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['is_active' => true]);
        $teacherProfile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji Provenance',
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
            'name' => 'V-A-PROVENANCE',
        ]);

        $multiCurriculum = MultiCurriculum::create([
            'tenant_id' => $systemTenant->id,
            'code' => 'MERDEKA-PROVENANCE',
            'name' => 'Kurikulum Merdeka Uji Provenance',
            'status' => 'ACTIVE',
        ]);
        $curriculumVersion = MultiCurriculumVersion::create([
            'tenant_id' => $systemTenant->id,
            'multi_curriculum_id' => $multiCurriculum->id,
            'version_code' => '2026-PROVENANCE',
            'title' => 'Versi Uji Provenance',
            'effective_year' => 2026,
            'status' => 'ACTIVE',
        ]);
        $structure = MultiCurriculumStructure::create([
            'tenant_id' => $systemTenant->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'node_type' => 'ELEMENT',
            'code' => 'ELEM-PROVENANCE-01',
            'title' => 'Elemen Uji Provenance',
            'status' => 'ACTIVE',
        ]);
        $cp = MultiLearningOutcome::create([
            'tenant_id' => $systemTenant->id,
            'multi_curriculum_structure_id' => $structure->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'code' => 'CP-PROVENANCE-01',
            'outcome_type' => 'CP',
            'description' => 'Capaian pembelajaran untuk pengujian provenance.',
            'status' => 'ACTIVE',
            'metadata' => ['title' => 'Bilangan dan operasi'],
        ]);
        $registration = TenantCurriculumRegistration::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $systemTenant->id,
            'status' => 'ACTIVE',
        ]);

        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $curriculumVersion->id,
            'curriculum_owner_id' => $systemTenant->id,
            'curriculum_context_snapshot' => [
                'phase' => ['id' => $phase->id, 'code' => $phase->code, 'name' => $phase->name],
                'grade' => ['id' => $grade->id, 'level' => $grade->level, 'name' => $grade->name],
                'subject' => ['id' => $subject->id, 'code' => $subject->code, 'name' => $subject->name],
            ],
        ]);

        return compact(
            'systemTenant',
            'tenant',
            'context',
            'user',
            'teacherProfile',
            'curriculum',
            'phase',
            'grade',
            'year',
            'semester',
            'subject',
            'rombel',
            'multiCurriculum',
            'curriculumVersion',
            'structure',
            'cp',
            'registration',
            'assignment'
        );
    }

    private function makePublishedQuestionVersion(array $fixture, string $code, array $metadata = []): QuestionVersion
    {
        $question = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => $code,
            'status' => 'PUBLISHED',
            'subject_id' => $fixture['subject']->id,
            'phase_id' => $fixture['phase']->id,
            'grade_level_id' => $fixture['grade']->id,
            'created_by' => $fixture['user']->id,
            'updated_by' => $fixture['user']->id,
        ]);

        $version = QuestionVersion::create([
            'question_id' => $question->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah 2 + 2?',
            'default_points' => 1,
            'metadata' => $metadata,
            'status' => 'PUBLISHED',
            'is_current' => true,
            'created_by' => $fixture['user']->id,
        ]);

        foreach ([
            ['A', 'Empat', true],
            ['B', 'Lima', false],
        ] as $sequence => [$key, $content, $correct]) {
            QuestionOption::create([
                'question_version_id' => $version->id,
                'option_key' => $key,
                'content' => $content,
                'sequence' => $sequence + 1,
                'is_correct' => $correct,
                'score_weight' => $correct ? 1 : 0,
            ]);
        }

        return $version;
    }

    private function makeOfficialTaxonomy(string $systemTenantId): array
    {
        $options = [];
        foreach ([
            ['FUNCTION', 'SUMATIF', 'Asesmen Sumatif'],
            ['SCOPE', 'LINGKUP_MATERI', 'Sumatif Lingkup Materi'],
            ['INSTRUMENT', 'TES_TERTULIS', 'Tes Tertulis'],
            ['DELIVERY_MODE', 'CBT', 'CBT'],
        ] as [$dimension, $code, $label]) {
            $options[$dimension] = AssessmentTaxonomyOption::create([
                'tenant_id' => $systemTenantId,
                'dimension' => $dimension,
                'code' => $code,
                'label' => $label,
                'version_code' => 'PROVENANCE-TEST-1',
                'status' => 'ACTIVE',
                'is_selectable' => true,
                'is_official' => true,
                'is_editable' => false,
                'sort_order' => 1,
            ]);
        }

        return $options;
    }
}
