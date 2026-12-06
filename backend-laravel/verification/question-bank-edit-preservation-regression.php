<?php
$root = dirname(__DIR__);
$component = file_get_contents($root . '/app/Livewire/Admin/QuestionBank.php');
$checks = [
    str_contains($component, '$preservedOptions = $oldVersion->options()->get();'),
    str_contains($component, '$createdDraftFromPublished = true;'),
    str_contains($component, '$optionIdentity = static function ($option): ?string'),
    str_contains($component, "return 'option:' . \$option->option_key;"),
    str_contains($component, "return 'matching:' . \$option->matching_key;"),
    str_contains($component, '$preservedByKey = $preservedOptions->keyBy($optionIdentity)'),
    str_contains($component, '(string) $oldOption->content !== (string) $savedOption->content'),
    str_contains($component, '$savedOption->metadata = $oldOption->metadata;'),
    str_contains($component, '$savedOption->score_weight = $oldOption->score_weight;'),
    str_contains($component, 'if ($createdDraftFromPublished && $sourceVersionForMedia)'),
    str_contains($component, '$sourceVersionForMedia->media()->get()'),
    str_contains($component, "'tenant_id' => \$tenantId"),
    str_contains($component, "'role' => \$mediaAsset->pivot->role"),
    str_contains($component, "'sequence' => \$mediaAsset->pivot->sequence"),
    str_contains($component, 'Str::uuid()'),
];
foreach ($checks as $i => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . ' check ' . ($i + 1) . PHP_EOL;
}
if (in_array(false, $checks, true)) exit(1);
echo 'RESULT: ' . count($checks) . '/' . count($checks) . ' PASS' . PHP_EOL;
