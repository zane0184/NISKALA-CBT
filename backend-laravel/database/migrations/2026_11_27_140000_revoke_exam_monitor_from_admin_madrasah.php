<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Remove the conflicting grant; exam.monitor remains available to GURU. */
    public function up(): void
    {
        foreach (['roles', 'permissions', 'permission_role'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("Admin permission correction aborted: required table [{$table}] is missing.");
            }
        }

        DB::transaction(function (): void {
            $roleId = DB::table('roles')->where('name', 'ADMIN_MADRASAH')->value('id');
            $permissionId = DB::table('permissions')->where('name', 'exam.monitor')->value('id');
            if ($roleId && $permissionId) {
                DB::table('permission_role')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->delete();
            }
        });
    }

    /** Intentionally do not restore a grant that violates the installer boundary. */
    public function down(): void
    {
        // No-op: restoring this grant would reintroduce the security boundary violation.
    }
};
