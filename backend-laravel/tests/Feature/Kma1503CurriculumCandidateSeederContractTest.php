<?php

namespace Tests\Feature;

use Tests\TestCase;

class Kma1503CurriculumCandidateSeederContractTest extends TestCase
{
    public function test_kma_1503_templates_are_candidates_not_official_cp_records_and_are_idempotent(): void
    {
        $source = file_get_contents(database_path('seeders/MadrasahIbtidaiyahMasterCpSeeder.php'));

        $this->assertStringContainsString("'KMA-1503-2025'", $source);
        $this->assertStringContainsString("'status' => 'DRAFT'", $source);
        $this->assertStringContainsString("'is_official' => false", $source);
        $this->assertStringContainsString("'is_editable' => true", $source);
        $this->assertStringContainsString("'verification_status' => 'PENDING'", $source);
        $this->assertStringContainsString("'source_checksum' => null", $source);
        $this->assertStringContainsString('firstOrNew([', $source);
        $this->assertStringContainsString('ARTIFACT_CHECKSUM_VERIFIED', $source);
        $this->assertStringContainsString('Do not overwrite a teacher-edited candidate on reseed.', $source);
        $this->assertStringContainsString("['cp_candidate_templates_seeded_at'] ??=", $source);
        $this->assertStringContainsString('cp_candidate_templates_seeded', $source);
    }

    public function test_phase_catalogue_contains_a_b_c_and_separates_plbj_under_mulok(): void
    {
        $source = file_get_contents(database_path('seeders/MadrasahIbtidaiyahMasterCpSeeder.php'));

        foreach (["'A' => [", "'B' => [", "'C' => ["] as $phase) {
            $this->assertStringContainsString($phase, $source);
        }

        $this->assertStringContainsString('\'FASE_\' . $phaseCode . \'_MULOK_PLBJ\'', $source);
        $this->assertStringContainsString("'node_type' => 'LOCAL_CONTENT_CATEGORY'", $source);
        $this->assertStringContainsString("'local_subject_code' => 'PLBJ'", $source);
        $this->assertStringContainsString("'local_content_parent' => 'MUATAN_LOKAL'", $source);
    }

    public function test_resolver_is_scoped_to_the_active_tenant_registration_and_subject(): void
    {
        $source = file_get_contents(app_path('Services/Questions/CurriculumAutoMappingResolver.php'));

        $this->assertStringContainsString('->where(\'tenant_id\', $tenantId)', $source);
        $this->assertStringContainsString('->where(\'tenant_id\', $ownerId)', $source);
        $this->assertStringContainsString('->where(\'multi_curriculum_version_id\', $versionId)', $source);
        $this->assertStringContainsString('->where(\'subject_id\', $subjectId)', $source);
        $this->assertStringContainsString('TenantCurriculumSubjectMapping::query()', $source);
        $this->assertStringContainsString('whereKey($subjectStructureId)', $source);
        $this->assertStringContainsString('whereHas(\'curriculumStructure\'', $source);
    }

    public function test_official_cp_resolution_rejects_orphaned_subject_structure_ids(): void
    {
        $source = file_get_contents(app_path('Services/Questions/CurriculumAutoMappingResolver.php'));

        $this->assertStringContainsString('whereExists(function ($query) use ($subjectStructure, $ownerId, $versionId)', $source);
        $this->assertStringContainsString("->where('cp_subject.node_type', 'SUBJECT')", $source);
        $this->assertStringContainsString("->where('is_official', true)", $source);
        $this->assertStringContainsString("->where('is_editable', false)", $source);
    }

    public function test_docx_import_keeps_unresolved_or_manual_empty_pairs_pending_and_audits_persisted_rows(): void
    {
        $source = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));

        $this->assertStringContainsString('!empty($row[\'mapping_pending_teacher\']) || !empty($row[\'mapping_manual\'])', $source);
        $this->assertStringContainsString('$persistedCpMappingCount = $version->curriculumMappings()->count();', $source);
        $this->assertStringContainsString('$persistedOutcomeMappingCount = $version->tenantOutcomeMappings()->count();', $source);
        $this->assertStringContainsString('\'cp_mapping_count\' => $persistedCpMappingCount', $source);
        $this->assertStringContainsString("'outcome_mapping_count' => \$persistedOutcomeMappingCount", $source);
    }

    public function test_bulk_save_preserves_pending_teacher_until_an_explicit_selection_change(): void
    {
        $source = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));

        $this->assertStringContainsString('$previousMappingStatus === \'PENDING_TEACHER\'', $source);
        $this->assertStringContainsString('&& !$this->curriculumSelectionManuallyChanged', $source);
        $this->assertStringContainsString('($preservePendingMapping ? \'PENDING_TEACHER\' : \'NOT_MAPPED\')', $source);
        $this->assertStringContainsString('DB::transaction(', $source);
    }

    public function test_publication_guard_rejects_pending_teacher_before_status_is_changed(): void
    {
        $source = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $guard = strpos($source, "if (strtoupper((string) data_get(\$mappingMetadata, 'status', '')) === 'PENDING_TEACHER')");
        $publish = strpos($source, "\$lockedQuestion->update(['status' => 'PUBLISHED'])");

        $this->assertNotFalse($guard);
        $this->assertNotFalse($publish);
        $this->assertLessThan($publish, $guard);
        $this->assertStringContainsString('abort(422,', substr($source, $guard - 200, 500));
    }

    public function test_docx_import_mapping_writes_remain_inside_a_database_transaction(): void
    {
        $source = file_get_contents(app_path('Services/Questions/DocxQuestionDraftImporter.php'));

        $this->assertStringContainsString('DB::transaction(', $source);
        $this->assertStringContainsString('QuestionVersionCurriculumMappingService::class', $source);
    }
    public function test_candidate_seeder_cannot_empty_tenant_tp_atp_or_question_outcome_mappings(): void
    {
        $source = file_get_contents(database_path('seeders/MadrasahIbtidaiyahMasterCpSeeder.php'));

        // This master-candidate seeder must never own tenant TP/ATP projections
        // or question-version mappings. Rerunning it therefore cannot clear them.
        foreach ([
            'tenant_learning_outcomes',
            'tenant_learning_outcome_structure_mappings',
            'question_version_tenant_outcome_mappings',
        ] as $protectedTable) {
            $this->assertStringNotContainsString($protectedTable, $source);
        }

        foreach (['truncate(', 'delete(', 'forceDelete(', '->delete(', '->forceDelete('] as $destructiveCall) {
            $this->assertStringNotContainsString($destructiveCall, strtolower($source));
        }

        $this->assertStringContainsString('DB::transaction(', $source);
        $this->assertStringContainsString('firstOrNew([', $source);
    }

}
