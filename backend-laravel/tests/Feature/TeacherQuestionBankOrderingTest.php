<?php

namespace Tests\Feature;

use Tests\TestCase;

class TeacherQuestionBankOrderingTest extends TestCase
{
    public function test_bank_questions_are_numbered_and_docx_source_order_is_preserved(): void
    {
        $component = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($component);
        $this->assertIsString($view);

        $this->assertStringContainsString('question_docx_import_batches batches', $component);
        $this->assertStringContainsString('batches.teacher_subject_assignment_id', $component);
        $this->assertStringContainsString('questions.created_at) ASC', $component);
        $this->assertStringContainsString("$.source_file_sha256", $component);
        $this->assertStringContainsString("$.source_locator.sequence", $component);
        $this->assertStringContainsString("$.source_question_number", $component);
        $this->assertStringNotContainsString("->latest()->paginate(12)", $component);

        $this->assertStringContainsString('@forelse($questions as $questionIndex => $q)', $view);
        $this->assertStringContainsString("metadata['import_source'] ?? null) === 'DOCX'", $view);
        $this->assertStringContainsString("metadata['source_question_number'] ?? 0", $view);
        $this->assertStringContainsString('$questions->firstItem() + $questionIndex', $view);
        $this->assertStringContainsString("metadata['source_question_number']", $view);
    }
    public function test_bank_view_explains_blocked_docx_features_without_offering_review_override(): void
    {
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString("metadata['rich_content']['blocked_features']", $view);
        $this->assertStringContainsString('tidak dapat diterbitkan maupun dibuka blokirnya', $view);
        $this->assertStringContainsString('Saya sudah memeriksa konten DOCX', $view);
    }


    public function test_parallel_rombel_copy_enforces_exact_grade_and_subject_and_copies_draft_content(): void
    {
        $component = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $view = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));

        $this->assertIsString($component);
        $this->assertIsString($view);
        $this->assertStringContainsString('public function copyQuestion(', $component);
        $this->assertStringContainsString('public function confirmCopyQuestion()', $component);
        $this->assertStringContainsString('->where(\'teacher_profile_id\', $profile->id)', $component);
        $this->assertStringContainsString("->where('status', 'ACTIVE')", $component);
        $this->assertStringContainsString("->where('subject_id', $source->subject_id)", $component);
        $this->assertStringContainsString('(string) $target->rombel->grade_level_id !== (string) $sourceGradeLevelId', $component);
        $this->assertStringContainsString('Penyalinan ditolak.', $component);
        $this->assertStringContainsString('Pilih rombel paralel yang berbeda', $component);
        $this->assertStringContainsString("'status' => 'DRAFT'", $component);
        $this->assertStringContainsString("'score_weight' => $option->score_weight", $component);
        $this->assertStringContainsString("'role' => $asset->pivot->role", $component);
        $this->assertStringContainsString('Salin Soal Antar-Rombel Setingkat', $view);
        $this->assertStringContainsString('Belum ada penugasan rombel paralel', $view);
    }

    public function test_teacher_assignment_lookup_is_profile_based_without_operational_tenant_filters(): void
    {
        $service = file_get_contents(app_path('Services/TeacherPortal/TeacherPortalDataService.php'));
        $this->assertIsString($service);
        $start = strpos($service, 'private function assignments(');
        $end = strpos($service, 'private function assignmentRows(', $start);
        $lookup = substr($service, $start, $end - $start);

        $this->assertStringContainsString('where(\'teacher_profile_id\', $profile->id)', $lookup);
        $this->assertStringNotContainsString("where('tenant_id'", $lookup);
        $this->assertStringNotContainsString("->whereHas('subject', fn ($query) => $query->where('tenant_id'", $lookup);
    }

}
