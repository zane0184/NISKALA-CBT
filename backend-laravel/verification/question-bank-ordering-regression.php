<?php
$root = dirname(__DIR__);
$component = file_get_contents($root . '/app/Livewire/Admin/QuestionBank.php');
$view = file_get_contents($root . '/resources/views/livewire/admin/question-bank.blade.php');
$checks = [
    str_contains($component, 'question_docx_import_batches batches'),
    str_contains($component, 'batches.teacher_subject_assignment_id'),
    str_contains($component, 'questions.created_at) ASC'),
    str_contains($component, "$.source_file_sha256"),
    str_contains($component, "$.source_locator.sequence"),
    str_contains($component, "$.source_question_number"),
    !str_contains($component, "->latest()->paginate(12)"),
    str_contains($view, '@forelse($questions as $questionIndex => $q)'),
    str_contains($view, 'Soal {{ (int) $questions->firstItem() + $questionIndex }}'),
    str_contains($view, "metadata['source_question_number']"),
    str_contains($view, 'Nomor pada dokumen sumber:'),
];
foreach ($checks as $i => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . ' check ' . ($i + 1) . PHP_EOL;
}
if (in_array(false, $checks, true)) exit(1);
echo 'RESULT: ' . count($checks) . '/' . count($checks) . ' PASS' . PHP_EOL;
