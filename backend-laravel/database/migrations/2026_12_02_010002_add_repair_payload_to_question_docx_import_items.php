<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_docx_import_items', function (Blueprint $table): void {
            $table->json('repaired_payload')->nullable()->after('source_payload');
            $table->foreignUuid('repaired_by')->nullable()->after('question_id')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('repaired_at')->nullable()->after('repair_reasons');
        });
    }

    public function down(): void
    {
        $hasRepairHistory = DB::table('question_docx_import_items')
            ->where(function ($query): void {
                $query->whereNotNull('repaired_payload')
                    ->orWhereNotNull('repaired_by')
                    ->orWhereNotNull('repaired_at');
            })
            ->exists();

        if ($hasRepairHistory) {
            throw new RuntimeException(
                'Refusing to drop populated DOCX repair history. Preserve repaired payloads with a forward-only migration.'
            );
        }

        Schema::table('question_docx_import_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('repaired_by');
            $table->dropColumn(['repaired_payload', 'repaired_at']);
        });
    }
};
