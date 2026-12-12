<?php

namespace Tests\Feature;

use App\Livewire\Teacher\QuestionDocxImport;
use Tests\TestCase;

class TeacherDocxPreviewReviewStateTest extends TestCase
{
    public function test_preview_review_reasons_are_recomputed_from_current_question_values(): void
    {
        $component = new QuestionDocxImport();
        $method = new \ReflectionMethod($component, 'reviewReasons');

        $question = [
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => '',
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan A', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'Pilihan B', 'is_correct' => false],
            ],
            'errors' => [
                'Teks soal belum ditemukan.',
                'Kunci jawaban pilihan belum lengkap atau tidak sesuai jenis soal.',
            ],
        ];

        $this->assertCount(2, $method->invoke($component, $question));

        $question['stem'] = 'Berapakah hasil dua ditambah dua?';
        $question['options'][1]['is_correct'] = true;

        $this->assertSame([], $method->invoke($component, $question));
    }

    public function test_preview_summary_and_item_badges_follow_live_question_edits(): void
    {
        \Illuminate\Support\Facades\Cache::shouldReceive('put')->twice();

        $component = new QuestionDocxImport();
        $question = [
            'source_number' => 1,
            'question_type' => 'MULTIPLE_CHOICE',
            'question_type' => 'MULTIPLE_CHOICE',
            'publish_on_import' => true,
            'stem' => '',
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan A', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'Pilihan B', 'is_correct' => false],
            ],
            'errors' => [
                'Teks soal belum ditemukan.',
                'Kunci jawaban pilihan belum lengkap atau tidak sesuai jenis soal.',
            ],
        ];

        $questions = new \ReflectionProperty($component, 'questions');
        $questions->setValue($component, [$question]);
        $persist = new \ReflectionMethod($component, 'persistQuestionCache');

        $persist->invoke($component);
        $this->assertSame(0, $component->summary['valid']);
        $this->assertSame(1, $component->summary['invalid']);
        $this->assertSame('Perlu Cek', $component->questionSummaries[0]['status']);

        $question['stem'] = 'Berapakah hasil dua ditambah dua?';
        $question['options'][1]['is_correct'] = true;
        $questions->setValue($component, [$question]);
        $persist->invoke($component);

        $this->assertSame(1, $component->summary['valid']);
        $this->assertSame(0, $component->summary['invalid']);
        $this->assertSame('Valid Awal', $component->questionSummaries[0]['status']);
    }

    public function test_preview_view_exposes_contrasting_status_markers_and_sequential_review_navigation(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));

        $this->assertStringContainsString('data-review-status="{{ $needsReview ? \'needs_review\' : \'valid\' }}"', $view);
        $this->assertStringContainsString('border-rose-500 bg-rose-50/40', $view);
        $this->assertStringContainsString('bg-rose-600 text-white', $view);
        $this->assertStringContainsString('Perlu Cek', $view);
        $this->assertStringContainsString('border-emerald-200 bg-white', $view);
        $this->assertStringContainsString('bg-emerald-600 text-white', $view);
        $this->assertStringContainsString('data-docx-review-next', $view);
        $this->assertStringContainsString('scrollIntoView({ behavior: \'smooth\', block: \'center\' })', $view);
        $this->assertStringContainsString("'invalid' => $reviewCount", $component);
        $this->assertStringContainsString("'valid' => $validCount", $component);
    }
}
