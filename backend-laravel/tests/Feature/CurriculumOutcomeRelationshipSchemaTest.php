<?php

namespace Tests\\Feature;

use App\\Models\\LearningOutcomeStructureMapping;
use App\\Models\\MultiLearningOutcome;
use App\\Models\\TenantLearningOutcome;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use Tests\\TestCase;

class CurriculumOutcomeRelationshipSchemaTest extends TestCase
{
    public function test_cp_tp_atp_relationship_chain_uses_the_canonical_models_and_keys(): void
    {
        $tp = new TenantLearningOutcome(['outcome_type' => 'TP']);
        $atp = new TenantLearningOutcome(['outcome_type' => 'ATP']);

        $tpToCp = $tp->parentCp();
        $atpToTp = $atp->parentTp();
        $tpChildren = $tp->children();

        $this->assertInstanceOf(BelongsTo::class, $tpToCp);
        $this->assertSame(MultiLearningOutcome::class, $tpToCp->getRelated()::class);
        $this->assertSame('parent_cp_id', $tpToCp->getForeignKeyName());

        $this->assertInstanceOf(BelongsTo::class, $atpToTp);
        $this->assertSame(TenantLearningOutcome::class, $atpToTp->getRelated()::class);
        $this->assertSame('parent_tp_id', $atpToTp->getForeignKeyName());

        $this->assertInstanceOf(HasMany::class, $tpChildren);
        $this->assertSame('parent_tp_id', $tpChildren->getForeignKeyName());
        $this->assertSame('tenant_learning_outcomes', $tp->getTable());
        $this->assertSame('multi_learning_outcomes', (new MultiLearningOutcome())->getTable());
    }

    public function test_four_curriculum_tables_and_their_foreign_key_links_exist_on_mysql_8(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Curriculum FK contract is verified against MySQL 8 in CI.');
        }

        $tables = [
            'multi_curriculum_structures',
            'multi_learning_outcomes',
            'tenant_learning_outcomes',
            'tenant_learning_outcome_structure_mappings',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing curriculum table: {$table}");
        }

        $expectedForeignKeys = [
            ['multi_learning_outcomes', 'multi_curriculum_structure_id', 'multi_curriculum_structures', 'id'],
            ['tenant_learning_outcomes', 'parent_cp_id', 'multi_learning_outcomes', 'id'],
            ['tenant_learning_outcomes', 'parent_tp_id', 'tenant_learning_outcomes', 'id'],
            ['tenant_learning_outcome_structure_mappings', 'tenant_learning_outcome_id', 'tenant_learning_outcomes', 'id'],
            ['tenant_learning_outcome_structure_mappings', 'multi_curriculum_structure_id', 'multi_curriculum_structures', 'id'],
        ];

        foreach ($expectedForeignKeys as [$table, $column, $referencedTable, $referencedColumn]) {
            $matches = DB::select(
                'SELECT COUNT(*) AS aggregate
                   FROM information_schema.KEY_COLUMN_USAGE
                  WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = ?
                    AND COLUMN_NAME = ?
                    AND REFERENCED_TABLE_NAME = ?
                    AND REFERENCED_COLUMN_NAME = ?',
                [$table, $column, $referencedTable, $referencedColumn]
            );

            $this->assertGreaterThan(
                0,
                (int) $matches[0]->aggregate,
                "Missing FK {$table}.{$column} -> {$referencedTable}.{$referencedColumn}"
            );
        }

        $mapping = new LearningOutcomeStructureMapping();
        $this->assertSame('tenant_learning_outcome_structure_mappings', $mapping->getTable());
    }
}
