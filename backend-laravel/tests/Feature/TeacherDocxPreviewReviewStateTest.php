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


    public function test_preview_applies_multiple_response_source_key_and_preserves_pgk_type(): void
    {
        $component = new QuestionDocxImport();
        $apply = new \ReflectionMethod($component, 'applyParsedAnswerKey');
        $question = [
            'question_type' => 'MULTIPLE_RESPONSE',
            'stem' => 'Pilih dua jawaban yang benar.',
            'source_answer_key' => [
                'text' => 'Pernyataan 1 & 3',
                'status' => 'APPLIED_AUTOMATICALLY',
            ],
            'options' => [
                ['option_key' => 'A', 'content' => 'Pilihan satu', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'Pilihan dua', 'is_correct' => false],
                ['option_key' => 'C', 'content' => 'Pilihan tiga', 'is_correct' => false],
                ['option_key' => 'D', 'content' => 'Pilihan empat', 'is_correct' => false],
            ],
            'errors' => [],
        ];

        $parser = new \App\Services\Questions\DocxQuestionParser();
        $map = new \ReflectionMethod($parser, 'mapSourceAnswerKey');
        $mapped = $map->invoke($parser, 'MULTIPLE_RESPONSE', 'Pernyataan 1 & 3', $question['options'], [], 2);
        $this->assertTrue($mapped['valid']);
        $question['options'] = $mapped['options'];

        $question = $apply->invoke($component, $question);

        $this->assertSame('MULTIPLE_RESPONSE', $question['question_type']);
        $this->assertSame('APPLIED_AUTOMATICALLY', $question['source_answer_key']['status']);
        $this->assertSame(['A', 'C'], collect($question['options'])
            ->filter(fn (array $option): bool => $option['is_correct'])
            ->pluck('option_key')->all());

        \Illuminate\Support\Facades\Cache::shouldReceive('put')->once();
        $questions = new \ReflectionProperty($component, 'questions');
        $questions->setValue($component, [$question]);
        (new \ReflectionMethod($component, 'persistQuestionCache'))->invoke($component);
        $this->assertSame('Valid Awal', $component->questionSummaries[0]['status']);
    }

    public function test_preview_binds_grouped_true_false_keys_and_marks_item_valid(): void
    {
        \Illuminate\Support\Facades\Cache::shouldReceive('put')->once();

        $component = new QuestionDocxImport();
        $apply = new \ReflectionMethod($component, 'applyParsedAnswerKey');
        $question = [
            'source_number' => 4,
            'question_type' => 'TRUE_FALSE_GROUP',
            'stem' => 'Tentukan benar atau salah untuk setiap pernyataan.',
            'source_answer_key' => [
                'text' => 'B – B – S',
                'status' => 'APPLIED_AUTOMATICALLY',
            ],
            'statements' => [
                ['id' => 'sa', 'text' => 'Pernyataan pertama', 'is_true' => true],
                ['id' => 'sb', 'text' => 'Pernyataan kedua', 'is_true' => true],
                ['id' => 'sc', 'text' => 'Pernyataan ketiga', 'is_true' => false],
            ],
            'options' => [],
            'errors' => [],
        ];

        $parser = new \App\Services\Questions\DocxQuestionParser();
        $map = new \ReflectionMethod($parser, 'mapSourceAnswerKey');
        $mapped = $map->invoke($parser, 'TRUE_FALSE_GROUP', 'B – B – S', [], $question['statements'], null);
        $this->assertTrue($mapped['valid']);
        $question['statements'] = $mapped['statements'];

        $question = $apply->invoke($component, $question);
        $this->assertSame(['1', '1', '0'], array_column($question['statements'], 'is_true'));
        $this->assertSame('APPLIED_AUTOMATICALLY', $question['source_answer_key']['status']);
        $this->assertTrue($question['answer_key_confirmed']);

        $questions = new \ReflectionProperty($component, 'questions');
        $questions->setValue($component, [$question]);
        (new \ReflectionMethod($component, 'persistQuestionCache'))->invoke($component);

        $this->assertSame('Valid Awal', $component->questionSummaries[0]['status']);
    }

    public function test_grouped_true_false_preview_normalizes_all_supported_key_formats_to_select_values(): void
    {
        $component = new QuestionDocxImport();
        $apply = new \\ReflectionMethod($component, 'applyParsedAnswerKey');

        foreach ([
            [true, true, false],
            ['1', '1', '0'],
            ['BENAR', 'B', 'SALAH'],
            ['B', 'BENAR', 'S'],
        ] as $values) {
            $question = [
                'question_type' => 'TRUE_FALSE_GROUP',
                'source_answer_key' => [
                    'text' => 'B – B – S',
                    'status' => 'APPLIED_AUTOMATICALLY',
                ],
                'statements' => array_map(
                    static fn ($value, $index): array => [
                        'id' => 's' . ($index + 1),
                        'text' => 'Pernyataan ' . ($index + 1),
                        'is_true' => $value,
                    ],
                    $values,
                    array_keys($values)
                ),
                'options' => [],
                'errors' => [],
            ];

            $mapped = $apply->invoke($component, $question);

            $this->assertSame(['1', '1', '0'], array_column($mapped['statements'], 'is_true'));
            $this->assertTrue($mapped['answer_key_confirmed']);
        }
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
        $this->assertStringContainsString("=== 'MULTIPLE_RESPONSE' ? 'selected' : ''", $view);
        $this->assertStringContainsString("=== '1' ? 'selected' : ''", $view);
        $this->assertStringContainsString("=== '0' ? 'selected' : ''", $view);
        $this->assertStringContainsString('wire:key="docx-statement-{{ $index }}-{{ $statementIndex }}"', $view);
        $this->assertStringContainsString("@selected((string) (\$statement['is_true'] ?? '') === '1')", $view);
        $this->assertStringContainsString("@selected((string) (\$statement['is_true'] ?? '') === '0')", $view);
        $this->assertStringContainsString('scrollIntoView({ behavior: \'smooth\', block: \'center\' })', $view);
        $this->assertStringContainsString("'invalid' => \$reviewCount", $component);
        $this->assertStringContainsString("'valid' => \$validCount", $component);
    }
}
