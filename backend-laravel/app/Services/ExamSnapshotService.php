<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\Exam;
use App\Models\ExamQuestionSnapshot;
use App\Models\QuestionVersion;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ExamSnapshotService
{
    private function buildAssessmentSnapshot(Assessment $assessment, TeacherSubjectAssignment $assignment, $mappings): array
    {
        $firstMapping = $mappings->first();
        $cpRows = $mappings->map(fn ($mapping) => $mapping->curriculumOutcome)->filter()->unique('id')->values();
        $outcomeRows = $mappings->map(fn ($mapping) => $mapping->tenantOutcome)->filter()->unique('id')->values();

        // Academic class/phase identity is required for roster fencing, but it
        // must not depend on CP/TP/ATP or a pinned curriculum registration.
        // Prefer the assignment's immutable context; fall back to its academic
        // Rombel -> GradeLevel -> Phase relations when older assignments lack it.
        $grade = $assignment->rombel?->gradeLevel;
        $phase = $grade?->phase;
        $phaseSnapshot = data_get($assignment->curriculum_context_snapshot, 'phase');
        if (!is_array($phaseSnapshot) || empty($phaseSnapshot['code'])) {
            $phaseSnapshot = $phase ? [
                'id' => $phase->id,
                'code' => $phase->code,
                'name' => $phase->name,
            ] : null;
        }
        $gradeSnapshot = data_get($assignment->curriculum_context_snapshot, 'grade');
        if (!is_array($gradeSnapshot) || !isset($gradeSnapshot['level'])) {
            $gradeSnapshot = $grade ? [
                'id' => $grade->id,
                'level' => $grade->level,
                'name' => $grade->name,
            ] : null;
        }

        return [
            'assessment' => [
                'id' => $assessment->id,
                'title' => $assessment->title,
                'activity_name' => $assessment->activity_name,
                'purpose' => $assessment->description,
                'assessment_function' => [
                    'id' => $assessment->assessmentFunctionOption?->id,
                    'code' => $assessment->assessmentFunctionOption?->code,
                    'title' => $assessment->assessmentFunctionOption?->label,
                ],
                'assessment_scope' => [
                    'id' => $assessment->assessmentScopeOption?->id,
                    'code' => $assessment->assessmentScopeOption?->code,
                    'title' => $assessment->assessmentScopeOption?->label,
                ],
                'instrument_type' => [
                    'id' => $assessment->instrumentTypeOption?->id,
                    'code' => $assessment->instrumentTypeOption?->code,
                    'title' => $assessment->instrumentTypeOption?->label,
                ],
                'delivery_mode' => [
                    'id' => $assessment->deliveryModeOption?->id,
                    'code' => $assessment->deliveryModeOption?->code,
                    'title' => $assessment->deliveryModeOption?->label,
                ],
                'origin' => $assessment->assessment_origin,
                'external_program_name' => $assessment->external_program_name,
                'legacy_assessment_type' => $assessment->assessment_type,
            ],
            'assignment' => [
                'id' => $assignment->id,
                'subject_id' => $assignment->subject_id,
                'subject_code' => $assignment->subject?->code,
                'subject_name' => $assignment->subject?->name,
                'rombel_id' => $assignment->rombel_id,
                'rombel_name' => $assignment->rombel?->name,
                'phase' => $phaseSnapshot,
                'grade' => $gradeSnapshot,
                'official_subject' => $assignment->curriculum_context_snapshot['subject'] ?? null,
                'academic_year_id' => $assignment->academic_year_id,
                'academic_year_name' => $assignment->academicYear?->name,
                'semester_id' => $assignment->semester_id,
                'semester_name' => $assignment->semester?->term,
            ],
            'curriculum' => [
                'registration_id' => $assignment->tenant_curriculum_registration_id,
                'owner_id' => $assignment->curriculum_owner_id,
                'version_id' => $assignment->multi_curriculum_version_id,
                'version_code' => $assignment->curriculumVersion?->version_code,
                'version_title' => $assignment->curriculumVersion?->title,
                'effective_year' => $assignment->curriculumVersion?->effective_year,
                'source_document' => $assignment->curriculumVersion?->source?->document_number,
                'source_verification_status' => $assignment->curriculumVersion?->source?->verification_status,
            ],
            'curriculum_mappings' => [
                'status' => $mappings->isEmpty() ? 'NOT_MAPPED' : 'MAPPED',
                'cp' => $cpRows->map(fn ($cp) => [
                    'id' => $cp->id,
                    'code' => $cp->code,
                    'title' => $cp->metadata['title'] ?? $cp->code,
                    'description' => $cp->description,
                    'source_document' => $cp->source?->document_number,
                    'source_checksum' => $cp->source_checksum,
                ])->all(),
                'tp_atp' => $outcomeRows->map(fn ($outcome) => [
                    'id' => $outcome->id,
                    'type' => $outcome->outcome_type,
                    'code' => $outcome->code,
                    'title' => $outcome->title,
                    'description' => $outcome->description,
                    'version_code' => $outcome->version_code,
                    'parent_cp_id' => $outcome->parent_cp_id,
                    'parent_cp_code' => $outcome->parentCp?->code,
                ])->all(),
                'material_id' => $firstMapping?->material_id,
                'material_code' => $firstMapping?->material?->material_code,
                'material_name' => $firstMapping?->material?->name,
                'material_topic_id' => $firstMapping?->material_topic_id,
                'material_topic_code' => $firstMapping?->materialTopic?->code,
                'material_topic_title' => $firstMapping?->materialTopic?->title,
            ],
            'captured_at' => now()->toISOString(),
        ];
    }

    private function buildQuestionCurriculumSnapshot(
        QuestionVersion $version,
        TeacherSubjectAssignment $assignment,
        $cpMappings,
        $outcomeMappings,
        $structureMappings
    ): array {
        $firstMapping = $cpMappings->first() ?? $outcomeMappings->first();

        return [
            'assignment_id' => $assignment->id,
            'academic_year_id' => $assignment->academic_year_id,
            'academic_year_name' => $assignment->academicYear?->name,
            'semester_id' => $assignment->semester_id,
            'semester_name' => $assignment->semester?->term,
            'curriculum_registration_id' => $assignment->tenant_curriculum_registration_id,
            'curriculum_owner_id' => $assignment->curriculum_owner_id,
            'curriculum_version_id' => $assignment->multi_curriculum_version_id,
            'curriculum_version_code' => $assignment->curriculumVersion?->version_code,
            'curriculum_version_title' => $assignment->curriculumVersion?->title,
            'phase' => $assignment->curriculum_context_snapshot['phase'] ?? null,
            'grade' => $assignment->curriculum_context_snapshot['grade'] ?? null,
            'subject' => $assignment->curriculum_context_snapshot['subject'] ?? null,
            'mapping_status' => $cpMappings->isEmpty() && $outcomeMappings->isEmpty() && $structureMappings->isEmpty()
                ? 'NOT_MAPPED'
                : 'MAPPED',
            'cp' => $cpMappings->map(fn ($mapping) => [
                'id' => $mapping->learningOutcome?->id,
                'code' => $mapping->learningOutcome?->code,
                'title' => $mapping->learningOutcome?->metadata['title'] ?? $mapping->learningOutcome?->code,
                'description' => $mapping->learningOutcome?->description,
                'source_document' => $mapping->learningOutcome?->source?->document_number,
                'source_checksum' => $mapping->learningOutcome?->source_checksum,
            ])->values()->all(),
            'tp_atp' => $outcomeMappings->map(fn ($mapping) => [
                'id' => $mapping->learningOutcome?->id,
                'type' => $mapping->mapping_role,
                'code' => $mapping->learningOutcome?->code,
                'title' => $mapping->learningOutcome?->title,
                'description' => $mapping->learningOutcome?->description,
                'version_code' => $mapping->learningOutcome?->version_code,
                'parent_cp_id' => $mapping->learningOutcome?->parent_cp_id,
                'parent_cp_code' => $mapping->learningOutcome?->parentCp?->code,
            ])->values()->all(),
            'framework' => $structureMappings->map(fn ($mapping) => [
                'id' => $mapping->structure?->id,
                'node_type' => $mapping->structure?->node_type,
                'code' => $mapping->structure?->code,
                'title' => $mapping->structure?->title,
                'source_document' => $mapping->structure?->source?->document_number,
                'mapping_role' => $mapping->mapping_role,
            ])->values()->all(),
            'material_id' => $firstMapping?->material_id,
            'material_code' => $firstMapping?->material?->material_code,
            'material_name' => $firstMapping?->material?->name,
            'material_topic_id' => $firstMapping?->material_topic_id,
            'material_topic_code' => $firstMapping?->materialTopic?->code,
            'material_topic_title' => $firstMapping?->materialTopic?->title,
            'captured_at' => now()->toISOString(),
        ];
    }

    public function createSnapshots(Exam $exam, array $questionVersionIds, bool $append = false, bool $allowEmptySnapshot = false): void
    {
        DB::transaction(function () use ($exam, $questionVersionIds, $append, $allowEmptySnapshot): void {
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$lockedExam->canBeEdited()) {
                abort(409, 'Ujian sudah diterbitkan dan snapshot tidak dapat diubah.');
            }

            $assessment = Assessment::query()
                ->whereKey($lockedExam->assessment_id)
                ->with([
                    'subject',
                    'academicYear',
                    'semester',
                    'assessmentFunctionOption',
                    'assessmentScopeOption',
                    'instrumentTypeOption',
                    'deliveryModeOption',
                    'curriculumRegistration.version.source',
                    'teacherSubjectAssignment.subject',
                    'teacherSubjectAssignment.rombel.gradeLevel.phase',
                    'teacherSubjectAssignment.academicYear',
                    'teacherSubjectAssignment.semester',
                    'teacherSubjectAssignment.curriculumVersion.source',
                    'curriculumMappings.curriculumOutcome.source',
                    'curriculumMappings.tenantOutcome.parentCp.source',
                    'curriculumMappings.material',
                    'curriculumMappings.materialTopic',
                ])
                ->firstOrFail();

            $assignment = TeacherSubjectAssignment::query()
                ->whereKey($assessment->teacher_subject_assignment_id)
                ->where('subject_id', $assessment->subject_id)
                ->where('academic_year_id', $assessment->academic_year_id)
                ->where('semester_id', $assessment->semester_id)
                ->where('tenant_curriculum_registration_id', $assessment->tenant_curriculum_registration_id)
                ->where('multi_curriculum_version_id', $assessment->curriculum_version_id)
                ->where('curriculum_owner_id', $assessment->curriculum_owner_id)
                ->with([
                    'subject',
                    'rombel.gradeLevel.phase',
                    'academicYear',
                    'semester',
                    'curriculumVersion.source',
                ])
                ->lockForUpdate()
                ->firstOrFail();

            // Curriculum registration is optional for CBT snapshot creation.
            // The assignment's academic/teaching identity remains mandatory above;
            // curriculum fields are captured as nullable historical metadata only.

            $taxonomyOptions = [
                [$assessment->assessmentFunctionOption, 'FUNCTION'],
                [$assessment->assessmentScopeOption, 'SCOPE'],
                [$assessment->instrumentTypeOption, 'INSTRUMENT'],
                [$assessment->deliveryModeOption, 'DELIVERY_MODE'],
            ];

            if (!$assessment->activity_name
                || !$assessment->teacher_subject_assignment_id
                || !$assessment->curriculum_context_snapshot
                || $assessment->assessment_taxonomy_owner_id !== Tenant::SYSTEM_TENANT_ID
                || $assessment->assessment_origin !== 'INTERNAL' && $assessment->assessment_origin !== 'EXTERNAL'
                || ($assessment->assessment_origin === 'EXTERNAL' && !$assessment->external_program_name)) {
                abort(422, 'Konteks taksonomi, asal asesmen, dan penugasan belum lengkap.');
            }

            foreach ($taxonomyOptions as [$option, $dimension]) {
                if (!$option
                    || $option->tenant_id !== Tenant::SYSTEM_TENANT_ID
                    || $option->dimension !== $dimension
                    || $option->status !== 'ACTIVE'
                    || !$option->is_selectable
                    || !$option->is_official
                    || $option->is_editable) {
                    abort(422, 'Opsi taksonomi asesmen harus berasal dari registry resmi dan aktif.');
                }
            }

            if ($assessment->assessment_type !== $assessment->assessmentFunctionOption->code
                || $assessment->deliveryModeOption->code !== 'CBT'
                || $assessment->instrumentTypeOption->code !== 'TES_TERTULIS') {
                abort(422, 'Exam CBT hanya menerima asesmen berinstrumen tes dengan mode CBT dan fungsi sesuai taksonomi.');
            }

            $assessmentMappings = $assessment->curriculumMappings;
            // CP/TP assessment mapping is retained as historical context, but it is
            // temporarily not a gate for CBT snapshot creation. Each question keeps
            // its own curriculum mapping in its immutable question context.

            $examStart = $lockedExam->start_at;
            $examEnd = $lockedExam->end_at;
            if ($assignment->starts_at && $examStart && $examStart->toDateString() < $assignment->starts_at->toDateString()) {
                abort(422, 'Jadwal ujian berada sebelum masa penugasan Guru.');
            }
            if ($assignment->ends_at && $examEnd && $examEnd->toDateString() > $assignment->ends_at->toDateString()) {
                abort(422, 'Jadwal ujian melewati masa penugasan Guru.');
            }

            $existingSnapshotIds = $lockedExam->snapshots()->pluck('id')->all();
            $hasSnapshotHistory = $lockedExam->attempts()->exists();
            if (!$hasSnapshotHistory && $existingSnapshotIds !== []) {
                $hasSnapshotHistory = DB::table('exam_attempt_answers')
                    ->where('exam_id', $lockedExam->id)
                    ->whereIn('exam_question_snapshot_id', $existingSnapshotIds)
                    ->exists();
            }
            if (!$hasSnapshotHistory && $existingSnapshotIds !== []) {
                $hasSnapshotHistory = DB::table('exam_question_scores')
                    ->where('exam_id', $lockedExam->id)
                    ->whereIn('snapshot_id', $existingSnapshotIds)
                    ->exists();
            }
            if ($hasSnapshotHistory) {
                abort(409, 'Snapshot tidak dapat diubah setelah riwayat attempt, jawaban, atau skor tersedia.');
            }

            if (!$append) {
                $lockedExam->snapshots()->delete();
                $nextSequence = 0;
            } else {
                $nextSequence = ((int) $lockedExam->snapshots()->max('sequence')) + 1;
            }

            $assessmentContext = $this->buildAssessmentSnapshot($assessment, $assignment, $assessmentMappings);
            $lockedExam->update(['assessment_context_snapshot' => $assessmentContext]);

            foreach ($questionVersionIds as $versionId) {
                $version = QuestionVersion::query()
                    ->whereKey($versionId)
                    ->where('status', 'PUBLISHED')
                    ->where('is_current', true)
                    ->where(function ($provenance) use ($assignment, $lockedExam): void {
                        $provenance->where('metadata->curriculum_mapping->teacher_subject_assignment_id', (string) $assignment->id)
                            ->orWhereHas('curriculumMappings', fn ($mapping) => $mapping
                                ->where('teacher_subject_assignment_id', $assignment->id))
                            ->orWhereHas('tenantOutcomeMappings', fn ($mapping) => $mapping
                                ->where('teacher_subject_assignment_id', $assignment->id))
                            ->orWhereHas('structureMappings', fn ($mapping) => $mapping
                                ->where('teacher_subject_assignment_id', $assignment->id));
                    })
                    ->whereHas('question', function ($query) use ($lockedExam, $assignment): void {
                        $gradeId = $assignment->rombel?->gradeLevel?->id;
                        $phaseId = $assignment->rombel?->gradeLevel?->phase?->id;
                        $query->where('subject_id', $assignment->subject_id)
                            ->where('status', 'PUBLISHED')
                            ->where(fn ($gradeQuery) => $gradeQuery->whereNull('grade_level_id')->orWhere('grade_level_id', $gradeId))
                            ->where(fn ($phaseQuery) => $phaseQuery->whereNull('phase_id')->orWhere('phase_id', $phaseId));
                    })
                    ->with([
                        'question',
                        'options' => fn ($query) => $query->orderBy('sequence'),
                        'media',
                        'curriculumMappings.learningOutcome.source',
                        'curriculumMappings.material',
                        'curriculumMappings.materialTopic',
                        'tenantOutcomeMappings.learningOutcome.parentCp.source',
                        'tenantOutcomeMappings.learningOutcome.structureMappings.structure.source',
                        'tenantOutcomeMappings.material',
                        'tenantOutcomeMappings.materialTopic',
                        'structureMappings.structure.source',
                    ])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((float) $version->default_points <= 0) {
                    abort(422, 'Snapshot diblokir: bobot nilai soal belum ditentukan oleh Guru.');
                }

                $supportedQuestionTypes = [
                    'MC',
                    'MULTIPLE_CHOICE',
                    'MULTIPLE_RESPONSE',
                    'TRUE_FALSE',
                    'TF',
                    'TRUE_FALSE_GROUP',
                    'MATCHING',
                    'SHORT_ANSWER',
                    'ESSAY',
                ];
                if (!in_array($version->question_type, $supportedQuestionTypes, true)) {
                    abort(422, 'Snapshot diblokir: tipe soal belum didukung oleh alur jawaban dan penilaian CBT.');
                }
                if (in_array($version->question_type, ['MC', 'MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE', 'TF'], true)) {
                    $options = $version->options;
                    $optionCount = $options->count();
                    $correctCount = $options->filter(fn ($option) => (bool) $option->is_correct)->count();
                    $validKeys = match ($version->question_type) {
                        'MC', 'MULTIPLE_CHOICE' => $optionCount >= 2 && $optionCount <= 4 && $correctCount === 1,
                        'MULTIPLE_RESPONSE' => $optionCount >= 2 && $optionCount <= 4 && $correctCount >= 1,
                        'TRUE_FALSE', 'TF' => $optionCount === 2 && $correctCount === 1,
                        default => false,
                    };
                    if (!$validKeys) {
                        abort(422, 'Snapshot diblokir: kunci jawaban soal belum lengkap atau tidak valid.');
                    }
                }

                $versionMetadata = $version->metadata ?? [];
                if ($version->question_type === 'SHORT_ANSWER') {
                    $acceptedAnswers = $versionMetadata['accepted_answers'] ?? [];
                    if (!is_array($acceptedAnswers)) {
                        $acceptedAnswers = [];
                    }
                    $acceptedAnswers = array_values(array_unique(array_filter(
                        array_map(static fn ($answer) => is_string($answer) ? trim($answer) : '', $acceptedAnswers),
                        static fn ($answer) => $answer !== ''
                    )));
                    if ($acceptedAnswers === []) {
                        abort(422, 'Snapshot Isian Singkat diblokir: minimal satu kunci jawaban yang valid wajib diisi Guru.');
                    }
                    $versionMetadata['accepted_answers'] = $acceptedAnswers;
                }
                if ($version->question_type === 'ESSAY'
                    && trim((string) $version->explanation) === '') {
                    abort(422, 'Snapshot soal uraian diblokir: pedoman penskoran/rubrik belum diisi Guru.');
                }
                if ($version->question_type === 'MATCHING') {
                    $options = $version->options;
                    $leftOptions = $options->filter(fn ($option) => is_string($option->option_key) && $option->option_key !== '' && empty($option->matching_key));
                    $rightOptions = $options->filter(fn ($option) => is_string($option->matching_key) && $option->matching_key !== '' && empty($option->option_key));
                    $leftKeys = $leftOptions->pluck('option_key')->all();
                    $rightKeys = $rightOptions->pluck('matching_key')->all();
                    $validMatching = $leftOptions->count() >= 2
                        && $leftOptions->count() === $rightOptions->count()
                        && $options->count() === ($leftOptions->count() + $rightOptions->count())
                        && count(array_unique($leftKeys)) === count($leftKeys)
                        && count(array_unique($rightKeys)) === count($rightKeys)
                        && collect($leftKeys)->sort()->values()->all() === collect($rightKeys)->sort()->values()->all()
                        && $leftOptions->every(fn ($option) => trim((string) $option->content) !== '')
                        && $rightOptions->every(fn ($option) => trim((string) $option->content) !== '');
                    if (!$validMatching) {
                        abort(422, 'Snapshot Menjodohkan tidak valid: setiap premis harus memiliki tepat satu jawaban pasangan.');
                    }
                }
                if ($version->question_type === 'TRUE_FALSE_GROUP') {
                    $items = $version->metadata['statement_items'] ?? [];
                    $ids = array_map(fn ($item) => (string) ($item['id'] ?? ''), $items);
                    $validItems = count($items) === 3
                        && count(array_unique($ids)) === 3
                        && !in_array('', $ids, true)
                        && collect($items)->every(fn ($item) => is_array($item)
                            && trim((string) ($item['text'] ?? '')) !== ''
                            && is_bool($item['is_true'] ?? null));
                    if (!$validItems) {
                        abort(422, 'Snapshot Benar/Salah kelompok tidak valid: wajib tepat tiga pernyataan dan kunci boolean.');
                    }
                }

                $cpMappings = $version->curriculumMappings
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->values();
                $outcomeMappings = $version->tenantOutcomeMappings
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->values();
                $structureMappings = $version->structureMappings
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->values();

                $metadataAssignmentId = (string) ($version->metadata['curriculum_mapping']['teacher_subject_assignment_id'] ?? '');
                $hasExactAssignmentProvenance = $metadataAssignmentId === (string) $assignment->id
                    || $cpMappings->isNotEmpty()
                    || $outcomeMappings->isNotEmpty()
                    || $structureMappings->isNotEmpty();
                if (!$hasExactAssignmentProvenance) {
                    abort(422, 'Snapshot diblokir: soal tidak berasal dari penugasan mapel/kelas/rombel yang dipilih.');
                }

                // Do not compare a question's CP/TP/ATP/framework mapping against
                // assessment-level mapping while CBT operation is being stabilized.
                // The mappings are still captured below for audit and future curriculum work.

                if ($lockedExam->snapshots()->where('source_question_id', $version->question_id)->exists()) {
                    continue;
                }

                $media = $version->media()
                    ->orderByPivot('sequence')
                    ->orderBy('media_assets.id')
                    ->lockForUpdate()
                    ->get();

                $questionContext = $this->buildQuestionCurriculumSnapshot(
                    $version,
                    $assignment,
                    $cpMappings,
                    $outcomeMappings,
                    $structureMappings
                );

                $snapshot = new ExamQuestionSnapshot([
                    'id' => (string) Str::uuid(),
                    'source_question_id' => $version->question_id,
                    'source_question_version_id' => $version->id,
                    'sequence' => $nextSequence,
                    'points' => $version->default_points,
                    'snapshot_stem' => $version->stem,
                    'snapshot_explanation' => $version->explanation,
                    'snapshot_options' => $version->options->map(fn ($option) => [
                        'id' => $option->id,
                        'content' => $option->content,
                        'is_correct' => $option->is_correct,
                        'score_weight' => $option->score_weight,
                        'option_key' => $option->option_key,
                        'matching_key' => $option->matching_key,
                        // Preserve safe option-level rendering metadata (including
                        // private media IDs and DOCX relationship mapping) in the
                        // immutable exam snapshot. Student API strips scoring keys.
                        'metadata' => $option->metadata ?? [],
                    ])->all(),
                    'snapshot_media' => $media->map(fn ($asset) => [
                        'id' => $asset->id,
                        'storage_path' => $asset->storage_path,
                        'role' => $asset->pivot->role,
                        'mime_type' => $asset->mime_type,
                    ])->all(),
                    'metadata' => array_merge($versionMetadata, [
                        'difficulty' => $version->difficulty,
                        'cognitive_level' => $version->cognitive_level,
                        'question_type' => $version->question_type,
                    ]),
                    'curriculum_context_snapshot' => $questionContext,
                ]);

                $snapshot->exam_id = $lockedExam->id;
                $snapshot->tenant_id = $lockedExam->tenant_id;
                $snapshot->save();
                $nextSequence++;
            }

            if (!$allowEmptySnapshot && $lockedExam->snapshots()->count() === 0) {
                abort(422, 'Ujian tidak dapat disimpan tanpa minimal satu snapshot soal yang valid.');
            }
        });
    }
}
