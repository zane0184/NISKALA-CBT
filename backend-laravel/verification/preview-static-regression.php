<?php

declare(strict_types=1);

/**
 * Preview regression checks that do not require a database.
 *
 * Run from backend-laravel:
 *   php verification/preview-static-regression.php
 *
 * This does NOT replace authenticated HTTP / MySQL feature tests.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$examId = '11111111-1111-4111-8111-111111111111';
$mediaId = '22222222-2222-4222-8222-222222222222';

$routes = collect(app('router')->getRoutes())->keyBy(static fn ($route) => $route->getName());
$pageRoute = $routes->get('teacher.exams.preview');
$mediaRoute = $routes->get('teacher.exams.media.show');

$assert($pageRoute !== null, 'Halaman Preview tidak terdaftar.');
$assert($mediaRoute !== null, 'Route media Preview tidak terdaftar.');
$assert(
    in_array(App\Http\Middleware\EnsureTeacherPortalAccess::class, $pageRoute->gatherMiddleware(), true),
    'Middleware Portal Guru tidak terpasang pada halaman Preview.'
);
$assert(
    in_array(App\Http\Middleware\EnsureTeacherPortalAccess::class, $mediaRoute->gatherMiddleware(), true),
    'Middleware Portal Guru tidak terpasang pada media Preview.'
);

$mediaUrl = route('teacher.exams.media.show', ['exam' => $examId, 'media' => $mediaId]);
$assert(
    str_contains($mediaUrl, '/guru/exams/' . $examId . '/media/' . $mediaId),
    'URL media tidak terikat pada ID ujian dan media.'
);

$richContent = app(App\Support\RichQuestionContent::class);
$unsafeHtml = '<p>Konten</p><script>alert(1)</script><img data-media-id="' . $mediaId . '" alt="gambar">';
$safeHtml = $richContent->withTeacherImageUrls($unsafeHtml, $examId);
$assert(!str_contains($safeHtml, '<script'), 'Sanitizer membiarkan elemen script.');
$assert(str_contains($safeHtml, $mediaUrl), 'Konten gambar tidak menggunakan route media exam-bound.');

$previewTemplates = [
    dirname(__DIR__) . '/resources/views/teacher/exams/preview.blade.php',
    dirname(__DIR__) . '/resources/views/livewire/teacher/exam-preview.blade.php',
];
foreach ($previewTemplates as $previewTemplate) {
    $previewBlade = file_get_contents($previewTemplate);
    $assert(is_string($previewBlade), 'Template Preview tidak dapat dibaca: ' . $previewTemplate);
    $assert(!preg_match('/@php\s*\(/', $previewBlade), 'Template Preview masih memakai sintaks inline @php(...): ' . $previewTemplate);
    $assert(!preg_match('/(?:is_correct|correct_answer|answer_key|score_weight)/i', $previewBlade), 'Template Preview mengandung field kunci jawaban: ' . $previewTemplate);
}

$tenantId = '33333333-3333-4333-8333-333333333333';
$storagePath = 'private/tenants/' . $tenantId . '/media/preview-regression.png';
$disk = Illuminate\Support\Facades\Storage::disk('local');
$disk->put($storagePath, "\x89PNG\r\n\x1a\nCBT-PREVIEW-REGRESSION");

try {
    $asset = new App\Models\MediaAsset([
        'disk' => 'local',
        'storage_path' => $storagePath,
        'mime_type' => 'image/png',
    ]);
    $asset->setAttribute('tenant_id', $tenantId);

    $controller = app(App\Http\Controllers\Api\V1\MediaController::class);
    $method = new ReflectionMethod($controller, 'streamPrivateTenantMedia');
    $method->setAccessible(true);
    $response = $method->invoke($controller, $asset);
    $response->prepare(Illuminate\Http\Request::create('/', 'GET'));

    $cacheControl = (string) $response->headers->get('Cache-Control');
    $assert(stripos($cacheControl, 'public') === false, 'Respons media privat memiliki directive public.');
    $assert(stripos($cacheControl, 'private') !== false, 'Respons media tidak ditandai private.');
    $assert(stripos($cacheControl, 'no-store') !== false, 'Respons media tidak memiliki no-store.');
    $assert($response->headers->get('X-Content-Type-Options') === 'nosniff', 'Header nosniff tidak tersedia.');

    echo "PASS: route Preview dan middleware Portal Guru\n";
    echo "PASS: route media terikat exam + media\n";
    echo "PASS: sanitizer dan URL gambar snapshot\n";
    echo "PASS: template bebas inline @php dan field kunci jawaban\n";
    echo "PASS: streaming media private, no-store, nosniff (" . $cacheControl . ")\n";
    echo "CATATAN: tidak ada database, policy request, atau HTTP session nyata yang diuji.\n";
} finally {
    $disk->delete($storagePath);
}
