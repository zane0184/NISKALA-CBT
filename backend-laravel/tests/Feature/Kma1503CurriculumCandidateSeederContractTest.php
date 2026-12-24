<?php

namespace Tests\\Feature;

use PHPUnit\\Framework\\TestCase;

class Kma1503CurriculumCandidateSeederContractTest extends TestCase
{
    public function test_kma_1503_templates_are_candidates_not_official_cp_records(): void
    {
        $source = file_get_contents(database_path('seeders/MadrasahIbtidaiyahMasterCpSeeder.php'));

        $this->assertStringContainsString("'KMA-1503-2025'", $source);
        $this->assertStringContainsString("'status' => 'DRAFT'", $source);
        $this->assertStringContainsString("'is_official' => false", $source);
        $this->assertStringContainsString("'is_editable' => true", $source);
        $this->assertStringContainsString("'verification_status' => 'PENDING'", $source);
        $this->assertStringContainsString("'source_checksum' => null", $source);
        $this->assertStringContainsString('firstOrNew([', $source);
        $this->assertStringContainsString('cp_candidate_templates_seeded', $source);
        $this->assertStringContainsString("cp_content_imported'] = false", $source);
        $this->assertStringContainsString('ARTIFACT_CHECKSUM_VERIFIED', $source);
     
    public function test_docx_import_audit_counts_are_taken_from_persisted_mapping_relations(): void
    {
        $source = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));

        $this->assertStringContainsString('$persistedCpMappingCount = $version->curriculumMappings()->count();', $source);
        $this->assertStringContainsString('$persistedOutcomeMappingCount = $version->tenantOutcomeMappings()->count();', $source);
        $this->assertStringContainsString("'cp_mapping_count' => $persistedCpMappingCount", $source);
        $this->assertStringContainsString("'outcome_mapping_count' => $persistedOutcomeMappingCount", $source);
        $this->assertStringContainsString("!empty($row['mapping_pending_teacher']) || !empty($row['mapping_manual'])", $source);
    }

    public function test_bulk_save_preserves_pending_teacher_until_explicit_mapping_change(): void
    {
        $source = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));

        $this->assertStringContainsString("$previousMappingStatus === 'PENDING_TEACHER'", $source);
        $this->assertStringContainsString("&& !$this->curriculumSelectionManuallyChanged", $source);
        $this->assertStringContainsString("($preservePendingMapping ? 'PENDING_TEACHER' : 'NOT_MAPPED')", $source);
    }

    public function test_question_publication_rejects_pending_teacher_mapping_before_publishing(): void
    {
        $source = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $guard = strpos($source, "=== 'PENDING_TEACHER'");
        $publish = strpos($source, "$lockedQuestion->update(['status' => 'PUBLISHED'])");

        $this->assertNotFalse($guard);
        $this->assertNotFalse($publish);
        $this->assertLessThan($publish, $guard);
        $this->assertStringContainsString('abort(422,', substr($source, $guard - 200, 500));
    }

    public function test_bulk_save_and_docx_import_keep_mapping_writes_inside_database_transactions(): void
    {
        $importer = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));
        $bank = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));

        $this->assertStringContainsString('DB::transaction(', $importer);
        $this->assertStringContainsString('DB::transaction(', $bank);
        $this->assertStringContainsString('QuestionVersionCurriculumMappingService::class', $bank);
    }
}

    public function test_phase_catalogue_contains_a_b_c_and_separates_plbj_under_mulok(): void
    {
        $source = file_get_contents(database_path('seeders/MadrasahIbtidaiyahMasterCpSeeder.php'));

        foreach (['A', 'B', 'C'] as $phase) {
            $this->assertStringContainsString("'{$phase}' => [", $source);
        }

        $this->assertStringContainsString("'FASE_' . $phaseCode . '_MULOK_PLBJ'", $source);
        $this->assertStringContainsString("'node_type' => 'LOCAL_CONTENT_CATEGORY'", $source);
        $this->assertStringContainsString("'local_subject_code' => 'PLBJ'", $source);
        $this->assertStringContainsString("'local_content_parent' => 'MUATAN_LOKAL'", $source);
    }

    public function test_verified_cp_query_is_bound_to_a_real_subject_node_in_the_registered_owner_and_version(): void
    {
        $source = file_get_contents(app_path('Services/Questions/CurriculumAutoMappingResolver.php'));

        $this->assertStringContainsString('whereExists(function ($query) use ($subjectStructure, $ownerId, $versionId)', $source);
        $this->assertStringContainsString("->where('tenant_id', $ownerId)", $source);
        $this->assertStringContainsString("->where('multi_curriculum_version_id', $versionId)", $source);
        $this->assertStringContainsString("->where('node_type', 'SUBJECT')", $source);
        $this->assertStringContainsString("->where('is_official', true)", $source);
        $this->assertStringContainsString("->where('is_editable', false)", $source);
    }
}
