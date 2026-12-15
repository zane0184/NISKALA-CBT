<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('tenant_learning_outcomes')) {
            return;
        }

        $columnsToMakeNullable = array_values(array_filter(
            [
                'teacher_subject_assignment_id',
                'author_user_id',
                'academic_year_id',
                'semester_id',
                'tenant_curriculum_registration_id',
            ],
            fn (string $column): bool => Schema::hasColumn('tenant_learning_outcomes', $column)
        ));

        if ($columnsToMakeNullable !== []) {
            Schema::table('tenant_learning_outcomes', function (Blueprint $table) use ($columnsToMakeNullable): void {
                foreach ($columnsToMakeNullable as $column) {
                    $table->uuid($column)->nullable()->change();
                }
            });
        }

        // Standalone installations link mappings to outcomes by primary IDs,
        // not by legacy tenant/curriculum/assignment scope tuples.
        $this->replaceWithSingleColumnNullOnDeleteForeignKey(
            'assessment_curriculum_mappings',
            'tenant_learning_outcome_id',
            'tenant_learning_outcomes',
            'acm_tenant_learning_outcome_fk'
        );

        // CP references use the same standalone rule. Deleting a CP detaches
        // the mapping rather than deleting the mapping record.
        $this->replaceWithSingleColumnNullOnDeleteForeignKey(
            'assessment_curriculum_mappings',
            'multi_learning_outcome_id',
            'multi_learning_outcomes',
            'acm_multi_learning_outcome_fk'
        );
    }

    private function replaceWithSingleColumnNullOnDeleteForeignKey(
        string $tableName,
        string $columnName,
        string $referencedTable,
        string $foreignKeyName
    ): void {
        if (!Schema::hasTable($tableName)
            || !Schema::hasTable($referencedTable)
            || !Schema::hasColumn($tableName, $columnName)
            || !Schema::hasColumn($referencedTable, 'id')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($columnName): void {
            $table->uuid($columnName)->nullable()->change();
        });

        foreach ($this->foreignKeysReferencingColumn($tableName, $columnName, $referencedTable) as $existingForeignKey) {
            Schema::table($tableName, function (Blueprint $table) use ($existingForeignKey): void {
                $table->dropForeign($existingForeignKey);
            });
        }

        Schema::table($tableName, function (Blueprint $table) use ($columnName, $referencedTable, $foreignKeyName): void {
            $table->foreign($columnName, $foreignKeyName)
                ->references('id')
                ->on($referencedTable)
                ->nullOnDelete();
        });
    }

    /**
     * Detect legacy composite constraints through MySQL metadata. SQLite
     * metadata is used for the local test database.
     *
     * @return array<int, string>
     */
    private function foreignKeysReferencingColumn(
        string $tableName,
        string $columnName,
        string $referencedTable
    ): array {
        if (DB::getDriverName() === 'mysql') {
            return DB::table('information_schema.KEY_COLUMN_USAGE')
                ->select('CONSTRAINT_NAME')
                ->where('CONSTRAINT_SCHEMA', DB::raw('DATABASE()'))
                ->where('TABLE_NAME', $tableName)
                ->where('COLUMN_NAME', $columnName)
                ->where('REFERENCED_TABLE_NAME', $referencedTable)
                ->groupBy('CONSTRAINT_NAME')
                ->pluck('CONSTRAINT_NAME')
                ->map(static fn ($name): string => (string) $name)
                ->all();
        }

        return collect(Schema::getForeignKeys($tableName))
            ->filter(static fn (array $foreignKey): bool =>
                in_array($columnName, $foreignKey['columns'] ?? [], true)
                && ($foreignKey['foreign_table'] ?? null) === $referencedTable
            )
            ->map(static fn (array $foreignKey): string => (string) $foreignKey['name'])
            ->values()
            ->all();
    }

    public function down(): void
    {
        if (!Schema::hasTable('tenant_learning_outcomes')) {
            return;
        }

        $columnsToRestore = array_values(array_filter(
            [
                'teacher_subject_assignment_id',
                'author_user_id',
                'academic_year_id',
                'tenant_curriculum_registration_id',
            ],
            fn (string $column): bool => Schema::hasColumn('tenant_learning_outcomes', $column)
        ));

        foreach ($columnsToRestore as $column) {
            if (DB::table('tenant_learning_outcomes')->whereNull($column)->exists()) {
                throw new \RuntimeException(
                    "Cannot make tenant_learning_outcomes.{$column} NOT NULL while NULL values exist."
                );
            }
        }

        if (Schema::hasTable('assessment_curriculum_mappings')
            && Schema::hasColumn('assessment_curriculum_mappings', 'multi_learning_outcome_id')
            && DB::table('assessment_curriculum_mappings')->whereNull('multi_learning_outcome_id')->exists()) {
            throw new \RuntimeException(
                'Cannot restore multi_learning_outcome_id as NOT NULL while NULL mapping references exist.'
            );
        }

        // Restore the historical constraints only on an explicit rollback.
        // This may be unsuitable for KBC master outcomes, so validation below
        // fails safely rather than silently accepting an invalid scope tuple.
        if (Schema::hasTable('assessment_curriculum_mappings')) {
            $this->replaceWithCompositeOutcomeForeignKeys();
        }

        if ($columnsToRestore !== []) {
            Schema::table('tenant_learning_outcomes', function (Blueprint $table) use ($columnsToRestore): void {
                foreach ($columnsToRestore as $column) {
                    $table->uuid($column)->nullable(false)->change();
                }
            });
        }
    }

    private function replaceWithCompositeOutcomeForeignKeys(): void
    {
        $tableName = 'assessment_curriculum_mappings';

        if (Schema::hasColumn($tableName, 'tenant_learning_outcome_id')
            && Schema::hasTable('tenant_learning_outcomes')) {
            foreach ($this->foreignKeysReferencingColumn($tableName, 'tenant_learning_outcome_id', 'tenant_learning_outcomes') as $name) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign($name));
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreign(
                    ['tenant_learning_outcome_id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id', 'teacher_subject_assignment_id'],
                    'acm_tenant_outcome_scope_fk'
                )->references(
                    ['id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id', 'teacher_subject_assignment_id']
                )->on('tenant_learning_outcomes')->onDelete('RESTRICT');
            });
        }

        if (Schema::hasColumn($tableName, 'multi_learning_outcome_id')
            && Schema::hasTable('multi_learning_outcomes')) {
            foreach ($this->foreignKeysReferencingColumn($tableName, 'multi_learning_outcome_id', 'multi_learning_outcomes') as $name) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign($name));
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreign(
                    ['multi_learning_outcome_id', 'multi_curriculum_version_id', 'curriculum_owner_id'],
                    'acm_cp_scope_fk'
                )->references(
                    ['id', 'multi_curriculum_version_id', 'tenant_id']
                )->on('multi_learning_outcomes')->onDelete('RESTRICT');
            });
        }
    }
};
