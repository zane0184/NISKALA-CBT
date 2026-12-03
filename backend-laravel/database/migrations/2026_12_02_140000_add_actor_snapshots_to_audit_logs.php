<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->string('actor_type', 20)->nullable()->after('user_id');
            $table->string('actor_name_snapshot', 255)->nullable()->after('actor_type');
            $table->string('actor_role_snapshot', 255)->nullable()->after('actor_name_snapshot');
        });

        // Backfill only actor classes that can be established from an existing FK or
        // an unambiguous historical action. Do not infer identities for unknown rows.
        DB::table('audit_logs')
            ->where('action', 'PRE_ACTIVATION_FINALIZED')
            ->whereNull('actor_type')
            ->update([
                'actor_type' => 'INSTALLER',
                'actor_name_snapshot' => 'CBT Installer',
            ]);

        DB::table('audit_logs')
            ->where('action', 'EXPIRE_ATTEMPT')
            ->whereNull('actor_type')
            ->update([
                'actor_type' => 'SYSTEM',
                'actor_name_snapshot' => 'ExpireExamAttemptsCommand',
            ]);

        DB::table('audit_logs')
            ->where('action', 'LEGACY_ROLE_ACCESS_RETIRED')
            ->whereNull('actor_type')
            ->update([
                'actor_type' => 'SYSTEM',
                'actor_name_snapshot' => 'Legacy role access retirement migration',
            ]);

        DB::table('audit_logs as audit')
            ->join('users', 'users.id', '=', 'audit.user_id')
            ->whereNull('audit.actor_type')
            ->update([
                'actor_type' => 'USER',
                'actor_name_snapshot' => DB::raw('users.name'),
            ]);
    }

    public function down(): void
    {
        $hasActorSnapshots = DB::table('audit_logs')
            ->where(function ($query): void {
                $query->whereNotNull('actor_type')
                    ->orWhereNotNull('actor_name_snapshot')
                    ->orWhereNotNull('actor_role_snapshot');
            })
            ->exists();

        if ($hasActorSnapshots) {
            throw new RuntimeException(
                'Refusing to drop populated audit actor snapshots. Preserve audit history with a forward-only migration.'
            );
        }

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropColumn([
                'actor_type',
                'actor_name_snapshot',
                'actor_role_snapshot',
            ]);
        });
    }
};
