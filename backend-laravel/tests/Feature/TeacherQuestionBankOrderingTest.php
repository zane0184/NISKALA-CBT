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

}
