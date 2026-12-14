<?php

$root = dirname(__DIR__);
$components = [
    'app/Livewire/Teacher/ResultList.php',
    'app/Livewire/Teacher/ResultDetail.php',
    'app/Livewire/Teacher/AnalyticsDashboard.php',
    'app/Livewire/Teacher/ItemAnalysis.php',
];
$routesPath = $root . '/routes/web.php';
$routes = file_get_contents($routesPath);
$layoutPath = $root . '/resources/views/layouts/teacher.blade.php';
$layoutExists = is_file($layoutPath);
$defaultLayoutExists = is_file($root . '/resources/views/components/layouts/app.blade.php');
$failures = [];

foreach ($components as $relative) {
    $source = file_get_contents($root . '/' . $relative);
    if (!is_string($source) || !preg_match("/->layout\\(['\"]layouts\\.teacher['\"]\\)/", $source)) {
        $failures[] = $relative . ' does not explicitly select layouts.teacher';
    }
}

if (!$layoutExists) {
    $failures[] = 'resources/views/layouts/teacher.blade.php is missing';
}

$requiredRoutes = [
    "Route::get('/exams/{exam}/results', ResultList::class)",
    "Route::get('/exams/{exam}/results/{attempt}', ResultDetail::class)",
    "Route::get('/exams/{exam}/analytics', \\App\\Livewire\\Teacher\\AnalyticsDashboard::class)",
    "Route::get('/exams/{exam}/analytics/items', \\App\\Livewire\\Teacher\\ItemAnalysis::class)",
];

foreach ($requiredRoutes as $route) {
    $position = strpos($routes, $route);
    if ($position === false) {
        $failures[] = 'Route definition missing: ' . $route;
        continue;
    }
    $segment = substr($routes, $position, 260);
    if (!str_contains($segment, 'EnsureTeacherPortalAccess::class')) {
        $failures[] = 'Teacher portal middleware missing on route: ' . $route;
    }
}

echo 'Teacher layout exists: ' . ($layoutExists ? 'PASS' : 'FAIL') . PHP_EOL;
echo 'Default components.layouts.app exists: ' . ($defaultLayoutExists ? 'YES' : 'NO (not used by patched pages)') . PHP_EOL;
echo 'Explicit layouts.teacher on 4 full-page components: ' . (count($failures) === 0 ? 'PASS' : 'CHECK') . PHP_EOL;
echo 'Teacher middleware on 4 report/analytics routes: ' . (count($failures) === 0 ? 'PASS' : 'CHECK') . PHP_EOL;

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}" . PHP_EOL);
    }
    exit(1);
}

echo 'RESULT: 8/8 configuration assertions PASS' . PHP_EOL;
