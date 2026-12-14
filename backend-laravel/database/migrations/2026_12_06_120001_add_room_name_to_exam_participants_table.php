<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_participants', function (Blueprint $table): void {
            $table->string('room_name', 64)->nullable()->after('roster_snapshot');
            $table->index(['exam_id', 'room_name']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('exam_participants')) {
            return;
        }

        if (Schema::hasIndex('exam_participants', ['exam_id', 'room_name'])) {
            Schema::table('exam_participants', function (Blueprint $table): void {
                $table->dropIndex(['exam_id', 'room_name']);
            });
        }

        if (Schema::hasColumn('exam_participants', 'room_name')) {
            Schema::table('exam_participants', function (Blueprint $table): void {
                $table->dropColumn('room_name');
            });
        }
    }
};
