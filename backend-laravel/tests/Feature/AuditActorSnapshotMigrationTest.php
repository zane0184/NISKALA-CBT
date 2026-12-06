<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AuditActorSnapshotMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_down_refuses_to_remove_populated_actor_snapshots(): void
    {
        $id = (string) Str::uuid();

        DB::table('audit_logs')->insert([
            'id' => $id,
            'action' => 'AUDIT_SNAPSHOT_ROLLBACK_GUARD_TEST',
            'entity_type' => 'TestEntity',
            'entity_id' => 'test-1',
            'actor_type' => 'USER',
            'actor_name_snapshot' => 'Guru Uji',
            'actor_role_snapshot' => 'GURU',
            'created_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_02_140000_add_actor_snapshots_to_audit_logs.php');

        try {
            $migration->down();
            $this->fail('Rollback must not remove populated actor snapshots.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to drop populated audit actor snapshots', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumns('audit_logs', [
            'actor_type',
            'actor_name_snapshot',
            'actor_role_snapshot',
        ]));
        $this->assertDatabaseHas('audit_logs', [
            'id' => $id,
            'actor_type' => 'USER',
            'actor_name_snapshot' => 'Guru Uji',
            'actor_role_snapshot' => 'GURU',
        ]);
    }
}
