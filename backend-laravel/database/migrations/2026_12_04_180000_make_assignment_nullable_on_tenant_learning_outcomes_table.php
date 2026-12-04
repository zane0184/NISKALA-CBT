<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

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

        if ($columnsToMakeNullable === []) {
            return;
        }

        Schema::table('tenant_learning_outcomes', function (Blueprint $table) use ($columnsToMakeNullable): void {
            foreach ($columnsToMakeNullable as $column) {
                $table->uuid($column)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('tenant_learning_outcomes')) {
            return;
        }

        // semester_id was nullable in the original table definition. Restore
        // NOT NULL only for columns that this migration relaxes from NOT NULL.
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
                throw new \\RuntimeException(
                    "Cannot make tenant_learning_outcomes.{$column} NOT NULL while NULL values exist."
                );
            }
        }

        if ($columnsToRestore === []) {
            return;
        }

        Schema::table('tenant_learning_outcomes', function (Blueprint $table) use ($columnsToRestore): void {
            foreach ($columnsToRestore as $column) {
                $table->uuid($column)->nullable(false)->change();
            }
        });
    }
};
