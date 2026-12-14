<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use App\Livewire\Teacher\QuestionDocxImport;
use Tests\TestCase;

class TeacherExamSchedulingFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_teacher_exam_schedule_uses_explicit_wib_datetime_local_validation(): void
    {
        $source = file_get_contents(app_path('Livewire/Admin/ExamManagement.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString("date_format:Y-m-d\TH:i", $source);
        $this->assertStringContainsString("createFromFormat('Y-m-d\\TH:i'", $source);
        $this->assertStringContainsString("'Asia/Jakarta')", $source);
        $this->assertStringContainsString("now('Asia/Jakarta')", $source);
    }

    public function test_schedule_draft_can_be_saved_before_imported_questions_are_published(): void
    {
        $source = file_get_contents(app_path('Livewire/Admin/ExamManagement.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString('createSnapshots(', $source);
        $this->assertStringContainsString('$allowEmptySnapshot', $source);
        $this->assertStringContainsString('Drafts may be saved with no eligible published questions', $source);
        $this->assertStringContainsString('Jadwal tersimpan sebagai DRAFT', $source);
        $this->assertStringContainsString("orWhereHas('curriculumMappings'", $source);
        $this->assertStringContainsString("orWhereHas('tenantOutcomeMappings'", $source);
        $this->assertStringContainsString("orWhereHas('structureMappings'", $source);
        $this->assertStringContainsString("where('question_versions.is_current', true)", $source);
        $this->assertStringNotContainsString('selectedQuestionVersionIds', $source);
    }

    public function test_exam_snapshot_service_revalidates_current_versions_and_all_assignment_provenance_sources(): void
    {
        $source = file_get_contents(app_path('Services/ExamSnapshotService.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString("->where('is_current', true)", $source);
        $this->assertStringContainsString("orWhereHas('curriculumMappings'", $source);
        $this->assertStringContainsString("orWhereHas('tenantOutcomeMappings'", $source);
        $this->assertStringContainsString("orWhereHas('structureMappings'", $source);
        $this->assertStringContainsString('$hasExactAssignmentProvenance', $source);
    }

    public function test_teacher_preview_permission_does_not_require_question_bank_permission(): void
    {
        $source = file_get_contents(app_path('Policies/ExamPolicy.php'));
        $this->assertIsString($source);

        $previewStart = strpos($source, 'public function preview(');
        $this->assertNotFalse($previewStart);
        $previewEnd = strpos($source, 'public function create(', $previewStart);
        $this->assertNotFalse($previewEnd);

        $previewPolicy = substr($source, $previewStart, $previewEnd - $previewStart);
        $this->assertStringContainsString("hasPermission('exam.manage')", $previewPolicy);
        $this->assertStringNotContainsString("hasPermission('question.manage')", $previewPolicy);
        $this->assertStringContainsString('TeacherAccess::canManageExam', $previewPolicy);
    }

    public function test_optional_metadata_fields_do_not_break_the_form_markup(): void
    {
        $view = file_get_contents(resource_path('views/livewire/admin/exam-management.blade.php'));

        $this->assertIsString($view);

        // Activity is selected through the smart preset dropdown; free text is only
        // available through the conditional manual-activity field.
        $this->assertStringContainsString('Nama Kegiatan', $view);
        $this->assertStringContainsString('wire:model.live="selectedActivityPreset"', $view);
        $this->assertStringContainsString('Lainnya / Input Manual', $view);
        $this->assertStringContainsString('wire:model.live="manualActivityName"', $view);
        $this->assertStringNotContainsString('wire:model="activityName" type="text" maxlength="255"', $view);

        // Assessment purpose remains an optional editable metadata field.
        $this->assertStringContainsString('Tujuan Asesmen', $view);
        $this->assertStringContainsString('wire:model="assessmentPurpose" rows="2" maxlength="5000"', $view);
        $this->assertStringNotContainsString('maxlength="255' . PHP_EOL . '                            class=', $view);
        $this->assertStringNotContainsString('maxlength="5000' . PHP_EOL . '                            class=', $view);
    }

    public function test_teacher_access_allows_exact_assignment_when_curriculum_metadata_is_null(): void
    {
        $source = file_get_contents(app_path('Support/Security/TeacherAccess.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString("->where('tenant_curriculum_registration_id', \$assessment->tenant_curriculum_registration_id)", $source);
        $this->assertStringContainsString("->where('multi_curriculum_version_id', \$assessment->curriculum_version_id)", $source);
        $this->assertStringContainsString("->where('curriculum_owner_id', \$assessment->curriculum_owner_id)", $source);
        $this->assertStringNotContainsString("|| !\$assessment->tenant_curriculum_registration_id", $source);
        $this->assertStringNotContainsString("|| !\$assessment->curriculum_version_id", $source);
        $this->assertStringNotContainsString("|| !\$assessment->curriculum_owner_id", $source);
    }

    public function test_teacher_exam_visibility_joins_nullable_curriculum_fields_null_safely(): void
    {
        $source = file_get_contents(app_path('Support/Security/TeacherAccess.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString('teacher_assignments.tenant_curriculum_registration_id <=> teacher_assessments.tenant_curriculum_registration_id', $source);
        $this->assertStringContainsString('teacher_assignments.multi_curriculum_version_id <=> teacher_assessments.curriculum_version_id', $source);
        $this->assertStringContainsString('teacher_assignments.curriculum_owner_id <=> teacher_assessments.curriculum_owner_id', $source);
        $this->assertStringContainsString('teacher_coverage_assignments.tenant_curriculum_registration_id <=> teacher_coverage_assessments.tenant_curriculum_registration_id', $source);
        $this->assertStringContainsString('teacher_coverage_assignments.multi_curriculum_version_id <=> teacher_coverage_assessments.curriculum_version_id', $source);
        $this->assertStringContainsString('teacher_coverage_assignments.curriculum_owner_id <=> teacher_coverage_assessments.curriculum_owner_id', $source);
    }

    public function test_cp_tp_atp_are_not_required_to_save_exam_schedule(): void
    {
        $source = file_get_contents(app_path('Livewire/Admin/ExamManagement.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString("'selectedCpIds' => ['nullable', 'array']", $source);
        $this->assertStringContainsString("'selectedOutcomeIds' => ['nullable', 'array']", $source);
        $this->assertStringNotContainsString("'selectedCpIds' => ['required'", $source);
        $this->assertStringNotContainsString("'selectedOutcomeIds' => ['required'", $source);
    }

    public function test_docx_import_ui_exposes_optional_per_question_curriculum_mapping_scoped_to_assignment(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));
        $importer = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));

        $this->assertIsString($view);
        $this->assertIsString($component);
        $this->assertIsString($importer);
        $this->assertStringContainsString('Soal yang diimpor langsung ditautkan ke Kelas & Mata Pelajaran aktif pada penugasan Anda.', $view);
        $this->assertStringNotContainsString('wire:model="selectedCpIds"', $view);
        $this->assertStringNotContainsString('wire:model="selectedOutcomeIds"', $view);
        $this->assertStringContainsString('wire:model.live="mappingCpSelections.{{ $index }}"', $view);
        $this->assertStringContainsString('wire:model.live="mappingOutcomeSelections.{{ $index }}"', $view);
        $this->assertStringContainsString('@if(empty($curriculumCpOptions) && empty($curriculumOutcomeOptions))', $view);
        $this->assertStringNotContainsString('<select multiple', $view);
        $this->assertMatchesRegularExpression('/<select\\b(?=[^>]*wire:model\\.live="mappingCpSelections\\.\\{\\{ \\$index \\}\\}")/s', $view);
        $this->assertMatchesRegularExpression('/<select\\b(?=[^>]*wire:model\\.live="mappingOutcomeSelections\\.\\{\\{ \\$index \\}\\}")/s', $view);
        $this->assertStringContainsString('optionsForAssignment($assignment)', $component);
        $this->assertStringNotContainsString('TenantLearningOutcome::query()', $component);
        $this->assertStringContainsString("abort_unless(count(array_diff(\$ids, \$allowedIds)) === 0", $component);
        $this->assertStringContainsString("\$questionRow['mapping_cp_ids'] = array_values", $component);
        $this->assertStringContainsString("\$questionRow['mapping_outcome_ids'] = array_values", $component);
        $this->assertStringContainsString("!empty(\$row['mapping_manual'])", $importer);
        $this->assertStringContainsString("QuestionVersionCurriculumMappingService::class", $importer);
    }

    public function test_docx_curriculum_preview_has_empty_options_when_assignment_has_no_curriculum_master(): void
    {
        $fixture = $this->createGuruWithoutCurriculumMaster();
        $this->actingAs($fixture['user']);

        $component = new \App\Livewire\Teacher\QuestionDocxImport();
        $reflection = new \ReflectionClass($component);
        $method = $reflection->getMethod('curriculumChoicesForPreview');
        $method->setAccessible(true);

        $this->assertSame(
            ['cp_options' => [], 'outcome_options' => []],
            $method->invoke($component)
        );
    }

    public function test_unpinned_published_assignment_uses_resolver_options_and_selects_only_valid_docx_defaults(): void
    {
        $resolver = file_get_contents(app_path('Services/Questions/CurriculumAutoMappingResolver.php'));
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));
        $portal = file_get_contents(app_path('Services/TeacherPortal/TeacherPortalDataService.php'));
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));

        $this->assertIsString($resolver);
        $this->assertIsString($component);
        $this->assertIsString($portal);
        $this->assertIsString($view);
        $this->assertStringContainsString('function optionsForAssignment(TeacherSubjectAssignment $assignment)', $resolver);
        $this->assertStringContainsString("->where('status', 'PUBLISHED')", $resolver);
        $this->assertStringContainsString("->where('is_current', true)", $resolver);
        $this->assertStringContainsString("whereIn('id', \$referencedCpIds->all())", $resolver);
        $this->assertStringContainsString("optionsForAssignment(\$assignment)", $component);
        $this->assertStringContainsString('$allowedCpIds', $component);
        $this->assertStringContainsString('$allowedOutcomeIds', $component);
        $this->assertStringNotContainsString('MultiLearningOutcome::query()', $component);
        $this->assertStringNotContainsString('TenantLearningOutcome::query()', $component);
        $this->assertStringContainsString("\$curriculumContext['status_label'] = 'Kurikulum Terpetakan'", $portal);
        $this->assertStringContainsString('wire:model.live="mappingCpSelections.{{ $index }}"', $view);
        $this->assertStringContainsString('wire:model.live="mappingOutcomeSelections.{{ $index }}"', $view);
        $this->assertStringContainsString('@if(empty($curriculumCpOptions) && empty($curriculumOutcomeOptions))', $view);
        $this->assertStringNotContainsString('<select multiple', $view);
    }

    public function test_docx_import_livewire_loads_global_cp_and_subject_tp_without_assignment_fk_and_resolves_defaults(): void
    {
        $fixture = $this->createGuruWithoutCurriculumMaster();
        $this->actingAs($fixture['user']);

        $curriculum = \App\Models\MultiCurriculum::create([
            'tenant_id' => null, 'code' => 'MERDEKA-TEST', 'name' => 'Kurikulum Merdeka', 'status' => 'ACTIVE',
        ]);
        $version = \App\Models\MultiCurriculumVersion::create([
            'tenant_id' => null, 'multi_curriculum_id' => $curriculum->id,
            'version_code' => 'TEST-2026', 'title' => 'Versi Uji', 'status' => 'ACTIVE',
        ]);
        $phaseNode = \App\Models\MultiCurriculumStructure::create([
            'tenant_id' => null, 'multi_curriculum_version_id' => $version->id,
            'node_type' => 'PHASE', 'code' => 'FASE_C', 'title' => 'Fase C', 'status' => 'ACTIVE',
        ]);
        $subjectNode = \App\Models\MultiCurriculumStructure::create([
            'tenant_id' => null, 'multi_curriculum_version_id' => $version->id, 'parent_id' => $phaseNode->id,
            'node_type' => 'SUBJECT', 'code' => 'MAT', 'title' => 'Matematika', 'status' => 'ACTIVE',
        ]);
        $cp = \App\Models\MultiLearningOutcome::create([
            'tenant_id' => null, 'multi_curriculum_structure_id' => $subjectNode->id,
            'code' => 'CP-MAT-01', 'outcome_type' => 'CP',
            'description' => 'Memahami operasi bilangan dan pecahan', 'status' => 'ACTIVE',
            'is_official' => true, 'is_editable' => false,
        ]);
        $registration = \App\Models\TenantCurriculumRegistration::create([
            'tenant_id' => $fixture['tenant']->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $version->curriculum_owner_id,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        $outcome = \App\Models\TenantLearningOutcome::create([
            'tenant_id' => $fixture['tenant']->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'subject_id' => $fixture['assignment']->subject_id,
            'multi_curriculum_version_id' => $version->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'curriculum_owner_id' => $registration->curriculum_owner_id,
            'teacher_subject_assignment_id' => null,
            'academic_year_id' => $fixture['assignment']->academic_year_id,
            'parent_cp_id' => $cp->id,
            'author_user_id' => $fixture['user']->id,
            'outcome_type' => 'TP',
            'code' => 'TP-MAT-01',
            'title' => 'Menentukan hasil operasi bilangan dan pecahan',
            'description' => 'Menentukan hasil operasi bilangan dan pecahan.',
            'sequence_number' => 1,
            'is_current' => true,
            'status' => 'PUBLISHED',
        ]);

        Livewire::test(QuestionDocxImport::class)
            ->assertSet('curriculumCpOptions.0.id', (string) $cp->id)
            ->assertSet('curriculumOutcomeOptions.0.id', (string) $outcome->id);

        $resolved = app(\App\Services\Questions\CurriculumAutoMappingResolver::class)
            ->resolve($fixture['assignment'], 'Hitung hasil operasi bilangan dan pecahan berikut.');
        $this->assertSame((string) $cp->id, $resolved['default_cp_id']);
        $this->assertSame((string) $outcome->id, $resolved['default_outcome_id']);
    }

    private function createGuruWithoutCurriculumMaster(): array
    {
        $tenant = \App\Models\Tenant::factory()->create();
        $context = new \App\Contexts\TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(\App\Contexts\TenantContext::class, $context);

        $user = \App\Models\User::factory()->create(['is_active' => true]);
        $role = \App\Models\Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = \App\Models\Permission::create(['name' => 'question.manage', 'label' => 'Kelola Bank Soal']);
        $viewPermission = \App\Models\Permission::create(['name' => 'question.view', 'label' => 'Lihat Bank Soal']);
        $role->permissions()->attach([$permission->id, $viewPermission->id]);
        $user->roles()->attach($role->id);

        $profile = \App\Models\TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji Override DOCX',
        ]);
        $curriculum = \App\Models\Curriculum::factory()->create();
        $phase = \App\Models\Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = \App\Models\GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 5]);
        $year = \App\Models\AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = \App\Models\Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = \App\Models\Subject::factory()->create(['name' => 'Matematika']);
        $rombel = \App\Models\Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-A-DOCX-OVERRIDE',
        ]);
        $assignment = \App\Models\TeacherSubjectAssignment::create([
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

        return compact('tenant', 'user', 'profile', 'assignment');
    }
}
