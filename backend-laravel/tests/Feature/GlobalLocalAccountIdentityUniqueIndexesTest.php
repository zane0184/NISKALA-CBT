<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class GlobalLocalAccountIdentityUniqueIndexesTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_03_100001_add_global_local_account_identity_unique_indexes.php';

    public function test_all_six_global_identity_indexes_exist_with_exact_single_column_definitions(): void
    {
        $expected = [
            ['users', 'username', 'users_username_global_unique'],
            ['users', 'email', 'users_email_global_unique'],
            ['teacher_profiles', 'nip', 'teacher_profiles_nip_global_unique'],
            ['teacher_profiles', 'nik', 'teacher_profiles_nik_global_unique'],
            ['teacher_profiles', 'nuptk', 'teacher_profiles_nuptk_global_unique'],
            ['student_profiles', 'nisn', 'student_profiles_nisn_global_unique'],
        ];

        foreach ($expected as [$table, $column, $name]) {
            $index = collect(Schema::getIndexes($table))->firstWhere('name', $name);
            $this->assertNotNull($index, "Missing global unique index {$name}.");
            $this->assertTrue((bool) ($index['unique'] ?? false), "{$name} must be unique.");
            $this->assertSame([$column], $index['columns'] ?? [], "{$name} must cover only {$column}.");
        }
    }

    public function test_user_username_and_email_are_unique_across_tenants(): void
    {
        $tenantA = $this->createTenant(1);
        $tenantB = $this->createTenant(2);

        $this->createUser($tenantA, 'same.username', 'first@example.test');
        $this->assertUniqueViolation(
            fn () => $this->createUser($tenantB, 'same.username', 'second@example.test'),
            'users_username_global_unique'
        );

        $this->createUser($tenantA, 'different.username', 'shared@example.test');
        $this->assertUniqueViolation(
            fn () => $this->createUser($tenantB, 'another.username', 'shared@example.test'),
            'users_email_global_unique'
        );
    }

    public function test_teacher_nip_nik_and_nuptk_are_unique_across_tenants(): void
    {
        $tenantA = $this->createTenant(3);
        $tenantB = $this->createTenant(4);

        $nip = '198801012010011241';
        $nipUserA = $this->createUser($tenantA, 'guru.nip.a', 'guru.nip.a@example.test');
        $nipUserB = $this->createUser($tenantB, 'guru.nip.b', 'guru.nip.b@example.test');
        $this->createTeacherProfile($tenantA, $nipUserA, 'PNS', $nip, null, null);
        $this->assertUniqueViolation(
            fn () => $this->createTeacherProfile($tenantB, $nipUserB, 'PNS', $nip, null, null),
            'teacher_profiles_nip_global_unique'
        );

        $nik = '3201010101010001';
        $nikUserA = $this->createUser($tenantA, 'guru.nik.a', 'guru.nik.a@example.test');
        $nikUserB = $this->createUser($tenantB, 'guru.nik.b', 'guru.nik.b@example.test');
        $this->createTeacherProfile($tenantA, $nikUserA, 'HONORER', null, $nik, null);
        $this->assertUniqueViolation(
            fn () => $this->createTeacherProfile($tenantB, $nikUserB, 'HONORER', null, $nik, null),
            'teacher_profiles_nik_global_unique'
        );

        $nuptk = '1234567890123456';
        $nuptkUserA = $this->createUser($tenantA, 'guru.nuptk.a', 'guru.nuptk.a@example.test');
        $nuptkUserB = $this->createUser($tenantB, 'guru.nuptk.b', 'guru.nuptk.b@example.test');
        $this->createTeacherProfile($tenantA, $nuptkUserA, 'PNS', '198801012010011242', null, $nuptk);
        $this->assertUniqueViolation(
            fn () => $this->createTeacherProfile($tenantB, $nuptkUserB, 'PNS', '198801012010011243', null, $nuptk),
            'teacher_profiles_nuptk_global_unique'
        );
    }

    public function test_student_nisn_is_unique_across_tenants(): void
    {
        $tenantA = $this->createTenant(5);
        $tenantB = $this->createTenant(6);
        $nisn = '0012345678';

        $studentA = $this->createUser($tenantA, 'siswa.nisn.a', 'siswa.nisn.a@example.test');
        $studentB = $this->createUser($tenantB, 'siswa.nisn.b', 'siswa.nisn.b@example.test');

        $this->createStudentProfile($tenantA, $studentA, $nisn);
        $this->assertUniqueViolation(
            fn () => $this->createStudentProfile($tenantB, $studentB, $nisn),
            'student_profiles_nisn_global_unique'
        );
    }

    public function test_multiple_null_values_remain_allowed_for_nullable_global_unique_columns(): void
    {
        $tenant = $this->createTenant(7);

        $this->createUser($tenant, null, null);
        $this->createUser($tenant, null, null);

        $teacherA = $this->createUser($tenant, 'guru.null.a', 'guru.null.a@example.test');
        $teacherB = $this->createUser($tenant, 'guru.null.b', 'guru.null.b@example.test');

        $this->createTeacherProfile($tenant, $teacherA, 'PNS', '198801012010011244', null, null);
        $this->createTeacherProfile($tenant, $teacherB, 'PNS', '198801012010011245', null, null);

        $this->assertSame(2, DB::table('users')->where('tenant_id', $tenant)->whereNull('username')->whereNull('email')->count());
        $this->assertSame(2, DB::table('teacher_profiles')->where('tenant_id', $tenant)->whereNull('nik')->whereNull('nuptk')->count());
    }

    public function test_migration_blocks_duplicate_identity_even_when_one_row_is_soft_deleted_before_any_ddl(): void
    {
        $this->createTemporaryUsersTable();

        try {
            DB::table('users')->insert([
                [
                    'tenant_id' => '00000000-0000-4000-8000-000000000001',
                    'username' => 'duplicate.history',
                    'email' => 'old@example.test',
                    'deleted_at' => now(),
                ],
                [
                    'tenant_id' => '00000000-0000-4000-8000-000000000002',
                    'username' => 'duplicate.history',
                    'email' => 'new@example.test',
                    'deleted_at' => null,
                ],
            ]);

            $migration = require database_path('migrations/' . self::MIGRATION);
            try {
                $migration->up();
                $this->fail('Global identity migration must reject duplicate history before DDL.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('duplicate users.username', $exception->getMessage());
                $this->assertStringNotContainsString('duplicate.history', $exception->getMessage());
            }
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS users');
        }
    }

    public function test_migration_blocks_blank_or_padded_identifiers_without_normalizing_them(): void
    {
        $this->createTemporaryUsersTable();

        try {
            DB::table('users')->insert([
                'tenant_id' => '00000000-0000-4000-8000-000000000003',
                'username' => 'canonical.username',
                'email' => ' padded@example.test ',
                'deleted_at' => null,
            ]);

            $migration = require database_path('migrations/' . self::MIGRATION);
            try {
                $migration->up();
                $this->fail('Global identity migration must reject padded values.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('whitespace-padded users.email', $exception->getMessage());
                $this->assertStringNotContainsString('padded@example.test', $exception->getMessage());
            }

            $this->assertSame(
                ' padded@example.test ',
                DB::table('users')->value('email'),
                'Preflight must not trim or rewrite source values.'
            );
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS users');
        }
    }

    public function test_migration_blocks_tab_and_newline_only_identifiers_before_ddl(): void
    {
        $this->createTemporaryUsersTable();
        $schema = DB::connection()->getSchemaBuilder();
        $before = $schema->getIndexes('teacher_profiles');
        try {
            DB::table('users')->insert([
                'tenant_id' => '00000000-0000-4000-8000-000000000004',
                'username' => "\t\n",
                'email' => null,
                'deleted_at' => null,
            ]);
            $migration = require database_path('migrations/' . self::MIGRATION);
            try {
                $migration->up();
                $this->fail('Whitespace-only identifiers must be rejected before DDL.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('blank or whitespace-only users.username', $exception->getMessage());
            }
            $this->assertSame($before, $schema->getIndexes('teacher_profiles'), 'No DDL may run after whitespace preflight fails.');
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS users');
        }
    }

    public function test_migration_blocks_tab_padded_identifiers_without_normalizing_them(): void
    {
        $this->createTemporaryUsersTable();
        $value = "\t padded@example.test";
        try {
            DB::table('users')->insert([
                'tenant_id' => '00000000-0000-4000-8000-000000000005',
                'username' => 'canonical.username',
                'email' => $value,
                'deleted_at' => null,
            ]);
            $migration = require database_path('migrations/' . self::MIGRATION);
            try {
                $migration->up();
                $this->fail('Tab-padded identifiers must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('whitespace-padded users.email', $exception->getMessage());
            }
            $this->assertSame($value, DB::table('users')->value('email'));
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS users');
        }
    }

    public function test_migration_rejects_existing_target_index_with_wrong_column_before_any_ddl(): void
    {
        $this->createTemporaryUsersTable();
        $schema = DB::connection()->getSchemaBuilder();
        $before = $schema->getIndexes('teacher_profiles');
        try {
            DB::statement('CREATE UNIQUE INDEX users_username_global_unique ON users (email)');
            $migration = require database_path('migrations/' . self::MIGRATION);
            try {
                $migration->up();
                $this->fail('A target index with a different column must fail closed.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('users_username_global_unique exists with a different definition', $exception->getMessage());
            }
            $this->assertSame($before, $schema->getIndexes('teacher_profiles'), 'No DDL may run before all preflight checks pass.');
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS users');
        }
    }

    public function test_mysql_migration_rejects_unique_prefix_index_as_not_exact_definition(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL prefix index metadata is specific to MySQL.');
        }
        $this->createTemporaryUsersTable();
        $schema = DB::connection()->getSchemaBuilder();
        $before = $schema->getIndexes('teacher_profiles');
        try {
            DB::statement('CREATE UNIQUE INDEX users_username_global_unique ON users (username(10))');
            $migration = require database_path('migrations/' . self::MIGRATION);
            try {
                $migration->up();
                $this->fail('A unique prefix index must not satisfy the full-column invariant.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('users_username_global_unique exists with a different definition', $exception->getMessage());
            }
            $this->assertSame($before, $schema->getIndexes('teacher_profiles'), 'No DDL may run after a mismatched prefix index is detected.');
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS users');
        }
    }
    public function test_migration_is_idempotent_when_exact_global_indexes_already_exist(): void
    {
        $migration = require database_path('migrations/' . self::MIGRATION);
        $migration->up();

        $this->test_all_six_global_identity_indexes_exist_with_exact_single_column_definitions();
    }

    private function createTemporaryUsersTable(): void
    {
        DB::statement('DROP TEMPORARY TABLE IF EXISTS users');
        DB::statement(
            'CREATE TEMPORARY TABLE users (
                tenant_id CHAR(36) NOT NULL,
                username VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
                email VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
                deleted_at DATETIME NULL
            ) ENGINE=InnoDB'
        );
    }

    private function createTenant(int $number): string
    {
        $id = (string) Str::uuid();
        DB::table('tenants')->insert([
            'id' => $id,
            'name' => 'Madrasah Unique ' . $number,
            'code' => 'MI-GLOBAL-' . $number,
            'nsm' => str_pad((string) (700000000000 + $number), 12, '0', STR_PAD_LEFT),
            'npsn' => str_pad((string) (70000000 + $number), 8, '0', STR_PAD_LEFT),
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function createUser(string $tenantId, ?string $username, ?string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'name' => 'Pengguna Global Unique',
            'username' => $username,
            'email' => $email,
            'password' => 'not-used-in-index-test',
            'role' => 'STUDENT',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function createTeacherProfile(
        string $tenantId,
        string $userId,
        string $employmentStatus,
        ?string $nip,
        ?string $nik,
        ?string $nuptk
    ): void {
        $employeeIdentifier = $employmentStatus === 'HONORER' ? $nik : $nip;

        DB::table('teacher_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'tenant_id' => $tenantId,
            'employee_identifier' => $employeeIdentifier,
            'employment_status' => $employmentStatus,
            'nip' => $nip,
            'nik' => $nik,
            'nuptk' => $nuptk,
            'full_name' => 'Guru Global Unique',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createStudentProfile(string $tenantId, string $userId, string $nisn): void
    {
        DB::table('student_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'tenant_id' => $tenantId,
            'nis' => 'NIS-GLOBAL-' . substr($nisn, -4),
            'nisn' => $nisn,
            'full_name' => 'Siswa Global Unique',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertUniqueViolation(callable $callback, string $indexName): void
    {
        try {
            $callback();
            $this->fail("Expected global unique index {$indexName} to reject the duplicate.");
        } catch (QueryException $exception) {
            $this->assertStringContainsString($indexName, $exception->getMessage());
        }
    }
}
