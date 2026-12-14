<?php
$root = dirname(__DIR__);
$component = file_get_contents($root . '/app/Livewire/Admin/QuestionBank.php');
$view = file_get_contents($root . '/resources/views/livewire/admin/question-bank.blade.php');
$checks = [
    'question save does not invoke CP/TP mapping validation during temporary CBT mode' => !str_contains($component, 'QuestionVersionCurriculumMappingService::class)->sync('),
    'saving an unmapped draft does not delete existing curriculum mapping rows' => !str_contains($component, "QuestionVersionCurriculumMapping::query()\n                    ->where('tenant_id', \$tenantId)\n                    ->where('question_version_id', \$version->id)\n                    ->delete();"),
    'new draft cloned from published version preserves CP mapping rows' => str_contains($component, '->curriculumMappings()->where(\'teacher_subject_assignment_id\', $this->selectedAssignmentId)->get()')
        && str_contains($component, '$mappingCopy->question_version_id = $version->id;'),
    'new draft cloned from published version preserves tenant outcome mapping rows' => str_contains($component, '->tenantOutcomeMappings()->where(\'teacher_subject_assignment_id\', $this->selectedAssignmentId)->get()'),
    'new draft cloned from published version preserves structure mapping rows' => str_contains($component, '->structureMappings()->where(\'teacher_subject_assignment_id\', $this->selectedAssignmentId)->get()'),
    'DOCX rich-content review acknowledgement is independent of CP/TP mapping status' => (function () use ($component): bool {
        $start = strpos($component, 'public function acknowledgeImportedRichContentReview');
        $end = $start === false ? false : strpos($component, 'public function publishQuestion', $start);
        $method = $start === false || $end === false ? '' : substr($component, $start, $end - $start);
        return !str_contains($method, 'PENDING_TEACHER')
            && !str_contains($method, 'curriculumMappings()')
            && str_contains($method, 'requires_manual_review');
    })(),
    'question publication does not reject partial or unverified curriculum mappings' => !str_contains($component, 'Pemetaan kurikulum parsial tidak valid')
        && !str_contains($component, 'Pemetaan Panca Cinta, Pembelajaran Mendalam'),
    'question publication still records mapped or unmapped metadata' => str_contains($component, "'status' => \$hasAnyCurriculumMapping ? 'MAPPED' : 'NOT_MAPPED'"),
    'teacher assignment authorization remains in question bank' => str_contains($component, 'authorizeTeacherQuestionAccess($this->selectedSubjectId)'),
    'question save verifies and locks the exact active teacher assignment inside its write transaction' => (function () use ($component): bool {
        $transactionStart = strpos($component, 'DB::transaction(function () use ($tenantId, $user)');
        $writeStart = $transactionStart === false ? false : strpos($component, '$oldAuditValues = null;', $transactionStart);
        $assignmentGuard = $transactionStart === false || $writeStart === false
            ? ''
            : substr($component, $transactionStart, $writeStart - $transactionStart);
        return str_contains($assignmentGuard, "where('teacher_profile_id', \$profile->id)")
            && str_contains($assignmentGuard, 'whereKey($this->selectedAssignmentId)')
            && str_contains($assignmentGuard, "where('subject_id', \$this->selectedSubjectId)")
            && str_contains($assignmentGuard, "->whereHas('semester'")
            && str_contains($assignmentGuard, '->lockForUpdate()');
    })(),
    'question content and answer validation remains in publish flow' => str_contains($component, 'default_points <= 0')
        && str_contains($component, '$correctCount === 1'),
    'UI explains CP/TP mapping is paused and existing mappings are retained' => str_contains($view, 'Pemetaan CP/TP sementara tidak menjadi syarat CBT')
        && str_contains($view, 'mapping lama tetap dipertahankan'),
];
$passed = 0;
foreach ($checks as $label => $ok) {
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $label);
    $passed += $ok ? 1 : 0;
}
printf("RESULT: %d/%d PASS\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
