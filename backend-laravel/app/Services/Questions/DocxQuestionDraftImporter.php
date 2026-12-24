<?php

namespace App\Services\Questions;

use App\Models\MediaAsset;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Models\TeacherSubjectAssignment;
use App\Services\AuditService;
use App\Services\TeacherPortal\QuestionVersionCurriculumMappingService;
use App\Support\Security\TeacherAccess;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DocxQuestionDraftImporter
{
    private const IMPORTABLE_TYPES = [
        'MULTIPLE_CHOICE',
        'MULTIPLE_RESPONSE',
        'TRUE_FALSE',
        'TRUE_FALSE_GROUP',
        'MATCHING',
        'SHORT_ANSWER',
        'ESSAY',
    ];

    public function import(
        array $questions,
        string $fileSha256,
        string $assignmentId,
        array $cpIds,
        array $outcomeIds,
        ?string $materialId = null,
        ?string $topicId = null,
        ?string $docxPath = null,
        array $publishSourceSequences = [],
        bool $suppressImportAudit = false
    ): array {
        $user = auth()->user();
        abort_unless(
            $user
            && $user->tenant_id
            && $user->hasExactRole('GURU')
            && $user->hasPermission('question.manage'),
            403,
            'Hanya Guru dengan penugasan aktif dan kewenangan pengelolaan soal yang dapat mengimpor DOCX.'
        );

        $profile = app(TeacherPortalAccess::class)->profile($user);
        $tenantId = (string) $user->tenant_id;

        // Resolve the uploaded DOCX once and capture this canonical source path
        // through the transaction; do not substitute a preview/export path.
        if ($docxPath !== null) {
            $resolvedDocxPath = realpath($docxPath);
            if ($resolvedDocxPath === false || !is_file($resolvedDocxPath) || !is_readable($resolvedDocxPath)) {
                throw ValidationException::withMessages(['docx' => 'File DOCX sumber tidak tersedia untuk pemulihan media.']);
            }
            $docxPath = $resolvedDocxPath;
        }

        $storedPaths = [];
        try {
            return DB::transaction(function () use (
                $questions, $fileSha256, $assignmentId, $cpIds, $outcomeIds,
                $materialId, $topicId, $docxPath, $publishSourceSequences, $suppressImportAudit, $user, $profile, $tenantId, &$storedPaths
            ): array {
            $assignment = TeacherSubjectAssignment::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($assignmentId)
                ->where('teacher_profile_id', $profile->id)
                ->where('status', 'ACTIVE')
                ->activeForDate()
                ->with('subject')
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $assignment->subject && TeacherAccess::canManageSubject($user, (string) $assignment->subject_id),
                403,
                'Mata pelajaran tidak berada dalam penugasan aktif Guru.'
            );

            $existingBatch = DB::table('question_docx_import_batches')
                ->where('tenant_id', $tenantId)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->where('file_sha256', $fileSha256)
                ->lockForUpdate()
                ->first();

            if ($existingBatch) {
                throw ValidationException::withMessages([
                    'docx' => 'Dokumen DOCX dengan isi yang sama sudah pernah diimpor ke penugasan ini.',
                ]);
            }

            // Missing include state is never interpreted as consent to import.
            $ready = array_values(array_filter(
                $questions,
                fn (array $question): bool => in_array($question['included'] ?? null, [true, 1, '1'], true)
            ));

            if ($ready === []) {
                throw ValidationException::withMessages(['docx' => 'Pilih minimal satu soal untuk diimpor.']);
            }

            $ready = $this->normalizeSourceSequences($ready);
            foreach ($ready as &$draftRow) {
                if (!in_array($draftRow['question_type'] ?? '', ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE'], true)) {
                    continue;
                }
                $draftOptions = array_values($draftRow['options'] ?? []);
                foreach ($draftOptions as $optionIndex => &$option) {
                    $content = (string) ($option['content'] ?? '');
                    $content = preg_replace('/^[A-E]\\s*[.)=:]\\s*/iu', '', $content) ?? $content;
                    $option['option_key'] = chr(65 + $optionIndex);
                    $option['content'] = trim(preg_replace('/[\\s\\p{Z}]+/u', ' ', $content) ?? $content);
                }
                unset($option);
                $draftRow['options'] = $draftOptions;
            }
            unset($draftRow);
            $validRows = [];
            $invalidRows = [];
            foreach ($ready as $index => $row) {
                $sequence = (int) $row['source_locator']['sequence'];

                try {
                    $this->validateQuestion($row, $index + 1);
                    $validRows[] = $row;
                } catch (ValidationException $exception) {
                    $reasons = collect($exception->errors())->flatten()->filter(
                        fn ($reason): bool => is_string($reason) && trim($reason) !== ''
                    )->values()->all();
                    $invalidRows[$sequence] = [
                        'row' => $row,
                        'reasons' => $reasons !== [] ? $reasons : ['Struktur soal perlu diperiksa.'],
                    ];
                }
            }

            $pendingPublishRows = array_filter($validRows, fn (array $row): bool =>
                ($row['import_action'] ?? 'DRAFT') === 'PUBLISH'
                && (!empty($row['mapping_pending_teacher']) || !empty($row['mapping_catalog_item_ids']))
            );
            if ($pendingPublishRows !== []) {
                throw ValidationException::withMessages([
                    'docx' => 'Soal dengan pemetaan CP/TP/ATP PENDING_TEACHER tidak dapat dipublikasikan. Simpan sebagai DRAFT dan lengkapi pasangan CP resmi serta TP/ATP tervalidasi terlebih dahulu.',
                ]);
            }

            $mediaSafeRows = array_values(array_filter(
                $validRows,
                fn (array $row): bool => empty($row['blocked_features'])
            ));
            $hasRecoverableImageReferences = false;
            foreach ($mediaSafeRows as $mediaRow) {
                foreach (($mediaRow['source_fragments'] ?? []) as $fragment) {
                    if (($fragment['kind'] ?? null) === 'IMAGE_REFERENCE') {
                        $hasRecoverableImageReferences = true;
                        break 2;
                    }
                }
                foreach (($mediaRow['options'] ?? []) as $mediaOption) {
                    foreach (($mediaOption['source_fragments'] ?? []) as $fragment) {
                        if (($fragment['kind'] ?? null) === 'IMAGE_REFERENCE') {
                            $hasRecoverableImageReferences = true;
                            break 3;
                        }
                    }
                }
            }
            if ($hasRecoverableImageReferences && $docxPath === null) {
                throw ValidationException::withMessages(['docx' => 'Arsip DOCX sumber wajib tersedia untuk memulihkan gambar soal dan opsi.']);
            }
            $mediaByQuestion = $hasRecoverableImageReferences
                ? app(DocxQuestionMediaExtractor::class)->extractForQuestions((string) $docxPath, $mediaSafeRows)
                : [];
            $mappingService = app(QuestionVersionCurriculumMappingService::class);
            $importedIds = [];
            $importedSourceSequences = [];
            $questionIdBySequence = [];
            $pendingMappingCount = 0;
            $batchId = (string) Str::uuid();

            foreach ($validRows as $row) {
                // A per-question override is an atomic CP + TP/ATP pair.
                // Never combine one side of a local override with the other side
                // from the batch default; partial local choices must stay pending.
                $hasQuestionSpecificMapping = !empty($row['mapping_manual'])
                    || !empty($row['mapping_pending_teacher'])
                    || !empty($row['mapping_cp_ids'])
                    || !empty($row['mapping_outcome_ids']);
                $questionCpIds = array_values(array_unique(
                    $hasQuestionSpecificMapping ? ($row['mapping_cp_ids'] ?? []) : $cpIds
                ));
                $questionOutcomeIds = array_values(array_unique(
                    $hasQuestionSpecificMapping ? ($row['mapping_outcome_ids'] ?? []) : $outcomeIds
                ));
                $question = Question::query()->create([
                    'tenant_id' => $tenantId,
                    'owner_type' => 'SUBJECT',
                    'owner_user_id' => null,
                    'question_code' => 'DOCX-' . strtoupper(Str::random(12)),
                    'status' => 'DRAFT',
                    'subject_id' => $assignment->subject_id,
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ]);

                $metadata = [
                    'import_source' => 'DOCX',
                    'docx_import' => [
                        'batch_id' => $batchId,
                        'source_sequence' => (int) ($row['source_locator']['sequence'] ?? 0),
                        'source_question_number' => (int) ($row['source_number'] ?? 0),
                        'teacher_subject_assignment_id' => (string) $assignment->id,
                        'state' => $this->docxRepairState($row),
                        'repair_reasons' => $this->docxRepairReasons($row),
                        'repaired_at' => null,
                    ],
                    'source_file_sha256' => $fileSha256,
                    'source_question_number' => (int) ($row['source_number'] ?? 0),
                    'source_locator' => $row['source_locator'] ?? [],
                    'source_section' => $row['source_section'] ?? null,
                    // Preserve detected answer-key text as source evidence only.
                    // It is never treated as a validated/correct answer here.
                    'source_answer_key' => $row['source_answer_key'] ?? ['status' => 'NOT_FOUND', 'text' => null],
                    'source_tables' => array_values($row['table_rows'] ?? []),
                    'source_review_required' => (bool) ($row['source_review_required'] ?? false),
                    'source_review_reasons' => array_values($row['source_review_reasons'] ?? []),
                    'answer_key_status' => in_array($row['answer_key_confirmed'] ?? false, [true, 1, '1'], true)
                        ? 'TEACHER_CONFIRMED'
                        : 'PENDING_TEACHER',
                    'score_weight_status' => (float) ($row['default_points'] ?? 0) > 0 ? 'TEACHER_SET' : 'PENDING_TEACHER',
                ];

                $sourceFragments = array_values($row['source_fragments'] ?? []);
                $metadata['rich_content'] = [
                    'format' => 'OOXML',
                    'text_direction' => in_array($row['text_direction'] ?? 'auto', ['ltr', 'rtl', 'auto'], true)
                        ? ($row['text_direction'] ?? 'auto')
                        : 'auto',
                    'preview_runs' => array_values($row['rich_paragraphs'] ?? []),
                    'mathml_fragments' => array_values($row['mathml_fragments'] ?? []),
                    'table_structure' => array_values($row['table_structure'] ?? []),
                    // Persist parser-blocked source features independently from
                    // the acknowledgement flag. They cannot be cleared by review alone.
                    'blocked_features' => array_values(array_unique(array_filter(
                        $row['blocked_features'] ?? [],
                        static fn ($feature): bool => is_string($feature) && trim($feature) !== ''
                    ))),
                    'requires_manual_review' => (bool) ($row['source_review_required'] ?? false)
                        || (int) ($row['math_count'] ?? 0) > 0
                        || (int) ($row['nested_table_count'] ?? 0) > 0
                        || count(array_filter(
                            $row['mathml_fragments'] ?? [],
                            fn (array $fragment): bool => ($fragment['supported'] ?? false) !== true
                        )) > 0,
                    'math_omml' => array_values(array_map(
                        fn (array $fragment): array => [
                            'xml' => (string) ($fragment['xml'] ?? ''),
                            'sha256' => (string) ($fragment['xml_sha256'] ?? ''),
                        ],
                        array_filter($sourceFragments, fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_MATH_OMML')
                    )),
                    'paragraphs' => array_values(array_map(
                        fn (array $fragment): array => [
                            'xml' => (string) ($fragment['xml'] ?? ''),
                            'sha256' => (string) ($fragment['xml_sha256'] ?? ''),
                        ],
                        array_filter($sourceFragments, fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_PARAGRAPH_OOXML')
                    )),
                    'table_rows' => array_values(array_map(
                        fn (array $fragment): array => [
                            'xml' => (string) ($fragment['xml'] ?? ''),
                            'sha256' => (string) ($fragment['xml_sha256'] ?? ''),
                        ],
                        array_filter($sourceFragments, fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_TABLE_ROW_OOXML')
                    )),
                ];

                if (($row['question_type'] ?? null) === 'ESSAY') {
                    $metadata['grading_mode'] = 'MANUAL_REVIEW';
                }

                if (($row['question_type'] ?? null) === 'SHORT_ANSWER') {
                    $acceptedAnswers = $row['accepted_answers'] ?? [];
                    if (!is_array($acceptedAnswers) || $acceptedAnswers === []) {
                        $sourceAnswer = trim(strip_tags((string) data_get($row, 'source_answer_key.text', '')));
                        $acceptedAnswers = $sourceAnswer !== '' ? [$sourceAnswer] : [];
                    }
                    $metadata['accepted_answers'] = array_values(array_unique(array_filter(
                        array_map(static fn ($answer): string => is_string($answer) ? trim(strip_tags($answer)) : '', is_array($acceptedAnswers) ? $acceptedAnswers : []),
                        static fn (string $answer): bool => $answer !== ''
                    )));
                }

                if (($row['question_type'] ?? null) === 'TRUE_FALSE_GROUP') {
                    $metadata['statement_items'] = array_map(
                        fn (array $statement): array => [
                            'id' => (string) $statement['id'],
                            'text' => trim((string) $statement['text']),
                            'is_true' => in_array($statement['is_true'] ?? null, [true, 1, '1'], true)
                                ? true
                                : (in_array($statement['is_true'] ?? null, [false, 0, '0'], true) ? false : null),
                        ],
                        array_values($row['statements'])
                    );
                    $metadata['statement_scoring'] = 'PROPORTIONAL_PER_STATEMENT_V1';
                    $metadata['answer_key_status'] = in_array($row['answer_key_confirmed'] ?? false, [true, 1, '1'], true)
                        ? 'TEACHER_CONFIRMED'
                        : 'PENDING_TEACHER';
                }

                if (!empty($row['stimulus']['content'])) {
                    $stimulusContent = trim((string) $row['stimulus']['content']);
                    $metadata['shared_stimulus'] = [
                        'group_id' => hash('sha256', $fileSha256 . '|' . ($row['stimulus']['id'] ?? 'stimulus')),
                        'source_group_key' => (string) ($row['stimulus']['id'] ?? ''),
                        'version' => 1,
                        'content' => $stimulusContent,
                        'content_sha256' => hash('sha256', $stimulusContent),
                        'text_direction' => preg_match('/[\\x{0590}-\\x{08FF}]/u', $stimulusContent) === 1 ? 'rtl' : 'auto',
                        'source_locator' => $row['stimulus']['source'] ?? [],
                    ];
                }

                $version = QuestionVersion::query()->create([
                    'tenant_id' => $tenantId,
                    'question_id' => $question->id,
                    'major_version' => 1,
                    'minor_version' => 0,
                    'question_type' => $row['question_type'],
                    'stem' => trim((string) $row['stem']),
                    'explanation' => trim((string) ($row['explanation'] ?? '')) ?: null,
                    'metadata' => $metadata,
                    'difficulty' => $row['difficulty'] ?? 'MEDIUM',
                    // Score weight is entered or default-distributed in the import preview.
                    'default_points' => round((float) ($row['default_points'] ?? 0), 2),
                    'status' => 'DRAFT',
                    'is_current' => true,
                    'created_by' => $user->id,
                ]);

                $sourceSequence = (int) ($row['source_locator']['sequence'] ?? 0);
                $stemMediaIds = [];
                $stemMediaRelationships = [];
                foreach (($mediaByQuestion[$sourceSequence] ?? []) as $mediaSequence => $payload) {
                    if (!is_int($mediaSequence)) {
                        continue;
                    }
                    $fileName = (string) Str::uuid() . '.' . $payload['extension'];
                    $storagePath = "private/tenants/{$tenantId}/media/{$fileName}";
                    // Register before writing so partial files are cleaned on rollback.
                    $storedPaths[] = $storagePath;
                    if (!Storage::disk('local')->put($storagePath, $payload['bytes'])) {
                        throw ValidationException::withMessages(['docx' => 'Gagal menyimpan gambar soal ke penyimpanan privat madrasah.']);
                    }

                    $media = MediaAsset::query()->create([
                        'tenant_id' => $tenantId,
                        'owner_type' => 'QUESTION',
                        'owner_id' => $question->id,
                        'file_name' => $fileName,
                        'original_name' => 'DOCX-image-' . ($mediaSequence + 1) . '.' . $payload['extension'],
                        'storage_path' => $storagePath,
                        'mime_type' => $payload['mime_type'],
                        'extension' => $payload['extension'],
                        'file_size' => $payload['file_size'],
                        'checksum' => $payload['sha256'],
                        'disk' => 'local',
                        'metadata' => [
                            'import_source' => 'DOCX',
                            'source_file_sha256' => $fileSha256,
                            'source_target' => $payload['source_target'],
                            'relationship_id' => $payload['relationship_id'],
                        ],
                        'uploaded_by' => $user->id,
                    ]);

                    $version->media()->attach($media->id, [
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $tenantId,
                        'role' => 'STEM',
                        'sequence' => $mediaSequence,
                    ]);
                    $stemMediaIds[] = (string) $media->id;
                    $relationshipId = trim((string) ($payload['relationship_id'] ?? ''));
                    if ($relationshipId !== '') {
                        $stemMediaRelationships[$relationshipId] = (string) $media->id;
                    }

                    app(AuditService::class)->log(
                        'QUESTION_DOCX_MEDIA_ATTACHED',
                        MediaAsset::class,
                        (string) $media->id,
                        null,
                        [
                            'question_id' => $question->id,
                            'question_version_id' => $version->id,
                            'source_file_sha256' => $fileSha256,
                            'media_sha256' => $payload['sha256'],
                        ]
                    );
                }

                if ($stemMediaIds !== []) {
                    // Store only immutable media IDs, not a copy of editable
                    // stem text. The exam renderer combines the current
                    // snapshot stem with these IDs inside the question area.
                    $metadata['rich_content']['inline_media_ids'] = array_values($stemMediaIds);
                    $metadata['rich_content']['media_relationships'] = $stemMediaRelationships;
                    $metadata['rich_content']['inline_content_blocks'] = $this->buildInlineContentBlocks($sourceFragments, $stemMediaRelationships);
                    $version->forceFill(['metadata' => $metadata])->save();
                }

                if (in_array($row['question_type'], ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
                    $correctOptionCount = max(1, count(array_filter(
                        $row['options'],
                        fn (array $option): bool => (bool) ($option['is_correct'] ?? false)
                    )));
                    $totalScoreCents = (int) round((float) ($row['default_points'] ?? 0) * 100);
                    $baseOptionScoreCents = intdiv($totalScoreCents, $correctOptionCount);
                    $remainingOptionScoreCents = $totalScoreCents % $correctOptionCount;
                    $correctOptionSequence = 0;
                    foreach (array_values($row['options']) as $sequence => $option) {
                        $isCorrect = (bool) ($option['is_correct'] ?? false);
                        $optionScoreWeight = 0.0;
                        if ($isCorrect) {
                            $optionScoreWeight = ($baseOptionScoreCents + ($correctOptionSequence < $remainingOptionScoreCents ? 1 : 0)) / 100;
                            $correctOptionSequence++;
                        }
                        $optionMediaIds = [];
                        $optionMediaRelationships = [];
                        foreach (($mediaByQuestion[$sourceSequence]['options'][$option['option_key']] ?? []) as $optionMediaSequence => $payload) {
                            $fileName = (string) Str::uuid() . '.' . $payload['extension'];
                            $storagePath = "private/tenants/{$tenantId}/media/{$fileName}";
                            // Register before writing so partial files are cleaned on rollback.
                            $storedPaths[] = $storagePath;
                            if (!Storage::disk('local')->put($storagePath, $payload['bytes'])) {
                                throw ValidationException::withMessages(['docx' => 'Gagal menyimpan gambar pilihan jawaban ke penyimpanan privat madrasah.']);
                            }
                            $media = MediaAsset::query()->create([
                                'tenant_id' => $tenantId,
                                'owner_type' => 'QUESTION',
                                'owner_id' => $question->id,
                                'file_name' => $fileName,
                                'original_name' => 'DOCX-option-' . $option['option_key'] . '-' . ($optionMediaSequence + 1) . '.' . $payload['extension'],
                                'storage_path' => $storagePath,
                                'mime_type' => $payload['mime_type'],
                                'extension' => $payload['extension'],
                                'file_size' => $payload['file_size'],
                                'checksum' => $payload['sha256'],
                                'disk' => 'local',
                                'metadata' => [
                                    'import_source' => 'DOCX',
                                    'source_file_sha256' => $fileSha256,
                                    'source_target' => $payload['source_target'],
                                    'relationship_id' => $payload['relationship_id'],
                                    'role' => 'OPTION',
                                    'option_key' => $option['option_key'],
                                ],
                                'uploaded_by' => $user->id,
                            ]);
                            $optionMediaIds[] = (string) $media->id;
                            $relationshipId = trim((string) ($payload['relationship_id'] ?? ''));
                            if ($relationshipId !== '') {
                                $optionMediaRelationships[$relationshipId] = (string) $media->id;
                            }
                            $version->media()->attach($media->id, [
                                'id' => (string) Str::uuid(),
                                'tenant_id' => $tenantId,
                                'role' => 'OPTION',
                                'sequence' => (($sequence + 1) * 10) + $optionMediaSequence,
                            ]);
                            app(AuditService::class)->log(
                                'QUESTION_DOCX_OPTION_MEDIA_ATTACHED',
                                MediaAsset::class,
                                (string) $media->id,
                                null,
                                [
                                    'question_id' => $question->id,
                                    'question_version_id' => $version->id,
                                    'option_key' => $option['option_key'],
                                    'source_file_sha256' => $fileSha256,
                                    'media_sha256' => $payload['sha256'],
                                ]
                            );
                        }
                        QuestionOption::query()->create([
                            'tenant_id' => $tenantId,
                            'question_version_id' => $version->id,
                            'option_key' => $option['option_key'],
                            'content' => trim((string) $option['content']),
                            'sequence' => $sequence + 1,
                            // Only explicit Teacher selections from the confirmed preview are stored.
                            'is_correct' => $isCorrect,
                            'score_weight' => $optionScoreWeight,
                            'metadata' => ($optionMediaIds !== [] || !empty($option['source_fragments'])) ? [
                                'media_asset_ids' => $optionMediaIds,
                                'media_role' => 'OPTION',
                                // Retain ordered source paragraphs so a future renderer can
                                // place text and images exactly where Word placed them.
                                'source_fragments' => array_values($option['source_fragments'] ?? []),
                                'media_relationships' => $optionMediaRelationships,
                                'inline_content_blocks' => $this->buildInlineContentBlocks(
                                    array_values($option['source_fragments'] ?? []),
                                    $optionMediaRelationships
                                ),
                            ] : null,
                        ]);
                    }
                }

                if (($row['question_type'] ?? null) === 'MATCHING') {
                    $pairs = array_values($row['matching_pairs'] ?? []);
                    $pairCount = count($pairs);
                    foreach ($pairs as $sequence => $pair) {
                        $key = trim((string) ($pair['key'] ?? ('P' . ($sequence + 1))));
                        QuestionOption::query()->create([
                            'tenant_id' => $tenantId,
                            'question_version_id' => $version->id,
                            'option_key' => $key,
                            'matching_key' => null,
                            'content' => trim((string) ($pair['left'] ?? '')),
                            'sequence' => $sequence + 1,
                            'is_correct' => false,
                            'score_weight' => 0.00,
                            'metadata' => ['matching_side' => 'PREMISE'],
                        ]);
                    }
                    foreach ($pairs as $sequence => $pair) {
                        $key = trim((string) ($pair['key'] ?? ('P' . ($sequence + 1))));
                        QuestionOption::query()->create([
                            'tenant_id' => $tenantId,
                            'question_version_id' => $version->id,
                            'option_key' => null,
                            'matching_key' => $key,
                            'content' => trim((string) ($pair['right'] ?? '')),
                            'sequence' => $pairCount + $sequence + 1,
                            'is_correct' => false,
                            'score_weight' => 0.00,
                            'metadata' => ['matching_side' => 'TARGET'],
                        ]);
                    }
                    $metadata = $version->metadata ?? [];
                    $metadata['matching_pair_count'] = $pairCount;
                    $version->forceFill(['metadata' => $metadata])->save();
                }

                // An intentionally empty mapping is a valid NOT_MAPPED state,
                // not a pending task. This applies to every assigned subject,
                // including Religious Education and local-content subjects.
                // Partial or invalid mappings remain pending for teacher review.
                $mappingStatus = 'NOT_MAPPED';
                $mappingMessage = null;

                if ($questionCpIds === [] && $questionOutcomeIds === []) {
                    // A DOCX preview that attempted automatic resolution but
                    // found zero or ambiguous candidates must remain visible
                    // for teacher review. Legacy/general imports without this
                    // explicit marker retain the intentional NOT_MAPPED state.
                    if (!empty($row['mapping_pending_teacher']) || !empty($row['mapping_manual'])) {
                        $mappingStatus = 'PENDING_TEACHER';
                        $mappingMessage = 'Kandidat CP atau TP/ATP tidak tersedia secara unik pada data lokal untuk penugasan ini. Periksa pilihan kurikulum melalui editor Bank Soal.';
                    } else {
                        $mappingStatus = 'NOT_MAPPED';
                    }
                } elseif ($questionCpIds !== [] && $questionOutcomeIds !== []) {
                    $mappingStatus = 'PENDING_TEACHER';
                    $mappingMessage = 'Pemetaan CP dan TP/ATP belum tervalidasi. Lengkapi melalui editor Bank Soal sebelum menerbitkan soal.';
                    try {
                        $mappingService->sync(
                            $version,
                            (string) $assignment->id,
                            $questionCpIds,
                            $questionOutcomeIds,
                            $materialId,
                            $topicId
                        );
                        $mappingStatus = 'MAPPED';
                        $mappingMessage = null;
                    } catch (ValidationException $exception) {
                        // A semantically invalid or unverifiable mapping is an
                        // expected repair state. Keep the question as DRAFT and
                        // retain an explicit PENDING_TEACHER reason in this batch.
                        $mappingErrors = collect($exception->errors())->flatten()->filter()->values();
                        $mappingMessage = (string) ($mappingErrors->first()
                            ?? 'Pemetaan belum memenuhi validasi kurikulum resmi. Lengkapi kembali melalui editor Bank Soal.');
                    } catch (AuthorizationException $exception) {
                        // Import remains available without curriculum.manage, but
                        // mapping writes remain fail-closed and pending for review.
                        $mappingStatus = 'PENDING_TEACHER';
                        $mappingMessage = $exception->getMessage()
                            ?: 'Pemetaan menunggu pengguna dengan izin curriculum.manage.';
                    }
                } else {
                    $mappingStatus = 'PENDING_TEACHER';
                    $mappingMessage = 'Pemetaan CP dan TP/ATP harus dilengkapi berpasangan. Lengkapi keduanya melalui editor Bank Soal sebelum menerbitkan soal.';
                }

                if (($row['import_action'] ?? 'DRAFT') === 'PUBLISH' && $mappingStatus === 'PENDING_TEACHER') {
                    throw ValidationException::withMessages([
                        'docx' => 'Soal dengan pemetaan CP/TP/ATP PENDING_TEACHER tidak dapat dipublikasikan. Simpan sebagai DRAFT dan lengkapi pasangan CP resmi serta TP/ATP tervalidasi terlebih dahulu.',
                    ]);
                }

                // Audit the rows actually persisted by sync(), not the requested IDs.
                $persistedCpMappingCount = $version->curriculumMappings()->count();
                $persistedOutcomeMappingCount = $version->tenantOutcomeMappings()->count();

                $versionMetadata = $version->metadata ?? [];
                $versionMetadata['curriculum_mapping'] = [
                    'persisted_cp_mapping_count' => $persistedCpMappingCount,
                    'persisted_outcome_mapping_count' => $persistedOutcomeMappingCount,
                    'status' => $mappingStatus,
                    'teacher_subject_assignment_id' => (string) $assignment->id,
                    'requested_cp_ids' => $questionCpIds,
                    'requested_outcome_ids' => $questionOutcomeIds,
                    'message' => $mappingMessage,
                ];
                $version->metadata = $versionMetadata;
                $version->save();

                if ($mappingStatus === 'PENDING_TEACHER') {
                    $pendingMappingCount++;
                    app(AuditService::class)->log(
                        'QUESTION_VERSION_CURRICULUM_MAPPING_PENDING',
                        QuestionVersion::class,
                        (string) $version->id,
                        null,
                        [
                            'teacher_subject_assignment_id' => (string) $assignment->id,
                            'requested_cp_ids' => $questionCpIds,
                            'requested_outcome_ids' => $questionOutcomeIds,
                            'reason' => $mappingMessage,
                        ]
                    );
                }

                $importedIds[] = $question->id;
                $sourceSequence = (int) ($row['source_locator']['sequence'] ?? 0);
                $importedSourceSequences[] = $sourceSequence;
                $questionIdBySequence[$sourceSequence] = (string) $question->id;
                if (!$suppressImportAudit) {
                    app(AuditService::class)->log(
                        'QUESTION_IMPORTED_FROM_DOCX',
                        Question::class,
                        (string) $question->id,
                        null,
                        [
                            'question_version_id' => $version->id,
                            'question_type' => $version->question_type,
                            'teacher_subject_assignment_id' => $assignment->id,
                            'source_file_sha256' => $fileSha256,
                            'source_question_number' => (int) ($row['source_number'] ?? 0),
                            'cp_mapping_count' => $persistedCpMappingCount,
                            'outcome_mapping_count' => $persistedOutcomeMappingCount,
                        ]
                    );
                }
            }

            DB::table('question_docx_import_batches')->insert([
                'id' => $batchId,
                'tenant_id' => $tenantId,
                'uploaded_by' => $user->id,
                'teacher_subject_assignment_id' => $assignment->id,
                'file_sha256' => $fileSha256,
                'imported_count' => count($ready),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $itemRows = [];
            foreach ($ready as $index => $row) {
                $sourceSequence = (int) ($row['source_locator']['sequence'] ?? ($index + 1));
                $invalid = $invalidRows[$sourceSequence] ?? null;
                $reasons = $invalid['reasons'] ?? $this->docxRepairReasons($row);
                $itemRows[] = [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'batch_id' => $batchId,
                    'source_sequence' => $sourceSequence,
                    'source_question_number' => isset($row['source_number']) ? (int) $row['source_number'] : null,
                    'question_id' => $questionIdBySequence[$sourceSequence] ?? null,
                    'state' => $invalid !== null ? 'NEEDS_REPAIR' : $this->docxRepairState($row),
                    'source_payload' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    'repair_reasons' => json_encode(array_values($reasons), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            foreach (array_chunk($itemRows, 100) as $chunk) {
                DB::table('question_docx_import_items')->insert($chunk);
            }
            foreach ($itemRows as $itemRow) {
                if ($itemRow['state'] !== 'NEEDS_REPAIR') {
                    continue;
                }
                app(AuditService::class)->log(
                    'QUESTION_DOCX_ITEM_NEEDS_REPAIR',
                    'DOCX_IMPORT_ITEM',
                    $itemRow['id'],
                    null,
                    [
                        'batch_id' => $batchId,
                        'source_sequence' => $itemRow['source_sequence'],
                        'source_question_number' => $itemRow['source_question_number'],
                        'question_id' => $itemRow['question_id'],
                        'repair_reasons' => json_decode($itemRow['repair_reasons'], true, 512, JSON_THROW_ON_ERROR),
                    ]
                );
            }

            $publishedCount = 0;
            // Publish only source rows explicitly selected by the Guru. Draft rows
            // remain in the same batch and retain their original source metadata/media.
            // Any canonical publication failure rolls back every row in this outer transaction.
            $publisher = null;
            foreach ($importedIds as $index => $questionId) {
                if (!in_array($importedSourceSequences[$index], $publishSourceSequences, true)) {
                    continue;
                }
                $publisher ??= app(\App\Livewire\Admin\QuestionBank::class);
                $publisher->publishQuestion($questionId, false);
                $publishedCount++;
            }
            $draftCount = count($importedIds) - $publishedCount;

            return [
                // "imported" counts every successfully parsed source item retained in this batch,
                // including structurally invalid items stored in question_docx_import_items.
                'imported' => count($ready),
                'question_count' => count($importedIds),
                'published' => $publishedCount,
                'draft' => $draftCount,
                'needs_repair' => count($invalidRows) + count(array_filter(
                    $validRows,
                    fn (array $row): bool => $this->docxRepairState($row) === 'NEEDS_REPAIR'
                )),
                'pending_mapping_count' => $pendingMappingCount,
                'question_ids' => $importedIds,
                'batch_sha256' => $fileSha256,
            ];
            // File writes occur inside this transaction; disable automatic closure retries
            // so a rolled-back attempt cannot leave unreferenced files after a later retry.
            }, 1);
        } catch (\Throwable $exception) {
            foreach ($storedPaths as $storedPath) {
                Storage::disk('local')->delete($storedPath);
            }
            throw $exception;
        }
    }

    /**
     * Materialize one repaired source item as a DRAFT Question without re-uploading DOCX.
     * Original source_payload remains immutable evidence; the edited payload is retained separately.
     */
    public function repairItem(string $itemId, array $changes): array
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->tenant_id && $user->hasExactRole('GURU')
            && $user->hasPermission('question.manage'),
            403,
            'Hanya Guru dengan kewenangan pengelolaan soal yang dapat memperbaiki item DOCX.'
        );
        $profile = app(TeacherPortalAccess::class)->profile($user);
        $tenantId = (string) $user->tenant_id;

        return DB::transaction(function () use ($itemId, $changes, $user, $profile, $tenantId): array {
            $item = DB::table('question_docx_import_items')
                ->where('tenant_id', $tenantId)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->first();
            abort_unless($item, 404, 'Item DOCX tidak ditemukan pada tenant ini.');
            abort_if($item->question_id !== null, 409, 'Item DOCX ini sudah terhubung ke soal Bank Soal.');
            abort_unless($item->state === 'NEEDS_REPAIR', 409, 'Hanya item NEEDS_REPAIR yang dapat diperbaiki.');

            $batch = DB::table('question_docx_import_batches')
                ->where('tenant_id', $tenantId)
                ->where('id', $item->batch_id)
                ->first();
            abort_unless($batch, 404, 'Batch sumber DOCX tidak ditemukan.');

            $assignment = TeacherSubjectAssignment::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($batch->teacher_subject_assignment_id)
                ->where('teacher_profile_id', $profile->id)
                ->where('status', 'ACTIVE')
                ->activeForDate()
                ->first();
            abort_unless(
                $assignment && TeacherAccess::canManageSubject($user, (string) $assignment->subject_id),
                403,
                'Item DOCX tidak berada dalam penugasan aktif Guru.'
            );

            $source = json_decode((string) $item->source_payload, true, 512, JSON_THROW_ON_ERROR);
            abort_unless(is_array($source), 422, 'Payload sumber DOCX tidak valid.');

            // Media extraction needs the original DOCX package. Never silently create
            // a question that drops an embedded image or unresolved relationship.
            $containsMedia = !empty($source['blocked_features']);
            foreach (array_merge(
                (array) ($source['source_fragments'] ?? []),
                ...array_map(fn (array $option): array => (array) ($option['source_fragments'] ?? []), (array) ($source['options'] ?? []))
            ) as $fragment) {
                $xml = (string) ($fragment['xml'] ?? '');
                if (($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                    || preg_match('/(?:r:embed|r:link)=[\x22\x27][^\x22\x27]+[\x22\x27]/', $xml)) {
                    $containsMedia = true;
                    break;
                }
            }
            abort_if(
                $containsMedia,
                422,
                'Soal ini memuat gambar/media DOCX. Perbaikan otomatis ditahan agar media tidak hilang; gunakan alur pemulihan media dengan dokumen sumber.'
            );

            $allowed = ['question_type', 'stem', 'difficulty', 'options', 'statements', 'matching_pairs', 'accepted_answers', 'default_points', 'explanation', 'answer_key_confirmed'];
            foreach ($allowed as $key) {
                if (array_key_exists($key, $changes)) {
                    $source[$key] = $changes[$key];
                }
            }
            $source['included'] = true;
            $source['import_action'] = 'DRAFT';
            $source['source_number'] = (int) ($item->source_question_number ?: $item->source_sequence);
            $source['source_locator'] = array_merge((array) ($source['source_locator'] ?? []), ['sequence' => 1]);
            $source['source_review_required'] = false;
            $source['source_review_reasons'] = [];

            $this->validateQuestion($source, (int) $item->source_sequence);
            $repairReasons = $this->docxRepairReasons($source);
            abort_if($repairReasons !== [], 422, implode(' ', $repairReasons));

            // Use the canonical importer for Question/Version/options creation. The
            // synthetic batch is removed in this same outer transaction after linking
            // the resulting Question to the original source item.
            $syntheticHash = hash('sha256', 'docx-repair-item:' . $item->id);
            $result = $this->import(
                [$source],
                $syntheticHash,
                (string) $assignment->id,
                [],
                [],
                null,
                null,
                null,
                [],
                true
            );
            $questionId = (string) ($result['question_ids'][0] ?? '');
            abort_unless($questionId !== '', 500, 'Question hasil perbaikan tidak terbentuk.');

            // The canonical importer uses a synthetic batch only to reuse its
            // validated Question/Version creation path. Restore immutable source
            // provenance before deleting that temporary batch so the resulting
            // version points to the original DOCX batch/hash and source sequence.
            $repairedVersion = QuestionVersion::query()
                ->where('tenant_id', $tenantId)
                ->where('question_id', $questionId)
                ->where('is_current', true)
                ->lockForUpdate()
                ->firstOrFail();
            $versionMetadata = $repairedVersion->metadata ?? [];
            $docxMetadata = $versionMetadata['docx_import'] ?? [];
            $docxMetadata['batch_id'] = (string) $item->batch_id;
            $docxMetadata['source_sequence'] = (int) $item->source_sequence;
            $docxMetadata['source_question_number'] = (int) ($item->source_question_number ?: $item->source_sequence);
            $versionMetadata['docx_import'] = $docxMetadata;
            $versionMetadata['source_file_sha256'] = (string) $batch->file_sha256;
            $versionMetadata['source_question_number'] = (int) ($item->source_question_number ?: $item->source_sequence);
            $versionMetadata['source_locator'] = array_merge(
                (array) ($source['source_locator'] ?? []),
                ['sequence' => (int) $item->source_sequence]
            );
            $repairedVersion->forceFill(['metadata' => $versionMetadata])->save();

            $temporaryBatch = DB::table('question_docx_import_batches')
                ->where('tenant_id', $tenantId)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->where('file_sha256', $syntheticHash)
                ->lockForUpdate()
                ->first();
            abort_unless($temporaryBatch, 500, 'Batch sementara perbaikan tidak ditemukan.');

            $temporaryItems = DB::table('question_docx_import_items')
                ->where('tenant_id', $tenantId)
                ->where('batch_id', $temporaryBatch->id)
                ->lockForUpdate()
                ->get();

            abort_unless(
                $temporaryItems->count() === 1
                && (string) $temporaryItems->first()->question_id === $questionId,
                500,
                'Batch sementara perbaikan tidak memiliki tepat satu item hasil yang diharapkan.'
            );

            // Preserve original source ledgers by deleting only the verified
            // synthetic item before removing its temporary batch.
            DB::table('question_docx_import_items')
                ->where('tenant_id', $tenantId)
                ->where('id', $temporaryItems->first()->id)
                ->delete();

            DB::table('question_docx_import_batches')
                ->where('id', $temporaryBatch->id)
                ->where('tenant_id', $tenantId)
                ->delete();

            // The repair payload records the original source locator, not the
            // synthetic sequence used internally by the canonical importer.
            $source['source_locator'] = array_merge(
                (array) ($source['source_locator'] ?? []),
                ['sequence' => (int) $item->source_sequence]
            );

            DB::table('question_docx_import_items')
                ->where('id', $item->id)
                ->where('tenant_id', $tenantId)
                ->update([
                    'question_id' => $questionId,
                    'state' => 'DRAFT_BY_CHOICE',
                    'repaired_payload' => json_encode($source, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    'repair_reasons' => json_encode([], JSON_THROW_ON_ERROR),
                    'repaired_by' => (string) $user->id,
                    'repaired_at' => now(),
                    'updated_at' => now(),
                ]);

            app(AuditService::class)->log(
                'QUESTION_DOCX_ITEM_REPAIRED',
                'DOCX_IMPORT_ITEM',
                (string) $item->id,
                [
                    'state' => 'NEEDS_REPAIR',
                    'question_id' => null,
                    'batch_id' => (string) $item->batch_id,
                    'source_sequence' => (int) $item->source_sequence,
                    'source_file_sha256' => (string) $batch->file_sha256,
                ],
                [
                    'state' => 'DRAFT_BY_CHOICE',
                    'question_id' => $questionId,
                    'batch_id' => (string) $item->batch_id,
                    'source_sequence' => (int) $item->source_sequence,
                    'source_file_sha256' => (string) $batch->file_sha256,
                ]
            );

            return ['question_id' => $questionId, 'state' => 'DRAFT_BY_CHOICE'];
        }, 1);
    }

    private function docxRepairReasons(array $row): array
    {
        $reasons = array_values(array_filter($row['source_review_reasons'] ?? [], 'is_string'));
        $type = $row['question_type'] ?? '';
        if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE', 'TRUE_FALSE_GROUP', 'MATCHING', 'SHORT_ANSWER'], true)
            && !in_array($row['answer_key_confirmed'] ?? false, [true, 1, '1'], true)) {
            $reasons[] = 'Kunci jawaban belum terdeteksi secara eksplisit dan valid.';
        }
        if ($type === 'SHORT_ANSWER') {
            $answers = $row['accepted_answers'] ?? [];
            if (!is_array($answers) || array_filter($answers, fn ($answer): bool => is_string($answer) && trim($answer) !== '') === []) {
                $reasons[] = 'Minimal satu variasi kunci jawaban isian singkat wajib diisi.';
            }
        }
        if ($type === 'MATCHING') {
            $pairs = $row['matching_pairs'] ?? [];
            if (count($pairs) < 2 || !collect($pairs)->every(fn (array $pair): bool =>
                trim((string) ($pair['left'] ?? '')) !== '' && trim((string) ($pair['right'] ?? '')) !== ''
            )) {
                $reasons[] = 'Minimal dua pasangan premis dan target wajib lengkap.';
            }
        }
        if ($type === 'ESSAY' && trim((string) ($row['explanation'] ?? '')) === '') {
            $reasons[] = 'Pedoman penskoran/rubrik belum diisi.';
        }
        if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
            $correctCount = collect($row['options'] ?? [])->filter(
                fn (array $option): bool => in_array($option['is_correct'] ?? false, [true, 1, '1'], true)
            )->count();
            if ($correctCount < 1 || ($type !== 'MULTIPLE_RESPONSE' && $correctCount !== 1)) {
                $reasons[] = 'Tentukan kunci jawaban secara eksplisit; PG/Benar-Salah harus tepat satu, PGK minimal satu.';
            }
        }
        if ($type === 'TRUE_FALSE_GROUP') {
            $statements = $row['statements'] ?? [];
            if (count($statements) !== 3 || !collect($statements)->every(
                fn (array $statement): bool => in_array($statement['is_true'] ?? null, [true, false, 1, 0, '1', '0'], true)
            )) {
                $reasons[] = 'Tiga pernyataan Benar/Salah harus masing-masing memiliki kunci Benar atau Salah.';
            }
        }
        if (!empty($row['source_review_required']) && $reasons === []) {
            $reasons[] = 'Soal memerlukan pemeriksaan/perbaikan sumber.';
        }
        return array_values(array_unique($reasons));
    }

    private function docxRepairState(array $row): string
    {
        if ($this->docxRepairReasons($row) !== []) {
            return 'NEEDS_REPAIR';
        }
        return ($row['import_action'] ?? 'DRAFT') === 'PUBLISH'
            ? 'READY_FOR_PUBLICATION'
            : 'DRAFT_BY_CHOICE';
    }

    /**
     * Build one ordered content stream from DOCX paragraphs and their inline media.
     * Image references remain inside the paragraph block that owns them instead
     * of becoming a detached gallery. XML is retained as source evidence; the
     * renderer resolves each relationship to a tenant-private MediaAsset ID.
     */
    private function buildInlineContentBlocks(array $sourceFragments, array $mediaRelationships): array
    {
        $blocks = [];

        foreach ($sourceFragments as $fragment) {
            if (($fragment['kind'] ?? null) !== 'WORD_PARAGRAPH_OOXML') {
                continue;
            }

            $xml = (string) ($fragment['xml'] ?? '');
            if ($xml === '') {
                continue;
            }

            preg_match_all('/(?:r:embed|r:link|r:id)=[\"\']([^\"\']+)[\"\']/', $xml, $matches);
            $inlineMedia = [];
            foreach ($matches[1] ?? [] as $relationshipId) {
                $relationshipId = trim((string) $relationshipId);
                if ($relationshipId !== '' && isset($mediaRelationships[$relationshipId])) {
                    $inlineMedia[] = [
                        'relationship_id' => $relationshipId,
                        'media_asset_id' => (string) $mediaRelationships[$relationshipId],
                    ];
                }
            }

            $blocks[] = [
                'type' => 'DOCX_PARAGRAPH',
                'source_xml' => $xml,
                'source_sha256' => (string) ($fragment['xml_sha256'] ?? hash('sha256', $xml)),
                'inline_media' => $inlineMedia,
            ];
        }

        return $blocks;
    }

    /**
     * Keep every parsed source item addressable in the import ledger.
     * Duplicate or missing parser sequence numbers receive a synthetic,
     * deterministic sequence after the highest reported sequence. The
     * original duplicate value remains in source_locator for audit.
     */
    private function normalizeSourceSequences(array $rows): array
    {
        $reportedSequences = [];
        foreach ($rows as $index => $row) {
            $reportedSequences[] = max(0, (int) ($row['source_locator']['sequence'] ?? ($index + 1)));
        }

        $nextSyntheticSequence = max($reportedSequences ?: [0]);
        $usedSequences = [];

        foreach ($rows as $index => &$row) {
            $reportedSequence = (int) ($row['source_locator']['sequence'] ?? 0);
            $sequence = $reportedSequence;

            if ($sequence < 1 || isset($usedSequences[$sequence])) {
                if ($reportedSequence > 0) {
                    $row['source_locator']['reported_sequence'] = $reportedSequence;
                    $row['source_review_required'] = true;
                    $row['source_review_reasons'] = array_values(array_unique(array_merge(
                        $row['source_review_reasons'] ?? [],
                        ['Nomor urutan sumber DOCX duplikat; periksa posisi soal pada dokumen asli.']
                    )));
                }
                $sequence = ++$nextSyntheticSequence;
                $row['source_locator']['sequence'] = $sequence;
            }

            $usedSequences[$sequence] = true;
        }
        unset($row);

        return $rows;
    }

    private function validateQuestion(array $row, int $index): void
    {
        $prefix = 'Soal ' . $index . ': ';
        $type = $row['question_type'] ?? '';

        if (!in_array($type, self::IMPORTABLE_TYPES, true)) {
            throw ValidationException::withMessages([
                'docx' => $prefix . 'jenis soal belum didukung untuk penyimpanan otomatis.',
            ]);
        }

        if (trim((string) ($row['stem'] ?? '')) === '') {
            throw ValidationException::withMessages(['docx' => $prefix . 'teks soal wajib diisi.']);
        }
        if (!in_array($row['difficulty'] ?? 'MEDIUM', ['EASY', 'MEDIUM', 'HARD'], true)) {
            throw ValidationException::withMessages(['docx' => $prefix . 'tingkat kesulitan tidak valid.']);
        }

        if ($type === 'TRUE_FALSE_GROUP') {
            $statements = $row['statements'] ?? [];
            if (count($statements) !== 3) {
                throw ValidationException::withMessages(['docx' => $prefix . 'Benar/Salah kelompok wajib tepat tiga pernyataan.']);
            }
            $statementIds = array_map(fn (array $statement): string => trim((string) ($statement['id'] ?? '')), $statements);
            if (in_array('', $statementIds, true) || count(array_unique($statementIds)) !== 3) {
                throw ValidationException::withMessages(['docx' => $prefix . 'Setiap pernyataan wajib memiliki ID stabil yang unik.']);
            }
            foreach ($statements as $statement) {
                if (trim((string) ($statement['text'] ?? '')) === '') {
                    throw ValidationException::withMessages(['docx' => $prefix . 'setiap pernyataan Benar/Salah harus memiliki teks.']);
                }
            }
            return;
        }

        if ($type === 'SHORT_ANSWER') {
            $acceptedAnswers = $row['accepted_answers'] ?? [];
            $acceptedAnswers = is_array($acceptedAnswers) ? array_values(array_unique(array_filter(
                array_map(static fn ($answer): string => is_string($answer) ? trim(strip_tags($answer)) : '', $acceptedAnswers),
                static fn (string $answer): bool => $answer !== ''
            ))) : [];
            if ($acceptedAnswers === []) {
                throw ValidationException::withMessages(['docx' => $prefix . 'isian singkat wajib memiliki minimal satu variasi kunci jawaban.']);
            }
            return;
        }

        if ($type === 'MATCHING') {
            $pairs = $row['matching_pairs'] ?? [];
            $keys = array_map(fn (array $pair): string => trim((string) ($pair['key'] ?? '')), $pairs);
            if (count($pairs) < 2 || in_array('', $keys, true) || count(array_unique($keys)) !== count($keys)) {
                throw ValidationException::withMessages(['docx' => $prefix . 'menjodohkan wajib memiliki minimal dua pasangan dengan ID unik.']);
            }
            foreach ($pairs as $pair) {
                if (trim((string) ($pair['left'] ?? '')) === '' || trim((string) ($pair['right'] ?? '')) === '') {
                    throw ValidationException::withMessages(['docx' => $prefix . 'setiap premis dan target pasangan wajib diisi.']);
                }
            }
            return;
        }

        if ($type === 'ESSAY') {
            if (($row['options'] ?? []) !== []) {
                throw ValidationException::withMessages(['docx' => $prefix . 'soal uraian tidak boleh memiliki opsi pilihan ganda.']);
            }
            return;
        }

        if ($type === 'TRUE_FALSE') {
            $options = $row['options'] ?? [];
            if (count($options) !== 2) {
                throw ValidationException::withMessages(['docx' => $prefix . 'Benar/Salah tunggal wajib memiliki tepat dua opsi Benar dan Salah.']);
            }

            $optionKeys = [];
            $optionLabels = [];
            foreach ($options as $option) {
                $key = strtoupper(trim((string) ($option['option_key'] ?? '')));
                $label = mb_strtoupper(trim((string) ($option['content'] ?? '')));
                if (!in_array($key, ['A', 'B'], true)
                    || isset($optionKeys[$key])
                    || $label === ''
                    || isset($optionLabels[$label])) {
                    throw ValidationException::withMessages([
                        'docx' => $prefix . 'Opsi Benar/Salah harus memiliki label A dan B yang unik serta isi tidak boleh kosong.',
                    ]);
                }
                $optionKeys[$key] = true;
                $optionLabels[$label] = true;
            }

            if (!isset($optionKeys['A'], $optionKeys['B'])) {
                throw ValidationException::withMessages([
                    'docx' => $prefix . 'Opsi Benar/Salah harus memiliki label A dan B.',
                ]);
            }
            return;
        }

        $options = $row['options'] ?? [];
        if (count($options) < 2 || count($options) > 5) {
            throw ValidationException::withMessages(['docx' => $prefix . 'PG/PGK wajib memiliki 2 sampai 5 opsi.']);
        }

        $keys = [];
        foreach ($options as $option) {
            $key = strtoupper(trim((string) ($option['option_key'] ?? '')));
            if (!in_array($key, ['A', 'B', 'C', 'D', 'E'], true)
                || isset($keys[$key])
                || (trim((string) ($option['content'] ?? '')) === ''
                    && !count(array_filter(
                        $option['source_fragments'] ?? [],
                        fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                            && !empty($fragment['relationship_resolved'])
                            && !empty($fragment['media_valid'])
                    )))) {
                throw ValidationException::withMessages(['docx' => $prefix . 'label opsi harus unik A-D dan isi opsi wajib lengkap.']);
            }
            $keys[$key] = true;
        }

    }
}
