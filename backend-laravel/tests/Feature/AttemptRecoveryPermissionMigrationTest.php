<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttemptRecoveryPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrade_migration_grants_recovery_permission_only_to_admin_and_is_idempotent(): void
    {
        $admin = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $teacher = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $existingTeacherPermission = Permission::create([
            'name' => 'exam.manage',
            'label' => 'Guru mengelola asesmen dan ujian',
        ]);
        $teacher->permissions()->attach($existingTeacherPermission->id);

        $migration = require database_path('migrations/2026_12_01_150000_grant_admin_attempt_recovery_permission.php');

        $migration->up();
        $migration->up();

        $recoveryPermission = Permission::query()
            ->where('name', 'exam.attempt.recover')
            ->firstOrFail();

        $this->assertTrue($admin->permissions()->whereKey($recoveryPermission->id)->exists());
        $this->assertFalse($teacher->permissions()->whereKey($recoveryPermission->id)->exists());
        $this->assertTrue($teacher->permissions()->whereKey($existingTeacherPermission->id)->exists());

        $this->assertDatabaseCount('permissions', 2);
        $this->assertDatabaseCount('permission_role', 2);
    }

    public function test_upgrade_migration_is_safe_when_admin_role_has_not_been_created_yet(): void
    {
        $migration = require database_path('migrations/2026_12_01_150000_grant_admin_attempt_recovery_permission.php');

        $migration->up();

        $this->assertDatabaseMissing('permissions', [
            'name' => 'exam.attempt.recover',
        ]);
    }
    public function test_upgrade_migration_reuses_existing_permission_without_creating_duplicate(): void
    {
        $admin = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $existingPermission = Permission::create([
            'name' => 'exam.attempt.recover',
            'label' => 'Existing recovery permission',
        ]);

        $migration = require database_path('migrations/2026_12_01_150000_grant_admin_attempt_recovery_permission.php');
        $migration->up();

        $this->assertSame(
            $existingPermission->id,
            Permission::query()->where('name', 'exam.attempt.recover')->value('id')
        );
        $this->assertTrue($admin->permissions()->whereKey($existingPermission->id)->exists());
        $this->assertDatabaseCount('permissions', 1);
        $this->assertDatabaseCount('permission_role', 1);
    }

}
