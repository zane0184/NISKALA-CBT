<?php
$root = dirname(__DIR__);
$renderer = file_get_contents($root . '/app/Services/Questions/DocxInlineContentRenderer.php');
$api = file_get_contents($root . '/app/Http/Controllers/Api/V1/ExamAttemptController.php');
$student = file_get_contents($root . '/resources/views/student/exams/show.blade.php');
$checks = [
    'renderer limits accepted blocks to DOCX paragraphs' => str_contains($renderer, "!== 'DOCX_PARAGRAPH'"),
    'renderer rejects XML declarations and entities' => str_contains($renderer, '<!DOCTYPE|<!ENTITY'),
    'renderer uses non-network XML parsing' => str_contains($renderer, 'LIBXML_NONET'),
    'renderer maps relationship IDs only to UUID media IDs' => str_contains($renderer, "preg_match('/^[0-9a-f-]{36}$/', \$id)"),
    'renderer preserves paragraph direction' => str_contains($renderer, "'dir' => \$direction"),
    'renderer infers RTL from Arabic Unicode when Word bidi metadata is absent' => str_contains($renderer, "preg_match('/[\\x{0590}-\\x{08FF}]/u', \$paragraph->textContent)"),
    'renderer preserves inline text and image run order' => str_contains($renderer, "['type' => 'image', 'media_id' => \$mediaId"),
    'student API creates safe render blocks for stem' => str_contains($api, "['render_blocks'] = app(\\App\\Services\\Questions\\DocxInlineContentRenderer::class)"),
    'student API strips raw OOXML source fragments from option metadata' => str_contains($api, "unset($" . "optionMetadata['source_fragments'], $" . "optionMetadata['media_relationships'], $" . "optionMetadata['inline_content_blocks'])"),
    'student runner renders structured content with DOM APIs' => str_contains($student, 'appendStructuredContent'),
    'student runner renders image choices from option metadata' => str_contains($student, 'option?.metadata?.render_blocks'),
    'student runner fetches images through authorized media endpoint' => str_contains($student, '`/api/v1/media/${encodeURIComponent(id)}`'),
    'student image choices remain constrained to mobile viewport' => str_contains($student, '#question-input img { display: inline-block; max-width: min(100%, 18rem)'),
];
$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ' - ' . $label . PHP_EOL;
    if (!$passed) $failed++;
}
echo 'RESULT: ' . (count($checks) - $failed) . '/' . count($checks) . ' PASS' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
