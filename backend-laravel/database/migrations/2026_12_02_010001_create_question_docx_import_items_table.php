<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_docx_import_batches', function (Blueprint $table): void {
            $table->unique(['id', 'tenant_id'], 'qdib_id_tenant_uq');
        });

        Schema::create('question_docx_import_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id');
            $table->foreignUuid('batch_id');
            $table->unsignedInteger('source_sequence');
            $table->unsignedInteger('source_question_number')->nullable();
            $table->foreignUuid('question_id')->nullable();
            $table->string('state', 40);
            $table->json('source_payload');
            $table->json('repair_reasons')->nullable();
            $table->timestamps();

            $table->foreign(['batch_id', 'tenant_id'], 'qdid_batch_tenant_fk')
                ->references(['id', 'tenant_id'])->on('question_docx_import_batches')->restrictOnDelete();
            $table->foreign(['question_id', 'tenant_id'], 'qdid_question_tenant_fk')
                ->references(['id', 'tenant_id'])->on('questions')->restrictOnDelete();
            $table->unique(['batch_id', 'source_sequence'], 'qdid_batch_sequence_uq');
            $table->index(['tenant_id', 'state'], 'qdid_tenant_state_idx');
            $table->index(['tenant_id', 'question_id'], 'qdid_question_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('question_docx_import_items')
            && DB::table('question_docx_import_items')->exists()) {
            throw new RuntimeException(
                'Refusing to drop the DOCX source ledger while imported question history exists.'
            );
        }

        Schema::dropIfExists('question_docx_import_items');
        Schema::table('question_docx_import_batches', function (Blueprint $table): void {
            $table->dropUnique('qdib_id_tenant_uq');
        });
    }
};
