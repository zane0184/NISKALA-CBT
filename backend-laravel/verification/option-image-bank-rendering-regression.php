<?php
/**
 * Static regression guard for DOCX option-image rendering in the Guru Bank Soal.
 * Run: php verification/option-image-bank-rendering-regression.php
 */

$root = dirname(__DIR__);
$view = file_get_contents($root . '/resources/views/livewire/admin/question-bank.blade.php');
$importer = file_get_contents($root . '/app/Services/Questions/DocxQuestionDraftImporter.php');
$parser = file_get_contents($root . '/app/Services/Questions/DocxQuestionParser.php');
$controller = file_get_contents($root . '/app/Http/Controllers/Api/V1/MediaController.php');
$snapshotService = file_get_contents($root . '/app/Services/ExamSnapshotService.php');

$checks = [
    'DOCX importer persists option media IDs' => str_contains($importer, "'media_asset_ids' => \$optionMediaIds"),
    'Exam snapshot preserves option rendering metadata' => str_contains($snapshotService, "'metadata' => \$option->metadata ?? []"),
    'DOCX importer attaches option media to question version' => str_contains($importer, "'role' => 'OPTION'"),
    'Parser retains ordered option paragraph OOXML with image references' => str_contains($parser, '$optionSourceFragments = array_values($blockSourceFragments)'),
    'Option metadata retains ordered source fragments' => str_contains($importer, "'source_fragments' => array_values(\$option['source_fragments'] ?? [])"),
    'Option metadata maps DOCX relationship IDs to private media IDs' => str_contains($importer, "'media_relationships' => \$optionMediaRelationships"),
    'Stem metadata maps DOCX relationship IDs to private media IDs' => str_contains($importer, "'media_relationships'] = \$stemMediaRelationships"),
    'Stem stores ordered inline content blocks with embedded media references' => str_contains($importer, "'inline_content_blocks'] = \$this->buildInlineContentBlocks("),
    'Option stores ordered inline content blocks with embedded media references' => str_contains($importer, "'inline_content_blocks' => \$this->buildInlineContentBlocks("),
    'Inline content blocks bind relationship IDs to private media IDs' => str_contains($importer, "'media_asset_id' => (string) \$mediaRelationships[\$relationshipId]"),
    'Bank Soal reads option media IDs from option metadata' => str_contains($view, "data_get(\$opt->metadata, 'media_asset_ids', [])"),
    'Bank Soal resolves media only from the current version media relation' => str_contains($view, '$q->currentVersion->media') && str_contains($view, "->whereIn('id', \$optionMediaIds)"),
    'Bank Soal uses the protected Guru media route' => str_contains($view, "route('teacher.questions.media.show'"),
    'Media endpoint enforces tenant boundary' => str_contains($controller, '$media->tenant_id === $user->tenant_id'),
    'Media endpoint enforces Question view policy' => str_contains($controller, "Gate::allows('view', \$question)"),
];

$passed = 0;
foreach ($checks as $label => $result) {
    printf("%s %s\n", $result ? 'PASS' : 'FAIL', $label);
    $passed += $result ? 1 : 0;
}
printf("%d/%d checks passed\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
