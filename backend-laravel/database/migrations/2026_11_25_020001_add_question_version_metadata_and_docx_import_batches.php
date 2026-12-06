<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_versions', function (Blueprint $table): void {
            $table->json('metadata')->nullable()->after('explanation');
        });

        Schema::create('question_docx_import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id');
            $table->foreign('tenant_id', 'qdib_tenant_fk')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignUuid('uploaded_by');
            $table->foreign('uploaded_by', 'qdib_uploader_fk')->references('id')->on('users')->cascadeOnDelete();
            $table->foreignUuid('teacher_subject_assignment_id');
            $table->foreign('teacher_subject_assignment_id', 'qdib_assignment_fk')->references('id')->on('teacher_subject_assignments')->cascadeOnDelete();
            $table->char('file_sha256', 64);
            $table->unsignedInteger('imported_count');
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'teacher_subject_assignment_id', 'file_sha256'],
                'question_docx_import_idempotency_uq'
            );
            $table->index(['tenant_id', 'uploaded_by', 'created_at'], 'question_docx_import_actor_idx');
        });
    }

    public function down(): void
    {
        $hasImportBatches = Schema::hasTable('question_docx_import_batches')
            && DB::table('question_docx_import_batches')->exists();
        $hasVersionMetadata = Schema::hasTable('question_versions')
            && Schema::hasColumn('question_versions', 'metadata')
            && DB::table('question_versions')->whereNotNull('metadata')->exists();

        if ($hasImportBatches || $hasVersionMetadata) {
            throw new RuntimeException(
                'Refusing to remove DOCX import batches or populated question version metadata. Preserve question provenance with a forward-only migration.'
            );
        }

        Schema::dropIfExists('question_docx_import_batches');
        Schema::table('question_versions', function (Blueprint $table): void {
            $table->dropColumn('metadata');
        });
    }
};
