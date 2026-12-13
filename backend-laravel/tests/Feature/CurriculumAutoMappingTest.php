<?php

namespace Tests\Feature;

use App\Livewire\Admin\QuestionBank;
use App\Models\TeacherSubjectAssignment;
use App\Services\Questions\CurriculumAutoMappingResolver;
use PHPUnit\Framework\TestCase;

class CurriculumAutoMappingTest extends TestCase
{
    public function test_keyword_matching_is_case_insensitive_and_prefers_relevant_curriculum_terms(): void
    {
        $resolver = new CurriculumAutoMappingResolver();

        $relevant = $resolver->keywordScore(
            'Siswa mengukur luas persegi panjang menggunakan satuan persegi',
            'Mengukur Luas Persegi Panjang'
        );
        $unrelated = $resolver->keywordScore(
            'Siswa mengukur luas persegi panjang menggunakan satuan persegi',
            'Mengenal perubahan wujud benda'
        );

        $this->assertGreaterThan(0, $relevant);
        $this->assertGreaterThan($unrelated, $relevant);
        $this->assertSame(
            $resolver->keywordScore('AIR DAN TANAH', 'air dan tanah'),
            $resolver->keywordScore('air dan tanah', 'AIR DAN TANAH')
        );
    }

    public function test_resolver_falls_back_to_not_mapped_when_assignment_has_no_official_registry(): void
    {
        $assignment = new TeacherSubjectAssignment();
        $assignment->subject_id = 'subject-without-registry';

        $this->assertSame(
            ['cp_ids' => [], 'outcome_ids' => []],
            (new CurriculumAutoMappingResolver())->resolve($assignment, 'Materi pecahan')
        );
    }

    public function test_manual_cp_and_outcome_choices_are_not_replaced_by_auto_mapping(): void
    {
        $assignment = new TeacherSubjectAssignment();
        $resolver = new CurriculumAutoMappingResolver();

        $this->assertSame(
            ['cp_ids' => ['manual-cp'], 'outcome_ids' => ['manual-tp']],
            $resolver->resolveUnlessManuallySelected(
                $assignment,
                'teks soal yang berbeda',
                ['manual-cp'],
                ['manual-tp']
            )
        );
    }

    public function test_livewire_question_bank_records_manual_curriculum_dropdown_changes(): void
    {
        $component = new QuestionBank();

        $component->updatedSelectedCpIds(['teacher-selected-cp']);
        $this->assertTrue($component->curriculumSelectionManuallyChanged);

        $component->curriculumSelectionManuallyChanged = false;
        $component->updatedSelectedOutcomeIds(['teacher-selected-tp']);
        $this->assertTrue($component->curriculumSelectionManuallyChanged);
    }

    public function test_docx_default_resolution_keeps_not_mapped_fallback_when_master_data_is_unavailable(): void
    {
        $assignment = new TeacherSubjectAssignment();
        $resolved = (new CurriculumAutoMappingResolver())->resolveUnlessManuallySelected(
            $assignment,
            'Soal hasil impor DOCX tentang pecahan',
            [],
            []
        );

        $this->assertSame([], $resolved['cp_ids']);
        $this->assertSame([], $resolved['outcome_ids']);
    }
}
