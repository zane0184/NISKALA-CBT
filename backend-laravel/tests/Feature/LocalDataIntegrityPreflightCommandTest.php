<?php

namespace Tests\\Feature;

use App\\Models\\Tenant;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Artisan;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Str;
use Tests\\TestCase;

class LocalDataIntegrityPreflightCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_core_preflight_passes_on_fresh_mysql_schema_and_does_not_write_rows(): void
    {
        $tables = [
            'migrations',
            'teacher_import_batches',
            'student_import_batches',
            'question_docx_import_batches',
            'question_docx_import_items',
            'audit_logs',
        ];
        $before = $this->tableCounts($tables);

        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'core',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $after = $this->tableCounts($tables);

        $this->assertSame(84, $report['findings'][0]['details']['source_files']);
        $this->assertSame(84, $report['findings'][0]['details']['applied_rows']);
        $this->assertSame(0, $report['summary']['blockers']);
        $this->assertSame(0, $report['summary']['not_verified']);
        $this->assertTrue($report['read_only']);
        $this->assertTrue($report['data_rows_scanned']);
        $this->assertFalse($report['data_rows_output']);
        $this->assertFalse($report['cutover_ready']);
        $this->assertContains('FK_ORPHANS', $report['not_run_domains']);
        $this->assertSame($before, $after, 'Read-only preflight must not mutate any inspected table.');
    }

    public function test_command_uses_and_rolls_back_read_only_transaction_without_outer_transaction(): void
    {
        $connection = DB::connection();
        $this->assertGreaterThan(0, $connection->transactionLevel());

        $connection->rollBack();
        try {
            $exitCode = Artisan::call('local-data:integrity-preflight', [
                '--scope' => 'core',
                '--format' => 'json',
            ]);
            $output = Artisan::output();
            $this->assertSame(0, $exitCode, $output);

            $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('read_only_transaction', $report['transaction_mode']);
            $this->assertTrue($report['read_only']);
        } finally {
            if ($connection->transactionLevel() === 0) {
                $connection->beginTransaction();
            }
        }
    }

    public function test_all_scope_fails_closed_and_marks_unimplemented_domains_not_verified(): void
    {
        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'all',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(1, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $statuses = [];
        foreach ($report['findings'] as $finding) {
            $statuses[$finding['domain'].'|'.$finding['check']] = $finding['status'];
        }

        $this->assertSame('PASS', $statuses['FK_ORPHANS|foreign_key_orphan_scan']);
        $fkSummary = collect($report['findings'])->first(
            fn (array $item): bool => $item['domain'] === 'FK_ORPHANS'
                && $item['check'] === 'foreign_key_orphan_scan'
        );
        $this->assertNotNull($fkSummary);
        $this->assertGreaterThan(0, $fkSummary['details']['checked_foreign_keys']);
        $this->assertGreaterThan(0, $fkSummary['details']['excluded_foreign_keys']);
        $this->assertSame(0, $fkSummary['details']['orphan_rows_total']);
        $this->assertSame('PASS', $statuses['ACCOUNT_LIFECYCLE|active_profile_login_disabled_user']);
        $this->assertSame('PASS', $statuses['ACCOUNT_LIFECYCLE|active_profile_soft_deleted_user']);
        $this->assertSame('NOT_VERIFIED', $statuses['MEDIA_STORAGE|database_filesystem_checksum_references']);
        $this->assertSame('NOT_VERIFIED', $statuses['BRANDING|tenant_school_profile_consistency']);
        $this->assertSame('NOT_VERIFIED', $statuses['INSTALLER_LICENSE|installer_state_and_signed_artifact_consistency']);
        $this->assertSame('EXCLUDED_BY_SCOPE', $statuses['CBT_ENGINE|attempt_answer_score_device_lease_fencing_recovery']);
        $this->assertFalse($report['cutover_ready']);
    }

    public function test_fk_orphan_scan_detects_synthetic_composite_orphans_without_disclosing_ids(): void
    {
        $connection = DB::connection();
        $rowId = (string) Str::uuid();
        $tenantId = (string) Str::uuid();
        $rombelId = (string) Str::uuid();
        $studentProfileId = (string) Str::uuid();

        $connection->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('rombel_student')->insert([
                'id' => $rowId,
                'tenant_id' => $tenantId,
                'rombel_id' => $rombelId,
                'student_id' => $studentProfileId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            $connection->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'all',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(1, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $findings = [];
        foreach ($report['findings'] as $finding) {
            $findings[$finding['check']] = $finding;
        }

        $this->assertSame('BLOCKER', $findings['rombel_student.rombel_student_rombel_tenant_fk']['status']);
        $this->assertSame(1, $findings['rombel_student.rombel_student_rombel_tenant_fk']['count']);
        $this->assertSame('BLOCKER', $findings['rombel_student.rombel_student_student_tenant_fk']['status']);
        $this->assertSame(1, $findings['rombel_student.rombel_student_student_tenant_fk']['count']);
        $this->assertStringNotContainsString($rowId, $output);
        $this->assertStringNotContainsString($tenantId, $output);
        $this->assertStringNotContainsString($rombelId, $output);
        $this->assertStringNotContainsString($studentProfileId, $output);
    }

    public function test_composite_fk_scan_skips_rows_when_any_child_component_is_null(): void
    {
        $tenant = $this->createTenant('MI-NULL-COMPOSITE', '333333333333', '33333333');
        $uploaderId = $this->createUploader($tenant, 'assessment-null-semester');
        $academicYearId = (string) Str::uuid();

        DB::table('academic_years')->insert([
            'id' => $academicYearId,
            'tenant_id' => $tenant->id,
            'name' => 'Tahun Uji',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('assessments')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'academic_year_id' => $academicYearId,
            'semester_id' => null,
            'curriculum_id' => null,
            'subject_id' => null,
            'title' => 'Asesmen Uji',
            'description' => null,
            'assessment_type' => 'DAILY',
            'status' => 'DRAFT',
            'created_by' => $uploaderId,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'all',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(1, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $finding = collect($report['findings'])->first(
            fn (array $item): bool => $item['check'] === 'assessments.assessment_semester_year_tenant_fk'
        );

        $this->assertNotNull($finding);
        $this->assertSame('PASS', $finding['status']);
        $this->assertSame(0, $finding['count']);
        $this->assertSame(1, DB::table('assessments')->count());
    }

    public function test_inactive_and_soft_deleted_users_retain_profiles_as_warnings_without_mutation(): void
    {
        $tenant = $this->createTenant('MI-PROFILE-LIFECYCLE', '444444444444', '44444444');
        $inactiveUserId = $this->createUploader($tenant, 'inactive-profile-user');
        $deletedUserId = $this->createUploader($tenant, 'deleted-profile-user');

        DB::table('users')->where('id', $inactiveUserId)->update(['is_active' => false]);
        DB::table('users')->where('id', $deletedUserId)->update([
            'is_active' => false,
            'deleted_at' => now(),
        ]);

        $this->createTeacherProfile($tenant, $inactiveUserId, '198801012345678901', 'Guru Nonaktif');
        $this->createTeacherProfile($tenant, $deletedUserId, '198801012345678902', 'Guru Historis');

        $before = [
            'profiles' => DB::table('teacher_profiles')->count(),
            'inactive_deleted_at' => DB::table('teacher_profiles')->where('user_id', $inactiveUserId)->value('deleted_at'),
            'historical_deleted_at' => DB::table('teacher_profiles')->where('user_id', $deletedUserId)->value('deleted_at'),
        ];

        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'all',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(1, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $inactive = collect($report['findings'])->first(
            fn (array $item): bool => $item['check'] === 'active_profile_login_disabled_user'
        );
        $deleted = collect($report['findings'])->first(
            fn (array $item): bool => $item['check'] === 'active_profile_soft_deleted_user'
        );

        $this->assertNotNull($inactive);
        $this->assertSame('WARNING', $inactive['status']);
        $this->assertSame(1, $inactive['details']['teacher_profiles']);
        $this->assertNotNull($deleted);
        $this->assertSame('WARNING', $deleted['status']);
        $this->assertSame(1, $deleted['details']['teacher_profiles']);

        $after = [
            'profiles' => DB::table('teacher_profiles')->count(),
            'inactive_deleted_at' => DB::table('teacher_profiles')->where('user_id', $inactiveUserId)->value('deleted_at'),
            'historical_deleted_at' => DB::table('teacher_profiles')->where('user_id', $deletedUserId)->value('deleted_at'),
        ];
        $this->assertSame($before, $after, 'Account lifecycle preflight must preserve academic profiles.');
        $this->assertStringNotContainsString('inactive-profile-user', $output);
        $this->assertStringNotContainsString('deleted-profile-user', $output);
        $this->assertStringNotContainsString('Guru Nonaktif', $output);
        $this->assertStringNotContainsString('Guru Historis', $output);
        $this->assertStringNotContainsString('198801012345678901', $output);
    }

    public function test_unknown_migration_ledger_entry_is_blocker_and_name_is_not_disclosed(): void
    {
        $unknownMigration = '2099_01_01_000001_private_unknown_migration_test';
        DB::table('migrations')->insert([
            'migration' => $unknownMigration,
            'batch' => 999,
        ]);

        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'core',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(1, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $ledger = $report['findings'][0];

        $this->assertSame('BLOCKER', $ledger['status']);
        $this->assertSame(1, $ledger['details']['unknown_applied']);
        $this->assertStringNotContainsString($unknownMigration, $output);
    }

    public function test_teacher_import_duplicate_file_hash_across_legacy_tenants_is_blocker_without_pii(): void
    {
        $tenantA = $this->createTenant('MI-DUP-A', '111111111111', '11111111');
        $tenantB = $this->createTenant('MI-DUP-B', '222222222222', '22222222');
        $uploaderA = $this->createUploader($tenantA, 'teacher-import-a');
        $uploaderB = $this->createUploader($tenantB, 'teacher-import-b');
        $fileHash = str_repeat('a', 64);

        foreach ([[$tenantA, $uploaderA], [$tenantB, $uploaderB]] as [$tenant, $uploaderId]) {
            DB::table('teacher_import_batches')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'uploaded_by' => $uploaderId,
                'file_sha256' => $fileHash,
                'idempotency_key' => hash('sha256', 'teacher-import-v1|'.$tenant->id.'|'.$fileHash),
                'total_rows' => 1,
                'imported_rows' => 1,
                'status' => 'COMPLETED',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $before = DB::table('teacher_import_batches')->count();
        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'core',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(1, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $finding = collect($report['findings'])->first(
            fn (array $item): bool => $item['domain'] === 'IMPORT_TEACHER'
                && $item['check'] === 'duplicate_local_file_hash'
        );

        $this->assertNotNull($finding);
        $this->assertSame('BLOCKER', $finding['status']);
        $this->assertSame(1, $finding['count']);
        $this->assertSame($before, DB::table('teacher_import_batches')->count());
        $this->assertStringNotContainsString($fileHash, $output);
        $this->assertStringNotContainsString('teacher-import-a', $output);
        $this->assertStringNotContainsString('teacher-import-b', $output);
        $this->assertStringNotContainsString('MI-DUP-A', $output);
        $this->assertStringNotContainsString('MI-DUP-B', $output);
    }

    public function test_historical_user_role_snapshot_null_is_warning_not_automatic_blocker(): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => null,
            'user_id' => null,
            'action' => 'HISTORICAL_TEST',
            'entity_type' => 'Test',
            'entity_id' => null,
            'old_values' => null,
            'new_values' => null,
            'ip_address' => null,
            'user_agent' => null,
            'actor_type' => 'USER',
            'actor_name_snapshot' => 'Nama Historis',
            'actor_role_snapshot' => null,
            'created_at' => now(),
        ]);

        $exitCode = Artisan::call('local-data:integrity-preflight', [
            '--scope' => 'core',
            '--format' => 'json',
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exitCode, $output);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $finding = collect($report['findings'])->first(
            fn (array $item): bool => $item['check'] === 'legacy_user_role_snapshot_not_backfilled'
        );

        $this->assertNotNull($finding);
        $this->assertSame('WARNING', $finding['status']);
        $this->assertSame(1, $finding['count']);
        $this->assertStringNotContainsString('Nama Historis', $output);
    }

    private function createTenant(string $code, string $nsm, string $npsn): Tenant
    {
        return Tenant::create([
            'name' => 'Madrasah '.$code,
            'code' => $code,
            'nsm' => $nsm,
            'npsn' => $npsn,
            'status' => 'ACTIVE',
        ]);
    }

    private function createTeacherProfile(Tenant $tenant, string $userId, string $nip, string $fullName): void
    {
        DB::table('teacher_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'tenant_id' => $tenant->id,
            'employee_identifier' => $nip,
            'employment_status' => 'PNS',
            'nip' => $nip,
            'nik' => null,
            'nuptk' => null,
            'full_name' => $fullName,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createUploader(Tenant $tenant, string $username): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'name' => 'Uploader Pengujian',
            'username' => $username,
            'email' => $username.'@example.test',
            'password' => 'not-used-in-preflight-test',
            'role' => 'STUDENT',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function tableCounts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
