<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Grant the dedicated attempt-recovery permission when the operational
     * tenant-admin role already exists (upgrade of an established database).
     *
     * Fresh installs create operational roles and synchronize their grants
     * later through RolePermissionBootstrapper. A migration must therefore
     * not fail merely because ADMIN_MADRASAH has not been seeded yet.
     */
    public function up(): void
    {
        foreach (['roles', 'permissions', 'permission_role'] as $table) {
            if (!Schema::hasTable($table)) {
                // Fresh installation/bootstrap owns creation of these records.
                return;
            }
        }

        DB::transaction(function (): void {
            $role = DB::table('roles')->where('name', 'ADMIN_MADRASAH')->first();

            if (!$role) {
                // The role may be created by RolePermissionBootstrapper after
                // migrations. That bootstrapper also grants this permission.
                return;
            }

            $permission = DB::table('permissions')->where('name', 'exam.attempt.recover')->first();

            if (!$permission) {
                $permissionId = (string) Str::uuid();
                DB::table('permissions')->insert([
                    'id' => $permissionId,
                    'name' => 'exam.attempt.recover',
                    'label' => 'Admin Madrasah memulihkan attempt siswa dengan audit dan pembatasan tenant',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $permissionId = (string) $permission->id;
            }

            DB::table('permission_role')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $role->id,
            ]);
        });
    }

    /**
     * This grant is also part of RolePermissionBootstrapper's canonical
     * role definition. Reversing this migration must not revoke a grant that
     * may have been synchronized independently by the bootstrapper.
     */
    public function down(): void
    {
        // Intentionally non-destructive. The permission catalogue and role
        // grants are managed by the versioned role bootstrap process.
    }
};
