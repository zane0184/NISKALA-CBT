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
        $this->assertStringContainsString("$metadata['cp_content_imported'] = false", $source);
        $this->assertStringContainsString('ARTIFACT_CHECKSUM_VERIFIED', $source);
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
