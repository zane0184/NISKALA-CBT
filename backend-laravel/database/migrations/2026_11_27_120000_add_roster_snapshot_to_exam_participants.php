<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('exam_participants', 'roster_snapshot')) {
            Schema::table('exam_participants', function (Blueprint $table): void {
                $table->json('roster_snapshot')->nullable()->after('attempt_limit_override');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('exam_participants', 'roster_snapshot')) {
            Schema::table('exam_participants', function (Blueprint $table): void {
                $table->dropColumn('roster_snapshot');
            });
        }
    }
};
