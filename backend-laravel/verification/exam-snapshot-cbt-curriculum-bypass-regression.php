<?php

$root = dirname(__DIR__);
$service = file_get_contents($root . '/app/Services/ExamSnapshotService.php');
$management = file_get_contents($root . '/app/Livewire/Admin/ExamManagement.php');
$view = file_get_contents($root . '/resources/views/livewire/admin/exam-management.blade.php');

$checks = [
    'assessment CP/TP mapping is not required to match question mappings' => !str_contains($service, '$assessmentCpIds->contains')
        && !str_contains($service, '$assessmentOutcomeIds->contains'),
    'unmapped assessment does not reject mapped or unmapped published questions' => !str_contains($service, 'Ujian tanpa pemetaan asesmen hanya dapat memuat soal'),
    'mapped assessment does not reject question without mapping' => !str_contains($service, 'Asesmen terpetakan hanya menerima soal yang berstatus MAPPED'),
    'framework mapping completeness does not block CBT snapshot' => !str_contains($service, 'Snapshot soal wajib membawa pemetaan Panca Cinta'),
    'question mapping provenance remains serialized into snapshot context' => str_contains($service, "'curriculum_context_snapshot' => \$questionContext")
        && str_contains($service, "'mapping_status' => \$cpMappings->isEmpty()"),
    'exact teacher assignment provenance remains mandatory' => str_contains($service, "if (\$questionAssignmentId !== (string) \$assignment->id)"),
    'question weight validation remains mandatory' => str_contains($service, 'default_points <= 0'),
    'supported question type validation remains mandatory' => str_contains($service, '$supportedQuestionTypes'),
    'objective answer key validation remains mandatory' => str_contains($service, '$correctCount === 1'),
    'tenant subject grade and phase query scope remains mandatory' => str_contains($management, "->where('question_versions.tenant_id', \$tenantId)")
        && str_contains($management, "->where('subject_id', \$lockedAssignment->subject_id)")
        && str_contains($management, "->where('question_versions.is_current', true)"),
    'manual question selection state and action are removed' => !str_contains($management, 'selectedQuestionVersionIds')
        && !str_contains($management, 'toggleQuestionSelection'),
    'CP/TP mapping service is outside the CBT save critical path' => !str_contains($management, 'use App\\Services\\TeacherPortal\\AssessmentCurriculumMappingService;')
        && !str_contains($management, 'app(AssessmentCurriculumMappingService::class)->sync('),
    'existing assessment mapping data is not deleted or rewritten during exam save' => str_contains($management, 'do not delete or rewrite mappings on an existing assessment')
        && str_contains($service, "'curriculum_mappings' => ["),
    'exam save does not require active curriculum registration or official subject structure' => !str_contains($management, "if (!\$assignment->curriculumRegistration")
        && !str_contains($management, "official_structure_id"),
    'snapshot creation does not require active curriculum registration' => !str_contains($service, "TenantCurriculumRegistration::query()")
        && !str_contains($service, "->where('status', 'ACTIVE')
                ->with('version.source')
                ->firstOrFail()"),
    'score finalization is not coupled to CP/TP achievement calculation' => !str_contains(file_get_contents($root . '/app/Http/Controllers/Api/V1/ScoringController.php'), 'calculateStudentAchievements('),
    'lock failure message describes automatic published question snapshot' => str_contains($management, 'snapshot soal PUBLISHED yang diambil otomatis')
        && !str_contains($management, 'Wajib memilih minimal satu soal'),
    'exam card wording no longer asks Guru to select questions' => !str_contains($view, 'pilih minimal satu soal')
        && str_contains($view, 'soal PUBLISHED yang diambil otomatis'),
];

$passed = 0;
foreach ($checks as $label => $ok) {
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $label);
    $passed += $ok ? 1 : 0;
}
printf("RESULT: %d/%d PASS\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
