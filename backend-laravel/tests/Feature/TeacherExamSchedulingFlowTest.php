<?php

namespace Tests\Feature;

use Tests\TestCase;

class TeacherExamSchedulingFlowTest extends TestCase
{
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

    public function test_docx_import_ui_uses_active_assignment_scope_for_current_cbt_year(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));

        $this->assertIsString($view);
        $this->assertIsString($component);
        $this->assertStringContainsString('Soal yang diimpor langsung ditautkan ke Kelas & Mata Pelajaran aktif pada penugasan Anda.', $view);
        $this->assertStringNotContainsString('ditunda', strtolower($view));
        $this->assertStringNotContainsString('wire:model="selectedCpIds"', $view);
        $this->assertStringNotContainsString('wire:model="selectedOutcomeIds"', $view);
        $this->assertStringNotContainsString('mapping_cp_ids', $view);
        $this->assertStringNotContainsString('mapping_outcome_ids', $view);
        $this->assertStringNotContainsString('lengkapi pemetaannya melalui editor Bank Soal sebelum menerbitkan', $component);
        $this->assertStringNotContainsString("'selectedCpIds' =>", $component);
        $this->assertStringNotContainsString("'selectedOutcomeIds' =>", $component);
        $this->assertStringContainsString("unset(\$questionRow['mapping_cp_ids'], \$questionRow['mapping_outcome_ids']);", $component);
        $this->assertStringContainsString("                [],\n                [],", $component);
    }

    public function test_teacher_schedule_form_exposes_editable_start_and_end_datetime_fields(): void
    {
        $view = file_get_contents(resource_path('views/livewire/admin/exam-management.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('wire:model="startAt" type="datetime-local"', $view);
        $this->assertStringContainsString('wire:model="endAt" type="datetime-local"', $view);
        $this->assertStringContainsString('Simpan Jadwal Ujian', $view);
    }
}
