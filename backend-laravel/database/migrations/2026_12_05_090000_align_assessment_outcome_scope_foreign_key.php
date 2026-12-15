<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OUTCOME_SCOPE_INDEX = 'tlo_id_outcome_scope_uq';

    private const OUTCOME_SCOPE_FOREIGN_KEY = 'acm_tenant_outcome_scope_fk';

    public function up(): void
    {
        if (!Schema::hasTable('assessment_curriculum_mappings')
            || !Schema::hasTable('tenant_learning_outcomes')) {
            return;
        }

        // Master KBC outcomes have no teacher assignment. Keep the assignment
        // relation on the mapping row, but validate outcome identity/scope
        // independently of that optional authoring context.
        if (!Schema::hasIndex(
            'tenant_learning_outcomes',
            self::OUTCOME_SCOPE_INDEX,
            'unique'
        ) && !Schema::hasIndex(
            'tenant_learning_outcomes',
            ['id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id'],
            'unique'
        )) {
            Schema::table('tenant_learning_outcomes', function (Blueprint $table): void {
                $table->unique(
                    ['id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id'],
                    self::OUTCOME_SCOPE_INDEX
                );
            });
        }

        if (Schema::hasForeignKey('assessment_curriculum_mappings', self::OUTCOME_SCOPE_FOREIGN_KEY)) {
            Schema::table('assessment_curriculum_mappings', function (Blueprint $table): void {
                $table->dropForeign(self::OUTCOME_SCOPE_FOREIGN_KEY);
            });
        }

        Schema::table('assessment_curriculum_mappings', function (Blueprint $table): void {
            $table->foreign(
                ['tenant_learning_outcome_id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id'],
                self::OUTCOME_SCOPE_FOREIGN_KEY
            )->references(
                ['id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id']
            )->on('tenant_learning_outcomes')->onDelete('RESTRICT');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('assessment_curriculum_mappings')
            || !Schema::hasTable('tenant_learning_outcomes')) {
            return;
        }

        // Refuse rollback if mappings already reference assignment-independent
        // master outcomes; restoring the old five-column FK would invalidate them.
        $hasMasterOutcomeMappings = DB::table('assessment_curriculum_mappings as acm')
            ->join('tenant_learning_outcomes as tlo', function ($join): void {
                $join->on('tlo.id', '=', 'acm.tenant_learning_outcome_id')
                    ->on('tlo.tenant_id', '=', 'acm.tenant_id')
                    ->on('tlo.multi_curriculum_version_id', '=', 'acm.multi_curriculum_version_id')
                    ->on('tlo.curriculum_owner_id', '=', 'acm.curriculum_owner_id');
            })
            ->whereNotNull('acm.tenant_learning_outcome_id')
            ->where(function ($query): void {
                $query->whereColumn(
                    'acm.teacher_subject_assignment_id',
                    '!=',
                    'tlo.teacher_subject_assignment_id'
                )->orWhere(function ($query): void {
                    $query->whereNull('acm.teacher_subject_assignment_id')
                        ->whereNotNull('tlo.teacher_subject_assignment_id');
                })->orWhere(function ($query): void {
                    $query->whereNotNull('acm.teacher_subject_assignment_id')
                        ->whereNull('tlo.teacher_subject_assignment_id');
                });
            })
            ->exists();

        if ($hasMasterOutcomeMappings) {
            throw new RuntimeException(
                'Cannot restore the assignment-bound assessment outcome FK while master KBC outcome mappings exist.'
            );
        }

        if (Schema::hasForeignKey('assessment_curriculum_mappings', self::OUTCOME_SCOPE_FOREIGN_KEY)) {
            Schema::table('assessment_curriculum_mappings', function (Blueprint $table): void {
                $table->dropForeign(self::OUTCOME_SCOPE_FOREIGN_KEY);
            });
        }

        Schema::table('assessment_curriculum_mappings', function (Blueprint $table): void {
            $table->foreign(
                ['tenant_learning_outcome_id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id', 'teacher_subject_assignment_id'],
                self::OUTCOME_SCOPE_FOREIGN_KEY
            )->references(
                ['id', 'tenant_id', 'multi_curriculum_version_id', 'curriculum_owner_id', 'teacher_subject_assignment_id']
            )->on('tenant_learning_outcomes')->onDelete('RESTRICT');
        });

        if (Schema::hasIndex('tenant_learning_outcomes', self::OUTCOME_SCOPE_INDEX, 'unique')) {
            Schema::table('tenant_learning_outcomes', function (Blueprint $table): void {
                $table->dropUnique(self::OUTCOME_SCOPE_INDEX);
            });
        }
    }
};
