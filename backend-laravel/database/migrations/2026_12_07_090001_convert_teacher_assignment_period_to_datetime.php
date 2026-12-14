<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('teacher_subject_assignments')) {
            return;
        }

        Schema::table('teacher_subject_assignments', function (Blueprint $table): void {
            $table->dateTime('starts_at')->nullable()->change();
            $table->dateTime('ends_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('teacher_subject_assignments')) {
            return;
        }

        Schema::table('teacher_subject_assignments', function (Blueprint $table): void {
            $table->date('starts_at')->nullable()->change();
            $table->date('ends_at')->nullable()->change();
        });
    }
};
