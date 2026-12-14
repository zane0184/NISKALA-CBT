<?php
$root = dirname(__DIR__);
$component = file_get_contents($root . '/app/Livewire/Admin/TeacherSubjectAssignmentManagement.php');
$view = file_get_contents($root . '/resources/views/livewire/admin/teacher-subject-assignment-management.blade.php');
$migration = file_get_contents($root . '/database/migrations/2026_11_23_000001_add_canonical_web_curriculum_contract.php');
$checks = [
    'single assignment no longer requires exactly one active curriculum registration' => !str_contains($component, 'Harus ada tepat satu versi kurikulum aktif')
        && !str_contains($component, "'selectedRegistrationId' => ['required'"),
    'bulk assignment no longer requires exactly one active curriculum registration' => substr_count($component, 'Harus ada tepat satu versi kurikulum aktif') === 0
        && !str_contains($component, "'selectedRegistrationId' => ['required'"),
    'assignment write does not require official curriculum phase or subject nodes' => !str_contains($component, 'Mata pelajaran belum memiliki pemetaan kurikulum yang sah')
        && !str_contains($component, 'Node mata pelajaran resmi atau provenance sumbernya belum memenuhi syarat'),
    'assignment context preserves local phase grade subject and academic period' => str_contains($component, "'phase' => [")
        && str_contains($component, "'grade' => [")
        && str_contains($component, "'local_name' => \$subject->name")
        && str_contains($component, "'academic_period' => ["),
    'assignment curriculum metadata is explicitly nullable/deferred' => str_contains($component, "'curriculum_status' => 'DEFERRED'")
        && str_contains($component, "'tenant_curriculum_registration_id' => null"),
    'operational teacher rombel semester and MI phase validation remain' => str_contains($component, '$teacher->user->roles->count() !== 1')
        && str_contains($component, "\$rombel->status !== 'ACTIVE'")
        && str_contains($component, 'Semester harus berada pada tahun ajaran yang sama')
        && str_contains($component, "['A', 'B', 'C']"),
    'duplicate assignment guard remains' => str_contains($component, 'Penugasan aktif yang sama sudah tersedia'),
    'assignment deletion explicitly protects CBT references when nullable curriculum foreign keys are bypassed' => str_contains($component, 'question_docx_import_batches')
        && str_contains($component, 'question_versions')
        && str_contains($component, 'assessments')
        && str_contains($component, 'materials')
        && str_contains($component, 'material_topics'),
    'schema supports nullable curriculum metadata without migration changes' => str_contains($migration, "'tenant_curriculum_registration_id'")
        && str_contains($migration, "'multi_curriculum_version_id'")
        && str_contains($migration, "'curriculum_owner_id'")
        && str_contains($migration, '$table->uuid(\'tenant_curriculum_registration_id\')->nullable();')
        && str_contains($migration, '$table->uuid(\'multi_curriculum_version_id\')->nullable();')
        && str_contains($migration, '$table->uuid(\'curriculum_owner_id\')->nullable();'),
    'assignment delete confirmation explains all protected CBT references' => str_contains($view, 'asesmen, soal, impor, materi, atau histori CBT'),
    'assignment UI no longer disables creation when registry is incomplete' => !str_contains($view, '@disabled($registrations->count() !== 1)')
        && str_contains($view, 'Kurikulum sementara ditangguhkan'),
];
$passed = 0;
foreach ($checks as $label => $ok) {
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $label);
    $passed += $ok ? 1 : 0;
}
printf("RESULT: %d/%d PASS\n", $passed, count($checks));
exit($passed === count($checks) ? 0 : 1);
