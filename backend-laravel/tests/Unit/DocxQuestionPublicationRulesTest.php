<?php

namespace Tests\Unit;

use App\Services\Questions\DocxQuestionPublicationRules;
use Tests\TestCase;

class DocxQuestionPublicationRulesTest extends TestCase
{
    public function test_blocked_docx_media_cannot_be_cleared_by_manual_review(): void
    {
        $reason = app(DocxQuestionPublicationRules::class)->blockedContentReason([
            'requires_manual_review' => false,
            'blocked_features' => ['IMAGE_OR_DIAGRAM'],
        ]);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('belum berhasil dipulihkan secara aman', $reason);
        $this->assertStringContainsString('IMAGE_OR_DIAGRAM', $reason);
    }

    public function test_invalid_blocked_feature_metadata_fails_closed(): void
    {
        $reason = app(DocxQuestionPublicationRules::class)->blockedContentReason([
            'blocked_features' => 'IMAGE_OR_DIAGRAM',
        ]);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('metadata fitur DOCX yang diblokir tidak valid', $reason);
    }

    public function test_publication_rules_reject_blocked_features_even_when_review_flag_is_false(): void
    {
        $question = [
            'question_type' => 'MULTIPLE_CHOICE',
            'default_points' => 100,
            'answer_key_confirmed' => true,
            'source_review_required' => false,
            'blocked_features' => ['IMAGE_OR_DIAGRAM'],
            'options' => [
                ['option_key' => 'A', 'content' => 'Jawaban benar', 'is_correct' => true],
                ['option_key' => 'B', 'content' => 'Jawaban salah', 'is_correct' => false],
            ],
        ];

        $errors = app(DocxQuestionPublicationRules::class)->validateForPublication([$question], false);

        $this->assertArrayHasKey(0, $errors);
        $this->assertStringContainsString('belum berhasil dipulihkan secara aman', $errors[0]);
    }

    public function test_publication_rules_allow_empty_blocked_feature_list(): void
    {
        $this->assertNull(app(DocxQuestionPublicationRules::class)->blockedContentReason([
            'blocked_features' => [],
        ]));
    }
}
