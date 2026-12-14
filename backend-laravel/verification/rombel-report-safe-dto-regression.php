<?php
/** Source-level regression only; no Laravel, SQL, HTTP, or authorization runtime. */
$root = dirname(__DIR__);
$source = (string) file_get_contents($root . '/app/Http/Controllers/Api/V1/ReportController.php');
$start = strpos($source, 'public function rombelReport');
$end = strpos($source, 'public function subjectReport', $start === false ? 0 : $start);
$method = ($start !== false && $end !== false) ? substr($source, $start, $end - $start) : '';
$checks = [
    'rombel report maps attempts into an explicit DTO' => str_contains($method, '$resultData = collect($results->items())->map('),
    'rombel report does not return raw attempt models' => !str_contains($method, "'results' => \$results->items()"),
    'DTO contains intended attempt identity and status fields' => str_contains($method, "'attempt_number' => \$attempt->attempt_number") && str_contains($method, "'status' => \$attempt->status"),
    'DTO limits participant data to name and roster snapshot' => str_contains($method, "'roster_snapshot' => [") && str_contains($method, "'name' => \$student->name"),
    'DTO limits score data to result values' => str_contains($method, "'percentage' => (float) \$score->percentage") && str_contains($method, "'grading_status' => \$score->grading_status"),
    'DTO excludes device fingerprint and fencing/session internals' => !str_contains($method, 'device_fingerprint') && !str_contains($method, 'fencing_token') && !str_contains($method, 'auth_session_hash'),
    'pagination metadata is preserved' => str_contains($method, "'current_page' => \$results->currentPage()") && str_contains($method, "'total' => \$results->total()"),
    'exam authorization and same-tenant rombel check remain' => str_contains($method, "authorize('viewExamResults', \$exam)") && str_contains($method, '$rombel->tenant_id !== $exam->tenant_id'),
];
$passed = 0;
foreach ($checks as $label => $ok) {
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $label);
    $passed += $ok ? 1 : 0;
}
printf("RESULT: %d/%d PASS\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
