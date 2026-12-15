<?php
$root = dirname(__DIR__);
$component = file_get_contents($root . '/resources/views/components/questions/docx-render-blocks.blade.php');
$bank = file_get_contents($root . '/resources/views/livewire/admin/question-bank.blade.php');
$preview = file_get_contents($root . '/resources/views/teacher/exams/preview.blade.php');
$student = file_get_contents($root . '/resources/views/student/exams/show.blade.php');
$api = file_get_contents($root . '/app/Http/Controllers/Api/V1/ExamAttemptController.php');
$checks = [
    'shared component renders ordered paragraph blocks' => str_contains($component, "\$blocks as \$block") && str_contains($component, "\$block['runs']"),
    'shared component escapes text through Blade interpolation' => str_contains($component, "{{ (string) (\$run['text'] ?? '') }}"),
    'shared component validates media UUID before route generation' => str_contains($component, "preg_match('/^[0-9a-f-]{36}$/', \$mediaId)"),
    'shared component supports explicit RTL/LTR paragraph direction' => str_contains($component, "in_array(\$block['dir'] ?? 'auto', ['ltr', 'rtl'], true)"),
    'question bank stem consumes DOCX inline blocks' => str_contains($bank, "rich_content.inline_content_blocks"),
    'question bank options consume option inline blocks' => str_contains($bank, "data_get(\$opt->metadata, 'inline_content_blocks', [])"),
    'question bank uses private teacher media route' => str_contains($bank, 'media-route="teacher.questions.media.show"'),
    'teacher preview stem consumes snapshot inline blocks' => str_contains($preview, "data_get(\$snapshot->metadata, 'rich_content.inline_content_blocks', [])"),
    'teacher preview options consume snapshot option inline blocks' => str_contains($preview, "data_get(\$option, 'metadata.inline_content_blocks', [])"),
    'teacher preview uses exam-scoped private media route' => str_contains($preview, "media-route=\"teacher.exams.media.show\""),
    'student stem consumes safe render blocks' => str_contains($student, "metadata.rich_content?.render_blocks"),
    'student options consume safe render blocks' => str_contains($student, "option?.metadata?.render_blocks"),
    'student API generates safe render blocks for stem and options' => substr_count($api, 'DocxInlineContentRenderer::class') >= 2,
];
$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ' ' . $label . PHP_EOL;
    if (!$passed) $failed++;
}
echo count($checks) . ' checks, ' . $failed . ' failures' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
