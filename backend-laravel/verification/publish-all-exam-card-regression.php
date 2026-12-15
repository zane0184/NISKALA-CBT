<?php
/**
 * Source-level regression guard for DOCX bulk publication and Exam card actions.
 * Run: php verification/publish-all-exam-card-regression.php
 * This does not execute Laravel, SQL, Livewire, or browser interactions.
 */
$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$importComponent = $read('app/Livewire/Teacher/QuestionDocxImport.php');
$importService = $read('app/Services/Questions/DocxQuestionDraftImporter.php');
$publicationRules = $read('app/Services/Questions/DocxQuestionPublicationRules.php');
$questionBank = $read('app/Livewire/Admin/QuestionBank.php');
$examManagement = $read('app/Livewire/Admin/ExamManagement.php');
$examCard = $read('resources/views/livewire/admin/exam-management.blade.php');
$importView = $read('resources/views/livewire/teacher/question-docx-import.blade.php');
$questionBankView = $read('resources/views/livewire/admin/question-bank.blade.php');
$snapshotService = $read('app/Services/ExamSnapshotService.php');
$attemptController = $read('app/Http/Controllers/Api/V1/ExamAttemptController.php');
$previewController = $read('app/Http/Controllers/Teacher/ExamPreviewController.php');
$webRoutes = $read('routes/web.php');
require_once $root . '/app/Services/Questions/DocxQuestionPublicationRules.php';
$publicationRulesRuntime = new \App\Services\Questions\DocxQuestionPublicationRules();
$runtimeWeights = $publicationRulesRuntime->distributeDefaultPoints(7);
$runtimeWeightTotal = array_sum($runtimeWeights);
$validPublishRow = [[
    'question_type' => 'MULTIPLE_CHOICE',
    'default_points' => 100,
    'answer_key_confirmed' => true,
    'options' => [
        ['option_key' => 'A', 'content' => 'A', 'is_correct' => true],
        ['option_key' => 'B', 'content' => 'B', 'is_correct' => false],
    ],
]];
$unconfirmedPublishRow = $validPublishRow;
$unconfirmedPublishRow[0]['answer_key_confirmed'] = false;

$mixedPartitionExists = method_exists($publicationRulesRuntime, 'partitionByDisposition');
$defaultDispositionPartition = $mixedPartitionExists
    ? $publicationRulesRuntime->partitionByDisposition([['source_number' => 1]])
    : ['publish' => [], 'draft' => [], 'skip' => []];
$mixedPartition = $mixedPartitionExists
    ? $publicationRulesRuntime->partitionByDisposition(array_merge(
        array_fill(0, 39, ['import_action' => 'PUBLISH', 'source_number' => 1]),
        [['import_action' => 'DRAFT', 'source_number' => 40]],
        [['import_action' => 'SKIP', 'source_number' => 41]]
    ))
    : ['publish' => [], 'draft' => [], 'skip' => []];
$mixedBatchWeights = $publicationRulesRuntime->distributeDefaultPoints(40);
$mixedPublishRows = array_map(
    static fn (float $weight): array => [
        'import_action' => 'PUBLISH',
        'question_type' => 'MULTIPLE_CHOICE',
        'default_points' => $weight,
        'answer_key_confirmed' => true,
        'options' => [
            ['option_key' => 'A', 'content' => 'A', 'is_correct' => true],
            ['option_key' => 'B', 'content' => 'B', 'is_correct' => false],
        ],
    ],
    array_slice($mixedBatchWeights, 0, 39)
);
$mixedRowsForWeightCheck = array_merge(
    $mixedPublishRows,
    [['import_action' => 'DRAFT', 'question_type' => 'MULTIPLE_CHOICE', 'default_points' => $mixedBatchWeights[39], 'answer_key_confirmed' => false]]
);
$mixedWeightPartition = $mixedPartitionExists
    ? $publicationRulesRuntime->partitionByDisposition($mixedRowsForWeightCheck)
    : ['publish' => [], 'draft' => [], 'skip' => []];
$publishSubsetWithoutBatchWeightValid = $mixedPartitionExists
    && $publicationRulesRuntime->validateForPublication($mixedWeightPartition['publish'], false) === [];
$totalMixedBatchWeightValid = method_exists($publicationRulesRuntime, 'validateTotalWeight')
    && $publicationRulesRuntime->validateTotalWeight($mixedRowsForWeightCheck) === [];

$invalidDispositionRejected = false;
if ($mixedPartitionExists) {
    try {
        $publicationRulesRuntime->partitionByDisposition([['import_action' => 'DELETE']]);
    } catch (\InvalidArgumentException) {
        $invalidDispositionRejected = true;
    }
}

$checks = [
    'per-question disposition is restricted to publish, draft, or skip' => str_contains($importComponent, "'questions.*.import_action' => ['required', 'in:PUBLISH,DRAFT,SKIP']"),
    'PUBLISH validates only the publish subset before persistence' => str_contains($importComponent, 'validateForPublication($questionsForPublication, false)'),
    'section change rebalances weights only for the selected section' => str_contains($importComponent, '$this->requiresSectionSplit && $this->selectedSection !== null') && str_contains($importComponent, '($question[\'source_section\'] ?? null) === $this->selectedSection'),
    'publication validation displays all detected errors in one response' => str_contains($importComponent, 'implode(\' \', $messages)'),
    'bulk publish reuses canonical per-question authorization and validation' => str_contains($importService, '$publisher->publishQuestion($questionId, false)'),
    'mixed import and selective publication share one outer transaction' => str_contains($importService, 'return DB::transaction(function ()') && str_contains($importService, '$publishSourceSequences'),
    'all-or-nothing behavior remains enforced by outer import transaction' => str_contains($importService, 'return DB::transaction(function ()') && str_contains($importService, 'catch (\\Throwable $exception)'),
    'publication requires positive weight' => str_contains($questionBank, 'default_points <= 0'),
    'publication validates answer key for objective question types' => str_contains($questionBank, '$correctCount === 1'),
    'batch publication enforces total weight of 100 points' => str_contains($publicationRules, 'abs($totalPoints - 100.0) > 0.009'),
    'default weight distribution totals 100 in live PHP rule execution' => abs($runtimeWeightTotal - 100.0) < 0.009,
    'valid answer key plus explicit teacher confirmation passes publication rules' => $publicationRulesRuntime->validateForPublication($validPublishRow) === [],
    'auto-detected key without explicit confirmation is rejected' => isset($publicationRulesRuntime->validateForPublication($unconfirmedPublishRow)[0]),
    'per-question disposition partitions 39 publish, 1 draft, and 1 skip' => $mixedPartitionExists && count($mixedPartition['publish']) === 39 && count($mixedPartition['draft']) === 1 && count($mixedPartition['skip']) === 1,
    'unknown per-question disposition is rejected' => $invalidDispositionRejected,
    'missing disposition defaults to publish for existing callers' => count($defaultDispositionPartition['publish']) === 1 && $defaultDispositionPartition['draft'] === [] && $defaultDispositionPartition['skip'] === [],
    'component validates and partitions per-question import action' => str_contains($importComponent, 'partitionByDisposition($candidateRows)') && str_contains($importComponent, "'questions.*.import_action' => ['required', 'in:PUBLISH,DRAFT,SKIP']"),
    'publish content validation can exclude subset weight check' => $publishSubsetWithoutBatchWeightValid,
    'all 40 rows including one draft retain total batch weight 100' => $totalMixedBatchWeightValid,
    'publication rules run only on publish subset' => str_contains($importComponent, 'validateForPublication($questionsForPublication, false)'),
    'draft questions remain in the same imported batch' => str_contains($importService, "'imported' => count(\$importedIds)") && str_contains($importService, "'draft' => \$draftCount"),
    'question editor preserves DOCX source metadata when saving a draft edit' => str_contains($questionBank, '$this->currentQuestionMetadata($version->metadata ?? [])') && str_contains($questionBank, '$this->currentQuestionMetadata($previousVersion->metadata ?? [])'),
    'canonical publish action remains available for the edited draft' => str_contains($questionBank, 'public function publishQuestion($questionId, bool $flashMessage = true)'),
    'Bank Soal draft editor exposes inline image upload for the missing image workflow' => str_contains($questionBankView, 'data-editor-insert-image') && str_contains($questionBankView, 'teacher.questions.media.store') && str_contains($questionBankView, 'data-upload-url'),
    'per-question UI exposes publish and draft choices' => str_contains($importView, 'questions.{{ $index }}.import_action') && str_contains($importView, 'Simpan sebagai DRAFT'),
    'import state transfers explicit answer-key confirmation to server validation' => str_contains($importComponent, "'questions.*.answer_key_confirmed' => ['sometimes', 'boolean']") && str_contains($importComponent, "'answer_key_confirmed']"),
    'importer stores teacher-confirmed status only from explicit confirmation' => str_contains($importService, 'in_array($row[\'answer_key_confirmed\'] ?? false, [true, 1, \'1\'], true)'),
    'DOCX answer-key hint is presented as suggestion requiring teacher confirmation' => str_contains($importView, 'menandainya sebagai saran') && str_contains($importView, 'mengonfirmasi setiap kunci'),
    'section split weight total is scoped to non-skipped rows in selected section' => str_contains($importView, '$row[\'source_section\'] ?? null) === $selectedSection') && str_contains($importView, '$selectedQuestionRows->sum'),
    'draft keeps its weight while excluded from the published subset' => str_contains($importComponent, 'validateTotalWeight($questionsForImport)') && str_contains($importView, 'Bobot soal DRAFT tetap tersimpan'),
    'mixed import action is disabled when all questions are skipped' => str_contains($importView, '$publishRows->isEmpty() && $draftRows->isEmpty()'),
    'exam builder only selects published current question versions' => str_contains($examManagement, "->where('question_versions.status', 'PUBLISHED')") && str_contains($examManagement, "->where('status', 'PUBLISHED')") && str_contains($examManagement, "->where('question_versions.is_current', true)"),
    'exam question order uses import batch timestamp and source sequence' => str_contains($examManagement, 'question_docx_import_batches batches') && str_contains($examManagement, '$.source_locator.sequence'),
    'manual/legacy questions retain deterministic fallback ordering' => str_contains($examManagement, "->orderBy('question_versions.created_at')") && str_contains($examManagement, "->orderBy('question_versions.id')"),
    'editing exam reloads snapshots in sequence order' => str_contains($examManagement, '\'snapshots\' => fn ($query) => $query->orderBy(\'sequence\')->orderBy(\'id\')'),
    'new exams preserve source order unless Guru explicitly enables shuffle' => str_contains($examManagement, '$this->shuffleQuestions = false;') && str_contains($examManagement, '$this->shuffleOptions = false;'),
    'editing exam restores persisted shuffle settings' => str_contains($examManagement, '$this->shuffleQuestions = (bool) $exam->shuffle_questions;') && str_contains($examManagement, '$this->shuffleOptions = (bool) $exam->shuffle_options;'),
    'snapshot preserves ordered options and option metadata' => str_contains($snapshotService, '\'options\' => fn ($query) => $query->orderBy(\'sequence\')') && str_contains($snapshotService, '\'metadata\' => $option->metadata ?? []'),
    'snapshot preserves attached media references' => str_contains($snapshotService, '\'snapshot_media\' => $media->map'),
    'attempt creation reads snapshot rows in sequence order before optional shuffle' => str_contains($attemptController, "->orderBy('sequence')") && str_contains($attemptController, 'if ($lockedExam->shuffle_questions)'),
    'preview reads snapshots in sequence order' => str_contains($previewController, "->orderBy('sequence')"),
    'exam publication button requires confirmation and disables while processing' => str_contains($examCard, 'wire:confirm="Terbitkan dan kunci ujian ini sekarang?') && str_contains($examCard, 'wire:loading.attr="disabled"'),
    'exam publication button is visibly disabled when prerequisites are missing' => str_contains($examCard, '$exam->snapshots->isNotEmpty() && $exam->assessment_context_snapshot') && str_contains($examCard, 'Lengkapi jadwal ujian dan pastikan tersedia minimal satu soal PUBLISHED yang diambil otomatis') && !str_contains($examCard, 'pilih minimal satu soal'),
    'token rotation requires confirmation' => str_contains($examCard, 'wire:confirm="Buat token baru? Token lama tidak akan berlaku lagi.'),
    'results and exports are hidden until locked and authorized' => str_contains($examCard, '@if($exam->isLocked())') && str_contains($examCard, '@can(\'viewExamResults\', $exam)'),
    'monitoring route is authenticated and tenant protected' => str_contains($webRoutes, "->middleware(['auth', 'active.user', 'tenant', 'license'])->name('exams.monitoring')"),
    'monitoring card points to named route' => str_contains($examCard, "route('exams.monitoring'"),
    'preview button is removed from exam cards and moved into the scheduling modal' => !str_contains(substr($examCard, 0, strpos($examCard, '<!-- Create / Edit Exam Modal -->') ?: strlen($examCard)), "route('teacher.exams.preview'") && str_contains($examCard, "route('teacher.exams.preview', ['exam' => \$editingExamId])"),
    'preview button is disabled until a saved exam snapshot contains published questions' => str_contains($examCard, '$editingExamId && $previewQuestionCount > 0 && $canPreviewCurrentExam') && str_contains($examCard, 'Simpan jadwal sebagai DRAFT terlebih dahulu'),
    'saved draft stays open so Guru can preview without returning to the exam card' => str_contains($examManagement, '$this->showModal = true;') && str_contains($examManagement, 'Preview tersedia di bagian jadwal ujian.'),
    'changing assignment invalidates the previously saved preview link' => str_contains($examManagement, '$this->previewQuestionCount = 0;') && str_contains($examManagement, '$this->canPreviewCurrentExam = false;'),
    'all current published questions for the exact assignment are included without manual selection or curriculum filter' => str_contains($examManagement, "->where('question_versions.status', 'PUBLISHED')") && str_contains($examManagement, "->where('question_versions.is_current', true)") && !str_contains($examManagement, "->where('question_versions.metadata->curriculum_mapping->status'"),
    'admin proctor action is permission-gated and accurately labeled' => str_contains($examCard, '@can(\'revokeProctor\', $exam)') && str_contains($examCard, 'Kelola Penugasan Pengawas'),
];

$passed = 0;
foreach ($checks as $label => $ok) {
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $label);
    $passed += $ok ? 1 : 0;
}
printf("RESULT: %d/%d PASS\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
