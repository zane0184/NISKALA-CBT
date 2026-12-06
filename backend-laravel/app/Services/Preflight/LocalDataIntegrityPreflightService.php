<?php

namespace App\Services\Preflight;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class LocalDataIntegrityPreflightService
{
    private const FK_CHILD_TABLE_ALLOWLIST = [
        'users', 'teacher_profiles', 'student_profiles', 'role_user', 'permission_role',
        'academic_years', 'semesters', 'subjects', 'rombels', 'rombel_student',
        'questions', 'question_versions', 'question_options', 'question_tag',
        'question_version_media', 'question_publications', 'teacher_subject_assignments',
        'assessments', 'exams', 'student_import_batches', 'teacher_import_batches',
        'question_docx_import_batches', 'question_docx_import_items', 'audit_logs',
        'media_assets', 'local_installation_identities',
    ];

    private const FK_EXCLUDED_PARENT_TABLES = [
        'curricula', 'phases', 'grade_levels', 'elements', 'learning_outcomes',
        'learning_objectives', 'multi_curriculums', 'multi_curriculum_versions',
        'multi_curriculum_structures', 'multi_learning_outcomes',
        'assessment_learning_objectives', 'kktp_versions', 'tp_achievements',
        'tp_assessment_contributions', 'atp_achievements', 'atp_tp_sources',
        'cp_achievements', 'cp_atp_sources', 'question_multi_curriculum_mappings',
    ];

    public function __construct(
        private readonly MySqlSchemaIntegrityInspector $schemaInspector,
    ) {
    }

    public function inspect(string $scope = 'core', ?string $connectionName = null): array
    {
        if (!in_array($scope, ['core', 'all'], true)) {
            throw new RuntimeException('Scope tidak valid. Gunakan core atau all.');
        }

        $schemaReport = $this->schemaInspector->inspect($connectionName);
        $connection = DB::connection($connectionName);
        $ownsTransaction = false;
        $transactionMode = 'existing_transaction_select_only';

        if ($connection->transactionLevel() === 0) {
            $connection->statement('SET TRANSACTION READ ONLY');
            $connection->beginTransaction();
            $ownsTransaction = true;
            $transactionMode = 'read_only_transaction';
        }

        try {
            $findings = [
                $this->inspectMigrationLedger($connection),
                ...$this->inspectImportIntegrity($connection),
                ...$this->inspectAuditSnapshots($connection),
            ];

            $notRunDomains = [];
            if ($scope === 'all') {
                $findings = array_merge(
                    $findings,
                    $this->inspectForeignKeyOrphans($schemaReport, $connection),
                    $this->inspectAccountLifecycle($connection)
                );

                foreach ([
                    ['MEDIA_STORAGE', 'database_filesystem_checksum_references'],
                    ['BRANDING', 'tenant_school_profile_consistency'],
                    ['INSTALLER_LICENSE', 'installer_state_and_signed_artifact_consistency'],
                ] as [$domain, $check]) {
                    $findings[] = $this->finding(
                        $domain,
                        $check,
                        'NOT_VERIFIED',
                        'warning',
                        null,
                        'Pemeriksaan domain ini belum diimplementasikan pada fase ini.',
                        'Lanjutkan pada fase domain khusus sebelum menyatakan cutover siap.'
                    );
                }
            } else {
                $notRunDomains = [
                    'FK_ORPHANS',
                    'ACCOUNT_LIFECYCLE',
                    'MEDIA_STORAGE',
                    'BRANDING',
                    'INSTALLER_LICENSE',
                ];
            }

            $findings[] = $this->finding(
                'CBT_ENGINE',
                'attempt_answer_score_device_lease_fencing_recovery',
                'EXCLUDED_BY_SCOPE',
                'info',
                null,
                'CBT Engine merupakan slice terpisah dan tidak diperiksa oleh preflight generik ini.',
                'Gunakan audit dan test khusus CBT Engine.'
            );

            $findings[] = $this->finding(
                'CURRICULUM',
                'cp_tp_atp_and_curriculum_history',
                'EXCLUDED_BY_SCOPE',
                'info',
                null,
                'Struktur CP/TP/ATP dan histori kurikulum dikecualikan dari preflight tenant cutover.',
                'Jangan mengubah atau melakukan backfill pada domain kurikulum melalui preflight ini.'
            );

            $statusCounts = [
                'PASS' => 0,
                'BLOCKER' => 0,
                'WARNING' => 0,
                'NOT_VERIFIED' => 0,
                'EXCLUDED_BY_SCOPE' => 0,
            ];

            foreach ($findings as $finding) {
                $statusCounts[$finding['status']] = ($statusCounts[$finding['status']] ?? 0) + 1;
            }

            return [
                'report_version' => 1,
                'scope' => $scope,
                'database' => $schemaReport['database'],
                'server_version' => $schemaReport['server_version'],
                'generated_at' => now()->toIso8601String(),
                'schema_fingerprint_sha256' => $schemaReport['schema_fingerprint_sha256'],
                'transaction_mode' => $transactionMode,
                'read_only' => true,
                'data_rows_scanned' => true,
                'data_rows_output' => false,
                'cutover_ready' => false,
                'not_run_domains' => $notRunDomains,
                'summary' => [
                    'pass' => $statusCounts['PASS'],
                    'blockers' => $statusCounts['BLOCKER'],
                    'warnings' => $statusCounts['WARNING'],
                    'not_verified' => $statusCounts['NOT_VERIFIED'],
                    'excluded_by_scope' => $statusCounts['EXCLUDED_BY_SCOPE'],
                ],
                'findings' => $findings,
            ];
        } finally {
            if ($ownsTransaction && $connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }
    }



    private function inspectAccountLifecycle($connection): array
    {
        $findings = [];
        $requiredUsers = $this->requireColumns($connection, 'users', [
            'id', 'tenant_id', 'is_active', 'deleted_at',
        ]);
        $requiredTeacherProfiles = $this->requireColumns($connection, 'teacher_profiles', [
            'user_id', 'tenant_id', 'deleted_at',
        ]);
        $requiredStudentProfiles = $this->requireColumns($connection, 'student_profiles', [
            'user_id', 'tenant_id', 'deleted_at',
        ]);

        foreach ([$requiredUsers, $requiredTeacherProfiles, $requiredStudentProfiles] as $required) {
            if ($required !== null) {
                $findings[] = $required;
            }
        }

        if ($findings !== []) {
            return $findings;
        }

        $teacherLoginDisabled = $connection->table('teacher_profiles as profile')
            ->join('users as account', function ($join): void {
                $join->on('account.id', '=', 'profile.user_id')
                    ->on('account.tenant_id', '=', 'profile.tenant_id');
            })
            ->whereNull('profile.deleted_at')
            ->whereNull('account.deleted_at')
            ->where('account.is_active', false)
            ->count();

        $studentLoginDisabled = $connection->table('student_profiles as profile')
            ->join('users as account', function ($join): void {
                $join->on('account.id', '=', 'profile.user_id')
                    ->on('account.tenant_id', '=', 'profile.tenant_id');
            })
            ->whereNull('profile.deleted_at')
            ->whereNull('account.deleted_at')
            ->where('account.is_active', false)
            ->count();

        $teacherSoftDeletedAccounts = $connection->table('teacher_profiles as profile')
            ->join('users as account', function ($join): void {
                $join->on('account.id', '=', 'profile.user_id')
                    ->on('account.tenant_id', '=', 'profile.tenant_id');
            })
            ->whereNull('profile.deleted_at')
            ->whereNotNull('account.deleted_at')
            ->count();

        $studentSoftDeletedAccounts = $connection->table('student_profiles as profile')
            ->join('users as account', function ($join): void {
                $join->on('account.id', '=', 'profile.user_id')
                    ->on('account.tenant_id', '=', 'profile.tenant_id');
            })
            ->whereNull('profile.deleted_at')
            ->whereNotNull('account.deleted_at')
            ->count();

        $disabledTotal = $teacherLoginDisabled + $studentLoginDisabled;
        $softDeletedTotal = $teacherSoftDeletedAccounts + $studentSoftDeletedAccounts;

        $findings[] = $this->finding(
            'ACCOUNT_LIFECYCLE',
            'active_profile_login_disabled_user',
            $disabledTotal === 0 ? 'PASS' : 'WARNING',
            $disabledTotal === 0 ? 'none' : 'warning',
            $disabledTotal,
            'Profil Guru/Siswa yang masih dipertahankan dapat terhubung ke akun login nonaktif; ini tidak otomatis berarti profil akademik harus dihapus.',
            'Pertahankan profil dan histori akademik; review status akses akun melalui kewenangan resmi.',
            [
                'teacher_profiles' => $teacherLoginDisabled,
                'student_profiles' => $studentLoginDisabled,
            ]
        );

        $findings[] = $this->finding(
            'ACCOUNT_LIFECYCLE',
            'active_profile_soft_deleted_user',
            $softDeletedTotal === 0 ? 'PASS' : 'WARNING',
            $softDeletedTotal === 0 ? 'none' : 'warning',
            $softDeletedTotal,
            'Profil non-soft-deleted terhubung ke user yang soft-deleted; hubungan ini dapat menjadi bagian dari retensi histori.',
            'Jangan menghapus atau mengaktifkan kembali profil/akun otomatis; review dengan kebijakan retensi madrasah.',
            [
                'teacher_profiles' => $teacherSoftDeletedAccounts,
                'student_profiles' => $studentSoftDeletedAccounts,
            ]
        );

        return $findings;
    }

    private function inspectForeignKeyOrphans(array $schemaReport, $connection): array
    {
        $findings = [];
        $checked = 0;
        $excluded = 0;
        $notVerified = 0;
        $orphanGroups = 0;
        $orphanRows = 0;
        $foreignKeys = $schemaReport['foreign_keys'] ?? [];

        if ($foreignKeys === []) {
            return [
                $this->finding(
                    'FK_ORPHANS',
                    'foreign_key_orphan_scan',
                    'NOT_VERIFIED',
                    'warning',
                    null,
                    'Metadata foreign key tidak tersedia untuk pemeriksaan orphan.',
                    'Periksa schema metadata sebelum melanjutkan.'
                ),
            ];
        }

        foreach ($foreignKeys as $foreignKey) {
            $table = (string) ($foreignKey['table_name'] ?? '');
            $parentTable = (string) ($foreignKey['referenced_table_name'] ?? '');
            $constraint = (string) ($foreignKey['constraint_name'] ?? '');

            if (!in_array($table, self::FK_CHILD_TABLE_ALLOWLIST, true)) {
                $excluded++;
                continue;
            }

            if (in_array($parentTable, self::FK_EXCLUDED_PARENT_TABLES, true)) {
                $excluded++;
                continue;
            }

            $parentSchema = (string) ($foreignKey['referenced_table_schema'] ?? '');
            $columns = $foreignKey['columns'] ?? [];
            if ($parentSchema !== $schemaReport['database']
                || $table === ''
                || $parentTable === ''
                || $constraint === ''
                || $columns === []
                || array_column($columns, 'ordinal_position') !== range(1, count($columns))) {
                $notVerified++;
                $findings[] = $this->finding(
                    'FK_ORPHANS',
                    $table !== '' && $constraint !== '' ? $table.'.'.$constraint : 'foreign_key_metadata',
                    'NOT_VERIFIED',
                    'warning',
                    null,
                    'Metadata FK tidak lengkap, urutan kolom tidak valid, atau parent berada di schema lain.',
                    'Periksa metadata FK secara manual; jangan mengubah relasi otomatis.'
                );
                continue;
            }

            try {
                $schemaIdentifier = $this->quoteIdentifier((string) $schemaReport['database']);
                $childIdentifier = $this->quoteIdentifier($table);
                $parentIdentifier = $this->quoteIdentifier($parentTable);
                $notNullPredicates = [];
                $joinPredicates = [];

                foreach ($columns as $column) {
                    $childColumn = $this->quoteIdentifier((string) ($column['column_name'] ?? ''));
                    $parentColumn = $this->quoteIdentifier((string) ($column['referenced_column_name'] ?? ''));
                    $notNullPredicates[] = 'child.'.$childColumn.' IS NOT NULL';
                    $joinPredicates[] = 'parent.'.$parentColumn.' = child.'.$childColumn;
                }

                $sql = 'SELECT COUNT(*) AS orphan_count FROM '
                    .$schemaIdentifier.'.'.$childIdentifier.' AS child WHERE '
                    .implode(' AND ', $notNullPredicates)
                    .' AND NOT EXISTS (SELECT 1 FROM '
                    .$schemaIdentifier.'.'.$parentIdentifier.' AS parent WHERE '
                    .implode(' AND ', $joinPredicates).')';

                $orphanCount = (int) ($connection->selectOne($sql)->orphan_count ?? 0);
                $checked++;

                if ($orphanCount > 0) {
                    $orphanGroups++;
                    $orphanRows += $orphanCount;
                }

                $findings[] = $this->finding(
                    'FK_ORPHANS',
                    $table.'.'.$constraint,
                    $orphanCount === 0 ? 'PASS' : 'BLOCKER',
                    $orphanCount === 0 ? 'none' : 'blocker',
                    $orphanCount,
                    $orphanCount === 0
                        ? 'Tidak ditemukan orphan untuk foreign key ini.'
                        : 'Ditemukan baris child tanpa pasangan parent pada foreign key ini.',
                    $orphanCount === 0
                        ? 'Tidak ada tindakan.'
                        : 'Rekonsiliasi referensi berdasarkan bukti; jangan menghapus atau mengubah baris otomatis.',
                    [
                        'table' => $table,
                        'constraint' => $constraint,
                        'referenced_table' => $parentTable,
                        'column_count' => count($columns),
                        'on_delete' => $foreignKey['delete_rule'] ?? null,
                        'on_update' => $foreignKey['update_rule'] ?? null,
                    ]
                );
            } catch (RuntimeException $exception) {
                $notVerified++;
                $findings[] = $this->finding(
                    'FK_ORPHANS',
                    $table.'.'.$constraint,
                    'NOT_VERIFIED',
                    'warning',
                    null,
                    'Identifier metadata FK tidak dapat diproses secara aman.',
                    'Periksa definisi FK secara manual sebelum pemeriksaan ulang.'
                );
            }
        }

        $findings[] = $this->finding(
            'FK_ORPHANS',
            'foreign_key_orphan_scan',
            $notVerified > 0 ? 'NOT_VERIFIED' : ($orphanGroups > 0 ? 'BLOCKER' : 'PASS'),
            $notVerified > 0 || $orphanGroups > 0 ? 'blocker' : 'none',
            $orphanGroups,
            $notVerified > 0
                ? 'Sebagian FK belum dapat diverifikasi; hasil orphan scan belum lengkap.'
                : ($orphanGroups > 0
                    ? 'Ditemukan satu atau lebih FK dengan orphan rows.'
                    : 'Semua FK dalam allowlist telah diperiksa tanpa orphan rows.'),
            $notVerified > 0 || $orphanGroups > 0
                ? 'Selesaikan temuan dan pemeriksaan metadata yang belum terverifikasi sebelum cutover.'
                : 'Tidak ada tindakan.',
            [
                'checked_foreign_keys' => $checked,
                'excluded_foreign_keys' => $excluded,
                'not_verified_foreign_keys' => $notVerified,
                'orphan_foreign_key_groups' => $orphanGroups,
                'orphan_rows_total' => $orphanRows,
            ]
        );

        if ($excluded > 0) {
            $findings[] = $this->finding(
                'FK_ORPHANS',
                'excluded_by_scope',
                'EXCLUDED_BY_SCOPE',
                'info',
                $excluded,
                'Foreign key di luar allowlist atau menuju struktur CP/TP/ATP dikecualikan.',
                'Audit CBT Engine dan kurikulum tetap berada pada slice terpisah.'
            );
        }

        return $findings;
    }

    private function quoteIdentifier(string $identifier): string
    {
        if ($identifier === '' || str_contains($identifier, "\0")) {
            throw new RuntimeException('Identifier metadata FK tidak valid.');
        }

        $escaped = str_replace(chr(96), chr(96).chr(96), $identifier);

        return chr(96).$escaped.chr(96);
    }

    private function inspectMigrationLedger($connection): array
    {
        $directory = database_path('migrations');
        if (!is_dir($directory) || !is_readable($directory)) {
            return $this->finding(
                'MIGRATION_LEDGER',
                'source_vs_applied',
                'NOT_VERIFIED',
                'warning',
                null,
                'Folder migration source tidak tersedia atau tidak dapat dibaca.',
                'Pulihkan source migration lengkap sebelum preflight.'
            );
        }

        $files = glob($directory.DIRECTORY_SEPARATOR.'*.php');
        if (!is_array($files) || $files === []) {
            return $this->finding(
                'MIGRATION_LEDGER',
                'source_vs_applied',
                'NOT_VERIFIED',
                'warning',
                null,
                'Tidak ditemukan file migration source.',
                'Pulihkan source migration lengkap sebelum preflight.'
            );
        }

        $schema = $connection->getSchemaBuilder();
        if (!$schema->hasTable('migrations')) {
            return $this->finding(
                'MIGRATION_LEDGER',
                'source_vs_applied',
                'NOT_VERIFIED',
                'warning',
                null,
                'Tabel migration ledger tidak tersedia.',
                'Periksa database dan histori migration tanpa menjalankan migration otomatis.'
            );
        }

        $sourceNames = array_map(
            static fn (string $file): string => pathinfo($file, PATHINFO_FILENAME),
            $files
        );
        $sourceCounts = array_count_values($sourceNames);
        $appliedRows = $connection->table('migrations')->get(['migration', 'batch']);
        $appliedNames = $appliedRows->map(static fn (object $row): string => (string) $row->migration)->all();
        $appliedCounts = array_count_values($appliedNames);

        $sourceDuplicates = count(array_filter($sourceCounts, static fn (int $count): bool => $count > 1));
        $appliedDuplicates = count(array_filter($appliedCounts, static fn (int $count): bool => $count > 1));
        $missingApplied = count(array_diff(array_keys($sourceCounts), array_keys($appliedCounts)));
        $unknownApplied = count(array_diff(array_keys($appliedCounts), array_keys($sourceCounts)));
        $invalidBatch = $appliedRows->filter(static fn (object $row): bool => (int) $row->batch < 1)->count();

        $anomalyCount = $sourceDuplicates + $appliedDuplicates + $missingApplied + $unknownApplied + $invalidBatch;

        return $this->finding(
            'MIGRATION_LEDGER',
            'source_vs_applied',
            $anomalyCount === 0 ? 'PASS' : 'BLOCKER',
            $anomalyCount === 0 ? 'none' : 'blocker',
            $anomalyCount,
            $anomalyCount === 0
                ? 'Semua file migration source memiliki satu entri applied dan tidak ditemukan entri ledger asing.'
                : 'Ditemukan ketidaksesuaian antara file migration source dan migration ledger.',
            $anomalyCount === 0
                ? 'Tidak ada tindakan.'
                : 'Rekonsiliasi histori berdasarkan source dan bukti backup; jangan menghapus atau menambah entri secara otomatis.',
            [
                'source_files' => count($sourceNames),
                'applied_rows' => $appliedRows->count(),
                'source_duplicate_names' => $sourceDuplicates,
                'applied_duplicate_names' => $appliedDuplicates,
                'missing_applied' => $missingApplied,
                'unknown_applied' => $unknownApplied,
                'invalid_batch_values' => $invalidBatch,
            ]
        );
    }

    private function inspectImportIntegrity($connection): array
    {
        $findings = [];

        $teacher = $this->requireColumns($connection, 'teacher_import_batches', [
            'file_sha256', 'idempotency_key',
        ]);
        if ($teacher !== null) {
            $findings[] = $teacher;
        } else {
            $duplicates = $this->duplicateGroups(
                $connection,
                $connection->table('teacher_import_batches')
                    ->selectRaw('LOWER(file_sha256) AS candidate_key, COUNT(*) AS group_rows')
                    ->whereNotNull('file_sha256')
                    ->groupByRaw('LOWER(file_sha256)')
                    ->havingRaw('COUNT(*) > 1')
            );
            $invalidHashes = $this->countInvalidHashes($connection, 'teacher_import_batches');
            $findings[] = $this->finding(
                'IMPORT_TEACHER',
                'duplicate_local_file_hash',
                $duplicates['duplicate_groups'] === 0 ? 'PASS' : 'BLOCKER',
                $duplicates['duplicate_groups'] === 0 ? 'none' : 'blocker',
                $duplicates['duplicate_groups'],
                'Pemeriksaan duplikasi candidate key Guru berdasarkan file SHA-256 lintas tenant legacy.',
                'Pertahankan batch historis; jangan merge atau menghapus batch duplikat otomatis.',
                $duplicates
            );
            $findings[] = $this->finding(
                'IMPORT_TEACHER',
                'invalid_file_sha256',
                $invalidHashes === 0 ? 'PASS' : 'BLOCKER',
                $invalidHashes === 0 ? 'none' : 'blocker',
                $invalidHashes,
                'Pemeriksaan format file SHA-256 pada batch Guru.',
                'Validasi sumber historis tanpa mengganti idempotency key.',
            );
        }

        $student = $this->requireColumns($connection, 'student_import_batches', [
            'file_sha256', 'idempotency_key', 'rombel_id',
        ]);
        if ($student !== null) {
            $findings[] = $student;
        } else {
            $duplicates = $this->duplicateGroups(
                $connection,
                $connection->table('student_import_batches')
                    ->selectRaw('LOWER(file_sha256) AS candidate_hash, rombel_id, COUNT(*) AS group_rows')
                    ->whereNotNull('file_sha256')
                    ->whereNotNull('rombel_id')
                    ->groupByRaw('LOWER(file_sha256), rombel_id')
                    ->havingRaw('COUNT(*) > 1')
            );
            $invalidHashes = $this->countInvalidHashes($connection, 'student_import_batches');
            $missingTargets = $connection->table('student_import_batches')->whereNull('rombel_id')->count();
            $findings[] = $this->finding(
                'IMPORT_STUDENT',
                'duplicate_local_file_hash_rombel',
                $duplicates['duplicate_groups'] === 0 ? 'PASS' : 'BLOCKER',
                $duplicates['duplicate_groups'] === 0 ? 'none' : 'blocker',
                $duplicates['duplicate_groups'],
                'Pemeriksaan duplikasi candidate key Siswa berdasarkan file SHA-256 dan Rombel.',
                'Pertahankan batch historis; jangan merge atau menghapus batch duplikat otomatis.',
                $duplicates
            );
            $findings[] = $this->finding(
                'IMPORT_STUDENT',
                'missing_target_rombel',
                $missingTargets === 0 ? 'PASS' : 'BLOCKER',
                $missingTargets === 0 ? 'none' : 'blocker',
                $missingTargets,
                'Batch Siswa tanpa Rombel tidak memiliki target lokal yang dapat dibuktikan.',
                'Rekonsiliasi target menggunakan bukti resmi; jangan menebak Rombel.',
            );
            $findings[] = $this->finding(
                'IMPORT_STUDENT',
                'invalid_file_sha256',
                $invalidHashes === 0 ? 'PASS' : 'BLOCKER',
                $invalidHashes === 0 ? 'none' : 'blocker',
                $invalidHashes,
                'Pemeriksaan format file SHA-256 pada batch Siswa.',
                'Validasi sumber historis tanpa mengganti idempotency key.',
            );
        }

        $docxBatch = $this->requireColumns($connection, 'question_docx_import_batches', [
            'teacher_subject_assignment_id', 'file_sha256',
        ]);
        if ($docxBatch !== null) {
            $findings[] = $docxBatch;
        } else {
            $duplicates = $this->duplicateGroups(
                $connection,
                $connection->table('question_docx_import_batches')
                    ->selectRaw('teacher_subject_assignment_id, LOWER(file_sha256) AS candidate_hash, COUNT(*) AS group_rows')
                    ->whereNotNull('teacher_subject_assignment_id')
                    ->whereNotNull('file_sha256')
                    ->groupBy('teacher_subject_assignment_id')
                    ->groupByRaw('LOWER(file_sha256)')
                    ->havingRaw('COUNT(*) > 1')
            );
            $invalidHashes = $this->countInvalidHashes($connection, 'question_docx_import_batches');
            $findings[] = $this->finding(
                'IMPORT_DOCX',
                'duplicate_assignment_file_hash',
                $duplicates['duplicate_groups'] === 0 ? 'PASS' : 'BLOCKER',
                $duplicates['duplicate_groups'] === 0 ? 'none' : 'blocker',
                $duplicates['duplicate_groups'],
                'Pemeriksaan duplikasi candidate key DOCX berdasarkan assignment dan file SHA-256.',
                'Pertahankan source batch dan ledger; jangan merge atau menghapus provenance.',
                $duplicates
            );
            $findings[] = $this->finding(
                'IMPORT_DOCX',
                'invalid_file_sha256',
                $invalidHashes === 0 ? 'PASS' : 'BLOCKER',
                $invalidHashes === 0 ? 'none' : 'blocker',
                $invalidHashes,
                'Pemeriksaan format file SHA-256 pada batch DOCX.',
                'Validasi source batch tanpa mengganti idempotency key.'
            );
        }

        $docxItems = $this->requireColumns($connection, 'question_docx_import_items', [
            'batch_id', 'source_sequence', 'source_payload', 'repair_reasons', 'repaired_payload',
        ]);
        if ($docxItems !== null) {
            $findings[] = $docxItems;
        } else {
            $duplicates = $this->duplicateGroups(
                $connection,
                $connection->table('question_docx_import_items')
                    ->selectRaw('batch_id, source_sequence, COUNT(*) AS group_rows')
                    ->groupBy('batch_id', 'source_sequence')
                    ->havingRaw('COUNT(*) > 1')
            );
            $invalidSourcePayload = $connection->table('question_docx_import_items')
                ->whereRaw('JSON_VALID(source_payload) = 0')
                ->count();
            $invalidRepairReasons = $connection->table('question_docx_import_items')
                ->whereNotNull('repair_reasons')
                ->whereRaw('JSON_VALID(repair_reasons) = 0')
                ->count();
            $invalidRepairedPayload = $connection->table('question_docx_import_items')
                ->whereNotNull('repaired_payload')
                ->whereRaw('JSON_VALID(repaired_payload) = 0')
                ->count();
            $invalidPayloadCount = $invalidSourcePayload + $invalidRepairReasons + $invalidRepairedPayload;

            $findings[] = $this->finding(
                'IMPORT_DOCX',
                'duplicate_batch_source_sequence',
                $duplicates['duplicate_groups'] === 0 ? 'PASS' : 'BLOCKER',
                $duplicates['duplicate_groups'] === 0 ? 'none' : 'blocker',
                $duplicates['duplicate_groups'],
                'Pemeriksaan sequence item yang duplikat dalam batch DOCX.',
                'Pertahankan urutan sumber dan ledger; jangan menghapus item.'
            );
            $findings[] = $this->finding(
                'IMPORT_DOCX',
                'invalid_json_provenance_payload',
                $invalidPayloadCount === 0 ? 'PASS' : 'BLOCKER',
                $invalidPayloadCount === 0 ? 'none' : 'blocker',
                $invalidPayloadCount,
                'Pemeriksaan validitas JSON pada source payload dan repair history DOCX.',
                'Pulihkan provenance hanya dari source resmi; jangan menebak atau menimpa payload.',
                [
                    'invalid_source_payload' => $invalidSourcePayload,
                    'invalid_repair_reasons' => $invalidRepairReasons,
                    'invalid_repaired_payload' => $invalidRepairedPayload,
                ]
            );
        }

        return $findings;
    }

    private function inspectAuditSnapshots($connection): array
    {
        $required = $this->requireColumns($connection, 'audit_logs', [
            'actor_type', 'actor_name_snapshot', 'actor_role_snapshot', 'tenant_id', 'user_id',
        ]);
        if ($required !== null) {
            return [$required];
        }

        $knownTypes = ['USER', 'SYSTEM', 'INSTALLER'];
        $unknownTypes = $connection->table('audit_logs')
            ->whereNotNull('actor_type')
            ->whereNotIn('actor_type', $knownTypes)
            ->count();
        $unclassified = $connection->table('audit_logs')->whereNull('actor_type')->count();
        $missingActorName = $connection->table('audit_logs')
            ->whereIn('actor_type', $knownTypes)
            ->where(function ($query): void {
                $query->whereNull('actor_name_snapshot')
                    ->orWhereRaw("TRIM(actor_name_snapshot) = ''");
            })
            ->count();
        $missingUserRoleSnapshot = $connection->table('audit_logs')
            ->where('actor_type', 'USER')
            ->where(function ($query): void {
                $query->whereNull('actor_role_snapshot')
                    ->orWhereRaw("TRIM(actor_role_snapshot) = ''");
            })
            ->count();
        $legacyTenantReferences = $connection->table('audit_logs')->whereNotNull('tenant_id')->count();

        return [
            $this->finding(
                'AUDIT_LOG',
                'unknown_actor_type',
                $unknownTypes === 0 ? 'PASS' : 'WARNING',
                $unknownTypes === 0 ? 'none' : 'warning',
                $unknownTypes,
                'Pemeriksaan actor_type di luar USER, SYSTEM, INSTALLER.',
                'Tinjau kontrak actor secara manual; jangan mengklasifikasikan actor secara otomatis.'
            ),
            $this->finding(
                'AUDIT_LOG',
                'unclassified_historical_actor',
                $unclassified === 0 ? 'PASS' : 'WARNING',
                $unclassified === 0 ? 'none' : 'warning',
                $unclassified,
                'Audit historis tanpa actor_type tidak dapat diklasifikasikan secara aman.',
                'Pertahankan histori; jangan menebak actor berdasarkan teks action.'
            ),
            $this->finding(
                'AUDIT_LOG',
                'missing_actor_name_snapshot',
                $missingActorName === 0 ? 'PASS' : 'BLOCKER',
                $missingActorName === 0 ? 'none' : 'blocker',
                $missingActorName,
                'Audit dengan actor_type dikenal tetapi tanpa actor_name_snapshot.',
                'Rekonsiliasi audit history dari bukti yang tersedia; jangan mengisi nama dengan tebakan.'
            ),
            $this->finding(
                'AUDIT_LOG',
                'legacy_user_role_snapshot_not_backfilled',
                $missingUserRoleSnapshot === 0 ? 'PASS' : 'WARNING',
                $missingUserRoleSnapshot === 0 ? 'none' : 'warning',
                $missingUserRoleSnapshot,
                'USER role snapshot NULL dapat berasal dari histori sebelum migration backfill yang memang tidak mengisi role.',
                'Pertahankan nilai historis; jangan menginferensikan role saat ini sebagai role masa lalu.'
            ),
            $this->finding(
                'AUDIT_LOG',
                'legacy_tenant_writer_dependency',
                $legacyTenantReferences === 0 ? 'PASS' : 'BLOCKER',
                $legacyTenantReferences === 0 ? 'none' : 'blocker',
                $legacyTenantReferences,
                'Audit log masih menyimpan tenant_id; kolom belum aman dihapus selama data dan writer legacy masih bergantung.',
                'Decouple AuditService dan rencanakan preservasi histori sebelum perubahan schema.'
            ),
        ];
    }

    private function requireColumns($connection, string $table, array $requiredColumns): ?array
    {
        $schema = $connection->getSchemaBuilder();
        if (!$schema->hasTable($table)) {
            return $this->finding(
                strtoupper($table),
                'required_schema',
                'NOT_VERIFIED',
                'warning',
                null,
                'Tabel yang diperlukan untuk pemeriksaan tidak tersedia.',
                'Periksa migration source dan schema aktual; jangan menjalankan migration otomatis.',
                ['table' => $table]
            );
        }

        $available = $schema->getColumnListing($table);
        $missing = array_values(array_diff($requiredColumns, $available));
        if ($missing !== []) {
            return $this->finding(
                strtoupper($table),
                'required_schema',
                'NOT_VERIFIED',
                'warning',
                null,
                'Kolom yang diperlukan untuk pemeriksaan belum lengkap.',
                'Bandingkan schema aktual dengan migration source; jangan menambah kolom otomatis.',
                ['table' => $table, 'missing_columns' => $missing]
            );
        }

        return null;
    }

    private function countInvalidHashes($connection, string $table): int
    {
        return $connection->table($table)
            ->where(function ($query): void {
                $query->whereNull('file_sha256')
                    ->orWhereRaw("LOWER(file_sha256) NOT REGEXP '^[a-f0-9]{64}$'");
            })
            ->count();
    }

    private function duplicateGroups($connection, $subquery): array
    {
        $summary = $connection->query()
            ->fromSub($subquery, 'duplicate_groups')
            ->selectRaw('COUNT(*) AS duplicate_groups, COALESCE(SUM(group_rows - 1), 0) AS excess_rows')
            ->first();

        return [
            'duplicate_groups' => (int) ($summary->duplicate_groups ?? 0),
            'excess_rows' => (int) ($summary->excess_rows ?? 0),
        ];
    }

    private function finding(
        string $domain,
        string $check,
        string $status,
        string $severity,
        ?int $count,
        string $message,
        string $action,
        array $details = []
    ): array {
        return [
            'domain' => $domain,
            'check' => $check,
            'status' => $status,
            'severity' => $severity,
            'count' => $count,
            'message' => $message,
            'action' => $action,
            'details' => $details,
        ];
    }
}
