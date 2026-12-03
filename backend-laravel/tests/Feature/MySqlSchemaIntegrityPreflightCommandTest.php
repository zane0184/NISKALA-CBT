<?php

namespace Tests\Feature;

use App\Services\Preflight\MySqlSchemaIntegrityInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use Tests\TestCase;

class MySqlSchemaIntegrityPreflightCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysql_schema_inspector_returns_metadata_and_a_stable_sha256_fingerprint_without_data_rows(): void
    {
        $before = [
            'migrations' => DB::table('migrations')->count(),
            'users' => DB::table('users')->count(),
        ];

        $exitCode = Artisan::call('schema:inspect-readonly', ['--format' => 'json']);
        $output = Artisan::output();
        $this->assertSame(0, $exitCode, $output);
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $after = [
            'migrations' => DB::table('migrations')->count(),
            'users' => DB::table('users')->count(),
        ];

        $this->assertSame(DB::connection()->getDatabaseName(), $report['database']);
        $this->assertMatchesRegularExpression('/^8\./', $report['server_version']);
        $this->assertTrue($report['read_only']);
        $this->assertFalse($report['data_rows_inspected']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $report['schema_fingerprint_sha256']);
        $this->assertGreaterThan(0, $report['summary']['tables_and_views']);
        $this->assertGreaterThan(0, $report['summary']['columns']);
        $this->assertContains('users', array_column($report['tables'], 'TABLE_NAME'));
        $this->assertNotEmpty($report['indexes']);
        $this->assertNotEmpty(array_filter($report['indexes'], static fn (array $index): bool => (int) $index['NON_UNIQUE'] === 0));
        $this->assertNotEmpty($report['foreign_keys']);
        $this->assertNotEmpty(array_filter($report['foreign_keys'], static fn (array $foreignKey): bool => count($foreignKey['columns']) > 1));

        foreach ($report['foreign_keys'] as $foreignKey) {
            $this->assertArrayHasKey('update_rule', $foreignKey);
            $this->assertArrayHasKey('delete_rule', $foreignKey);
            $this->assertNotEmpty($foreignKey['columns']);
            $this->assertNotEmpty($foreignKey['update_rule']);
            $this->assertNotEmpty($foreignKey['delete_rule']);
            $this->assertSame(
                range(1, count($foreignKey['columns'])),
                array_column($foreignKey['columns'], 'ordinal_position')
            );
        }

        $this->assertSame($before, $after, 'Schema inspection must not mutate application rows.');
        $this->assertArrayNotHasKey('rows', $report);
        $this->assertArrayNotHasKey('records', $report);

        $secondReport = app(MySqlSchemaIntegrityInspector::class)->inspect();
        $this->assertSame(
            $report['schema_fingerprint_sha256'],
            $secondReport['schema_fingerprint_sha256'],
            'Schema fingerprint must not depend on report generation time.'
        );
    }

    public function test_live_mysql_schema_matches_pr17_migration_contracts(): void
    {
        $report = app(MySqlSchemaIntegrityInspector::class)->inspect();

        $columnsByTable = [];
        foreach ($report['columns'] as $column) {
            $columnsByTable[$column['TABLE_NAME']][] = $column['COLUMN_NAME'];
        }

        foreach ([
            'question_versions' => ['metadata'],
            'question_docx_import_batches' => ['id', 'tenant_id', 'uploaded_by', 'teacher_subject_assignment_id', 'file_sha256'],
            'question_docx_import_items' => ['source_payload', 'repair_reasons', 'repaired_payload', 'repaired_by', 'repaired_at'],
            'school_profiles' => ['nsm', 'npsn', 'migration_source_id'],
            'audit_logs' => ['actor_type', 'actor_name_snapshot', 'actor_role_snapshot'],
        ] as $table => $expectedColumns) {
            foreach ($expectedColumns as $columnName) {
                $this->assertContains(
                    $columnName,
                    $columnsByTable[$table] ?? [],
                    "Expected migration column {$table}.{$columnName} is missing from MySQL metadata."
                );
            }
        }

        $uniqueIndexes = [];
        foreach ($report['indexes'] as $index) {
            if ((int) $index['NON_UNIQUE'] === 0) {
                $uniqueIndexes[] = $index['TABLE_NAME'].'|'.$index['INDEX_NAME'];
            }
        }

        foreach ([
            'question_docx_import_batches|question_docx_import_idempotency_uq',
            'question_docx_import_batches|qdib_id_tenant_uq',
            'question_docx_import_items|qdid_batch_sequence_uq',
            'school_profiles|school_profiles_nsm_unique',
            'school_profiles|school_profiles_npsn_unique',
            'school_profiles|school_profiles_migration_source_id_unique',
        ] as $expectedUniqueIndex) {
            $this->assertContains($expectedUniqueIndex, $uniqueIndexes);
        }

        $foreignKeys = [];
        foreach ($report['foreign_keys'] as $foreignKey) {
            $foreignKeys[$foreignKey['constraint_name']] = $foreignKey;
        }

        $this->assertSame('CASCADE', strtoupper($foreignKeys['qdib_tenant_fk']['delete_rule'] ?? ''));
        $this->assertSame('RESTRICT', strtoupper($foreignKeys['qdid_batch_tenant_fk']['delete_rule'] ?? ''));
        $this->assertSame('RESTRICT', strtoupper($foreignKeys['qdid_question_tenant_fk']['delete_rule'] ?? ''));

        $batchTenantColumns = $foreignKeys['qdid_batch_tenant_fk']['columns'] ?? [];
        $this->assertSame(['batch_id', 'tenant_id'], array_column($batchTenantColumns, 'column_name'));
        $this->assertSame(['id', 'tenant_id'], array_column($batchTenantColumns, 'referenced_column_name'));

        $questionTenantColumns = $foreignKeys['qdid_question_tenant_fk']['columns'] ?? [];
        $this->assertSame(['question_id', 'tenant_id'], array_column($questionTenantColumns, 'column_name'));
        $this->assertSame(['id', 'tenant_id'], array_column($questionTenantColumns, 'referenced_column_name'));

        $repairActorForeignKey = array_values(array_filter(
            $report['foreign_keys'],
            static fn (array $foreignKey): bool =>
                $foreignKey['table_name'] === 'question_docx_import_items'
                && count($foreignKey['columns']) === 1
                && $foreignKey['columns'][0]['column_name'] === 'repaired_by'
        ))[0] ?? null;

        $this->assertNotNull($repairActorForeignKey);
        $this->assertSame('SET NULL', strtoupper((string) $repairActorForeignKey['delete_rule']));
    }

    public function test_table_format_outputs_human_readable_summary_without_json_payload(): void
    {
        $exitCode = Artisan::call('schema:inspect-readonly', ['--format' => 'table']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('SHA-256 fingerprint', $output);
        $this->assertStringContainsString('Inspeksi metadata selesai', $output);
        $this->assertStringNotContainsString('"schema_fingerprint_sha256"', $output);
    }

    public function test_invalid_output_format_fails_before_inspecting_database(): void
    {
        $exitCode = Artisan::call('schema:inspect-readonly', ['--format' => 'xml']);

        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString('Format tidak valid', Artisan::output());
    }

    public function test_inspector_rejects_mariadb_even_when_pdo_reports_mysql_driver(): void
    {
        $connection = \Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('mysql');
        $connection->shouldReceive('selectOne')
            ->once()
            ->with('SELECT VERSION() AS server_version')
            ->andReturn((object) ['server_version' => '10.11.8-MariaDB']);

        DB::shouldReceive('connection')
            ->once()
            ->with('mysql')
            ->andReturn($connection);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tidak menerima MariaDB');

        app(MySqlSchemaIntegrityInspector::class)->inspect('mysql');
    }

    public function test_inspector_rejects_non_mysql_connections(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('hanya mendukung koneksi MySQL 8');

        app(MySqlSchemaIntegrityInspector::class)->inspect('sqlite');
    }
}
