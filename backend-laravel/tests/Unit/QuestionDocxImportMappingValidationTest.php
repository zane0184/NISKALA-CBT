<?php

namespace Tests\Unit;

use App\Livewire\Teacher\QuestionDocxImport;
use Illuminate\Support\Facades\Validator;
use ReflectionMethod;
use Tests\TestCase;

class QuestionDocxImportMappingValidationTest extends TestCase
{
    private function invokePrivate(string $method, array $arguments = []): mixed
    {
        $component = new QuestionDocxImport();
        $reflection = new ReflectionMethod($component, $method);

        return $reflection->invokeArgs($component, $arguments);
    }

    private function mappingRules(): array
    {
        return $this->invokePrivate('questionMappingValidationRules');
    }

    public function test_five_questions_may_share_the_same_cp_and_tp_ids(): void
    {
        $sharedCp = '11111111-1111-4111-8111-111111111111';
        $sharedTp = '22222222-2222-4222-8222-222222222222';
        $questions = [];

        for ($index = 0; $index < 5; $index++) {
            $questions[] = [
                'mapping_cp_ids' => [$sharedCp],
                'mapping_outcome_ids' => [$sharedTp],
            ];
        }

        $validator = Validator::make(['questions' => $questions], $this->mappingRules());

        $this->assertTrue($validator->passes(), json_encode($validator->errors()->toArray()));
    }

    public function test_duplicate_ids_inside_one_question_are_rejected(): void
    {
        $duplicate = '22222222-2222-4222-8222-222222222222';
        $validator = Validator::make([
            'questions' => [[
                'mapping_cp_ids' => [],
                'mapping_outcome_ids' => [$duplicate, $duplicate],
            ]],
        ], $this->mappingRules());

        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('questions.0.mapping_outcome_ids', $validator->errors()->toArray());
    }

    public function test_unmapped_questions_are_valid_and_invalid_uuid_is_still_rejected(): void
    {
        $unmapped = Validator::make([
            'questions' => [
                ['mapping_cp_ids' => [], 'mapping_outcome_ids' => []],
                ['mapping_cp_ids' => [], 'mapping_outcome_ids' => []],
            ],
        ], $this->mappingRules());
        $this->assertTrue($unmapped->passes(), json_encode($unmapped->errors()->toArray()));

        $invalidUuid = Validator::make([
            'questions' => [[
                'mapping_cp_ids' => ['not-a-uuid'],
                'mapping_outcome_ids' => [],
            ]],
        ], $this->mappingRules());
        $this->assertFalse($invalidUuid->passes());
        $this->assertArrayHasKey('questions.0.mapping_cp_ids.0', $invalidUuid->errors()->toArray());
    }


    public function test_docx_local_curriculum_copy_matches_mapped_and_pending_teacher_save_semantics(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));

        $this->assertStringContainsString('CP lokal madrasah (di luar registry terverifikasi)', $view);
        $this->assertStringContainsString('TP/ATP lokal madrasah (di luar registry terverifikasi)', $view);
        $this->assertStringContainsString('dapat disimpan sebagai MAPPED', $view);
        $this->assertStringContainsString('statusnya PENDING_TEACHER', $view);
        $this->assertStringNotContainsString('akan disimpan sebagai PENDING_TEACHER, bukan MAPPED', $view);
        $this->assertStringNotContainsString('status pemetaan tetap PENDING_TEACHER sampai provenance diverifikasi', $view);
    }

    public function test_resolver_mapping_ids_drop_empty_values_and_duplicates(): void
    {
        $normalized = $this->invokePrivate('normalizeMappingIds', [[
            '11111111-1111-4111-8111-111111111111',
            null,
            '',
            '  ',
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
        ]]);

        $this->assertSame([
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
        ], $normalized);
    }
}
