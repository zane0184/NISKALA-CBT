<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('school_profiles')) {
            return;
        }

        Schema::create('school_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('short_name', 120)->nullable();
            $table->string('level', 16)->nullable();
            $table->string('ownership_status', 16)->nullable();
            $table->string('nsm', 12)->nullable()->unique();
            $table->string('npsn', 8)->nullable()->unique();
            $table->text('address')->nullable();
            $table->string('village', 120)->nullable();
            $table->string('district', 120)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('province', 120)->nullable();
            $table->string('postal_code', 12)->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('website', 255)->nullable();
            $table->string('principal_name', 180)->nullable();
            $table->text('additional_info')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('document_logo_path', 500)->nullable();
            $table->string('favicon_path', 500)->nullable();
            $table->string('status')->default('ACTIVE');
            $table->uuid('migration_source_id')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('school_profiles') && DB::table('school_profiles')->exists()) {
            throw new LogicException(
                'School profiles contain local data; this migration is forward-only after data is written.'
            );
        }

        Schema::dropIfExists('school_profiles');
    }
};
