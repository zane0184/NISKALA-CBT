<?php

namespace Tests\Unit;

use App\Services\Questions\DocxQuestionDraftImporter;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class DocxQuestionDraftImporterValidationTest extends TestCase
{
    private function invokePrivate(string $method, array $arguments): mixed
    {
        $importer = new DocxQuestionDraftImporter();
        $reflection = new ReflectionMethod($importer, $method);

        return $reflection->invokeArgs($importer, $arguments);
    }

    public function test_true_false_requires_unique_a_b_labels_and_non_empty_option_content(): void
    {
        $valid = [
            'question_type' => 'TRUE_FALSE',
            'stem' => 'Pernyataan ini benar.',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'BENAR', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'SALAH', 'is_correct' => false],
            ],
        ];

        $this->invokePrivate('validateQuestion', [$valid, 1]);
        $this->expectException(ValidationException::class);

        $duplicateLabels = $valid;
        $duplicateLabels['options'][1]['option_key'] = 'A';
        $this->invokePrivate('validateQuestion', [$duplicateLabels, 1]);
    }

    public function test_true_false_rejects_empty_option_content(): void
    {
        $invalid = [
            'question_type' => 'TRUE_FALSE',
            'stem' => 'Pernyataan ini benar.',
            'difficulty' => 'MEDIUM',
            'options' => [
                ['option_key' => 'A', 'content' => 'BENAR', 'is_correct' => false],
                ['option_key' => 'B', 'content' => '   ', 'is_correct' => false],
            ],
        ];

        $this->expectException(ValidationException::class);
        $this->invokePrivate('validateQuestion', [$invalid, 1]);
    }

    public function test_duplicate_or_missing_source_sequences_are_normalized_without_overwriting_items(): void
    {
        $rows = [
            ['source_locator' => ['sequence' => 5]],
            ['source_locator' => ['sequence' => 5]],
            ['source_locator' => ['sequence' => 7]],
            ['source_locator' => []],
        ];

        $normalized = $this->invokePrivate('normalizeSourceSequences', [$rows]);
        $sequences = array_column(array_column($normalized, 'source_locator'), 'sequence');

        $this->assertSame([5, 8, 7, 9], $sequences);
        $this->assertCount(count($sequences), array_unique($sequences));
        $this->assertSame(5, $normalized[1]['source_locator']['reported_sequence']);
        $this->assertTrue($normalized[1]['source_review_required']);
        $this->assertNotEmpty($normalized[1]['source_review_reasons']);
    }
}
