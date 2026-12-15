<?php
$root = dirname(__DIR__);
$detail = file_get_contents($root . '/app/Livewire/Teacher/ResultDetail.php');
$controller = file_get_contents($root . '/app/Http/Controllers/Api/V1/ScoringController.php');
$checks = [
    'Livewire manual grading recalculates through the central score mutation service' => (function () use ($detail): bool {
        $start = strpos($detail, 'public function saveScore');
        $end = $start === false ? false : strpos($detail, 'public function finalize', $start);
        $method = $start === false || $end === false ? '' : substr($detail, $start, $end - $start);
        return str_contains($method, 'scoreAttempt($lockedAttempt, true)');
    })(),
    'API manual grading recalculates through the central score mutation service' => (function () use ($controller): bool {
        $start = strpos($controller, 'public function updateManualScore');
        $end = $start === false ? false : strpos($controller, 'public function finalize', $start);
        $method = $start === false || $end === false ? '' : substr($controller, $start, $end - $start);
        return str_contains($method, 'scoreAttempt($lockedAttempt, true)');
    })(),
    'all successful score recalculations schedule cache invalidation after commit' => (function () use ($root): bool {
        $service = file_get_contents($root . '/app/Services/ScoringService.php');
        $start = strpos($service, 'public function scoreAttempt');
        $end = $start === false ? false : strpos($service, 'protected function evaluateQuestion', $start);
        $method = $start === false || $end === false ? '' : substr($service, $start, $end - $start);
        return str_contains($method, 'DB::afterCommit(')
            && str_contains($method, 'invalidateExamAnalytics(')
            && str_contains($method, 'participant.user');
    })(),
    'student terminal submit invalidates analytics even when scoring is blocked' => (function () use ($root): bool {
        $controller = file_get_contents($root . '/app/Http/Controllers/Api/V1/ExamAttemptController.php');
        $start = strpos($controller, 'public function submit');
        $end = $start === false ? false : strpos($controller, 'public function show', $start);
        $method = $start === false || $end === false ? '' : substr($controller, $start, $end - $start);
        return str_contains($method, 'DB::afterCommit(')
            && str_contains($method, 'invalidateExamAnalytics(')
            && str_contains($method, 'SCORING_BLOCKED');
    })(),
    'analytics invalidation delegates rombel cache invalidation when attempt is supplied' => str_contains(file_get_contents($root . '/app/Services/Analytics/AnalyticsCacheService.php'), 'invalidateRombelCacheForAttempt($exam, $attempt)'),
    'manual grading retains current score pointer and scoring version checks' => str_contains($controller, 'Current score pointer target is invalid; grading is blocked pending integrity review.')
        && str_contains($controller, 'Cannot update historical score version.'),
];
$passed = 0;
foreach ($checks as $label => $ok) {
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $label);
    $passed += $ok ? 1 : 0;
}
printf("RESULT: %d/%d PASS\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
