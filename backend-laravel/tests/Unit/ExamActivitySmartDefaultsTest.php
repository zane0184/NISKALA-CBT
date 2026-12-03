<?php

namespace Tests\\Unit;

use App\\Livewire\\Admin\\ExamManagement;
use PHPUnit\\Framework\\TestCase;

class ExamActivitySmartDefaultsTest extends TestCase
{
    public function test_standard_activity_options_have_assessment_purposes(): void
    {
        $activities = [
            'Asesmen Harian / Sumatif Lingkup Materi',
            'Asesmen Sumatif Tengah Semester / ASTS',
            'Asesmen Sumatif Akhir Semester / ASAS',
            'Asesmen Sumatif Akhir Tahun / ASAT',
            'Asesmen Madrasah / AM',
            'Simulasi TKA',
            'Uji Coba TKA',
        ];

        foreach ($activities as $activity) {
            self::assertNotEmpty(ExamManagement::activityPurposeFor($activity), $activity);
        }

        self::assertNull(ExamManagement::activityPurposeFor('Kegiatan khusus'));
    }

    public function test_tka_options_are_limited_to_grade_five_and_six(): void
    {
        self::assertTrue(ExamManagement::isTkaEligibleGradeName('Kelas 5'));
        self::assertTrue(ExamManagement::isTkaEligibleGradeName('Kelas 6'));
        self::assertTrue(ExamManagement::isTkaEligibleGradeName('5'));
        self::assertTrue(ExamManagement::isTkaEligibleGradeName('VI'));
        self::assertFalse(ExamManagement::isTkaEligibleGradeName('Kelas 4'));
        self::assertFalse(ExamManagement::isTkaEligibleGradeName('Kelas 3'));
        self::assertFalse(ExamManagement::isTkaEligibleGradeName(null));
    }

    public function test_activity_selection_autofills_purpose_without_overwriting_manual_text(): void
    {
        $component = new ExamManagement();
        $component->assessmentPurpose = '';
        $component->updatedSelectedActivityPreset('Asesmen Sumatif Akhir Semester / ASAS');

        $expected = ExamManagement::activityPurposeFor('Asesmen Sumatif Akhir Semester / ASAS');
        self::assertSame($expected, $component->assessmentPurpose);

        $component->assessmentPurpose = 'Tujuan khusus yang ditulis guru.';
        $component->updatedSelectedActivityPreset('Asesmen Sumatif Akhir Tahun / ASAT');

        self::assertSame('Tujuan khusus yang ditulis guru.', $component->assessmentPurpose);
    }

    public function test_manual_activity_name_is_copied_to_activity_value(): void
    {
        $component = new ExamManagement();
        $component->selectedActivityPreset = '__MANUAL__';
        $component->updatedManualActivityName('Pemetaan Literasi Madrasah');

        self::assertSame('Pemetaan Literasi Madrasah', $component->activityName);
    }
}
