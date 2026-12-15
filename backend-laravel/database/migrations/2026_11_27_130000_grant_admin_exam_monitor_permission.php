<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Standalone package: exam.monitor belongs to GURU, never ADMIN_MADRASAH. */
    public function up(): void { /* intentionally no-op */ }
    public function down(): void { /* intentionally no-op */ }
};
