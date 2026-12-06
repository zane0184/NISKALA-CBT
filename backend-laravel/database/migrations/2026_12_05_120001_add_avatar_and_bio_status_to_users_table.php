<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        if (!Schema::hasColumn('users', 'avatar_path')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('avatar_path', 255)->nullable()->after('password');
            });
        }

        if (!Schema::hasColumn('users', 'bio_status')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('bio_status', 160)->nullable()->after('avatar_path');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        $columns = [];
        if (Schema::hasColumn('users', 'bio_status')) {
            $columns[] = 'bio_status';
        }
        if (Schema::hasColumn('users', 'avatar_path')) {
            $columns[] = 'avatar_path';
        }

        if ($columns !== []) {
            Schema::table('users', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
