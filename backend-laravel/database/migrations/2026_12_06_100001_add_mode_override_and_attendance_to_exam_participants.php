<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('exam_participants')) {
            return;
        }

        Schema::table('exam_participants', function (Blueprint $table): void {
            if (!Schema::hasColumn('exam_participants', 'delivery_mode_override')) {
                $table->string('delivery_mode_override', 24)->nullable()->after('attempt_limit_override');
            }

            if (!Schema::hasColumn('exam_participants', 'attendance_status')) {
                $table->string('attendance_status', 24)->default('UNMARKED')->after('delivery_mode_override');
            }

            if (!Schema::hasColumn('exam_participants', 'attendance_marked_at')) {
                $table->timestamp('attendance_marked_at')->nullable()->after('attendance_status');
            }

            if (!Schema::hasColumn('exam_participants', 'attendance_marked_by')) {
                $table->uuid('attendance_marked_by')->nullable()->after('attendance_marked_at');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('exam_participants')) {
            return;
        }

        Schema::table('exam_participants', function (Blueprint $table): void {
            foreach ([
                'attendance_marked_by',
                'attendance_marked_at',
                'attendance_status',
                'delivery_mode_override',
            ] as $column) {
                if (Schema::hasColumn('exam_participants', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
