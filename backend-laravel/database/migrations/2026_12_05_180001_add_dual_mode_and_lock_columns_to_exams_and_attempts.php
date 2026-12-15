<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('exams')) {
            Schema::table('exams', function (Blueprint $table): void {
                if (!Schema::hasColumn('exams', 'delivery_mode')) {
                    $table->string('delivery_mode', 24)->default('ONLINE');
                }
                if (!Schema::hasColumn('exams', 'require_camera')) {
                    $table->boolean('require_camera')->default(false);
                }
                if (!Schema::hasColumn('exams', 'is_school_wide')) {
                    $table->boolean('is_school_wide')->default(false);
                }
            });
        }

        if (Schema::hasTable('exam_attempts')) {
            Schema::table('exam_attempts', function (Blueprint $table): void {
                if (!Schema::hasColumn('exam_attempts', 'locked_reason')) {
                    $table->string('locked_reason', 500)->nullable();
                }
                if (!Schema::hasColumn('exam_attempts', 'locked_at')) {
                    $table->timestamp('locked_at')->nullable();
                }
                if (!Schema::hasColumn('exam_attempts', 'locked_by')) {
                    $table->uuid('locked_by')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('exam_attempts')) {
            Schema::table('exam_attempts', function (Blueprint $table): void {
                foreach (['locked_by', 'locked_at', 'locked_reason'] as $column) {
                    if (Schema::hasColumn('exam_attempts', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('exams')) {
            Schema::table('exams', function (Blueprint $table): void {
                foreach (['is_school_wide', 'require_camera', 'delivery_mode'] as $column) {
                    if (Schema::hasColumn('exams', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
