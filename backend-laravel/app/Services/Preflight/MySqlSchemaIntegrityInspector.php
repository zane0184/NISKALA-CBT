<?php

namespace App\Services\Preflight;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class MySqlSchemaIntegrityInspector
{
    public function inspect(?string $connectionName = null): array
    {
        $connection = DB::connection($connectionName);
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Schema inspector hanya mendukung koneksi MySQL 8.');
        }

        $serverVersion = (string) $connection->selectOne('SELECT VERSION() AS server_version')->server_version;
        $normalizedServerVersion = strtolower($serverVersion);
        if (str_contains($normalizedServerVersion, 'mariadb')
            || preg_match('/^(\d+)\.(\d+)/', $serverVersion, $matches) !== 1
            || (int) $matches[1] < 8) {
            throw new RuntimeException('Schema inspector mensyaratkan MySQL versi 8 atau lebih baru dan tidak menerima MariaDB.');
        }

        $schemaName = $connection->selectOne('SELECT DATABASE() AS schema_name')->schema_name;
        if (!is_string($schemaName) || $schemaName === '') {
            throw new RuntimeException('Koneksi MySQL tidak memilih database aktif.');
        }

        $informationSchemaColumns = $this->rows(
            $connection,
            "SELECT TABLE_NAME, COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = 'information_schema'
               AND TABLE_NAME IN ('TABLE_CONSTRAINTS', 'STATISTICS')"
        );

        $available = [];
        foreach ($informationSchemaColumns as $column) {
            $available[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
        }

        $constraintSelect = isset($available['TABLE_CONSTRAINTS']['ENFORCED'])
            ? 'CONSTRAINT_NAME, CONSTRAINT_TYPE, ENFORCED'
            : 'CONSTRAINT_NAME, CONSTRAINT_TYPE, NULL AS ENFORCED';

        $statisticsExpression = isset($available['STATISTICS']['EXPRESSION'])
            ? 'EXPRESSION'
            : 'NULL AS EXPRESSION';

        $tables = $this->rows(
            $connection,
            'SELECT TABLE_NAME, TABLE_TYPE, ENGINE, ROW_FORMAT, TABLE_COLLATION, CREATE_OPTIONS
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME',
            [$schemaName]
        );

        $columns = $this->rows(
            $connection,
            'SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE,
                    COLUMN_DEFAULT, EXTRA, COLUMN_KEY, CHARACTER_SET_NAME, COLLATION_NAME,
                    GENERATION_EXPRESSION
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME, ORDINAL_POSITION',
            [$schemaName]
        );

        $indexes = $this->rows(
            $connection,
            "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME,
                    COLLATION, SUB_PART, NULLABLE, INDEX_TYPE, COMMENT, INDEX_COMMENT,
                    {$statisticsExpression}
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
            [$schemaName]
        );

        $constraints = $this->rows(
            $connection,
            "SELECT TABLE_NAME, {$constraintSelect}
             FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = ?
             ORDER BY TABLE_NAME, CONSTRAINT_NAME",
            [$schemaName]
        );

        $foreignKeyColumns = $this->rows(
            $connection,
            'SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, ORDINAL_POSITION,
                    POSITION_IN_UNIQUE_CONSTRAINT, REFERENCED_TABLE_SCHEMA,
                    REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = ?
               AND REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION',
            [$schemaName]
        );

        $referentialRules = $this->rows(
            $connection,
            'SELECT TABLE_NAME, CONSTRAINT_NAME, UNIQUE_CONSTRAINT_NAME,
                    MATCH_OPTION, UPDATE_RULE, DELETE_RULE
             FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = ?
             ORDER BY TABLE_NAME, CONSTRAINT_NAME',
            [$schemaName]
        );

        $checks = [];
        $warnings = [];
        if (isset($available['TABLE_CONSTRAINTS']['CONSTRAINT_TYPE'])) {
            $checkTableExists = $connection->selectOne(
                "SELECT COUNT(*) AS aggregate
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = 'information_schema'
                   AND TABLE_NAME = 'CHECK_CONSTRAINTS'"
            );
            if ((int) $checkTableExists->aggregate > 0) {
                $checkEnforcedSelect = isset($available['TABLE_CONSTRAINTS']['ENFORCED'])
                    ? 'tc.ENFORCED'
                    : 'NULL AS ENFORCED';
                $checks = $this->rows(
                    $connection,
                    "SELECT tc.TABLE_NAME, tc.CONSTRAINT_NAME, {$checkEnforcedSelect}, cc.CHECK_CLAUSE
                     FROM information_schema.TABLE_CONSTRAINTS tc
                     INNER JOIN information_schema.CHECK_CONSTRAINTS cc
                       ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
                      AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
                     WHERE tc.CONSTRAINT_SCHEMA = ?
                       AND tc.CONSTRAINT_TYPE = 'CHECK'
                     ORDER BY tc.TABLE_NAME, tc.CONSTRAINT_NAME",
                    [$schemaName]
                );
            } else {
                $warnings[] = 'Metadata CHECK_CONSTRAINTS tidak tersedia pada server ini.';
            }
        }

        $foreignKeys = $this->groupForeignKeys($foreignKeyColumns, $referentialRules);
        $indexCount = count(array_unique(array_map(
            static fn (array $index): string => $index['TABLE_NAME'].'|'.$index['INDEX_NAME'],
            $indexes
        )));
        $normalized = [
            'tables' => $tables,
            'columns' => $columns,
            'indexes' => $indexes,
            'constraints' => $constraints,
            'foreign_keys' => $foreignKeys,
            'checks' => $checks,
        ];

        $canonical = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            'report_version' => 1,
            'database' => $schemaName,
            'server_version' => $serverVersion,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'tables_and_views' => count($tables),
                'columns' => count($columns),
                'indexes' => $indexCount,
                'constraints' => count($constraints),
                'foreign_keys' => count($foreignKeys),
                'check_constraints' => count($checks),
            ],
            'schema_fingerprint_sha256' => hash('sha256', $canonical),
            'tables' => $tables,
            'columns' => $columns,
            'indexes' => $indexes,
            'constraints' => $constraints,
            'foreign_keys' => $foreignKeys,
            'checks' => $checks,
            'warnings' => $warnings,
            'read_only' => true,
            'data_rows_inspected' => false,
        ];
    }

    private function rows($connection, string $sql, array $bindings = []): array
    {
        return array_map(
            static fn (object $row): array => (array) $row,
            $connection->select($sql, $bindings)
        );
    }

    private function groupForeignKeys(array $columns, array $rules): array
    {
        $ruleMap = [];
        foreach ($rules as $rule) {
            $ruleMap[$rule['TABLE_NAME'].'|'.$rule['CONSTRAINT_NAME']] = $rule;
        }

        $grouped = [];
        foreach ($columns as $column) {
            $key = $column['TABLE_NAME'].'|'.$column['CONSTRAINT_NAME'];
            if (!isset($grouped[$key])) {
                $rule = $ruleMap[$key] ?? [];
                $grouped[$key] = [
                    'table_name' => $column['TABLE_NAME'],
                    'constraint_name' => $column['CONSTRAINT_NAME'],
                    'referenced_table_schema' => $column['REFERENCED_TABLE_SCHEMA'],
                    'referenced_table_name' => $column['REFERENCED_TABLE_NAME'],
                    'unique_constraint_name' => $rule['UNIQUE_CONSTRAINT_NAME'] ?? null,
                    'match_option' => $rule['MATCH_OPTION'] ?? null,
                    'update_rule' => $rule['UPDATE_RULE'] ?? null,
                    'delete_rule' => $rule['DELETE_RULE'] ?? null,
                    'columns' => [],
                ];
            }

            $grouped[$key]['columns'][] = [
                'ordinal_position' => (int) $column['ORDINAL_POSITION'],
                'column_name' => $column['COLUMN_NAME'],
                'referenced_column_name' => $column['REFERENCED_COLUMN_NAME'],
                'position_in_unique_constraint' => $column['POSITION_IN_UNIQUE_CONSTRAINT'] === null
                    ? null
                    : (int) $column['POSITION_IN_UNIQUE_CONSTRAINT'],
            ];
        }

        return array_values($grouped);
    }
}
