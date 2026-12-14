<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LocalAccountIdentifierCollationSemanticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_preflight_lower_trim_comparison_never_misses_unique_index_collisions(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Identifier collation semantics are verified against MySQL 8 only.');
        }

        $identifierColumns = [
            ['users', 'username'],
            ['users', 'email'],
            ['teacher_profiles', 'nip'],
            ['teacher_profiles', 'nik'],
            ['teacher_profiles', 'nuptk'],
            ['student_profiles', 'nisn'],
        ];

        $collations = [];
        foreach ($identifierColumns as [$table, $column]) {
            $metadata = DB::selectOne(
                'SELECT CHARACTER_SET_NAME, COLLATION_NAME
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column]
            );

            $this->assertNotNull($metadata, "Missing schema metadata for {$table}.{$column}.");
            $this->assertSame('utf8mb4', $metadata->CHARACTER_SET_NAME, "{$table}.{$column} must use utf8mb4.");
            $collation = (string) $metadata->COLLATION_NAME;
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $collation);
            $collations[$collation] = true;
        }

        $pairs = [
            ['AdminUser', 'adminuser'],
            ['resume', 'résumé'],
            ['akun', 'akun '],
            ['akun', ' akun'],
            ["é", "e\u{0301}"],
        ];

        foreach (array_keys($collations) as $collation) {
            foreach ($pairs as [$left, $right]) {
                DB::statement('DROP TEMPORARY TABLE IF EXISTS local_identifier_preflight_probe');
                DB::statement(
                    "CREATE TEMPORARY TABLE local_identifier_preflight_probe (
                        id TINYINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        value VARCHAR(255) CHARACTER SET utf8mb4 COLLATE {$collation} NOT NULL
                    ) ENGINE=InnoDB"
                );
                DB::table('local_identifier_preflight_probe')->insert([
                    ['value' => $left],
                    ['value' => $right],
                ]);

                $normalized = DB::selectOne(
                    'SELECT LOWER(TRIM(MAX(CASE WHEN id = 1 THEN value END)))
                            = LOWER(TRIM(MAX(CASE WHEN id = 2 THEN value END))) AS same_value
                     FROM local_identifier_preflight_probe'
                );
                $preflightGroupsTogether = (bool) ($normalized->same_value ?? false);

                DB::statement('DROP TEMPORARY TABLE local_identifier_preflight_probe');
                DB::statement(
                    "CREATE TEMPORARY TABLE local_identifier_preflight_probe (
                        value VARCHAR(255) CHARACTER SET utf8mb4 COLLATE {$collation} NOT NULL,
                        UNIQUE KEY local_identifier_probe_unique (value)
                    ) ENGINE=InnoDB"
                );
                DB::table('local_identifier_preflight_probe')->insert(['value' => $left]);

                $uniqueIndexRejectsPair = false;
                try {
                    DB::table('local_identifier_preflight_probe')->insert(['value' => $right]);
                } catch (QueryException) {
                    $uniqueIndexRejectsPair = true;
                }

                $this->assertFalse(
                    $uniqueIndexRejectsPair && !$preflightGroupsTogether,
                    "Preflight LOWER(TRIM()) missed a unique-index collision for collation {$collation}."
                );

                DB::statement('DROP TEMPORARY TABLE local_identifier_preflight_probe');
            }
        }
    }

    public function test_mysql_unique_indexes_preserve_multiple_null_identifier_values(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Nullable unique-index semantics are verified against MySQL 8 only.');
        }

        $metadata = DB::selectOne(
            "SELECT COLLATION_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'username'"
        );
        $this->assertNotNull($metadata);
        $collation = (string) $metadata->COLLATION_NAME;
        $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $collation);

        DB::statement('DROP TEMPORARY TABLE IF EXISTS local_identifier_nullable_probe');
        DB::statement(
            "CREATE TEMPORARY TABLE local_identifier_nullable_probe (
                tenant_id CHAR(36) NOT NULL,
                username VARCHAR(80) CHARACTER SET utf8mb4 COLLATE {$collation} NULL,
                email VARCHAR(255) CHARACTER SET utf8mb4 COLLATE {$collation} NULL,
                UNIQUE KEY local_identifier_username_unique (tenant_id, username),
                UNIQUE KEY local_identifier_email_unique (tenant_id, email)
            ) ENGINE=InnoDB"
        );

        $tenantId = '00000000-0000-4000-8000-000000000001';
        DB::table('local_identifier_nullable_probe')->insert([
            ['tenant_id' => $tenantId, 'username' => null, 'email' => null],
            ['tenant_id' => $tenantId, 'username' => null, 'email' => null],
        ]);

        $this->assertSame(2, DB::table('local_identifier_nullable_probe')->count());
        DB::statement('DROP TEMPORARY TABLE local_identifier_nullable_probe');
    }
}
