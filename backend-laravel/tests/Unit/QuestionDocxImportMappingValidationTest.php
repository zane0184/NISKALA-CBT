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
        $this->assertStringContainsString('PENDING_TEACHER', $view);
        $this->assertStringContainsString('Pemetaan tetap PENDING_TEACHER', $view);
        $this->assertStringNotContainsString('akan disimpan sebagai PENDING_TEACHER, bukan MAPPED', $view);
        $this->assertStringNotContainsString('status pemetaan tetap PENDING_TEACHER sampai provenance diverifikasi', $view);
    }

    public function test_assignment_subject_mapping_takes_precedence_over_stale_snapshot_subject(): void
    {
        $context = file_get_contents(app_path('Services/TeacherPortal/TeacherCurriculumContextService.php'));
        $assignmentMethod = strpos($context, "public function forAssignment");
        $mappingLookup = strpos($context, "TenantCurriculumSubjectMapping::query()", $assignmentMethod);
        $snapshotFallback = strpos($context, "data_get(\$snapshot, 'subject.official_structure_id')", $assignmentMethod);

        $this->assertNotFalse($mappingLookup);
        $this->assertNotFalse($snapshotFallback);
        $this->assertLessThan($snapshotFallback, $mappingLookup);
        $this->assertStringContainsString("->where('tenant_id', (string) \$assignment->tenant_id)", substr($context, $mappingLookup, 1200));
        $this->assertStringContainsString("->where('subject_id', (string) \$assignment->subject_id)", substr($context, $mappingLookup, 1200));
        $this->assertStringContainsString("subjectNodeBelongsToPhase", $context);
    }

    public function test_selected_cp_auto_selects_only_one_scoped_tp_atp_candidate(): void
    {
        $selected = $this->invokePrivate('uniqueOutcomeForCp', [[
            ['id' => 'tp-only', 'parent_cp_id' => 'cp-selected'],
            ['id' => 'tp-other-cp', 'parent_cp_id' => 'cp-other'],
        ], 'cp-selected']);

        $this->assertSame('tp-only', $selected['id']);
    }

    public function test_selected_cp_does_not_auto_select_when_no_tp_atp_candidate_exists(): void
    {
        $selected = $this->invokePrivate('uniqueOutcomeForCp', [[
            ['id' => 'tp-other-cp', 'parent_cp_id' => 'cp-other'],
        ], 'cp-selected']);

        $this->assertNull($selected);
    }

    public function test_selected_cp_does_not_auto_select_when_tp_atp_candidates_are_ambiguous(): void
    {
        $selected = $this->invokePrivate('uniqueOutcomeForCp', [[
            ['id' => 'tp-one', 'parent_cp_id' => 'cp-selected'],
            ['id' => 'atp-two', 'parent_cp_id' => 'cp-selected'],
        ], 'cp-selected']);

        $this->assertNull($selected);
    }

    public function test_auto_select_rejects_outcomes_linked_to_another_parent_cp(): void
    {
        $selected = $this->invokePrivate('uniqueOutcomeForCp', [[
            ['id' => 'tp-foreign-parent', 'parent_cp_id' => 'cp-foreign'],
        ], 'cp-selected']);

        $this->assertNull($selected);
    }

    public function test_local_tp_atp_source_query_keeps_assignment_scope_dimensions(): void
    {
        $resolver = file_get_contents(app_path('Services/Questions/CurriculumAutoMappingResolver.php'));

        foreach ([
            '->where(\'tenant_id\', (string) $assignment->tenant_id)',
            '->where(\'subject_id\', (string) $assignment->subject_id)',
            '->whereIn(\'parent_cp_id\', $allCpIds)',
            '->orWhere(\'teacher_subject_assignment_id\', (string) $assignment->id)',
            '->orWhere(\'tenant_curriculum_registration_id\', $registrationId)',
            '->orWhere(\'multi_curriculum_version_id\', $versionId)',
            '->orWhere(\'curriculum_owner_id\', $ownerId)',
            '->orWhere(\'multi_curriculum_structure_id\', $subjectNode->id)',
        ] as $scopeClause) {
            $this->assertStringContainsString($scopeClause, $resolver);
        }
    }

    public function test_docx_import_marks_valid_complete_pairs_mapped_and_incomplete_pairs_pending(): void
    {
        $importer = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));
        $mappingService = file_get_contents(app_path('Services/TeacherPortal/QuestionVersionCurriculumMappingService.php'));

        $this->assertStringContainsString('$mappingStatus = \'MAPPED\';', $importer);
        $this->assertStringContainsString('$mappingStatus = \'PENDING_TEACHER\';', $importer);
        $this->assertStringContainsString('if (($cpIds === []) !== ($outcomeIds === []))', $mappingService);
        $this->assertStringContainsString('if ($outcomes->count() !== count($outcomeIds))', $mappingService);
    }

    public function test_docx_auto_selects_a_cp_only_when_exactly_one_strict_candidate_exists(): void
    {
        $only = $this->invokePrivate('uniqueOption', [[
            ['id' => 'cp-only'],
        ]]);
        $none = $this->invokePrivate('uniqueOption', [[]]);
        $ambiguous = $this->invokePrivate('uniqueOption', [[
            ['id' => 'cp-one'],
            ['id' => 'cp-two'],
        ]]);

        $this->assertSame('cp-only', $only['id']);
        $this->assertNull($none);
        $this->assertNull($ambiguous);
    }

    public function test_docx_open_mapping_never_keyword_guesses_between_multiple_candidates(): void
    {
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));
        $start = strpos($component, 'private function reapplyCurriculumDefaults(): void');
        $end = strpos($component, 'public function updatedSelectedAssignmentId(): void', $start);
        $method = substr($component, $start, $end - $start);

        $this->assertStringContainsString('$this->uniqueOption($this->curriculumCpOptions)', $method);
        $this->assertStringContainsString('$this->uniqueOutcomeForCp($this->curriculumOutcomeOptions', $method);
        $this->assertStringNotContainsString('resolveValidated(', $method);
        $this->assertStringContainsString("'AUTO_MAPPED'", $method);
        $this->assertStringContainsString("'PENDING_TEACHER'", $method);
        $this->assertStringContainsString("'mapping_pending_teacher'", $method);
        
        $importer = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));
        $this->assertStringNotContainsString('resolveValidated(', $importer);
        $this->assertStringContainsString('!empty($row[\'mapping_pending_teacher\'])', $importer);
        $this->assertStringContainsString("'Kandidat CP atau TP/ATP tidak tersedia secara unik", $importer);
    }

    public function test_tp_atp_candidates_are_read_only_existing_tenant_local_rows(): void
    {
        $resolver = file_get_contents(app_path('Services/Questions/CurriculumAutoMappingResolver.php'));
        $start = strpos($resolver, 'public function draftOptionsForAssignment');
        $end = strpos($resolver, 'public function resolveValidated', $start);
        $method = substr($resolver, $start, $end - $start);

        $this->assertStringContainsString('TenantLearningOutcome::withoutGlobalScopes()', $method);
        $this->assertStringContainsString("->whereNull('deleted_at')", $method);
        $this->assertStringContainsString('->where(\'tenant_id\', (string) $assignment->tenant_id)', $method);
        $this->assertStringContainsString('->whereIn(\'parent_cp_id\', $allCpIds)', $method);
        $this->assertStringContainsString('->orWhereIn(\'parent_tp_id\', $parentTpIds)', $method);
        $this->assertStringContainsString('->whereIn(\'outcome_type\', [\'TP\', \'ATP\'])', $method);
        $this->assertStringNotContainsString('TenantLearningOutcome::create(', $method);
        $this->assertStringNotContainsString('publisher', strtolower($method));
    }

    public function test_internal_tp_catalog_is_read_only_and_contains_696_non_official_candidates(): void
    {
        $path = resource_path('curriculum/catalogs/mi-internal-tp-atp-v0.2.0.json');
        $catalog = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($catalog);
        $this->assertSame('CBT_MI_INTERNAL_TP_ATP_CATALOG', $catalog['catalog_id']);
        $this->assertSame('0.2.0', $catalog['catalog_version']);
        $this->assertFalse($catalog['database_write_performed']);
        $this->assertCount(696, $catalog['items']);
        $this->assertSame('SYSTEM_DRAFT_INTERNAL', $catalog['items'][0]['content_status']);
        $this->assertFalse($catalog['items'][0]['is_official']);
        $this->assertSame('NEEDS_CURATOR_REVIEW', $catalog['items'][0]['verification_status']);
    }

    public function test_catalog_candidates_are_assignment_scoped_and_never_become_validated_outcomes(): void
    {
        $resolver = file_get_contents(app_path('Services/Questions/CurriculumAutoMappingResolver.php'));
        $draftMethodStart = strpos($resolver, 'public function draftOptionsForAssignment');
        $validatedMethodStart = strpos($resolver, 'public function resolveValidated', $draftMethodStart);
        $draftMethod = substr($resolver, $draftMethodStart, $validatedMethodStart - $draftMethodStart);

        foreach ([
            '->whereKey($registrationId)',
            '->where(\'tenant_id\', (string) $assignment->tenant_id)',
            '->where(\'multi_curriculum_version_id\', $versionId)',
            "resource_path('curriculum/catalogs/mi-internal-tp-atp-v0.2.0.json')",
            '\'id\' => \'catalog:\'.$itemId',
            '\'parent_cp_id\' => null',
            '\'origin\' => \'INTERNAL_CATALOG\'',
        ] as $contract) {
            $this->assertStringContainsString($contract, $draftMethod);
        }
        $this->assertStringNotContainsString('TenantLearningOutcome::create(', $draftMethod);
        $this->assertStringNotContainsString('\'catalog:\'.$itemId', substr($resolver, $validatedMethodStart));
    }

    public function test_internal_catalog_candidates_remain_pending_and_invalid_persisted_mappings_fail_closed(): void
    {
        $component = file_get_contents(app_path('Livewire/Teacher/QuestionDocxImport.php'));
        $importer = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));
        $mappingService = file_get_contents(app_path('Services/TeacherPortal/QuestionVersionCurriculumMappingService.php'));

        $this->assertStringContainsString("\$this->questions[\$questionIndex]['mapping_catalog_item_ids'] = \$ids", $component);
        $this->assertStringContainsString("\$this->questions[\$index]['mapping_catalog_item_ids'] = \$validCatalogIds", $component);
        $this->assertStringContainsString("\$questionRow['mapping_catalog_item_ids'] = array_values(\$previewRow['mapping_catalog_item_ids'] ?? [])", $component);
        $this->assertStringContainsString("'mapping_pending_teacher'] = true", $component);
        $this->assertStringContainsString("'mapping_status'] = 'PENDING_TEACHER'", $component);
        $this->assertStringContainsString('throw $exception;', $importer);
        $this->assertStringContainsString('Str::isUuid($mappingId)', $mappingService);
        $this->assertStringContainsString('metadata kelas/fase tidak cocok', $mappingService);
        $this->assertStringNotContainsString('$pendingPublishRows', $importer);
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
