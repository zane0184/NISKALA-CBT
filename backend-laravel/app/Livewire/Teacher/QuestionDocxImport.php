<?php

namespace App\Livewire\Teacher;

use App\Services\Questions\DocxQuestionDraftImporter;
use App\Services\Questions\CurriculumAutoMappingResolver;
use App\Models\TeacherSubjectAssignment;
use App\Services\Questions\DocxQuestionMediaExtractor;
use App\Services\Questions\DocxQuestionParser;
use App\Services\Questions\DocxQuestionPublicationRules;
use App\Services\Questions\DocxQuestionTemplate;
use App\Services\TeacherPortal\TeacherPortalDataService;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\QueryException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class QuestionDocxImport extends Component
{
    use WithFileUploads;

    public $file;
    public string $selectedAssignmentId = '';
    public array $selectedCpIds = [];
    public array $selectedOutcomeIds = [];
    public array $curriculumCpOptions = [];
    public array $curriculumOutcomeOptions = [];
    public array $curriculumCpDraftOptions = [];
    public array $curriculumOutcomeDraftOptions = [];
    public array $mappingCpSelections = [];
    public array $mappingOutcomeSelections = [];
    protected array $questions = [];
    public array $questionSummaries = [];
    public ?string $batchCacheWarning = null;
    #[Locked]
    public ?string $batchToken = null;
    public array $excludedContent = [];
    public array $summary = [];
    public array $sections = [];
    public bool $requiresSectionSplit = false;
    public ?string $selectedSection = null;
    #[Locked]
    public ?string $previewHash = null;
    #[Locked]
    public ?string $previewAssignmentId = null;
    #[Locked]
    public ?string $previewToken = null;
    #[Locked]
    public array $previewMedia = [];
    public bool $hasPreview = false;
    public int $previewActiveIndex = 0;
    public string $studentPreviewDevice = 'desktop';
    public string $studentPreviewFontScale = 'base';
    public bool $showStudentPreviewModal = false;
    public array $studentPreviewAnswers = [];
    public array $studentPreviewFlaggedQuestions = [];

    public function mount(): void
    {
        $this->authorizeAccess();
        $rows = $this->assignmentRows();
        $this->selectedAssignmentId = (string) ($rows[0]['assignment']->id ?? '');
        $this->reapplyCurriculumDefaults();
    }

    public function hydrate(): void
    {
        if (!$this->batchToken) {
            $this->invalidatePreview();
            return;
        }

        $rows = Cache::get($this->batchCacheKey());
        if (!is_array($rows)) {
            $this->batchCacheWarning = 'Masa penyimpanan preview soal telah berakhir. Silakan unggah ulang file Word (.docx) untuk membuat preview baru.';
            $this->invalidatePreview();
            return;
        }

        $this->batchCacheWarning = null;
        $this->questions = $rows;

        // Cache restores the canonical question rows; rebuild the dropdown
        // projection from those rows and the currently selected assignment.
        // reapplyCurriculumDefaults() preserves valid manual selections and
        // persists the synchronized question/dropdown state once.
        if ($this->hasPreview && $this->selectedAssignmentId !== ''
            && $this->previewAssignmentId === $this->selectedAssignmentId) {
            $this->reapplyCurriculumDefaults();
            return;
        }

        $this->mappingCpSelections = [];
        $this->mappingOutcomeSelections = [];
        $this->persistQuestionCache();
    }

    private function batchCacheKey(): string
    {
        return 'teacher-docx-import:' . (string) auth()->id() . ':' . (string) $this->batchToken;
    }

    private function persistQuestionCache(): void
    {
        if ($this->questions === []) {
            $this->questionSummaries = [];
            if ($this->batchToken) {
                Cache::forget($this->batchCacheKey());
            }
            return;
        }

        $this->batchToken ??= Str::random(64);
        $this->batchCacheWarning = null;
        $this->questionSummaries = [];
        $validCount = 0;
        $reviewCount = 0;
        foreach ($this->questions as $index => &$question) {
            $reasons = $this->reviewReasons($question);
            $question['review_reasons'] = $reasons;
            $question['review_status'] = $reasons === [] ? 'valid' : 'needs_review';
            // Valid rows are selected by default; preserve explicit teacher toggles.
            $question['included'] ??= $question['review_status'] === 'valid';
            $question['status'] = $question['review_status'] === 'valid' ? 'READY' : 'NEEDS_REVIEW';
            $validCount += $question['review_status'] === 'valid' ? 1 : 0;
            $reviewCount += $question['review_status'] === 'needs_review' ? 1 : 0;
            $this->questionSummaries[] = [
                'index' => (int) $index,
                'source_number' => (int) ($question['source_number'] ?? ($index + 1)),
                'question_type' => (string) ($question['question_type'] ?? ''),
                'publish_on_import' => (bool) ($question['publish_on_import'] ?? false),
                'status' => $question['review_status'] === 'needs_review' ? 'Perlu Cek' : 'Valid Awal',
                'review_reasons' => $reasons,
                'title' => mb_substr(trim(strip_tags((string) ($question['stem'] ?? ''))), 0, 90),
            ];
        }
        unset($question);
        Cache::put($this->batchCacheKey(), $this->questions, now()->addMinutes(60));

        $this->summary = array_merge($this->summary, [
            'total' => count($this->questions),
            'valid' => $validCount,
            'invalid' => $reviewCount,
        ]);

        $this->previewActiveIndex = $this->questions === []
            ? 0
            : min(max(0, $this->previewActiveIndex), count($this->questions) - 1);
    }

    /**
     * Preserve parser-mapped source answers when creating Livewire preview state.
     *
     * @param array<string, mixed> $question
     * @return array<string, mixed>
     */
    private function applyParsedAnswerKey(array $question): array
    {
        $type = (string) ($question['question_type'] ?? '');
        $sourceKey = strtoupper(trim((string) ($question['source_answer_key']['text'] ?? '')));
        $sourceStatus = (string) ($question['source_answer_key']['status'] ?? 'NOT_FOUND');
        $options = array_values($question['options'] ?? []);
        $availableKeys = array_map(
            static fn (array $option): string => strtoupper(trim((string) ($option['option_key'] ?? ''))),
            $options
        );
        $resolvedKeys = [];

        if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
            // Accept "Pernyataan 1 & 3", "1 & 3", "1, 3", and "A, C".
            $normalized = preg_replace('/\\bPERNYATAAN\\s*/iu', '', $sourceKey) ?? $sourceKey;
            $normalized = str_ireplace('DAN', ',', $normalized);
            $normalized = str_replace(['&', '+', '–', '—', '-'], ',', $normalized);
            $tokens = preg_split('/[,;|\\s]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach ($tokens as $token) {
                $resolvedKey = null;
                if (preg_match('/^[A-E]$/', $token) === 1 && in_array($token, $availableKeys, true)) {
                    $resolvedKey = $token;
                } elseif (preg_match('/^[1-5]$/', $token) === 1) {
                    $resolvedKey = $availableKeys[(int) $token - 1] ?? null;
                }
                if ($resolvedKey === null || in_array($resolvedKey, $resolvedKeys, true)) {
                    $resolvedKeys = [];
                    break;
                }
                $resolvedKeys[] = $resolvedKey;
            }
        }

        $expectedSelections = $question['metadata']['expected_selections'] ?? null;
        $canApply = in_array($sourceStatus, ['DETECTED_NEEDS_TEACHER_CONFIRMATION', 'APPLIED_AUTOMATICALLY'], true)
            && $resolvedKeys !== []
            && count(array_diff($resolvedKeys, $availableKeys)) === 0
            && (in_array($type, ['MULTIPLE_CHOICE', 'TRUE_FALSE'], true)
                ? count($resolvedKeys) === 1
                : (count($resolvedKeys) >= 2
                    && ($expectedSelections === null || count($resolvedKeys) === (int) $expectedSelections)));

        if ($type === 'TRUE_FALSE_GROUP') {
            $statements = array_values($question['statements'] ?? []);
            $normalizeStatementKey = static function (mixed $value): ?string {
                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }

                return match (strtoupper(trim((string) $value))) {
                    '1', 'B', 'BENAR', 'TRUE' => '1',
                    '0', 'S', 'SALAH', 'FALSE' => '0',
                    default => null,
                };
            };
            $normalizedStatements = array_map(static function (array $statement) use ($normalizeStatementKey): array {
                $statement['is_true'] = $normalizeStatementKey($statement['is_true'] ?? null) ?? '';
                return $statement;
            }, $statements);
            $canApply = in_array($sourceStatus, ['DETECTED_NEEDS_TEACHER_CONFIRMATION', 'APPLIED_AUTOMATICALLY'], true)
                && count($normalizedStatements) === 3
                && collect($normalizedStatements)->every(
                    static fn (array $statement): bool => in_array($statement['is_true'] ?? '', ['1', '0'], true)
                );

            // Keep Livewire preview state identical to the Blade option values.
            $question['statements'] = $normalizedStatements;
        }

        if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
            $question['options'] = array_map(
                static function (array $option) use ($resolvedKeys, $canApply): array {
                    $option['is_correct'] = $canApply
                        && in_array(strtoupper(trim((string) ($option['option_key'] ?? ''))), $resolvedKeys, true);
                    return $option;
                },
                $options
            );
        }

        if (in_array($sourceStatus, ['DETECTED_NEEDS_TEACHER_CONFIRMATION', 'APPLIED_AUTOMATICALLY'], true)) {
            $question['source_answer_key']['status'] = $canApply
                ? 'APPLIED_AUTOMATICALLY'
                : 'DETECTED_OPTION_NOT_FOUND';
            $question['answer_key_confirmed'] = $canApply;
        }

        return $question;
    }

    /**
     * Re-evaluate only repairable parser findings against the current preview
     * values. Unsupported source structures remain fail-closed until re-import.
     *
     * @return list<string>
     */
    private function reviewReasons(array $question): array
    {
        $options = array_values($question['options'] ?? []);
        $stemIsEmpty = trim(strip_tags((string) ($question['stem'] ?? ''))) === '';
        $type = (string) ($question['question_type'] ?? '');

        $reasons = array_filter($question['errors'] ?? [], function ($reason) use ($question, $options, $stemIsEmpty, $type): bool {
            $reason = (string) $reason;
            if (str_contains($reason, 'Teks soal belum ditemukan')) {
                return $stemIsEmpty;
            }
            if (str_contains($reason, 'pilihan jawaban belum lengkap')
                || str_contains($reason, 'Pilihan ganda harus memiliki')) {
                return in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE'], true)
                    && (count($options) < 2 || count($options) > 4);
            }
            if (str_contains($reason, 'Soal menjodohkan memerlukan')) {
                return $type === 'MATCHING' && count($question['matching_pairs'] ?? []) < 2;
            }
            if (str_contains($reason, 'Kunci jawaban') || str_contains($reason, 'kunci jawaban')) {
                $hasSelectedAnswer = collect($options)->contains(fn (array $option): bool =>
                    in_array($option['is_correct'] ?? false, [true, 1, '1'], true)
                );
                if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
                    return !$hasSelectedAnswer && empty($question['answer_key_confirmed']);
                }
                if ($type === 'SHORT_ANSWER') {
                    return empty($question['accepted_answers']);
                }
                if ($type === 'ESSAY') {
                    return trim((string) ($question['explanation'] ?? '')) === '';
                }
                if ($type === 'MATCHING') {
                    return empty($question['answer_key_confirmed']);
                }
                if ($type === 'TRUE_FALSE_GROUP') {
                    return !in_array($question['answer_key_confirmed'] ?? false, [true, 1, '1'], true);
                }

                return empty($question['answer_key_confirmed']);
            }

            return true;
        });

        if ($stemIsEmpty && !collect($reasons)->contains(
            fn ($reason): bool => str_contains((string) $reason, 'Teks soal belum ditemukan')
        )) {
            $reasons[] = 'Teks soal belum ditemukan atau masih kosong.';
        }

        if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE'], true)) {
            if (count($options) < 2 || count($options) > 4) {
                $reasons[] = 'Pilihan ganda harus memiliki 2 sampai 4 opsi.';
            }
            if (collect($options)->contains(fn (array $option): bool =>
                trim(strip_tags((string) ($option['content'] ?? ''))) === ''
            )) {
                $reasons[] = 'Konten salah satu pilihan jawaban masih kosong.';
            }
        }

        if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
            $hasSelectedAnswer = collect($options)->contains(fn (array $option): bool =>
                in_array($option['is_correct'] ?? false, [true, 1, '1'], true)
            );
            if (!$hasSelectedAnswer && !collect($reasons)->contains(
                fn ($reason): bool => str_contains(strtolower((string) $reason), 'kunci jawaban')
            )) {
                $reasons[] = 'Kunci jawaban belum terpilih atau tidak dapat dipetakan ke opsi.';
            }
        }

        if ($type === 'SHORT_ANSWER' && empty($question['accepted_answers'])) {
            $reasons[] = 'Jawaban yang diterima belum diisi.';
        }
        if ($type === 'ESSAY' && trim((string) ($question['explanation'] ?? '')) === '') {
            $reasons[] = 'Rubrik atau pedoman penilaian uraian belum diisi.';
        }
        if ($type === 'MATCHING' && count($question['matching_pairs'] ?? []) < 2) {
            $reasons[] = 'Soal menjodohkan memerlukan minimal dua pasangan.';
        }
        if ($type === 'TRUE_FALSE_GROUP') {
            $statements = array_values($question['statements'] ?? []);
            if (count($statements) !== 3 || !collect($statements)->every(fn (array $statement): bool =>
                trim((string) ($statement['text'] ?? '')) !== ''
                && in_array($statement['is_true'] ?? null, [true, false, 1, 0, '1', '0'], true)
            )) {
                $reasons[] = 'Tiga pernyataan dan kunci Benar/Salah harus lengkap.';
            }
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($reason): string => trim((string) $reason), $reasons),
            static fn (string $reason): bool => $reason !== ''
        )));
    }

    public function updateQuestionField(int $questionIndex, string $field, mixed $value): void
    {
        $this->authorizeAccess();
        abort_unless(isset($this->questions[$questionIndex]), 404, 'Soal preview tidak ditemukan.');

        $allowed = [
            'question_type', 'stem', 'difficulty', 'explanation', 'answer_key_confirmed',
            'publish_on_import', 'included', 'accepted_answers', 'stimulus.content', 'default_points',
        ];
        $isNestedOption = preg_match('/^options\.\d+\.(?:content|is_correct)$/', $field) === 1;
        $isNestedStatement = preg_match('/^statements\.\d+\.(?:text|is_true)$/', $field) === 1;
        $isNestedMatching = preg_match('/^matching_pairs\.\d+\.(?:left|right)$/', $field) === 1;
        abort_unless(in_array($field, $allowed, true) || $isNestedOption || $isNestedStatement || $isNestedMatching, 422);

        if ($field === 'default_points') {
            if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || (float) $value > 1000) {
                throw ValidationException::withMessages(['docx' => 'Bobot soal harus berupa angka antara 0 dan 1000.']);
            }
            $this->questions[$questionIndex]['default_points'] = round((float) $value, 2);
            $this->questions[$questionIndex]['default_points_manual'] = true;
        } elseif ($field === 'included') {
            $this->questions[$questionIndex]['included'] = in_array($value, [true, 1, '1', 'true', 'on'], true);
        } elseif ($field === 'publish_on_import') {
            $value = in_array($value, [true, 1, '1', 'true', 'on'], true);
            $this->questions[$questionIndex]['publish_on_import'] = $value;
            $this->questions[$questionIndex]['import_action'] = $value ? 'PUBLISH' : 'DRAFT';
        } elseif ($field === 'answer_key_confirmed' || str_ends_with($field, '.is_correct')) {
            $value = in_array($value, [true, 1, '1', 'true', 'on'], true);
            data_set($this->questions[$questionIndex], $field, $value);
        } elseif ($field === 'accepted_answers') {
            $answers = preg_split('/[\r\n,]+/u', (string) $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $this->questions[$questionIndex]['accepted_answers'] = array_values(array_unique(array_filter(
                array_map(static fn ($answer): string => trim(strip_tags($answer)), $answers),
                static fn (string $answer): bool => $answer !== ''
            )));
        } else {
            data_set($this->questions[$questionIndex], $field, $value);
        }

        if ($field === 'question_type') {
            if (in_array($value, ['ESSAY', 'TRUE_FALSE_GROUP', 'MATCHING', 'SHORT_ANSWER'], true)) {
                $this->questions[$questionIndex]['options'] = [];
            }
            if ($value === 'TRUE_FALSE_GROUP') {
                $statements = array_values($this->questions[$questionIndex]['statements'] ?? []);
                while (count($statements) < 3) {
                    $next = count($statements) + 1;
                    $statements[] = ['id' => 's' . $next, 'text' => '', 'is_true' => ''];
                }
                $this->questions[$questionIndex]['statements'] = array_slice($statements, 0, 3);
            }
            if (in_array($value, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE'], true) && empty($this->questions[$questionIndex]['options'])) {
                $this->questions[$questionIndex]['options'] = [
                    ['option_key' => 'A', 'content' => '', 'is_correct' => false],
                    ['option_key' => 'B', 'content' => '', 'is_correct' => false],
                ];
            }
            if ($value === 'TRUE_FALSE' && empty($this->questions[$questionIndex]['options'])) {
                $this->questions[$questionIndex]['options'] = [
                    ['option_key' => 'A', 'content' => 'BENAR', 'is_correct' => false],
                    ['option_key' => 'B', 'content' => 'SALAH', 'is_correct' => false],
                ];
            }
        }

        if ($field === 'included' || $field === 'default_points') {
            $this->rebalanceSelectedWeights();
        } else {
            $this->persistQuestionCache();
        }
    }

    private function authorizeAccess(): void
    {
        $user = auth()->user();
        abort_unless(
            $user
            && $user->tenant_id
            && $user->hasExactRole('GURU')
            && $user->hasPermission('question.view')
            && $user->hasPermission('question.manage'),
            403,
            'Import soal DOCX memerlukan akun Guru, penugasan aktif, serta kewenangan melihat dan mengelola Bank Soal.'
        );

        app(TeacherPortalAccess::class)->profile($user);
    }

    private function assignmentRows(): array
    {
        return app(TeacherPortalDataService::class)->assignmentOptions(auth()->user());
    }

    private function selectedAssignmentRow(): ?array
    {
        return collect($this->assignmentRows())->first(
            fn (array $row): bool => (string) $row['assignment']->id === $this->selectedAssignmentId
        );
    }

    /**
     * Normalize resolver and teacher-provided mapping IDs before caching/import.
     * Keep only non-empty scalar IDs and remove duplicates within this question.
     *
     * @param array<mixed> $ids
     * @return list<string>
     */
    private function normalizeMappingIds(array $ids): array
    {
        $ids = array_map(
            static fn (mixed $id): ?string => is_scalar($id) ? trim((string) $id) : null,
            $ids
        );

        return array_values(array_unique(array_filter(
            $ids,
            static fn (?string $id): bool => $id !== null && $id !== ''
        )));
    }

    /**
     * Mapping IDs may be shared by different questions in one DOCX batch.
     * Uniqueness is therefore checked on each concrete question array only.
     * UUID validation remains on every array item.
     *
     * @return array<string, array<int, mixed>>
     */
    private function questionMappingValidationRules(): array
    {
        $distinctWithinQuestion = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (!is_array($value)) {
                return;
            }

            $normalized = array_map(
                static fn (mixed $id): string => strtolower(trim((string) $id)),
                array_values($value)
            );

            if (count($normalized) !== count(array_unique($normalized))) {
                $fail('ID pemetaan tidak boleh berulang dalam satu soal.');
            }
        };

        return [
            'questions.*.mapping_cp_ids' => ['sometimes', 'array', $distinctWithinQuestion],
            'questions.*.mapping_cp_ids.*' => ['required', 'uuid'],
            'questions.*.mapping_outcome_ids' => ['sometimes', 'array', $distinctWithinQuestion],
            'questions.*.mapping_outcome_ids.*' => ['required', 'uuid'],
        ];
    }

    private function curriculumChoicesForPreview(): array
    {
        $assignment = $this->selectedAssignmentRow()['assignment'] ?? null;
        if (!$assignment instanceof TeacherSubjectAssignment) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $resolver = app(CurriculumAutoMappingResolver::class);
        $official = $resolver->validatedOptionsForAssignment($assignment);

        // Keep the legacy preview contract limited to official options.
        // Draft candidates are loaded through a separate method and never enter
        // the validated resolver or automatic MAPPED path.
        return $official;
    }

    private function draftCurriculumChoicesForPreview(): array
    {
        $assignment = $this->selectedAssignmentRow()['assignment'] ?? null;
        if (!$assignment instanceof TeacherSubjectAssignment) {
            return ['cp_draft_options' => [], 'outcome_draft_options' => []];
        }

        return app(CurriculumAutoMappingResolver::class)->draftOptionsForAssignment($assignment);
    }

    public function updatedMappingCpSelections(mixed $value, string $questionIndex): void
    {
        $this->updateQuestionMapping((int) $questionIndex, 'cp', [$value]);
    }

    public function updatedMappingOutcomeSelections(mixed $value, string $questionIndex): void
    {
        $this->updateQuestionMapping((int) $questionIndex, 'outcome', [$value]);
    }

    public function updateQuestionMapping(int $questionIndex, string $mappingType, array $ids): void
    {
        $this->authorizeAccess();
        abort_unless(isset($this->questions[$questionIndex]), 404, 'Soal preview tidak ditemukan.');
        abort_unless(in_array($mappingType, ['cp', 'outcome'], true), 422);
        $options = $this->curriculumChoicesForPreview()[
            $mappingType === 'cp' ? 'cp_options' : 'outcome_options'
        ];
        $draftChoices = $this->draftCurriculumChoicesForPreview();
        $draftOptions = $draftChoices[$mappingType === 'cp' ? 'cp_draft_options' : 'outcome_draft_options'] ?? [];
        $allowedIds = collect($options)->concat($draftOptions)->pluck('id')->all();
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        // Replaces abort_unless(count(array_diff($ids, $allowedIds)) === 0, 422, ...)
        // with a validation response so Livewire does not turn a rejected mapping into 405.
        if (count(array_diff($ids, $allowedIds)) !== 0) {
            throw ValidationException::withMessages([
                'curriculumMapping' => 'Pilihan CP/TP/ATP tidak tersedia dalam data lokal untuk tenant, mapel, dan fase penugasan aktif.',
            ]);
        }

        if ($mappingType === 'outcome' && isset($ids[0]) && str_starts_with($ids[0], 'catalog:')) {
            $this->questions[$questionIndex]['mapping_catalog_item_ids'] = $ids;
            $this->questions[$questionIndex]['mapping_outcome_ids'] = [];
            $this->questions[$questionIndex]['mapping_manual'] = true;
            $this->questions[$questionIndex]['mapping_pending_teacher'] = true;
            $this->questions[$questionIndex]['mapping_status'] = 'PENDING_TEACHER';
            $this->mappingOutcomeSelections[$questionIndex] = $ids[0];
            $this->persistQuestionCache();
            return;
        }

        $field = $mappingType === 'cp' ? 'mapping_cp_ids' : 'mapping_outcome_ids';
        $this->questions[$questionIndex][$field] = $ids;

        if ($mappingType === 'cp') {
            $selectedCpId = $ids[0] ?? '';
            $selectedOutcomeId = (string) ($this->mappingOutcomeSelections[$questionIndex] ?? '');
            $outcomeOptions = collect($this->curriculumOutcomeOptions)
                ->concat($this->curriculumOutcomeDraftOptions)
                ->values()
                ->all();
            $outcome = collect($outcomeOptions)
                ->first(fn (array $row): bool => (string) $row['id'] === $selectedOutcomeId
                    && (string) ($row['parent_cp_id'] ?? '') === $selectedCpId);

            if (!$outcome) {
                // Auto-fill only when this selected CP has exactly one
                // assignment-scoped TP/ATP candidate. Ambiguous or absent
                // candidates remain empty for explicit teacher review.
                $outcome = $selectedCpId !== ''
                    ? $this->uniqueOutcomeForCp($outcomeOptions, $selectedCpId)
                    : null;
            }

            $selectedOutcomeId = (string) ($outcome['id'] ?? '');
            $this->questions[$questionIndex]['mapping_outcome_ids'] = $selectedOutcomeId !== ''
                ? [$selectedOutcomeId]
                : [];
            $this->mappingOutcomeSelections[$questionIndex] = $selectedOutcomeId;
            $this->mappingCpSelections[$questionIndex] = $selectedCpId;
        } else {
            $this->questions[$questionIndex]['mapping_catalog_item_ids'] = [];
            $this->mappingOutcomeSelections[$questionIndex] = $ids[0] ?? '';
        }

        $this->questions[$questionIndex]['mapping_manual'] = true;
        $this->questions[$questionIndex]['mapping_status'] = 'MANUAL_SELECTION';
        $this->persistQuestionCache();
    }

    /**
     * Return a candidate only when exactly one strict, validated option exists.
     *
     * @param array<int, array<string, mixed>> $options
     * @return array<string, mixed>|null
     */
    private function uniqueOption(array $options): ?array
    {
        return count($options) === 1 ? $options[0] : null;
    }

    /**
     * Return the sole TP/ATP candidate linked to the selected CP.
     *
     * Candidate scope (tenant, subject, phase, assignment, registration,
     * version, owner, and subject structure) is enforced by the resolver
     * before these options reach the component. Parent CP is rechecked here
     * so a UI selection can never bind an outcome belonging to another CP.
     *
     * @param array<int, array<string, mixed>> $outcomes
     * @return array<string, mixed>|null
     */
    private function uniqueOutcomeForCp(array $outcomes, string $cpId): ?array
    {
        if ($cpId === '') {
            return null;
        }

        $matches = collect($outcomes)
            ->filter(fn (array $row): bool => (string) ($row['parent_cp_id'] ?? '') === $cpId)
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function reapplyCurriculumDefaults(): void
    {
        $assignment = $this->selectedAssignmentRow()['assignment'] ?? null;
        if (!$assignment instanceof TeacherSubjectAssignment) {
            $this->curriculumCpOptions = [];
            $this->curriculumOutcomeOptions = [];
            $this->curriculumCpDraftOptions = [];
            $this->curriculumOutcomeDraftOptions = [];
            $this->mappingCpSelections = [];
            $this->mappingOutcomeSelections = [];
            return;
        }

        $choices = $this->curriculumChoicesForPreview();
        $draftChoices = $this->draftCurriculumChoicesForPreview();
        $this->curriculumCpOptions = $choices['cp_options'];
        $this->curriculumOutcomeOptions = $choices['outcome_options'];
        $this->curriculumCpDraftOptions = $draftChoices['cp_draft_options'] ?? [];
        $this->curriculumOutcomeDraftOptions = $draftChoices['outcome_draft_options'] ?? [];
        $allOutcomeOptions = collect($this->curriculumOutcomeOptions)
            ->concat($this->curriculumOutcomeDraftOptions)
            ->values()
            ->all();
        $allowedCpIds = collect($this->curriculumCpOptions)
            ->concat($this->curriculumCpDraftOptions)
            ->pluck('id')
            ->map('strval')
            ->all();

        foreach ($this->questions as $index => $question) {
            if (!empty($question['mapping_manual'])) {
                // Explicit teacher choices remain authoritative. Keep the
                // original request for fail-closed PENDING_TEACHER handling,
                // while exposing only currently valid selections in the UI.
                $requestedCpIds = $this->normalizeMappingIds($question['mapping_cp_ids'] ?? []);
                $requestedOutcomeIds = $this->normalizeMappingIds($question['mapping_outcome_ids'] ?? []);
                $requestedCatalogIds = array_values(array_unique(array_filter(array_map('strval', $question['mapping_catalog_item_ids'] ?? []))));
                $validCatalogIds = array_values(array_intersect(
                    $requestedCatalogIds,
                    collect($this->curriculumOutcomeDraftOptions)
                        ->filter(fn (array $row): bool => ($row['origin'] ?? null) === 'INTERNAL_CATALOG')
                        ->pluck('id')->map('strval')->all()
                ));
                $validCpIds = $this->normalizeMappingIds(array_intersect($requestedCpIds, $allowedCpIds));
                $validOutcomeIds = $this->normalizeMappingIds(array_filter(
                    $requestedOutcomeIds,
                    fn (string $id): bool => collect($allOutcomeOptions)->contains(
                        fn (array $row): bool => (string) $row['id'] === $id
                            && in_array((string) ($row['parent_cp_id'] ?? ''), $validCpIds, true)
                    )
                ));

                $this->questions[$index]['mapping_cp_ids'] = $requestedCpIds;
                $this->questions[$index]['mapping_outcome_ids'] = $requestedCpIds === []
                    ? $requestedOutcomeIds
                    : $validOutcomeIds;
                $this->questions[$index]['mapping_catalog_item_ids'] = $validCatalogIds;
                $this->mappingCpSelections[$index] = $validCpIds[0] ?? '';
                $this->mappingOutcomeSelections[$index] = $validOutcomeIds[0] ?? ($validCatalogIds[0] ?? '');
                $this->questions[$index]['mapping_pending_teacher'] = $validCpIds === [] || $validOutcomeIds === [];
                $this->questions[$index]['mapping_status'] = $validCatalogIds !== []
                    ? 'PENDING_TEACHER'
                    : 'MANUAL_SELECTION';
                continue;
            }

            // Only strict, validated options may be auto-mapped. Draft/local
            // options remain visible for teacher selection but are not silently
            // promoted to MAPPED by a heuristic.
            // Recompute automatic choices from the current strict option set on
            // every preview/hydrate. A formerly unique choice must not survive
            // if the current data has become ambiguous.
            $uniqueCp = $this->uniqueOption($this->curriculumCpOptions);
            $cpIds = $uniqueCp ? [(string) $uniqueCp['id']] : [];
            $outcomeIds = [];

            // No text similarity/ranking is used here: when zero or multiple
            // CPs remain, or zero/multiple linked TP/ATP rows remain, guessing
            // would risk cross-curriculum mapping. A sole validated pair is the
            // only automatic path to MAPPED.
            if (count($cpIds) === 1) {
                $uniqueOutcome = $this->uniqueOutcomeForCp($this->curriculumOutcomeOptions, $cpIds[0]);
                if ($uniqueOutcome) {
                    $outcomeIds = [(string) $uniqueOutcome['id']];
                }
            }

            $this->questions[$index]['mapping_cp_ids'] = $cpIds;
            $this->questions[$index]['mapping_outcome_ids'] = $outcomeIds;
            $this->mappingCpSelections[$index] = $cpIds[0] ?? '';
            $this->mappingOutcomeSelections[$index] = $outcomeIds[0] ?? '';
            $this->questions[$index]['mapping_pending_teacher'] = $cpIds === [] || $outcomeIds === [];
            $this->questions[$index]['mapping_status'] = $this->questions[$index]['mapping_pending_teacher']
                ? 'PENDING_TEACHER'
                : 'AUTO_MAPPED';
        }

        $this->persistQuestionCache();
    }

    public function updatedSelectedAssignmentId(): void
    {
        $this->selectedCpIds = [];
        $this->selectedOutcomeIds = [];
        $this->reapplyCurriculumDefaults();

        // Multi-section DOCX is previewed before its assignment is chosen.
        if ($this->hasPreview && $this->previewHash && $this->requiresSectionSplit
            && $this->previewAssignmentId === null && $this->selectedAssignmentId !== '') {
            $this->previewAssignmentId = $this->selectedAssignmentId;
            return;
        }

        if ($this->previewAssignmentId !== null
            && !hash_equals($this->previewAssignmentId, $this->selectedAssignmentId)) {
            $this->invalidatePreview();
        }
    }

    public function updatedSelectedSection(): void
    {
        $this->selectedAssignmentId = '';
        $this->selectedCpIds = [];
        $this->selectedOutcomeIds = [];
        $this->curriculumCpOptions = [];
        $this->curriculumOutcomeOptions = [];
        $this->previewAssignmentId = null;

        // Each document section is imported as its own batch. Rebalance only
        // the newly selected section so its publication total remains 100.
        if ($this->hasPreview && $this->requiresSectionSplit && $this->selectedSection !== null && $this->selectedSection !== '') {
            $this->rebalanceSelectedWeights();
        }
    }

    private function clearImagePreview(): void
    {
        if ($this->previewToken) {
            Storage::disk('local')->deleteDirectory('docx-import-previews/' . $this->previewToken);
            $previews = session()->get('teacher_docx_image_previews', []);
            unset($previews[$this->previewToken]);
            session()->put('teacher_docx_image_previews', $previews);
        }

        $this->previewToken = null;
        $this->previewMedia = [];
    }

    /**
     * Create short-lived, session-bound image URLs for the review screen.
     * The original DOCX is still re-parsed at import time; these files are display-only.
     */
    private function createImagePreview(string $docxPath, array $questions): void
    {
        $this->cleanupExpiredImagePreviews();
        $mediaBySequence = app(DocxQuestionMediaExtractor::class)
            ->extractForQuestions($docxPath, $questions);

        if ($mediaBySequence === []) {
            return;
        }

        $token = Str::random(64);
        $expiresAt = now()->addMinutes(15)->timestamp;
        $storedFiles = [];
        $previewBySequence = [];

        try {
            $optionPreviewBySequence = [];
            foreach ($mediaBySequence as $sequence => $images) {
                foreach (($images['options'] ?? []) as $optionKey => $optionImages) {
                    foreach ($optionImages as $image) {
                        $extension = ($image['mime_type'] ?? null) === 'image/jpeg' ? 'jpg' : 'png';
                        $filename = Str::lower(Str::random(32)) . '.' . $extension;
                        $relativePath = 'docx-import-previews/' . $token . '/' . $filename;
                        if (!Storage::disk('local')->put($relativePath, $image['bytes'])) {
                            throw new \RuntimeException('Gagal menyimpan preview gambar opsi DOCX secara privat.');
                        }
                        $storedFiles[$filename] = [
                            'path' => $relativePath,
                            'mime_type' => $image['mime_type'],
                            'sha256' => $image['sha256'],
                        ];
                        $optionPreviewBySequence[(int) $sequence][$optionKey][] = [
                            'url' => route('teacher.questions.import-docx.media-preview', [
                                'token' => $token,
                                'file' => $filename,
                            ]),
                            'mime_type' => $image['mime_type'],
                        ];
                    }
                }

                foreach ($images as $imageKey => $image) {
                    if (!is_int($imageKey)) {
                        continue;
                    }
                    $extension = ($image['mime_type'] ?? null) === 'image/jpeg' ? 'jpg' : 'png';
                    $filename = Str::lower(Str::random(32)) . '.' . $extension;
                    $relativePath = 'docx-import-previews/' . $token . '/' . $filename;
                    if (!Storage::disk('local')->put($relativePath, $image['bytes'])) {
                        throw new \RuntimeException('Gagal menyimpan preview gambar DOCX secara privat.');
                    }
                    $storedFiles[$filename] = [
                        'path' => $relativePath,
                        'mime_type' => $image['mime_type'],
                        'sha256' => $image['sha256'],
                    ];
                    $previewBySequence[(int) $sequence][] = [
                        'url' => route('teacher.questions.import-docx.media-preview', [
                            'token' => $token,
                            'file' => $filename,
                        ]),
                        'mime_type' => $image['mime_type'],
                    ];
                }
            }

            foreach ($this->questions as $questionIndex => &$question) {
                $sequence = (int) ($question['source_locator']['sequence'] ?? 0);
                $question['preview_stem_media'] = array_values($previewBySequence[$sequence] ?? []);
                foreach (($question['options'] ?? []) as $optionIndex => $option) {
                    $key = strtoupper((string) ($option['option_key'] ?? ''));
                    $question['options'][$optionIndex]['preview_media'] =
                        $optionPreviewBySequence[$sequence][$key] ?? [];
                }
            }
            unset($question);

            if ($storedFiles !== []) {
                $previews = session()->get('teacher_docx_image_previews', []);
                $previews[$token] = [
                    'user_id' => (string) auth()->id(),
                    'tenant_id' => (string) auth()->user()->tenant_id,
                    'expires_at' => $expiresAt,
                    'files' => $storedFiles,
                ];
                session()->put('teacher_docx_image_previews', $previews);
                $this->previewToken = $token;
                $this->previewMedia = $previewBySequence;
            }
        } catch (\Throwable $exception) {
            Storage::disk('local')->deleteDirectory('docx-import-previews/' . $token);
            throw $exception;
        }
    }

    /** Opportunistic cleanup; a scheduled cleanup is still required for abandoned sessions. */
    private function cleanupExpiredImagePreviews(): void
    {
        $previews = session()->get('teacher_docx_image_previews', []);
        foreach ($previews as $token => $preview) {
            if ((int) ($preview['expires_at'] ?? 0) < now()->timestamp) {
                Storage::disk('local')->deleteDirectory('docx-import-previews/' . $token);
                unset($previews[$token]);
            }
        }
        session()->put('teacher_docx_image_previews', $previews);

        $cutoff = now()->subHours(2)->timestamp;
        foreach (Storage::disk('local')->directories('docx-import-previews') as $directory) {
            $files = Storage::disk('local')->allFiles($directory);
            if ($files === []) {
                Storage::disk('local')->deleteDirectory($directory);
                continue;
            }

            $allExpired = true;
            foreach ($files as $file) {
                if (Storage::disk('local')->lastModified($file) >= $cutoff) {
                    $allExpired = false;
                    break;
                }
            }

            if ($allExpired) {
                Storage::disk('local')->deleteDirectory($directory);
            }
        }
    }

    private function invalidatePreview(): void
    {
        $this->clearImagePreview();
        if ($this->batchToken) {
            Cache::forget($this->batchCacheKey());
        }
        $this->batchToken = null;
        $this->questionSummaries = [];
        $this->questions = [];
        $this->mappingCpSelections = [];
        $this->mappingOutcomeSelections = [];
        $this->curriculumCpOptions = [];
        $this->curriculumOutcomeOptions = [];
        $this->selectedCpIds = [];
        $this->selectedOutcomeIds = [];
        $this->excludedContent = [];
        $this->summary = [];
        $this->sections = [];
        $this->requiresSectionSplit = false;
        $this->selectedSection = null;
        $this->previewActiveIndex = 0;
        $this->previewHash = null;
        $this->previewAssignmentId = null;
        $this->hasPreview = false;
    }

    public function updated(string $propertyName, mixed $value): void
    {
        if (!preg_match('/^questions\.(\d+)\.question_type$/', $propertyName, $match)) {
            return;
        }

        $index = (int) $match[1];
        if (!isset($this->questions[$index])) {
            return;
        }

        if (in_array($value, ['ESSAY', 'TRUE_FALSE_GROUP'], true)) {
            $this->questions[$index]['options'] = [];
        }

        if ($value === 'TRUE_FALSE_GROUP') {
            $statements = array_values($this->questions[$index]['statements'] ?? []);
            while (count($statements) < 3) {
                $next = count($statements) + 1;
                $statements[] = ['id' => 's' . $next, 'text' => '', 'is_true' => ''];
            }
            $this->questions[$index]['statements'] = array_slice($statements, 0, 3);
        }

        if (in_array($value, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE'], true) && empty($this->questions[$index]['options'])) {
            $this->questions[$index]['options'] = [
                ['option_key' => 'A', 'content' => '', 'is_correct' => false],
                ['option_key' => 'B', 'content' => '', 'is_correct' => false],
            ];
        }

        if ($value === 'TRUE_FALSE' && empty($this->questions[$index]['options'])) {
            $this->questions[$index]['options'] = [
                ['option_key' => 'A', 'content' => 'BENAR', 'is_correct' => false],
                ['option_key' => 'B', 'content' => 'SALAH', 'is_correct' => false],
            ];
        }
        $this->persistQuestionCache();
    }

    public function rebalanceSelectedWeights(): void
    {
        $this->authorizeAccess();
        abort_unless($this->hasPreview, 409, 'Buat preview dokumen terlebih dahulu.');

        $selectedIndexes = [];
        $manualIndexes = [];
        foreach ($this->questions as $index => $question) {
            $belongsToSelectedSection = !$this->requiresSectionSplit
                || ($question['source_section'] ?? null) === $this->selectedSection;
            if (!$belongsToSelectedSection || empty($question['included'])) {
                continue;
            }

            if (!empty($question['default_points_manual'])) {
                $manualIndexes[] = $index;
            } else {
                $selectedIndexes[] = $index;
            }
        }

        $manualCents = 0;
        foreach ($manualIndexes as $questionIndex) {
            $manualCents += (int) round((float) ($this->questions[$questionIndex]['default_points'] ?? 0) * 100);
        }
        if ($manualCents > 10000) {
            throw ValidationException::withMessages(['docx' => 'Total bobot manual soal terpilih tidak boleh melebihi 100 poin.']);
        }

        if ($selectedIndexes === []) {
            if ($manualIndexes !== [] && $manualCents !== 10000) {
                throw ValidationException::withMessages(['docx' => 'Atur bobot manual soal terpilih hingga tepat 100 poin, atau sisakan soal otomatis untuk dibagi.']);
            }
        } elseif ($manualIndexes === []) {
            $weights = app(DocxQuestionPublicationRules::class)->distributeDefaultPoints(count($selectedIndexes));
            foreach ($selectedIndexes as $position => $questionIndex) {
                $this->questions[$questionIndex]['default_points'] = $weights[$position];
            }
        } else {
            $remainingCents = 10000 - $manualCents;
            $baseCents = intdiv($remainingCents, count($selectedIndexes));
            $remainderCents = $remainingCents % count($selectedIndexes);
            foreach ($selectedIndexes as $position => $questionIndex) {
                $this->questions[$questionIndex]['default_points'] =
                    ($baseCents + ($position < $remainderCents ? 1 : 0)) / 100;
            }
        }
        $this->persistQuestionCache();
    }

    public function addGroupedStatement(int $questionIndex): void
    {
        if (!isset($this->questions[$questionIndex]) || count($this->questions[$questionIndex]['statements'] ?? []) >= 3) {
            return;
        }
        $next = count($this->questions[$questionIndex]['statements'] ?? []) + 1;
        $this->questions[$questionIndex]['statements'][] = [
            'id' => 's' . $next,
            'text' => '',
            'is_true' => '',
        ];
        $this->persistQuestionCache();
    }

    public function removeGroupedStatement(int $questionIndex, int $statementIndex): void
    {
        if (!isset($this->questions[$questionIndex]['statements'])
            || count($this->questions[$questionIndex]['statements']) <= 3
            || !isset($this->questions[$questionIndex]['statements'][$statementIndex])) {
            return;
        }
        unset($this->questions[$questionIndex]['statements'][$statementIndex]);
        $this->questions[$questionIndex]['statements'] = array_values($this->questions[$questionIndex]['statements']);
        $this->persistQuestionCache();
    }

    public function preview(): void
    {
        $this->authorizeAccess();
        $this->validate([
            'file' => ['required', 'file', 'extensions:docx', 'max:10240'],
            'selectedAssignmentId' => ['nullable', 'uuid'],
        ]);

        // Clear old preview before parsing a replacement upload.
        $this->invalidatePreview();

        $result = app(DocxQuestionParser::class)->parse($this->file->getRealPath());
        if ((int) ($result['total'] ?? 0) === 0) {
            throw ValidationException::withMessages([
                'docx' => 'Belum ada soal yang dapat dikenali. Pastikan setiap soal memakai nomor otomatis/nomor 1., 2., dan seterusnya; pilihan A-D boleh berupa penomoran otomatis Word. Periksa struktur dokumen lalu unggah ulang.',
            ]);
        }

        $this->questions = array_map(function (array $question): array {
            $question['mapping_cp_ids'] = [];
            $question['mapping_outcome_ids'] = [];
            $question['mapping_manual'] = false;
            $question['mapping_pending_teacher'] = false;
            $question['mapping_status'] = 'NOT_MAPPED';
            $question['import_action'] = 'PUBLISH';
            $question['publish_on_import'] = true;
            $question['difficulty'] = $question['difficulty'] ?? 'MEDIUM';
            $question['default_points'] = 0.0;
            $question['default_points_manual'] = false;
            $question['explanation'] = '';
            // A clear, explicit source key is authoritative and is applied automatically.
            // Missing or ambiguous keys remain unset and are routed to repair.
            $question['answer_key_confirmed'] = false;
            $sourceAnswerKey = strtoupper(trim((string) (
                $question['source_answer_key']['text'] ?? ''
            )));
            $sourceAnswerKeyStatus = (string) (
                $question['source_answer_key']['status'] ?? 'NOT_FOUND'
            );

            $question = $this->applyParsedAnswerKey($question);
            $question['options'] = array_map(function (array $option): array {
                $option['source_fragments'] = array_map(function (array $fragment): array {
                    unset($fragment['xml'], $fragment['structure']);
                    return $fragment;
                }, $option['source_fragments'] ?? []);
                $option['preview_media'] = [];
                return $option;
            }, $question['options'] ?? []);

            $question['source_fragments'] = array_map(function (array $fragment): array {
                unset($fragment['xml'], $fragment['structure']);
                return $fragment;
            }, $question['source_fragments'] ?? []);
            if (isset($question['stimulus']['source_fragments'])) {
                $question['stimulus']['source_fragments'] = array_map(function (array $fragment): array {
                    unset($fragment['xml']);
                    return $fragment;
                }, $question['stimulus']['source_fragments']);
            }
            if (($question['question_type'] ?? null) === 'SHORT_ANSWER') {
                $sourceAnswers = preg_split('/[\r\n,;|]+/u', (string) ($question['source_answer_key']['text'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $question['accepted_answers'] = array_values(array_unique(array_filter(
                    array_map(static fn ($answer): string => trim(strip_tags($answer)), $sourceAnswers),
                    static fn (string $answer): bool => $answer !== ''
                )));
                $question['answer_key_confirmed'] = $question['accepted_answers'] !== []
                    && $sourceAnswerKeyStatus === 'DETECTED_NEEDS_TEACHER_CONFIRMATION';
                if ($question['answer_key_confirmed']) {
                    $question['source_answer_key']['status'] = 'APPLIED_AUTOMATICALLY';
                }
            }
            if (($question['question_type'] ?? null) === 'MATCHING') {
                $question['matching_pairs'] = array_values($question['matching_pairs'] ?? []);
                $question['answer_key_confirmed'] = count($question['matching_pairs']) >= 2
                    && collect($question['matching_pairs'])->every(fn (array $pair): bool =>
                        trim((string) ($pair['left'] ?? '')) !== '' && trim((string) ($pair['right'] ?? '')) !== ''
                    );
                if ($question['answer_key_confirmed']) {
                    $question['source_answer_key'] = [
                        'status' => 'APPLIED_AUTOMATICALLY',
                        'text' => 'Pasangan dipetakan dari tabel Word',
                    ];
                }
            }
            // applyParsedAnswerKey() already normalized grouped answers to option strings.
            return $question;
        }, $result['questions']);
        $defaultWeights = app(DocxQuestionPublicationRules::class)->distributeDefaultPoints(count($this->questions));
        foreach ($this->questions as $index => &$question) {
            $question['default_points'] = $defaultWeights[$index] ?? 0.0;
        }
        unset($question);
        $this->excludedContent = $result['excluded_content'] ?? [];
        $this->sections = $result['sections'] ?? [];
        $this->requiresSectionSplit = (bool) ($result['requires_section_split'] ?? false);
        $this->selectedSection = $this->sections[0]['title'] ?? null;
        if ($this->requiresSectionSplit) {
            $this->selectedAssignmentId = '';
            $this->selectedCpIds = [];
            $this->selectedOutcomeIds = [];
            $this->curriculumCpOptions = [];
            $this->curriculumOutcomeOptions = [];
            $this->previewAssignmentId = null;
        } else {
            abort_unless($this->selectedAssignmentRow(), 403, 'Penugasan tidak ditemukan atau bukan milik Guru yang sedang masuk.');
            $this->previewAssignmentId = $this->selectedAssignmentId;
        }
        $this->summary = [
            'total' => $result['total'],
            'valid' => $result['valid'],
            'invalid' => $result['invalid'],
            'excluded' => count($this->excludedContent),
        ];
        $this->createImagePreview($this->file->getRealPath(), $this->questions);
        $this->previewHash = $result['file_sha256'];
        $this->hasPreview = true;
        // Establish the final preview cache identity before deriving per-question
        // curriculum selections. This keeps the parsed rows, dropdown state and
        // cached preview in one consistent Livewire render cycle.
        $this->batchToken = Str::random(64);
        if (!$this->requiresSectionSplit && $this->selectedAssignmentId !== '') {
            $this->reapplyCurriculumDefaults();
        } else {
            $this->curriculumCpOptions = [];
            $this->curriculumOutcomeOptions = [];
            $this->mappingCpSelections = [];
            $this->mappingOutcomeSelections = [];
        }
        $this->persistQuestionCache();
        $this->rebalanceSelectedWeights();
    }

    public function importQuestions()
    {
        $this->authorizeAccess();
        $this->validate([
            'file' => ['required', 'file', 'extensions:docx', 'max:10240'],
            'selectedAssignmentId' => ['required', 'uuid'],
            'questionSummaries' => ['required', 'array', 'min:1'],
            'questionSummaries.*.publish_on_import' => ['sometimes', 'boolean'],
        ]);

        if (!$this->hasPreview || !$this->previewHash || !$this->previewAssignmentId) {
            throw ValidationException::withMessages(['docx' => 'Pilih penugasan yang sesuai dan buat preview dokumen terlebih dahulu.']);
        }

        if (!hash_equals($this->previewAssignmentId, $this->selectedAssignmentId)) {
            throw ValidationException::withMessages(['docx' => 'Penugasan berubah setelah preview. Buat preview ulang sebelum menyimpan.']);
        }

        $candidateRows = collect($this->questions)
            ->filter(fn (array $question): bool => !empty($question['included'])
                && (!$this->requiresSectionSplit
                    || ($question['source_section'] ?? null) === $this->selectedSection))
            ->values()
            ->all();
        $dispositionGroups = app(DocxQuestionPublicationRules::class)->partitionByDisposition($candidateRows);
        if ($dispositionGroups['publish'] === [] && $dispositionGroups['draft'] === []) {
            throw ValidationException::withMessages([
                'docx' => 'Tidak ada soal yang dipilih untuk disimpan. Ubah minimal satu soal menjadi Publikasikan atau Simpan sebagai DRAFT.',
            ]);
        }

        $freshHash = hash_file('sha256', $this->file->getRealPath());
        if (!hash_equals($this->previewHash, $freshHash)) {
            throw ValidationException::withMessages(['docx' => 'File berubah setelah preview. Unggah ulang dan buat preview baru.']);
        }

        // Re-parse the server-held upload at confirmation time. Unsupported
        // embedded content must never disappear silently during draft save.
        $freshParse = app(DocxQuestionParser::class)->parse($this->file->getRealPath());
        $freshSections = collect($freshParse['sections'] ?? []);
        $requiresSectionSelection = (bool) ($freshParse['requires_section_split'] ?? false);

        if ($requiresSectionSelection
            && !$freshSections->contains(fn (array $section): bool => ($section['title'] ?? null) === $this->selectedSection)) {
            throw ValidationException::withMessages([
                'selectedSection' => 'Pilih satu bagian mata pelajaran yang benar-benar terdeteksi pada dokumen.',
            ]);
        }

        // The parser output is the authority for source identity and unsupported
        // features. Livewire state is used only for explicit teacher edits and
        // include/exclude choices; its READY/NEEDS_REVIEW status is never trusted.
        if ($requiresSectionSelection !== $this->requiresSectionSplit) {
            throw ValidationException::withMessages([
                'docx' => 'Struktur bagian pada preview tidak cocok dengan hasil pembacaan ulang dokumen. Buat preview baru.',
            ]);
        }

        $freshQuestions = collect($freshParse['questions'] ?? []);
        $previewRowsForSection = collect($this->questions)->filter(
            fn (array $question): bool => !$requiresSectionSelection
                || ($question['source_section'] ?? null) === $this->selectedSection
        );
        $freshRowsForSection = $freshQuestions->filter(
            fn (array $question): bool => !$requiresSectionSelection
                || ($question['source_section'] ?? null) === $this->selectedSection
        );
        $previewSequences = $previewRowsForSection
            ->map(fn (array $question): int => (int) ($question['source_locator']['sequence'] ?? 0))
            ->values()->all();
        $freshSequences = $freshRowsForSection
            ->map(fn (array $question): int => (int) ($question['source_locator']['sequence'] ?? 0))
            ->values()->all();
        sort($previewSequences);
        sort($freshSequences);
        if (count($previewSequences) !== count($freshSequences)
            || count(array_unique($previewSequences)) !== count($previewSequences)
            || count(array_unique($freshSequences)) !== count($freshSequences)
            || $previewSequences !== $freshSequences) {
            throw ValidationException::withMessages([
                'docx' => 'Jumlah atau himpunan urutan soal pada preview berubah dibanding pembacaan ulang dokumen. Buat preview baru.',
            ]);
        }

        $previewBySequence = $previewRowsForSection->keyBy(
            fn (array $question): int => (int) ($question['source_locator']['sequence'] ?? 0)
        );

        $questionsForImport = [];
        $selectedSequences = [];
        foreach ($freshQuestions as $sourceRow) {
            if ($requiresSectionSelection
                && ($sourceRow['source_section'] ?? null) !== $this->selectedSection) {
                continue;
            }

            $sequence = (int) ($sourceRow['source_locator']['sequence'] ?? 0);
            $previewRow = $previewBySequence->get($sequence);
            if (!$previewRow
                || (int) ($previewRow['source_number'] ?? 0) !== (int) ($sourceRow['source_number'] ?? 0)) {
                throw ValidationException::withMessages([
                    'docx' => 'Identitas soal pada preview tidak cocok dengan hasil pembacaan ulang dokumen. Buat preview baru.',
                ]);
            }

            // Excluded rows are not imported. A selected repair row may still be
            // saved as DRAFT; it must never block other selected, valid rows.
            if (empty($previewRow['included'])) {
                continue;
            }

            // Only teacher-editable fields are accepted from the browser. Source
            // locators, media references, OOXML fragments, blocked features and
            // parser review reasons always come from the fresh server parse.
            $questionRow = $sourceRow;
            // Selection was verified against server-side preview state; explicitly pass it to the fail-closed importer.
            $questionRow['included'] = true;
            $questionRow['mapping_cp_ids'] = array_values($previewRow['mapping_cp_ids'] ?? []);
            $questionRow['mapping_outcome_ids'] = array_values($previewRow['mapping_outcome_ids'] ?? []);
            $questionRow['mapping_catalog_item_ids'] = array_values($previewRow['mapping_catalog_item_ids'] ?? []);
            $questionRow['mapping_manual'] = (bool) ($previewRow['mapping_manual'] ?? false);
            $questionRow['mapping_pending_teacher'] = (bool) ($previewRow['mapping_pending_teacher'] ?? false);
            foreach (['question_type', 'stem', 'difficulty', 'options', 'statements', 'matching_pairs', 'accepted_answers', 'table_rows', 'default_points', 'explanation', 'answer_key_confirmed', 'publish_on_import'] as $editableField) {
                if (array_key_exists($editableField, $previewRow)) {
                    $questionRow[$editableField] = $previewRow[$editableField];
                }
            }

            // Keep option media references from the fresh server-side parse;
            // Livewire may submit editable text/answer flags, never source paths.
            $freshOptionsByKey = collect($sourceRow['options'] ?? [])->keyBy(
                fn (array $option): string => strtoupper((string) ($option['option_key'] ?? ''))
            );
            foreach ($questionRow['options'] ?? [] as $optionIndex => $option) {
                $optionKey = strtoupper((string) ($option['option_key'] ?? ''));
                $questionRow['options'][$optionIndex]['source_fragments'] =
                    $freshOptionsByKey->get($optionKey)['source_fragments'] ?? [];
            }
            if (isset($sourceRow['stimulus']) && is_array($sourceRow['stimulus'])) {
                $questionRow['stimulus'] = $sourceRow['stimulus'];
                if (isset($previewRow['stimulus']['content'])) {
                    $questionRow['stimulus']['content'] = $previewRow['stimulus']['content'];
                }
            }

            $questionRow['import_action'] = !empty($previewRow['publish_on_import']) ? 'PUBLISH' : 'DRAFT';
            if (($questionRow['question_type'] ?? null) === 'TRUE_FALSE_GROUP') {
                $statements = $questionRow['statements'] ?? [];
                $questionRow['answer_key_confirmed'] = count($statements) === 3
                    && collect($statements)->every(fn (array $statement): bool =>
                        trim((string) ($statement['text'] ?? '')) !== ''
                        && in_array($statement['is_true'] ?? null, [true, false, 1, 0, '1', '0'], true)
                    );
            } elseif (($questionRow['question_type'] ?? null) === 'ESSAY') {
                $questionRow['answer_key_confirmed'] = trim((string) ($questionRow['explanation'] ?? '')) !== '';
            }
            $questionRow['source_review_required'] = !empty($sourceRow['errors']);
            $questionRow['source_review_reasons'] = array_values($sourceRow['errors'] ?? []);
            $questionsForImport[] = $questionRow;
            $selectedSequences[] = $sequence;
        }

        if ($questionsForImport === []) {
            throw ValidationException::withMessages([
                'docx' => 'Tidak ada soal yang dipilih untuk disimpan. Ubah minimal satu soal menjadi Publikasikan atau Simpan sebagai DRAFT.',
            ]);
        }

        validator(['questions' => $questionsForImport], [
            'questions' => ['required', 'array', 'min:1'],
            'questions.*.source_number' => ['required', 'integer', 'min:1'],
            'questions.*.import_action' => ['required', 'in:PUBLISH,DRAFT'],
            // Structural defects are item-level repair states, not batch validation failures.
            // Keep transport/type/size validation here; the importer validates exam semantics
            // independently and stores the original parsed row when those semantics fail.
            'questions.*.question_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'questions.*.stem' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'questions.*.difficulty' => ['sometimes', 'nullable', 'string', 'max:20'],
            'questions.*.options' => ['sometimes', 'array', 'max:20'],
            'questions.*.options.*' => ['array'],
            'questions.*.options.*.option_key' => ['sometimes', 'nullable', 'string', 'max:10'],
            'questions.*.options.*.content' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'questions.*.options.*.is_correct' => ['sometimes', 'boolean'],
            'questions.*.answer_key_confirmed' => ['sometimes', 'boolean'],
            'questions.*.default_points' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'questions.*.explanation' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'questions.*.statements' => ['sometimes', 'array', 'max:20'],
            'questions.*.statements.*' => ['array'],
            'questions.*.statements.*.id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'questions.*.statements.*.text' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'questions.*.statements.*.is_true' => ['sometimes', 'nullable', 'in:0,1'],
            'questions.*.stimulus.content' => ['sometimes', 'nullable', 'string', 'max:30000'],
            'questions.*.accepted_answers' => ['sometimes', 'array', 'max:20'],
            'questions.*.accepted_answers.*' => ['string', 'max:1000'],
            'questions.*.matching_pairs' => ['sometimes', 'array', 'max:20'],
            'questions.*.matching_pairs.*' => ['array'],
            'questions.*.matching_pairs.*.key' => ['sometimes', 'string', 'max:10'],
            'questions.*.matching_pairs.*.left' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'questions.*.matching_pairs.*.right' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'questions.*.source_section' => ['sometimes', 'nullable', 'string', 'max:120'],
            'questions.*.table_rows' => ['sometimes', 'array', 'max:100'],
            'questions.*.table_rows.*' => ['array', 'max:20'],
            'questions.*.table_rows.*.*' => ['nullable', 'string', 'max:12000'],
            ...$this->questionMappingValidationRules(),
        ])->validate();

        $blockedSequences = $freshQuestions
            ->filter(fn (array $question): bool => ($question['blocked_features'] ?? []) !== [])
            ->map(fn (array $question): int => (int) ($question['source_locator']['sequence'] ?? 0))
            ->all();
        // Preserve rows with blocked media as repairable DRAFTs. Their text and
        // source evidence remain importable; unsafe media payloads are not extracted.
        foreach ($questionsForImport as &$questionRow) {
            $sequence = (int) ($questionRow['source_locator']['sequence'] ?? 0);
            if (in_array($sequence, $blockedSequences, true)) {
                $questionRow['source_review_required'] = true;
                $questionRow['source_review_reasons'] = array_values(array_unique(array_merge(
                    $questionRow['source_review_reasons'] ?? [],
                    ['Relasi gambar atau format media sumber belum dapat diproses dengan aman.']
                )));
                $questionRow['import_action'] = 'DRAFT';
            }
        }
        unset($questionRow);

        $questionsForPublication = array_values(array_filter(
            $questionsForImport,
            fn (array $question): bool => ($question['import_action'] ?? 'PUBLISH') === 'PUBLISH'
        ));
        $publicationRules = app(DocxQuestionPublicationRules::class);
        $publicationErrors = $questionsForPublication !== []
            ? $publicationRules->validateForPublication($questionsForPublication, false)
            : [];
        // Invalid checked rows are not discarded and do not abort valid rows.
        // They are downgraded to DRAFT with an item-specific repair reason.
        if ($publicationErrors !== []) {
            foreach ($publicationErrors as $index => $reason) {
                if (!is_int($index) || !isset($questionsForPublication[$index])) {
                    continue;
                }
                $sequence = (int) ($questionsForPublication[$index]['source_locator']['sequence'] ?? 0);
                foreach ($questionsForImport as &$row) {
                    if ((int) ($row['source_locator']['sequence'] ?? 0) === $sequence) {
                        $row['import_action'] = 'DRAFT';
                        $row['source_review_required'] = true;
                        $row['source_review_reasons'] = array_values(array_unique(array_merge($row['source_review_reasons'] ?? [], [$reason])));
                        break;
                    }
                }
                unset($row);
            }
        }

        $assignmentRow = $this->selectedAssignmentRow();
        abort_unless($assignmentRow, 403, 'Penugasan tidak ditemukan atau bukan milik Guru yang sedang masuk.');

        try {
            $result = app(DocxQuestionDraftImporter::class)->import(
                $questionsForImport,
                $this->previewHash,
                $this->selectedAssignmentId,
                [],
                [],
                null,
                null,
                $this->file->getRealPath(),
                array_values(array_map(
                    fn (array $question): int => (int) ($question['source_locator']['sequence'] ?? 0),
                    array_values(array_filter($questionsForImport, fn (array $question): bool => ($question['import_action'] ?? 'DRAFT') === 'PUBLISH'))
                ))
            );
        } catch (QueryException $exception) {
            // The importer has already rolled back its transaction and removed
            // any media files written during the failed attempt. Report the
            // database failure, then return safe feedback at the Livewire edge.
            report($exception);

            throw ValidationException::withMessages([
                'docx' => 'Penyimpanan batch soal gagal karena kendala database. Tidak ada soal yang disimpan; silakan coba kembali.',
            ]);
        } catch (HttpExceptionInterface $exception) {
            // Convert canonical Bank Soal publication aborts (409/422) into
            // visible Livewire validation feedback instead of a silent reset.
            if (in_array($exception->getStatusCode(), [409, 422], true)) {
                throw ValidationException::withMessages([
                    'docx' => $exception->getMessage() ?: 'Publikasi soal ditolak oleh validasi Bank Soal. Periksa kembali soal yang dipilih.',
                ]);
            }

            throw $exception;
        }

        $message = $result['imported'] . ' soal berhasil disimpan: '
            . $result['published'] . ' siap digunakan di Exam Builder, ' . $result['draft'] . ' DRAFT, '
            . $result['needs_repair'] . ' perlu diperbaiki. Semua hasil parsing tersimpan dalam batch. ';
        session()->flash('message', $message);

        $this->invalidatePreview();
        $this->reset(['file', 'questionSummaries', 'excludedContent', 'summary', 'sections', 'requiresSectionSplit', 'selectedSection', 'previewHash', 'previewAssignmentId', 'hasPreview', 'selectedCpIds', 'selectedOutcomeIds']);

        // A successful import returns to Bank Soal, where the flashed message
        // and the newly imported questions are displayed.
        return redirect()->route('teacher.questions.index');
    }

    public function refreshCsrfToken(): string
    {
        $this->authorizeAccess();

        return csrf_token();
    }

    public function downloadTemplate()
    {
        $this->authorizeAccess();
        return app(DocxQuestionTemplate::class)->download();
    }


    public function showQuestionInStudentPreview(int $index): void
    {
        $this->authorizeAccess();
        abort_unless(array_key_exists($index, $this->questions), 404, 'Soal preview tidak ditemukan.');
        $this->previewActiveIndex = $index;
    }

    public function openStudentPreviewModal(string $device = 'desktop'): void
    {
        $this->authorizeAccess();
        abort_unless(in_array($device, ['mobile', 'desktop'], true), 422);
        abort_unless($this->questions !== [], 404, 'Preview soal belum tersedia.');
        $this->previewActiveIndex = min(max(0, $this->previewActiveIndex), count($this->questions) - 1);
        $this->studentPreviewDevice = $device;
        $this->showStudentPreviewModal = true;
    }

    public function toggleStudentPreviewFlag(): void
    {
        $this->authorizeAccess();
        abort_unless(array_key_exists($this->previewActiveIndex, $this->questions), 404, 'Soal preview tidak ditemukan.');

        if (in_array($this->previewActiveIndex, $this->studentPreviewFlaggedQuestions, true)) {
            $this->studentPreviewFlaggedQuestions = array_values(array_diff(
                $this->studentPreviewFlaggedQuestions,
                [$this->previewActiveIndex]
            ));
            return;
        }

        $this->studentPreviewFlaggedQuestions[] = $this->previewActiveIndex;
    }

    public function closeStudentPreviewModal(): void
    {
        $this->authorizeAccess();
        $this->showStudentPreviewModal = false;
    }

    public function setStudentPreviewDevice(string $device): void
    {
        $this->authorizeAccess();
        abort_unless(in_array($device, ['mobile', 'desktop'], true), 422);
        $this->studentPreviewDevice = $device;
    }

    public function setStudentPreviewFontScale(string $scale): void
    {
        $this->authorizeAccess();
        abort_unless(in_array($scale, ['sm', 'base', 'lg'], true), 422);
        $this->studentPreviewFontScale = $scale;
    }

    public function render()
    {
        $this->authorizeAccess();

        // Full question payloads remain server-side. Resolve them from the batch
        // cache for every render instead of relying on Livewire snapshot state.
        $questionsForView = [];
        if ($this->batchToken) {
            $cachedQuestions = Cache::get($this->batchCacheKey());
            if (is_array($cachedQuestions)) {
                $this->questions = $cachedQuestions;
                $this->batchCacheWarning = null;
            } else {
                $this->clearImagePreview();
                $this->questions = [];
                $this->questionSummaries = [];
                $this->hasPreview = false;
                $this->previewHash = null;
                $this->previewAssignmentId = null;
                $this->batchToken = null;
                $this->batchCacheWarning = 'Masa penyimpanan preview soal telah berakhir. Silakan unggah ulang file Word (.docx) untuk membuat preview baru.';
            }
        }

        $assignmentRows = $this->assignmentRows();
        if ($this->hasPreview && $this->selectedAssignmentId !== '') {
            $this->reapplyCurriculumDefaults();
        }
        $questionsForView = $this->questions;
        $selectedRow = collect($assignmentRows)->first(
            fn (array $row): bool => (string) $row['assignment']->id === $this->selectedAssignmentId
        );
        return view('livewire.teacher.question-docx-import', [
            'assignmentRows' => $assignmentRows,
            'selectedAssignment' => $selectedRow['assignment'] ?? null,
            'questions' => $questionsForView,
        ])->layout('layouts.teacher');
    }
}
