<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $identityIndexes = [
        ['table' => 'users', 'column' => 'username', 'name' => 'users_username_global_unique'],
        ['table' => 'users', 'column' => 'email', 'name' => 'users_email_global_unique'],
        ['table' => 'teacher_profiles', 'column' => 'nip', 'name' => 'teacher_profiles_nip_global_unique'],
        ['table' => 'teacher_profiles', 'column' => 'nik', 'name' => 'teacher_profiles_nik_global_unique'],
        ['table' => 'teacher_profiles', 'column' => 'nuptk', 'name' => 'teacher_profiles_nuptk_global_unique'],
        ['table' => 'student_profiles', 'column' => 'nisn', 'name' => 'student_profiles_nisn_global_unique'],
    ];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException("Global account identity indexes do not support database driver [{$driver}].");
        }

        // Complete all schema, whitespace, duplicate, and index-definition checks
        // before the first DDL statement. Never normalize or rewrite account data.
        foreach ($this->identityIndexes as $identity) {
            $table = $identity['table'];
            $column = $identity['column'];

            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                throw new RuntimeException("Global account identity migration requires {$table}.{$column}.");
            }

            $blank = $this->hasWhitespaceOnlyIdentity($table, $column);
            if ($blank) {
                throw new RuntimeException("Global account identity migration blocked: blank or whitespace-only {$table}.{$column} values must be reconciled to NULL.");
            }
            $padded = $this->hasWhitespacePaddedIdentity($table, $column);
            if ($padded) {
                throw new RuntimeException("Global account identity migration blocked: whitespace-padded {$table}.{$column} values require manual reconciliation.");
            }

            // GROUP BY the actual column, not LOWER/TRIM(column), so MySQL uses
            // the same column collation semantics as the unique index itself.
            // No deleted_at filter: soft-deleted identities remain reserved.
            $duplicate = DB::table($table)
                ->select($column)
                ->whereNotNull($column)
                ->groupBy($column)
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($duplicate) {
                throw new RuntimeException(
                    "Global account identity migration blocked: duplicate {$table}.{$column} values exist across records. Reconcile without merging or deleting history."
                );
            }

            $existing = $this->findIndex($table, $identity['name']);
            if ($existing && !$this->hasExactIndexDefinition($table, $column, $identity['name'], $existing)) {
                throw new RuntimeException("Global account identity migration blocked: index {$identity['name']} exists with a different definition.");
            }
        }

        // All checks passed. Keep the existing tenant-scoped indexes and FKs;
        // these global indexes are additive and can be safely resumed if DDL
        // stops after one or more indexes have been created.
        foreach ($this->identityIndexes as $identity) {
            $existing = $this->findIndex($identity['table'], $identity['name']);

            if (!$existing) {
                Schema::table($identity['table'], function (Blueprint $table) use ($identity): void {
                    $table->unique($identity['column'], $identity['name']);
                });
            }
        }
    }

    /**
     * Treat common ASCII whitespace characters consistently across supported
     * test/runtime drivers. MySQL 8 uses ICU POSIX whitespace classes; SQLite
     * TRIM accepts an explicit character set as its second argument.
     */
    private function hasWhitespaceOnlyIdentity(string $table, string $column): bool
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $pattern = DB::connection()->getPdo()->quote('^[[:space:]]*$');
            return DB::table($table)->whereNotNull($column)
                ->whereRaw('REGEXP_LIKE(' . $column . ', ' . $pattern . ')')->exists();
        }
        return DB::table($table)->whereNotNull($column)
            ->whereRaw("TRIM(" . $column . ", char(9) || char(10) || char(11) || char(12) || char(13) || ' ') = ''")->exists();
    }

    private function hasWhitespacePaddedIdentity(string $table, string $column): bool
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $pattern = DB::connection()->getPdo()->quote('^[[:space:]]|[[:space:]]$');
            return DB::table($table)->whereNotNull($column)
                ->whereRaw('REGEXP_LIKE(' . $column . ', ' . $pattern . ')')->exists();
        }
        return DB::table($table)->whereNotNull($column)
            ->whereRaw("LENGTH(" . $column . ") <> LENGTH(TRIM(" . $column . ", char(9) || char(10) || char(11) || char(12) || char(13) || ' '))")->exists();
    }

    /**
     * MySQL's Schema::getIndexes() omits prefix length metadata. Inspect
     * information_schema as well so a unique prefix index cannot masquerade
     * as the required full-column invariant.
     */
    private function findIndex(string $table, string $name): ?array
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return collect(Schema::getIndexes($table))->firstWhere('name', $name);
        }

        // SHOW INDEX sees both persistent and session-local temporary tables.
        // The table names come only from this migration's fixed identity map.
        $rows = collect(DB::select("SHOW INDEX FROM `{$table}`"))
            ->where('Key_name', $name)
            ->sortBy('Seq_in_index')
            ->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $first = $rows->first();
        return [
            'name' => $name,
            'unique' => (int) $first->Non_unique === 0,
            'columns' => $rows->pluck('Column_name')->all(),
            'sub_parts' => $rows->pluck('Sub_part')->all(),
            'index_type' => strtoupper((string) $first->Index_type),
        ];
    }

    private function hasExactIndexDefinition(string $table, string $column, string $name, array $schemaIndex): bool
    {
        if (!($schemaIndex['unique'] ?? false) || ($schemaIndex['columns'] ?? []) !== [$column]) {
            return false;
        }

        if (DB::connection()->getDriverName() !== 'mysql') {
            return true;
        }

        return ($schemaIndex['sub_parts'] ?? []) === [null]
            && ($schemaIndex['index_type'] ?? null) === 'BTREE';
    }
    public function down(): void
    {
        throw new LogicException(
            'Global account identity uniqueness is a forward-only security invariant and cannot be rolled back automatically.'
        );
    }
};
