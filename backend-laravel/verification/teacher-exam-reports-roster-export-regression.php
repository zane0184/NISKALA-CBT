<?php
/**
 * Source-level regression checks for teacher exam report navigation,
 * immutable participant roster snapshots, and Excel grade normalization.
 * Run: php verification/teacher-exam-reports-roster-export-regression.php
 * This does not execute Laravel, SQL, or browser workflows.
 */
$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);

$examCard = $read('resources/views/livewire/admin/exam-management.blade.php');
$resultList = $read('resources/views/livewire/teacher/result-list.blade.php');
$examCard = $read('resources/views/livewire/admin/exam-management.blade.php');
$resultDetail = $read('resources/views/livewire/teacher/result-detail.blade.php');
$roster = $read('app/Services/TeacherPortal/ExamRosterService.php');
$export = $read('app/Exports/ExamResultsExport.php');

$checks = [
    'exam card result route uses the teacher portal route name' => str_contains($examCard, "route('teacher.exams.results'"),
    'exam card analytics route uses the teacher portal route name' => str_contains($examCard, "route('teacher.exams.analytics'"),
    'exam card PDF route uses the teacher portal route name' => str_contains($examCard, "route('teacher.exams.export.pdf'"),
    'exam card Excel route uses the teacher portal route name' => str_contains($examCard, "route('teacher.exams.export.excel'"),
    'result list analytics route uses the teacher portal route name' => str_contains($resultList, "route('teacher.exams.analytics'"),
    'result list PDF and Excel use teacher portal route names' => str_contains($resultList, "route('teacher.exams.export.pdf'") && str_contains($resultList, "route('teacher.exams.export.excel'"),
    'result detail back link uses teacher portal route name' => str_contains($resultDetail, "route('teacher.exams.results'"),
    'student PDF export uses teacher portal route name' => str_contains($resultDetail, "route('teacher.students.export.pdf'"),
    'roster synchronization derives data from immutable exam assignment snapshot' => str_contains($roster, 'data_get($exam->assessment_context_snapshot,') && str_contains($roster, "'source' => 'EXAM_ASSIGNMENT_SNAPSHOT'"),
    'new participants are created with roster snapshot' => str_contains($roster, '$participant->roster_snapshot = $rosterSnapshot'),
    'existing draft participants with missing roster snapshot are backfilled' => str_contains($roster, 'if (!$existingRombelId)') && str_contains($roster, '$participant->save();'),
    'conflicting non-empty roster snapshots fail closed' => str_contains($roster, 'Snapshot rombel peserta tidak sesuai'),
    'legacy result rows fall back to the immutable exam assignment rombel' => str_contains($resultList, 'data_get($attempt->participant?->roster_snapshot,') && str_contains($resultList, 'data_get($exam->assessment_context_snapshot,'),
    'exam card displays the assignment rombel next to participant count' => str_contains($examCard, 'Kelas/Rombel:'),
    'Excel export exposes a clearly named grade on a 100-point scale' => str_contains($export, "'Nilai (Skala 100)'"),
    'Excel export calculates grade from current raw score divided by max score' => str_contains($export, '($rawScore / $maxScore) * 100'),
    'Excel export avoids relying on a potentially stale stored percentage field' => !str_contains($export, '$attempt->score->percentage'),
];

$passed = 0;
foreach ($checks as $label => $ok) {
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $label);
    $passed += $ok ? 1 : 0;
}
printf("RESULT: %d/%d PASS\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
