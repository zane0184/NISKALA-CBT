<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('school_profiles') || Schema::hasColumn('school_profiles', 'timezone')) {
            return;
        }

        Schema::table('school_profiles', function (Blueprint $table): void {
            $table->string('timezone', 32)->default('Asia/Jakarta')->after('additional_info');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('school_profiles') && Schema::hasColumn('school_profiles', 'timezone')) {
            Schema::table('school_profiles', function (Blueprint $table): void {
                $table->dropColumn('timezone');
            });
        }
    }
};
