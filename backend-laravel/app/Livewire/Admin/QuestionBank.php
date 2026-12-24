<?php

namespace App\Livewire\Admin;

use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Material;
use App\Models\MaterialTopic;
use App\Models\QuestionVersionCurriculumMapping;
use App\Models\QuestionVersionStructureMapping;
use App\Models\QuestionVersionTenantOutcomeMapping;
use App\Models\TeacherSubjectAssignment;
use App\Models\TenantLearningOutcome;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Support\Security\TeacherAccess;
use App\Support\Security\TeacherPortalAccess;
use App\Services\AuditService;
use App\Services\Questions\CurriculumAutoMappingResolver;
use App\Services\TeacherPortal\QuestionVersionCurriculumMappingService;
use App\Services\TeacherPortal\TeacherPortalDataService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class QuestionBank extends Component
{
    use WithPagination;

    public $search = '';
    public $assignmentFilter = '';
    public $statusFilter = '';

    public function boot(): void
    {
        $this->assertCanAccess();
    }

    public function mount(): void
    {
        $this->assertCanAccess();

        $questionId = request()->query('edit_question');
        if (is_string($questionId) && $questionId !== '') {
            $this->openEditModal($questionId);
        }
    }

    private function assertCanAccess(): void
    {
        $user = auth()->user();
        abort_unless($user, 403, 'Bank soal hanya dapat diakses Guru sesuai penugasan.');

        // Do not trust a previously loaded role relation after role changes.
        $user->unsetRelation('roles');
        abort_unless($user->hasPermission('question.view'), 403, 'Bank soal hanya dapat diakses Guru sesuai penugasan.');

        // Reuse the canonical Portal Guru boundary: exactly one GURU role
        // and exactly one TeacherProfile bound to the authenticated user.
        app(TeacherPortalAccess::class)->profile($user);

        // A valid profile without an active academic assignment is not enough
        // to enter the subject-scoped Guru management screens.
    }

    // Modal Form State
    public $showModal = false;
    public $editingQuestionId = null;
    public $editingQuestionVersionId = null;
    public $editingQuestionVersionStatus = null;

    public $questionCode = '';
    public $questionType = 'MULTIPLE_CHOICE'; // MULTIPLE_CHOICE, MULTIPLE_RESPONSE, TRUE_FALSE, TRUE_FALSE_GROUP, MATCHING, SHORT_ANSWER, ESSAY
    public $acceptedAnswers = ''; // One accepted short answer per line
    public array $groupStatements = [];
    public $selectedSubjectId = '';
    public $selectedAssignmentId = '';
    public array $selectedCpIds = [];
    public array $selectedOutcomeIds = [];
    public bool $curriculumSelectionManuallyChanged = false;
    public $selectedMaterialId = '';
    public $selectedMaterialTopicId = '';
    public $stem = '';
    public $explanation = ''; // Pedoman Penskoran / Rubrik / Pembahasan
    public $defaultPoints = 10.0;

    // Options for MC, MULTIPLE_RESPONSE & TRUE_FALSE
    public $optionA = '';
    public $optionB = '';
    public $optionC = '';
    public $optionD = '';
    public $correctOption = 'A';
    public $correctOptions = []; // Array of keys for MULTIPLE_RESPONSE e.g. ['A', 'C']

    // Options for MATCHING pairs [['left' => '', 'right' => ''], ...]
    public $matchingPairs = [];

    public ?string $copySourceAcademicYearId = null;
    public ?string $copySourceSemester = null;
    public ?string $copySourceSubjectId = null;
    public ?string $copySourceGradeLevel = null;
    public ?string $copySourceAssignmentId = null;
    public ?string $copyTargetSubjectId = null;
    public ?string $copyTargetGradeLevel = null;
    public ?string $copyTargetAssignmentId = null;

    public bool $showCopyModal = false;
    public ?string $copyingQuestionId = null;
    public ?string $copyingQuestionCode = null;
    public ?string $copySourceGradeLevelId = null;
    public ?string $copyTargetAcademicYearId = null;
    public ?string $copyTargetSemesterId = null;
    public bool $showBulkCopyModal = false;
    public string $bulkCopyFilter = 'ALL';

    // Delete Confirmation State
    public $showDeleteModal = false;
    public $deletingQuestionId = null;
    public $deletingQuestionCode = '';

    public function openCreateModal()
    {
        Gate::authorize('create', Question::class);
        $this->reset(['editingQuestionId', 'editingQuestionVersionId', 'editingQuestionVersionStatus', 'questionCode', 'stem', 'explanation', 'acceptedAnswers', 'optionA', 'optionB', 'optionC', 'optionD', 'correctOptions', 'matchingPairs', 'groupStatements', 'selectedSubjectId', 'selectedAssignmentId', 'selectedCpIds', 'selectedOutcomeIds', 'selectedMaterialId', 'selectedMaterialTopicId']);
        $this->curriculumSelectionManuallyChanged = false;
        $this->questionType = 'MULTIPLE_CHOICE';
        $this->correctOption = 'A';
        $this->correctOptions = [];
        $this->matchingPairs = [
            ['left' => '', 'right' => ''],
            ['left' => '', 'right' => ''],
        ];
        $this->groupStatements = [
            ['id' => 'sa', 'text' => '', 'is_true' => false],
            ['id' => 'sb', 'text' => '', 'is_true' => false],
            ['id' => 'sc', 'text' => '', 'is_true' => false],
        ];
        $this->defaultPoints = 10.0;
        $this->resetValidation();
        $this->showModal = true;
        $this->initializeDefaultAssignmentSelection();
    }

    public function openEditModal($questionId)
    {
        $question = Question::with(['currentVersion.options', 'currentVersion.curriculumMappings.learningOutcome', 'currentVersion.tenantOutcomeMappings.learningOutcome', 'currentVersion.structureMappings.structure'])->findOrFail($questionId);
        Gate::authorize('update', $question);
        $this->authorizeTeacherQuestionAccess($question->subject_id);
        $version = $question->currentVersion;

        $this->editingQuestionId = $question->id;
        $this->editingQuestionVersionId = $version?->id;
        $this->editingQuestionVersionStatus = $version?->status;
        $this->questionCode = $question->question_code;
        $this->selectedSubjectId = $question->subject_id;

        if ($version) {
            $this->questionType = $version->question_type ?? 'MULTIPLE_CHOICE';
            $this->stem = $version->stem ?? '';
            $this->explanation = $version->explanation ?? '';
            $acceptedAnswers = $version->metadata['accepted_answers'] ?? [];
            $this->acceptedAnswers = is_array($acceptedAnswers)
                ? implode("\n", array_values(array_filter($acceptedAnswers, 'is_string')))
                : '';
            $this->defaultPoints = $version->default_points ?? 10.0;
            $mappingMetadata = $version->metadata['curriculum_mapping'] ?? [];
            $mappedAssignmentIds = collect([
                ...$version->curriculumMappings->pluck('teacher_subject_assignment_id')->all(),
                ...$version->tenantOutcomeMappings->pluck('teacher_subject_assignment_id')->all(),
                ...$version->structureMappings->pluck('teacher_subject_assignment_id')->all(),
            ])->filter()->unique()->values();
            $assignmentRows = collect($this->assignmentRowsForCurrentTeacher());
            $subjectAssignmentRow = $assignmentRows->first(
                fn (array $row): bool => (string) $row['assignment']->subject_id === (string) $question->subject_id
                    && $mappedAssignmentIds->contains((string) $row['assignment']->id)
            ) ?? $assignmentRows->first(
                fn (array $row): bool => (string) $row['assignment']->subject_id === (string) $question->subject_id
            );
            $metadataAssignmentId = (string) ($mappingMetadata['teacher_subject_assignment_id'] ?? '');
            $metadataAssignmentRow = $assignmentRows->first(
                fn (array $row): bool => (string) $row['assignment']->id === $metadataAssignmentId
                    && (string) $row['assignment']->subject_id === (string) $question->subject_id
            );
            $this->selectedAssignmentId = (string) (
                $subjectAssignmentRow['assignment']->id
                ?? $metadataAssignmentRow['assignment']->id
                ?? ''
            );
            $this->selectedCpIds = $version->curriculumMappings
                ->where('teacher_subject_assignment_id', $this->selectedAssignmentId)
                ->pluck('multi_learning_outcome_id')->all();
            $this->selectedOutcomeIds = $version->tenantOutcomeMappings
                ->where('teacher_subject_assignment_id', $this->selectedAssignmentId)
                ->pluck('tenant_learning_outcome_id')->all();
            $this->curriculumSelectionManuallyChanged = $this->selectedCpIds !== [] || $this->selectedOutcomeIds !== [];
            $firstMaterialMapping = $version->curriculumMappings
                ->firstWhere('teacher_subject_assignment_id', $this->selectedAssignmentId);
            $this->selectedMaterialId = $firstMaterialMapping?->material_id ?? '';
            $this->selectedMaterialTopicId = $firstMaterialMapping?->material_topic_id ?? '';

            if (in_array($this->questionType, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'])) {
                $opts = $version->options->keyBy('option_key');
                $this->optionA = isset($opts['A']) ? $opts['A']->content : ($this->questionType === 'TRUE_FALSE' ? 'BENAR' : '');
                $this->optionB = isset($opts['B']) ? $opts['B']->content : ($this->questionType === 'TRUE_FALSE' ? 'SALAH' : '');
                $this->optionC = isset($opts['C']) ? $opts['C']->content : '';
                $this->optionD = isset($opts['D']) ? $opts['D']->content : '';

                if ($this->questionType === 'MULTIPLE_RESPONSE') {
                    $this->correctOptions = $version->options
                        ->where('is_correct', true)
                        ->pluck('option_key')
                        ->toArray();
                } else {
                    $correct = $version->options->firstWhere('is_correct', true);
                    $this->correctOption = $correct ? $correct->option_key : '';
                }
            } elseif ($this->questionType === 'MATCHING') {
                $leftOptions = $version->options->filter(fn($o) => !empty($o->option_key) && empty($o->matching_key));
                $rightOptions = $version->options->filter(fn($o) => !empty($o->matching_key))->keyBy('matching_key');

                $pairs = [];
                foreach ($leftOptions as $left) {
                    $right = $rightOptions->get($left->option_key);
                    $pairs[] = [
                        'left' => $left->content,
                        'right' => $right ? $right->content : '',
                    ];
                }

                if (count($pairs) < 2) {
                    while (count($pairs) < 2) {
                        $pairs[] = ['left' => '', 'right' => ''];
                    }
                }
                $this->matchingPairs = $pairs;
            }

            if ($this->questionType === 'TRUE_FALSE_GROUP') {
                $this->groupStatements = array_values($version->metadata['statement_items'] ?? []);
                while (count($this->groupStatements) < 3) {
                    $index = count($this->groupStatements);
                    $this->groupStatements[] = [
                        'id' => 's' . ($index + 1),
                        'text' => '',
                        'is_true' => null,
                    ];
                }
                $this->groupStatements = array_slice($this->groupStatements, 0, 3);
            }
        }

        $this->resetValidation();
        $this->showModal = true;
        $this->initializeCurriculumSelectionForAssignment();
    }

    public function addMatchingPair()
    {
        $this->matchingPairs[] = ['left' => '', 'right' => ''];
    }

    public function removeMatchingPair($index)
    {
        if (isset($this->matchingPairs[$index])) {
            unset($this->matchingPairs[$index]);
            $this->matchingPairs = array_values($this->matchingPairs);
        }
    }

    private function assignmentRowsForCurrentTeacher(): array
    {
        return app(TeacherPortalDataService::class)->assignmentOptions(auth()->user());
    }

    private function initializeDefaultAssignmentSelection(): void
    {
        $rows = $this->assignmentRowsForCurrentTeacher();
        if ($rows === []) {
            return;
        }

        $preferredRow = collect($rows)->first(
            fn (array $row): bool => (string) $row['assignment']->subject_id === (string) $this->selectedSubjectId
        ) ?? $rows[0];

        $this->selectedAssignmentId = (string) $preferredRow['assignment']->id;
        $this->selectedSubjectId = (string) $preferredRow['assignment']->subject_id;
        $this->initializeCurriculumSelectionForAssignment(true);
    }

    private function selectedAssignmentForCurrentTeacher(): ?TeacherSubjectAssignment
    {
        if ($this->selectedAssignmentId === '') {
            return null;
        }

        $row = collect($this->assignmentRowsForCurrentTeacher())->first(
            fn (array $row): bool => (string) $row['assignment']->id === (string) $this->selectedAssignmentId
        );

        return $row['assignment'] ?? null;
    }

    private function initializeCurriculumSelectionForAssignment(bool $forceResolve = false): void
    {
        $assignment = $this->selectedAssignmentForCurrentTeacher();
        if (!$assignment) {
            return;
        }

        $this->selectedSubjectId = (string) $assignment->subject_id;
        $user = auth()->user();

        if (!$user || !$user->hasPermission('curriculum.manage')) {
            return;
        }

        if (!$forceResolve && (
            $this->curriculumSelectionManuallyChanged
            || $this->selectedCpIds !== []
            || $this->selectedOutcomeIds !== []
        )) {
            return;
        }

        $resolved = app(CurriculumAutoMappingResolver::class)->resolveValidated($assignment, (string) $this->stem);
        $this->selectedCpIds = $resolved['cp_ids'];
        $this->selectedOutcomeIds = $resolved['outcome_ids'];
    }

    private function curriculumChoicesForSelectedAssignment(): array
    {
        $user = auth()->user();
        $assignment = $this->selectedAssignmentForCurrentTeacher();

        if (!$user || !$user->hasPermission('curriculum.manage') || !$assignment) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        return app(CurriculumAutoMappingResolver::class)->availableOptionsForAssignment($assignment);
    }

    public function updatedSelectedAssignmentId($value): void
    {
        $this->selectedCpIds = [];
        $this->selectedOutcomeIds = [];
        $this->curriculumSelectionManuallyChanged = false;
        $this->selectedMaterialId = '';
        $this->selectedMaterialTopicId = '';
        $this->selectedAssignmentId = (string) $value;

        $assignment = $this->selectedAssignmentForCurrentTeacher();
        abort_unless($assignment, 403, 'Penugasan tidak aktif atau bukan milik Guru yang sedang masuk.');

        $this->selectedSubjectId = (string) $assignment->subject_id;
        $this->initializeCurriculumSelectionForAssignment(true);
    }

    public function updatedSelectedCpIds($value): void
    {
        $this->curriculumSelectionManuallyChanged = true;
        if ($this->selectedAssignmentId === '') {
            return;
        }
        abort_unless(auth()->user()?->hasPermission('curriculum.manage'), 403, 'Pemetaan CP/TP memerlukan permission curriculum.manage.');
        $selectedIds = array_values(array_unique(array_map('strval', (array) $value)));
        $choices = $this->curriculumChoicesForSelectedAssignment();
        $allowedIds = collect($choices['cp_options'])->pluck('id')->map('strval')->all();
        abort_unless(array_diff($selectedIds, $allowedIds) === [], 422, 'CP tidak sesuai dengan penugasan aktif.');

        $this->selectedCpIds = $selectedIds;
        $allowedOutcomeIds = collect($choices['outcome_options'])
            ->filter(fn (array $outcome): bool => in_array((string) $outcome['parent_cp_id'], $selectedIds, true))
            ->pluck('id')->map('strval')->all();
        $this->selectedOutcomeIds = array_values(array_intersect(
            array_map('strval', $this->selectedOutcomeIds),
            $allowedOutcomeIds
        ));
    }

    public function updatedSelectedOutcomeIds($value): void
    {
        $this->curriculumSelectionManuallyChanged = true;
        if ($this->selectedAssignmentId === '') {
            return;
        }
        abort_unless(auth()->user()?->hasPermission('curriculum.manage'), 403, 'Pemetaan CP/TP memerlukan permission curriculum.manage.');
        $selectedIds = array_values(array_unique(array_map('strval', (array) $value)));
        $choices = $this->curriculumChoicesForSelectedAssignment();
        $allowedIds = collect($choices['outcome_options'])
            ->filter(fn (array $outcome): bool => in_array((string) $outcome['parent_cp_id'], array_map('strval', $this->selectedCpIds), true))
            ->pluck('id')->map('strval')->all();
        abort_unless(array_diff($selectedIds, $allowedIds) === [], 422, 'TP/ATP harus terhubung dengan CP terpilih pada penugasan aktif.');

        $this->selectedOutcomeIds = $selectedIds;
    }

    public function updatedQuestionType($value)
    {
        if ($value === 'TRUE_FALSE') {
            $this->optionA = 'BENAR';
            $this->optionB = 'SALAH';
            $this->optionC = '';
            $this->optionD = '';
            if (!in_array($this->correctOption, ['A', 'B'])) {
                $this->correctOption = 'A';
            }
        } elseif ($value === 'MULTIPLE_RESPONSE') {
            if (empty($this->correctOptions)) {
                $this->correctOptions = ['A'];
            }
        } elseif ($value === 'TRUE_FALSE_GROUP') {
            $this->groupStatements = [
                ['id' => 'sa', 'text' => '', 'is_true' => null],
                ['id' => 'sb', 'text' => '', 'is_true' => null],
                ['id' => 'sc', 'text' => '', 'is_true' => null],
            ];
        } elseif ($value === 'MATCHING') {
            if (count($this->matchingPairs) < 2) {
                $this->matchingPairs = [
                    ['left' => '', 'right' => ''],
                    ['left' => '', 'right' => ''],
                ];
            }
        }
    }

    public function createQuestion()
    {
        return $this->saveQuestion();
    }

    private function currentQuestionMetadata(array $existingMetadata = []): array
    {
        if ($this->questionType === 'TRUE_FALSE_GROUP') {
            $existingMetadata['statement_items'] = array_map(
                fn (array $statement): array => [
                    'id' => trim((string) $statement['id']),
                    'text' => trim((string) $statement['text']),
                    'is_true' => (bool) $statement['is_true'],
                ],
                array_values($this->groupStatements)
            );
            $existingMetadata['statement_scoring'] = 'PROPORTIONAL_PER_STATEMENT_V1';
        } else {
            unset($existingMetadata['statement_items'], $existingMetadata['statement_scoring']);
        }

        if ($this->questionType === 'SHORT_ANSWER') {
            $acceptedAnswers = preg_split('/\R/u', (string) $this->acceptedAnswers) ?: [];
            $acceptedAnswers = array_values(array_unique(array_filter(
                array_map(static fn ($answer) => trim(strip_tags($answer)), $acceptedAnswers),
                static fn ($answer) => $answer !== ''
            )));
            $existingMetadata['accepted_answers'] = $acceptedAnswers;
        } else {
            unset($existingMetadata['accepted_answers']);
        }

        $richContent = $existingMetadata['rich_content'] ?? [];
        if (!empty($richContent['mathml_fragments']) || !empty($richContent['table_structure'])) {
            $richContent['requires_manual_review'] = true;
            unset($richContent['reviewed_at'], $richContent['reviewed_by']);
            $existingMetadata['rich_content'] = $richContent;
        }

        return $existingMetadata;
    }

    public function saveQuestion()
    {
        // Normalize user-entered text before validation and persistence.
        $this->questionCode = strtoupper(trim((string) $this->questionCode));
        $this->stem = trim((string) $this->stem);
        $this->explanation = trim((string) $this->explanation);
        $this->acceptedAnswers = trim((string) $this->acceptedAnswers);

        foreach (['optionA', 'optionB', 'optionC', 'optionD'] as $optionField) {
            $this->{$optionField} = trim((string) $this->{$optionField});
        }

        foreach ($this->matchingPairs as $index => $pair) {
            if (is_array($pair)) {
                $this->matchingPairs[$index]['left'] = trim((string) ($pair['left'] ?? ''));
                $this->matchingPairs[$index]['right'] = trim((string) ($pair['right'] ?? ''));
            }
        }

        $this->validate([
            'questionCode' => [
                'required',
                'string',
                'max:50',
                Rule::unique('questions', 'question_code')
                    ->ignore($this->editingQuestionId),
            ],
            'questionType' => 'required|string|in:MULTIPLE_CHOICE,MULTIPLE_RESPONSE,TRUE_FALSE,TRUE_FALSE_GROUP,MATCHING,SHORT_ANSWER,ESSAY',
            'selectedAssignmentId' => 'required|uuid',
            'selectedSubjectId' => 'required|exists:subjects,id',
            'stem' => 'required|string',
            'defaultPoints' => 'required|numeric|min:0.01|decimal:0,2',
        ]);

        if ($this->questionType === 'SHORT_ANSWER') {
            $this->validate([
                'acceptedAnswers' => 'required|string|max:10000',
            ]);
        }

        if ($this->questionType === 'TRUE_FALSE_GROUP') {
            $this->validate([
                'groupStatements' => 'required|array|size:3',
                'groupStatements.*.id' => 'required|string|max:40|distinct',
                'groupStatements.*.text' => 'required|string|max:12000',
                'groupStatements.*.is_true' => 'required|boolean',
            ]);
        }

        if ($this->questionType === 'ESSAY' && trim((string) $this->explanation) === '') {
            $this->addError('explanation', 'Pedoman penskoran/rubrik wajib diisi untuk soal uraian.');
            return;
        }

        $user = auth()->user();
        $tenantId = $user->tenant_id ?? null;

        $existingQuestion = null;
        $preserveExistingCurriculumMapping = false;
        if ($this->editingQuestionId) {
            $existingQuestion = Question::with([
                'currentVersion.curriculumMappings',
                'currentVersion.tenantOutcomeMappings',
            ])->findOrFail($this->editingQuestionId);
            Gate::authorize('update', $existingQuestion);
            $this->authorizeTeacherQuestionAccess($existingQuestion->subject_id);
        } else {
            Gate::authorize('create', Question::class);
        }
        $this->authorizeTeacherQuestionAccess($this->selectedSubjectId);

        if (!$user->hasPermission('curriculum.manage')) {
            $persistedCpMappings = collect($existingQuestion?->currentVersion?->curriculumMappings ?? []);
            $persistedOutcomeMappings = collect($existingQuestion?->currentVersion?->tenantOutcomeMappings ?? []);
            $persistedCpIds = $persistedCpMappings->pluck('multi_learning_outcome_id')->map('strval')->all();
            $persistedOutcomeIds = $persistedOutcomeMappings->pluck('tenant_learning_outcome_id')->map('strval')->all();
            $persistedAssignmentIds = $persistedCpMappings->pluck('teacher_subject_assignment_id')
                ->merge($persistedOutcomeMappings->pluck('teacher_subject_assignment_id'))
                ->map('strval')->unique()->values();
            $submittedCpIds = array_map('strval', $this->selectedCpIds);
            $submittedOutcomeIds = array_map('strval', $this->selectedOutcomeIds);
            sort($persistedCpIds);
            sort($persistedOutcomeIds);
            sort($submittedCpIds);
            sort($submittedOutcomeIds);

            if ($persistedCpIds !== [] || $persistedOutcomeIds !== []) {
                abort_unless(
                    $existingQuestion
                        && $persistedAssignmentIds->count() === 1
                        && (string) $persistedAssignmentIds->first() === (string) $this->selectedAssignmentId
                        && $submittedCpIds === $persistedCpIds
                        && $submittedOutcomeIds === $persistedOutcomeIds,
                    403,
                    'Mengubah pemetaan CP/TP atau penugasan yang sudah dipetakan memerlukan permission curriculum.manage.'
                );

                $preserveExistingCurriculumMapping = true;
            } else {
                abort_unless(
                    $submittedCpIds === [] && $submittedOutcomeIds === [],
                    403,
                    'Pemetaan CP/TP memerlukan permission curriculum.manage.'
                );
            }
        }

        if ($this->questionType === 'MULTIPLE_CHOICE') {
            $this->validate([
                'optionA' => 'required|string',
                'optionB' => 'required|string',
                'correctOption' => 'required|in:A,B,C,D',
            ]);

            $availableOptionKeys = [
                'A' => trim((string) $this->optionA) !== '',
                'B' => trim((string) $this->optionB) !== '',
                'C' => trim((string) $this->optionC) !== '',
                'D' => trim((string) $this->optionD) !== '',
            ];
            if (!($availableOptionKeys[$this->correctOption] ?? false)) {
                $this->addError('correctOption', 'Kunci jawaban harus menunjuk pada opsi yang benar-benar diisi.');
                return;
            }
        } elseif ($this->questionType === 'MULTIPLE_RESPONSE') {
            $this->validate([
                'optionA' => 'required|string',
                'optionB' => 'required|string',
                'correctOptions' => 'required|array|min:1',
                'correctOptions.*' => 'required|string|distinct|in:A,B,C,D',
            ]);
            if (empty($this->correctOptions) || !is_array($this->correctOptions) || count($this->correctOptions) < 1) {
                $this->addError('correctOptions', 'Pilih setidaknya satu kunci jawaban benar untuk Pilihan Ganda Kompleks.');
                return;
            }

            $availableOptionKeys = [
                'A' => trim((string) $this->optionA) !== '',
                'B' => trim((string) $this->optionB) !== '',
                'C' => trim((string) $this->optionC) !== '',
                'D' => trim((string) $this->optionD) !== '',
            ];
            foreach ($this->correctOptions as $key) {
                if (!($availableOptionKeys[$key] ?? false)) {
                    $this->addError('correctOptions', 'Setiap kunci jawaban harus menunjuk pada opsi yang benar-benar diisi.');
                    return;
                }
            }
        } elseif ($this->questionType === 'TRUE_FALSE') {
            $this->validate([
                'correctOption' => 'required|in:A,B',
            ]);
            $this->optionA = 'BENAR';
            $this->optionB = 'SALAH';
        } elseif ($this->questionType === 'MATCHING') {
            if (!is_array($this->matchingPairs) || count($this->matchingPairs) < 2) {
                $this->addError('matchingPairs', 'Soal Menjodohkan membutuhkan setidaknya 2 pasangan.');
                return;
            }
            foreach ($this->matchingPairs as $idx => $pair) {
                if (!is_array($pair)
                    || !is_string($pair['left'] ?? null)
                    || !is_string($pair['right'] ?? null)
                    || trim($pair['left']) === ''
                    || trim($pair['right']) === '') {
                    $this->addError('matchingPairs', 'Setiap item premis dan jawaban pada pasangan ' . ($idx + 1) . ' wajib diisi.');
                    return;
                }
            }
        }

        DB::transaction(function () use ($tenantId, $user, $preserveExistingCurriculumMapping) {
            // Lock and revalidate the exact operational assignment in the same
            // transaction that writes the question/version provenance.
            $profile = app(TeacherPortalAccess::class)->profile($user);
            $assignment = TeacherSubjectAssignment::query()
                ->where('teacher_profile_id', $profile->id)
                ->whereKey($this->selectedAssignmentId)
                ->where('subject_id', $this->selectedSubjectId)
                ->where('status', 'ACTIVE')
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
                ->with(['rombel.gradeLevel.phase', 'subject', 'curriculumRegistration'])
                ->lockForUpdate()
                ->firstOrFail();

            $oldAuditValues = null;
            $auditAction = 'CREATE_QUESTION';
            $preservedOptions = collect();
            $sourceVersionForMedia = null;
            $createdDraftFromPublished = false;
            $copiedPublishedCurriculumMappings = false;

            if ($this->editingQuestionId) {
                // Update Existing Question
                $question = Question::query()->whereKey($this->editingQuestionId)->lockForUpdate()->firstOrFail();
                Gate::authorize('update', $question);
                $oldVersion = $question->currentVersion;
                if ($oldVersion) {
                    // Keep DOCX option metadata available while replacing mutable option rows.
                    $preservedOptions = $oldVersion->options()->get();
                    $sourceVersionForMedia = $oldVersion;
                }
                $oldAuditValues = [
                    'question_code' => $question->question_code,
                    'subject_id' => $question->subject_id,
                    'status' => $question->status,
                    'question_version_id' => $oldVersion?->id,
                    'question_type' => $oldVersion?->question_type,
                ];
                $auditAction = 'UPDATE_QUESTION';
                $question->update([
                    'question_code' => strtoupper($this->questionCode),
                    'subject_id' => $this->selectedSubjectId,
                    'updated_by' => auth()->id(),
                ]);

                $version = $question->currentVersion;
                if ($version && $version->status === 'PUBLISHED') {
                    // Published versions are immutable. Editing from Web creates
                    // a new draft version and moves the question identity back to
                    // DRAFT so the teacher can review and publish the new version.
                    $previousVersion = $version;
                    $question->versions()->update(['is_current' => false]);
                    $version = $question->versions()->create([
                        'major_version' => $previousVersion->major_version,
                        'minor_version' => $previousVersion->minor_version + 1,
                        'question_type' => $this->questionType,
                        'stem' => $this->stem,
                        'explanation' => $this->explanation,
                        'default_points' => $this->defaultPoints,
                        'difficulty' => $previousVersion->difficulty,
                        'metadata' => $this->currentQuestionMetadata($previousVersion->metadata ?? []),
                        'learning_outcome_id' => null,
                        'learning_objective_id' => null,
                        'status' => 'DRAFT',
                        'is_current' => true,
                        'created_by' => auth()->id(),
                    ]);
                    $question->update(['status' => 'DRAFT']);
                    $createdDraftFromPublished = true;
                } elseif ($version) {
                    $version->update([
                        'question_type' => $this->questionType,
                        'stem' => $this->stem,
                        'explanation' => $this->explanation,
                        'default_points' => $this->defaultPoints,
                        'metadata' => $this->currentQuestionMetadata($version->metadata ?? []),
                        'learning_outcome_id' => null,
                        'learning_objective_id' => null,
                    ]);

                    // Sync Options only for a mutable DRAFT version.
                    $version->options()->delete();
                } else {
                    $version = QuestionVersion::create([
                        'question_id' => $question->id,
                        'major_version' => 1,
                        'minor_version' => 0,
                        'question_type' => $this->questionType,
                        'stem' => $this->stem,
                        'explanation' => $this->explanation,
                        'default_points' => $this->defaultPoints,
                        'metadata' => $this->currentQuestionMetadata(),
                        'learning_outcome_id' => null,
                        'learning_objective_id' => null,
                        'is_current' => true,
                        'status' => $question->status,
                        'created_by' => auth()->id(),
                    ]);
                }
            } else {
                // Create New Question
                $question = Question::create([
                    'owner_type' => 'SUBJECT',
                    'question_code' => strtoupper($this->questionCode),
                    'status' => 'DRAFT',
                    'subject_id' => $this->selectedSubjectId,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]);

                $version = QuestionVersion::create([
                    'question_id' => $question->id,
                    'major_version' => 1,
                    'minor_version' => 0,
                    'question_type' => $this->questionType,
                    'stem' => $this->stem,
                    'explanation' => $this->explanation,
                    'default_points' => $this->defaultPoints,
                    'metadata' => $this->currentQuestionMetadata(),
                    'learning_outcome_id' => null,
                    'learning_objective_id' => null,
                    'is_current' => true,
                    'status' => 'DRAFT',
                    'created_by' => auth()->id(),
                ]);
            }

            // Options handling
            if ($this->questionType === 'MULTIPLE_CHOICE') {
                $optionsData = [
                    ['key' => 'A', 'text' => $this->optionA],
                    ['key' => 'B', 'text' => $this->optionB],
                ];
                if (!empty($this->optionC)) $optionsData[] = ['key' => 'C', 'text' => $this->optionC];
                if (!empty($this->optionD)) $optionsData[] = ['key' => 'D', 'text' => $this->optionD];

                foreach ($optionsData as $idx => $opt) {
                    QuestionOption::create([
                        'question_version_id' => $version->id,
                        'option_key' => $opt['key'],
                        'content' => $opt['text'],
                        'is_correct' => ($opt['key'] === $this->correctOption),
                        'sequence' => $idx + 1,
                    ]);
                }
            } elseif ($this->questionType === 'MULTIPLE_RESPONSE') {
                $optionsData = [
                    ['key' => 'A', 'text' => $this->optionA],
                    ['key' => 'B', 'text' => $this->optionB],
                ];
                if (!empty($this->optionC)) $optionsData[] = ['key' => 'C', 'text' => $this->optionC];
                if (!empty($this->optionD)) $optionsData[] = ['key' => 'D', 'text' => $this->optionD];

                foreach ($optionsData as $idx => $opt) {
                    QuestionOption::create([
                        'question_version_id' => $version->id,
                        'option_key' => $opt['key'],
                        'content' => $opt['text'],
                        'is_correct' => in_array($opt['key'], $this->correctOptions, true),
                        'sequence' => $idx + 1,
                    ]);
                }
            } elseif ($this->questionType === 'TRUE_FALSE') {
                $tfData = [
                    ['key' => 'A', 'text' => 'BENAR'],
                    ['key' => 'B', 'text' => 'SALAH'],
                ];
                foreach ($tfData as $idx => $opt) {
                    QuestionOption::create([
                        'question_version_id' => $version->id,
                        'option_key' => $opt['key'],
                        'content' => $opt['text'],
                        'is_correct' => ($opt['key'] === $this->correctOption),
                        'sequence' => $idx + 1,
                    ]);
                }
            } elseif ($this->questionType === 'MATCHING') {
                foreach ($this->matchingPairs as $idx => $pair) {
                    $pairKey = 'pair_' . ($idx + 1);
                    // Left Option (Premis)
                    QuestionOption::create([
                        'question_version_id' => $version->id,
                        'option_key' => $pairKey,
                        'matching_key' => null,
                        'content' => $pair['left'],
                        'is_correct' => false,
                        'sequence' => ($idx * 2) + 1,
                    ]);
                    // Right Option (Jawaban/Respon)
                    QuestionOption::create([
                        'question_version_id' => $version->id,
                        'option_key' => null,
                        'matching_key' => $pairKey,
                        'content' => $pair['right'],
                        'is_correct' => false,
                        'sequence' => ($idx * 2) + 2,
                    ]);
                }
            }

            // Restore imported DOCX option metadata only when the option identity and
            // visible content are unchanged. Edited text must not silently retain stale media.
            if ($preservedOptions->isNotEmpty()) {
                // Matching questions use the same pair key on both sides:
                // the premise stores it in option_key, while the response stores
                // it in matching_key. Keep those identities in separate namespaces.
                $optionIdentity = static function ($option): ?string {
                    if (!empty($option->option_key)) {
                        return 'option:' . $option->option_key;
                    }
                    if (!empty($option->matching_key)) {
                        return 'matching:' . $option->matching_key;
                    }
                    return null;
                };
                $preservedByKey = $preservedOptions->keyBy($optionIdentity);

                foreach ($version->options()->get() as $savedOption) {
                    $identity = $optionIdentity($savedOption);
                    $oldOption = $identity ? $preservedByKey->get($identity) : null;
                    if (!$oldOption || (string) $oldOption->content !== (string) $savedOption->content) {
                        continue;
                    }

                    $savedOption->metadata = $oldOption->metadata;
                    $savedOption->score_weight = $oldOption->score_weight;
                    $savedOption->save();
                }
            }

            // A new draft cloned from a published version receives its own
            // media pivots. The published version and its existing pivots remain untouched.
            if ($createdDraftFromPublished && $sourceVersionForMedia) {
                foreach ($sourceVersionForMedia->curriculumMappings()->get() as $mapping) {
                    $mappingCopy = $mapping->replicate();
                    $mappingCopy->question_version_id = $version->id;
                    $mappingCopy->save();
                    $copiedPublishedCurriculumMappings = true;
                }
                foreach ($sourceVersionForMedia->tenantOutcomeMappings()->get() as $mapping) {
                    $mappingCopy = $mapping->replicate();
                    $mappingCopy->question_version_id = $version->id;
                    $mappingCopy->save();
                    $copiedPublishedCurriculumMappings = true;
                }
                foreach ($sourceVersionForMedia->structureMappings()->get() as $mapping) {
                    $mappingCopy = $mapping->replicate();
                    $mappingCopy->question_version_id = $version->id;
                    $mappingCopy->save();
                    $copiedPublishedCurriculumMappings = true;
                }

                foreach ($sourceVersionForMedia->media()->get() as $mediaAsset) {
                    $version->media()->attach($mediaAsset->id, [
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $tenantId,
                        'role' => $mediaAsset->pivot->role,
                        'sequence' => $mediaAsset->pivot->sequence,
                    ]);
                }
            }

            // Respect explicit teacher choices. Only resolve defaults when the
            // teacher has not touched either curriculum selector in this edit.
            if ($user->hasPermission('curriculum.manage')
                && !$this->curriculumSelectionManuallyChanged
                && $this->selectedCpIds === []
                && $this->selectedOutcomeIds === []) {
                $resolved = app(CurriculumAutoMappingResolver::class)->resolveValidated($assignment, $this->stem);
                $this->selectedCpIds = $resolved['cp_ids'];
                $this->selectedOutcomeIds = $resolved['outcome_ids'];
            }

            // A draft cloned from a PUBLISHED version already has exact copies
            // of its immutable mappings across assignments. Do not re-resolve
            // or sync those copied rows during this content-only revision.
            if (!$preserveExistingCurriculumMapping && !$copiedPublishedCurriculumMappings) {
                $mappingResult = app(QuestionVersionCurriculumMappingService::class)->sync(
                    $version,
                    (string) $assignment->id,
                    $this->selectedCpIds,
                    $this->selectedOutcomeIds,
                    $this->selectedMaterialId !== '' ? (string) $this->selectedMaterialId : null,
                    $this->selectedMaterialTopicId !== '' ? (string) $this->selectedMaterialTopicId : null
                );
            }

            $versionMetadata = $version->metadata ?? [];
            $markDocxRepairFixed = false;
            $docxImport = $versionMetadata['docx_import'] ?? null;
            if (is_array($docxImport)) {
                $docxState = (string) ($docxImport['state'] ?? '');
                $richContent = $versionMetadata['rich_content'] ?? [];
                $hasBlockedSourceFeatures = !is_array($richContent)
                    || app(\App\Services\Questions\DocxQuestionPublicationRules::class)
                        ->blockedContentReason($richContent) !== null;

                if ($docxState === 'NEEDS_REPAIR' && !$hasBlockedSourceFeatures) {
                    $docxImport['state'] = 'REPAIR_FIXED_PENDING_PUBLICATION';
                    $docxImport['repair_reasons'] = [];
                    $docxImport['repaired_at'] = now()->toIso8601String();
                    $docxImport['repaired_by'] = (string) auth()->id();
                    $markDocxRepairFixed = true;
                } elseif ($docxState === 'REPAIR_FIXED_PENDING_PUBLICATION' && !$hasBlockedSourceFeatures) {
                    $docxImport['repaired_at'] = now()->toIso8601String();
                    $docxImport['repaired_by'] = (string) auth()->id();
                    $markDocxRepairFixed = true;
                } elseif ($docxState === 'PUBLISHED_READY') {
                    // Editing a published DOCX question creates a new DRAFT
                    // version; it is ready for publication, not a new repair.
                    $docxImport['state'] = 'READY_FOR_PUBLICATION';
                    unset($docxImport['published_at']);
                }

                $versionMetadata['docx_import'] = $docxImport;
                $version->metadata = $versionMetadata;
                $version->save();
            }
            $mappingMetadata = $versionMetadata['curriculum_mapping'] ?? [];
            $hasVersionMappings = $version->curriculumMappings()->exists()
                || $version->tenantOutcomeMappings()->exists()
                || $version->structureMappings()->exists();
            $previousMappingStatus = strtoupper((string) data_get($mappingMetadata, 'status', ''));
            $preservePendingMapping = $previousMappingStatus === 'PENDING_TEACHER'
                && !$this->curriculumSelectionManuallyChanged;
            $versionMetadata['curriculum_mapping'] = array_merge(
                is_array($mappingMetadata) ? $mappingMetadata : [],
                [
                    'status' => $hasVersionMappings
                        ? 'MAPPED'
                        : ($preservePendingMapping ? 'PENDING_TEACHER' : 'NOT_MAPPED'),
                    'teacher_subject_assignment_id' => (string) $this->selectedAssignmentId,
                    'auto_mapping' => !$this->curriculumSelectionManuallyChanged,
                    'resolved_at' => now()->toISOString(),
                ]
            );
            $version->metadata = $versionMetadata;
            $version->save();

            if (is_array($versionMetadata['docx_import'] ?? null)) {
                $this->syncDocxImportLedger(
                    $question,
                    $version,
                    $versionMetadata['docx_import'],
                    $markDocxRepairFixed,
                    true
                );
            }

            // Never write answer keys or full question content to the audit trail.
            $question->refresh();
            $version->refresh();
            app(AuditService::class)->log(
                $auditAction,
                Question::class,
                (string) $question->id,
                $oldAuditValues,
                [
                    'question_code' => $question->question_code,
                    'subject_id' => $question->subject_id,
                    'status' => $question->status,
                    'question_version_id' => $version->id,
                    'major_version' => $version->major_version,
                    'minor_version' => $version->minor_version,
                    'question_type' => $version->question_type,
                    'teacher_subject_assignment_id' => $this->selectedAssignmentId,
                    'cp_mapping_count' => $version->curriculumMappings()->count(),
                    'outcome_mapping_count' => $version->tenantOutcomeMappings()->count(),
                    'option_count' => $version->options()->count(),
                ]
            );
        });

        $this->showModal = false;
        session()->flash('message', "Soal {$this->questionCode} berhasil disimpan.");
    }

    /**
     * Keep the immutable source ledger and its editable repair payload aligned
     * with the exact QuestionVersion currently being saved or published.
     */
    private function syncDocxImportLedger(
        Question $question,
        QuestionVersion $version,
        array $docxImport,
        bool $markRepaired,
        bool $refreshExistingRepair
    ): void {
        $batchId = trim((string) ($docxImport['batch_id'] ?? ''));
        $sourceSequence = (int) ($docxImport['source_sequence'] ?? 0);
        if ($batchId === '' || $sourceSequence <= 0) {
            return;
        }

        $item = DB::table('question_docx_import_items')
            ->where('batch_id', $batchId)
            ->where('source_sequence', $sourceSequence)
            ->where('question_id', $question->id)
            ->lockForUpdate()
            ->first();

        if (!$item) {
            return;
        }

        $updates = [
            'state' => (string) ($docxImport['state'] ?? $item->state),
            'updated_at' => now(),
        ];

        if (isset($docxImport['repair_reasons']) && is_array($docxImport['repair_reasons'])) {
            $updates['repair_reasons'] = json_encode(
                array_values($docxImport['repair_reasons']),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            );
        }

        $richContent = $version->metadata['rich_content'] ?? [];
        $hasBlockedSourceFeatures = !is_array($richContent)
            || app(\App\Services\Questions\DocxQuestionPublicationRules::class)
                ->blockedContentReason($richContent) !== null;
        $shouldRefreshRepairPayload = !$hasBlockedSourceFeatures
            && ($markRepaired || ($refreshExistingRepair && $item->repaired_payload !== null));

        if ($shouldRefreshRepairPayload) {
            $sourcePayload = json_decode((string) $item->source_payload, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($sourcePayload)) {
                throw new \RuntimeException('DOCX source payload is not a valid object; ledger synchronization halted.');
            }

            $sourceOptions = collect($sourcePayload['options'] ?? [])
                ->filter(fn ($option) => is_array($option))
                ->keyBy(fn ($option) => (string) ($option['option_key'] ?? ''));

            $options = $version->options()
                ->orderBy('sequence')
                ->get()
                ->map(function (QuestionOption $option) use ($sourceOptions): array {
                    $sourceOption = $sourceOptions->get((string) $option->option_key, []);
                    $fragments = is_array($sourceOption)
                        ? ($sourceOption['source_fragments'] ?? [])
                        : [];
                    if (!is_array($fragments)) {
                        $fragments = data_get($option->metadata, 'source_fragments', []);
                    }
                    if (!is_array($fragments)) {
                        $fragments = [];
                    }

                    return [
                        'option_key' => (string) $option->option_key,
                        'content' => (string) $option->content,
                        'is_correct' => (bool) $option->is_correct,
                        'source_fragments' => array_values($fragments),
                    ];
                })
                ->all();

            $statementItems = data_get($version->metadata, 'statement_items', []);
            if (!is_array($statementItems)) {
                $statementItems = [];
            }

            $repairedPayload = array_merge($sourcePayload, [
                'question_type' => (string) $version->question_type,
                'stem' => (string) $version->stem,
                'difficulty' => (string) ($version->difficulty ?? 'MEDIUM'),
                'default_points' => (float) $version->default_points,
                'explanation' => $version->explanation,
                'options' => $options,
                'statements' => array_values($statementItems),
                'answer_key_confirmed' => true,
                'source_review_required' => false,
                'source_review_reasons' => [],
                'import_action' => 'DRAFT',
            ]);

            $updates['repaired_payload'] = json_encode(
                $repairedPayload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            $updates['repaired_by'] = (string) auth()->id();
            $updates['repaired_at'] = now();
        }

        DB::table('question_docx_import_items')
            ->where('id', $item->id)
            ->update($updates);
    }

    public function acknowledgeImportedRichContentReview(string $questionId): void
    {
        $this->assertCanAccess();

        $question = Question::query()->whereKey($questionId)->firstOrFail();
        Gate::authorize('update', $question);
        $this->authorizeTeacherQuestionAccess($question->subject_id);

        DB::transaction(function () use ($question): void {
            $lockedQuestion = Question::query()->whereKey($question->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $lockedQuestion);
            $version = $lockedQuestion->currentVersion;
            abort_unless($version, 409, 'Soal tidak memiliki versi aktif.');
            // Rich-content review is a content-safety check only; CP/TP mapping
            // status is deliberately independent during CBT stabilization.
            $metadata = $version->metadata ?? [];
            $richContent = $metadata['rich_content'] ?? [];
            $blockedContentReason = app(\App\Services\Questions\DocxQuestionPublicationRules::class)
                ->blockedContentReason($richContent);
            abort_if($blockedContentReason !== null, 422, $blockedContentReason);
            abort_unless(
                ($richContent['requires_manual_review'] ?? false) === true,
                409,
                'Soal ini tidak memiliki peninjauan konten kompleks yang tertunda.'
            );

            $richContent['requires_manual_review'] = false;
            $richContent['reviewed_at'] = now()->toIso8601String();
            $richContent['reviewed_by'] = (string) auth()->id();
            $metadata['rich_content'] = $richContent;
            $version->metadata = $metadata;
            $version->save();

            app(AuditService::class)->log(
                'QUESTION_DOCX_RICH_CONTENT_REVIEWED',
                QuestionVersion::class,
                (string) $version->id,
                ['requires_manual_review' => true],
                [
                    'requires_manual_review' => false,
                    'reviewed_by' => (string) auth()->id(),
                    'reviewed_at' => $richContent['reviewed_at'],
                ]
            );
        });

        session()->flash('message', 'Peninjauan konten kompleks DOCX dicatat. Soal dapat diterbitkan setelah seluruh validasi Bank Soal terpenuhi.');
    }

    public function publishQuestion($questionId, bool $flashMessage = true)
    {
        $question = Question::where('id', $questionId)->firstOrFail();
        Gate::authorize('publish', $question);
        $this->authorizeTeacherQuestionAccess($question->subject_id);
        try {
            DB::transaction(function () use ($question) {
            $lockedQuestion = Question::query()->whereKey($question->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('publish', $lockedQuestion);
            $version = $lockedQuestion->currentVersion;
            abort_unless($version, 409, 'Soal tidak memiliki versi aktif.');
            $richContent = $version->metadata['rich_content'] ?? [];
            $blockedContentReason = app(\App\Services\Questions\DocxQuestionPublicationRules::class)
                ->blockedContentReason($richContent);
            abort_if($blockedContentReason !== null, 422, $blockedContentReason);
            abort_if(
                ($richContent['requires_manual_review'] ?? false) === true,
                422,
                'Konten DOCX kompleks belum ditinjau. Periksa pratinjau rumus/tabel, lalu catat peninjauan sebelum menerbitkan.'
            );
            abort_if((float) $version->default_points <= 0, 422, 'Bobot nilai belum ditentukan. Lengkapi bobot pada editor Bank Soal sebelum menerbitkan.');
            if ($version->question_type === 'ESSAY') {
                abort_if(
                    trim((string) $version->explanation) === '',
                    422,
                    'Publikasi soal uraian memerlukan pedoman penskoran/rubrik yang diisi Guru.'
                );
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
                abort_if(!$validMatching, 422, 'Pasangan Menjodohkan tidak konsisten. Setiap premis harus memiliki tepat satu jawaban pasangan yang valid.');
            }
            if (in_array($version->question_type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
                $options = $version->options;
                $optionCount = $options->count();
                $correctCount = $options->filter(fn ($option) => (bool) $option->is_correct)->count();
                $validKeys = match ($version->question_type) {
                    'MULTIPLE_CHOICE' => $optionCount >= 2 && $optionCount <= 4 && $correctCount === 1,
                    'MULTIPLE_RESPONSE' => $optionCount >= 2 && $optionCount <= 4 && $correctCount >= 1,
                    'TRUE_FALSE' => $optionCount === 2 && $correctCount === 1,
                    default => false,
                };
                abort_if(!$validKeys, 422, 'Kunci jawaban belum lengkap atau tidak sesuai jenis soal. Lengkapi melalui editor Bank Soal.');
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
                abort_if(!$validItems, 422, 'Soal Benar/Salah kelompok wajib memiliki tepat tiga pernyataan valid sebelum diterbitkan.');
            }

            $mappingMetadata = $version->metadata['curriculum_mapping'] ?? [];
            if (strtoupper((string) data_get($mappingMetadata, 'status', '')) === 'PENDING_TEACHER') {
                abort(422, 'Soal masih berstatus PENDING_TEACHER. Lengkapi dan simpan pemetaan CP serta TP/ATP sebelum publikasi.');
            }

            $cpMappings = QuestionVersionCurriculumMapping::query()
                ->where('question_version_id', $version->id)
                ->with('learningOutcome.source')
                ->get();
            $outcomeMappings = QuestionVersionTenantOutcomeMapping::query()
                ->where('question_version_id', $version->id)
                ->with('learningOutcome')
                ->get();
            $structureMappings = QuestionVersionStructureMapping::query()
                ->where('question_version_id', $version->id)
                ->get();

            $hasAnyCurriculumMapping = $cpMappings->isNotEmpty()
                || $outcomeMappings->isNotEmpty()
                || $structureMappings->isNotEmpty();

            // A PENDING_TEACHER state is a publication blocker. Do not normalize it
            // into NOT_MAPPED merely because no relation rows exist yet.

            $versionMetadata = $version->metadata ?? [];
            if (isset($versionMetadata['docx_import']) && is_array($versionMetadata['docx_import'])) {
                $versionMetadata['docx_import']['state'] = 'PUBLISHED_READY';
                $versionMetadata['docx_import']['repair_reasons'] = [];
                $versionMetadata['docx_import']['published_at'] = now()->toIso8601String();
                $version->metadata = $versionMetadata;
                $version->save();
            }
            $mappingMetadata = $versionMetadata['curriculum_mapping'] ?? [];
            $versionMetadata['curriculum_mapping'] = array_merge(
                is_array($mappingMetadata) ? $mappingMetadata : [],
                [
                    'status' => $hasAnyCurriculumMapping ? 'MAPPED' : 'NOT_MAPPED',
                    'resolved_at' => now()->toISOString(),
                ]
            );
            $version->update(['metadata' => $versionMetadata]);

            if (is_array($versionMetadata['docx_import'] ?? null)) {
                $this->syncDocxImportLedger(
                    $lockedQuestion,
                    $version,
                    $versionMetadata['docx_import'],
                    false,
                    false
                );
            }

            $oldValues = [
                'question_status' => $lockedQuestion->status,
                'version_status' => $version->status,
                'question_version_id' => $version->id,
            ];
            $lockedQuestion->update(['status' => 'PUBLISHED']);
            $version->update(['status' => 'PUBLISHED']);

            app(AuditService::class)->log(
                'PUBLISH_QUESTION',
                Question::class,
                (string) $lockedQuestion->id,
                $oldValues,
                [
                    'question_status' => 'PUBLISHED',
                    'version_status' => 'PUBLISHED',
                    'question_version_id' => $version->id,
                    'curriculum_mapping_status' => $hasAnyCurriculumMapping ? 'MAPPED' : 'NOT_MAPPED',
                ]
            );
            });
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 422) {
                throw $exception;
            }

            session()->flash(
                'warning',
                'Soal belum dapat dipublikasikan: ' . $exception->getMessage()
                    . ' Silakan klik Edit untuk melengkapi bagian yang masih kurang.'
            );

            return;
        }

        if ($flashMessage) {
            session()->flash('message', "Soal {$question->question_code} berhasil dipublikasikan.");
        }
    }

    public function copyQuestion($questionId): void
    {
        $question = Question::with([
            'currentVersion.options', 'currentVersion.media',
            'currentVersion.curriculumMappings', 'currentVersion.tenantOutcomeMappings',
            'currentVersion.structureMappings',
        ])->findOrFail($questionId);
        Gate::authorize('update', $question);
        $this->authorizeTeacherQuestionAccess((string) $question->subject_id);
        $this->resetValidation();
        $this->showCopyModal = true;
        $this->copyingQuestionId = (string) $question->id;
        $this->copyingQuestionCode = (string) $question->question_code;
        $version = $question->currentVersion;
        $mappedAssignmentId = $version?->curriculumMappings->first()?->teacher_subject_assignment_id
            ?? $version?->tenantOutcomeMappings->first()?->teacher_subject_assignment_id
            ?? data_get($version?->metadata, 'curriculum_mapping.teacher_subject_assignment_id');
        $sourceRows = $this->copySourceRows();
        $sourceAssignment = $mappedAssignmentId
            ? ($sourceRows->first(fn (array $row): bool => (string) $row['assignment']->id === (string) $mappedAssignmentId)['assignment'] ?? null)
            : null;
        if (!$sourceAssignment) {
            $candidates = $sourceRows->pluck('assignment')->filter(fn (TeacherSubjectAssignment $assignment): bool =>
                (string) $assignment->subject_id === (string) $question->subject_id
                && $assignment->rombel?->grade_level_id !== null
                && (!$question->grade_level_id || (string) $assignment->rombel->grade_level_id === (string) $question->grade_level_id)
            )->values();
            $sourceAssignment = $candidates->count() === 1 ? $candidates->first() : null;
        }
        $gradeLevelId = $question->grade_level_id ?? $sourceAssignment?->rombel?->grade_level_id;
        if (!$version || !$sourceAssignment || !$gradeLevelId
            || ($question->grade_level_id && (string) $sourceAssignment->rombel?->grade_level_id !== (string) $question->grade_level_id)) {
            $this->copySourceAssignmentId = null;
            $this->addError('copySourceAssignmentId', 'Asal soal tidak dapat diverifikasi dari penugasan resmi Anda pada menu Kelas Saya.');
            return;
        }
        $this->copySourceAcademicYearId = (string) $sourceAssignment->academic_year_id;
        $this->copySourceSemester = (string) $sourceAssignment->semester_id;
        $this->copySourceSubjectId = (string) $sourceAssignment->subject_id;
        $this->copySourceGradeLevel = (string) $gradeLevelId;
        $this->copySourceGradeLevelId = (string) $gradeLevelId;
        $this->copySourceAssignmentId = (string) $sourceAssignment->id;
        $this->copyTargetSubjectId = (string) $sourceAssignment->subject_id;
        $this->copyTargetGradeLevel = (string) $gradeLevelId;
        $period = $this->activeCopyPeriod();
        $this->copyTargetAcademicYearId = $period['year']?->id ? (string) $period['year']->id : null;
        $this->copyTargetSemesterId = $period['semester']?->id ? (string) $period['semester']->id : null;
        $this->copyTargetAssignmentId = null;
    }

    public function updatedCopySourceAcademicYearId(): void
    {
        $this->copySourceSemester = $this->copySourceSubjectId = $this->copySourceGradeLevel = $this->copySourceAssignmentId = null;
        $this->syncCopyTargetSelection();
    }

    public function updatedCopySourceSemester(): void
    {
        $this->copySourceSubjectId = $this->copySourceGradeLevel = $this->copySourceAssignmentId = null;
        $this->syncCopyTargetSelection();
    }

    public function updatedCopySourceSubjectId(): void
    {
        $this->copySourceGradeLevel = $this->copySourceAssignmentId = null;
        $this->syncCopyTargetSelection();
    }

    public function updatedCopySourceGradeLevel(): void
    {
        $this->copySourceAssignmentId = null;
        $this->syncCopyTargetSelection();
    }

    private function syncCopyTargetSelection(): void
    {
        $source = $this->copySourceRows()->first(fn (array $row): bool =>
            (string) $row['assignment']->id === (string) $this->copySourceAssignmentId
        )['assignment'] ?? null;
        $this->copySourceGradeLevelId = $source?->rombel?->grade_level_id ? (string) $source->rombel->grade_level_id : null;
        $this->copyTargetSubjectId = $source?->subject_id ? (string) $source->subject_id : null;
        $this->copyTargetGradeLevel = $this->copySourceGradeLevelId;
        $this->copyTargetAssignmentId = null;
        $period = $this->activeCopyPeriod();
        $this->copyTargetAcademicYearId = $period['year']?->id ? (string) $period['year']->id : null;
        $this->copyTargetSemesterId = $period['semester']?->id ? (string) $period['semester']->id : null;
    }

    /** Mirrors the authenticated-teacher assignment scope in TeacherSubjectAssignmentManagement::render(). */
    private function bulkCopyQuestionsQuery(string $assignmentId): \Illuminate\Database\Eloquent\Builder
    {
        return Question::query()
            ->where('owner_type', 'SUBJECT')
            ->whereHas('currentVersion', function ($query) use ($assignmentId): void {
                $query->where(function ($mappingQuery) use ($assignmentId): void {
                    $mappingQuery
                        ->whereHas('curriculumMappings', fn ($mapping) => $mapping->where('teacher_subject_assignment_id', $assignmentId))
                        ->orWhereHas('tenantOutcomeMappings', fn ($mapping) => $mapping->where('teacher_subject_assignment_id', $assignmentId))
                        ->orWhere('metadata->curriculum_mapping->teacher_subject_assignment_id', $assignmentId);
                });
            });
    }

    private function copyTeacherAssignments(): \Illuminate\Support\Collection
    {
        $profile = app(TeacherPortalAccess::class)->profile(auth()->user());
        return TeacherSubjectAssignment::withoutGlobalScopes()
            ->where('teacher_profile_id', $profile->id)
            ->whereHas('teacher', fn ($query) => $query->withoutGlobalScopes()->where('user_id', $profile->user_id))
            ->with([
                'subject' => fn ($query) => $query->withoutGlobalScopes(),
                'rombel' => fn ($query) => $query->withoutGlobalScopes()->with(['gradeLevel' => fn ($gradeQuery) => $gradeQuery->withoutGlobalScopes()]),
                'academicYear' => fn ($query) => $query->withoutGlobalScopes(),
                'semester' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->orderByDesc('starts_at')->orderByDesc('created_at')->get()
            ->filter(fn (TeacherSubjectAssignment $assignment): bool =>
                $assignment->subject && $assignment->rombel && $assignment->rombel->gradeLevel
                && $assignment->academicYear && $assignment->semester
                && (string) $assignment->rombel->academic_year_id === (string) $assignment->academic_year_id
                && (string) $assignment->semester->academic_year_id === (string) $assignment->academic_year_id
            )->values();
    }

    private function copySourceRows(): \Illuminate\Support\Collection
    {
        return $this->copyTeacherAssignments()->map(fn (TeacherSubjectAssignment $assignment): array => [
            'assignment' => $assignment,
            'questions_count' => $this->bulkCopyQuestionsQuery((string) $assignment->id)->count(),
        ])->filter(fn (array $row): bool => $row['questions_count'] > 0)->values();
    }

    private function activeCopyPeriod(): array
    {
        $years = AcademicYear::withoutGlobalScopes()->where('is_active', true)->get();
        $semesters = Semester::withoutGlobalScopes()->where('is_active', true)->get();
        $year = $years->count() === 1 ? $years->first() : null;
        $semester = $semesters->count() === 1 ? $semesters->first() : null;
        if (!$year || !$semester || (string) $semester->academic_year_id !== (string) $year->id) {
            return ['year' => null, 'semester' => null];
        }
        return ['year' => $year, 'semester' => $semester];
    }

    private function copySourceOptions(): array
    {
        $rows = $this->copySourceRows();
        $yearId = (string) ($this->copySourceAcademicYearId ?? '');
        $semesterId = (string) ($this->copySourceSemester ?? '');
        $subjectId = (string) ($this->copySourceSubjectId ?? '');
        $gradeId = (string) ($this->copySourceGradeLevel ?? '');
        $years = $rows->pluck('assignment.academicYear')->unique('id')->sortByDesc('name')->values();
        $semesters = $rows->filter(fn (array $row): bool => $yearId !== '' && (string) $row['assignment']->academic_year_id === $yearId)->pluck('assignment.semester')->unique('id')->sortBy('term')->values();
        $subjects = $rows->filter(fn (array $row): bool => $yearId !== '' && $semesterId !== ''
            && (string) $row['assignment']->academic_year_id === $yearId && (string) $row['assignment']->semester_id === $semesterId)
            ->pluck('assignment.subject')->unique('id')->sortBy('name')->values();
        $grades = $rows->filter(fn (array $row): bool => $yearId !== '' && $semesterId !== '' && $subjectId !== ''
            && (string) $row['assignment']->academic_year_id === $yearId && (string) $row['assignment']->semester_id === $semesterId
            && (string) $row['assignment']->subject_id === $subjectId)
            ->pluck('assignment.rombel.gradeLevel')->unique('id')->sortBy('level')->values();
        $assignments = $rows->filter(fn (array $row): bool => $yearId !== '' && $semesterId !== '' && $subjectId !== '' && $gradeId !== ''
            && (string) $row['assignment']->academic_year_id === $yearId && (string) $row['assignment']->semester_id === $semesterId
            && (string) $row['assignment']->subject_id === $subjectId && (string) $row['assignment']->rombel?->grade_level_id === $gradeId)->values();
        return compact('years', 'semesters', 'subjects', 'grades', 'assignments');
    }

    private function copyTargetAssignmentsForSource(): \Illuminate\Support\Collection
    {
        $source = $this->copyTeacherAssignments()->first(fn (TeacherSubjectAssignment $assignment): bool =>
            (string) $assignment->id === (string) $this->copySourceAssignmentId
        );
        $period = $this->activeCopyPeriod();
        if (!$source || !$source->rombel?->grade_level_id || !$period['year'] || !$period['semester']) {
            return collect();
        }
        return $this->copyTeacherAssignments()->filter(fn (TeacherSubjectAssignment $assignment): bool =>
            (string) $assignment->id !== (string) $source->id
            && (string) $assignment->subject_id === (string) $source->subject_id
            && (string) $assignment->rombel?->grade_level_id === (string) $source->rombel->grade_level_id
            && (string) $assignment->rombel_id !== (string) $source->rombel_id
            && mb_strtolower(trim((string) ($assignment->rombel?->code ?: $assignment->rombel?->name))) !== mb_strtolower(trim((string) ($source->rombel?->code ?: $source->rombel?->name)))
            && (string) $assignment->academic_year_id === (string) $period['year']->id
            && (string) $assignment->semester_id === (string) $period['semester']->id
            && $assignment->status === 'ACTIVE' && $assignment->academicYear?->is_active && $assignment->semester?->is_active
            && (!$assignment->starts_at || $assignment->starts_at->toDateString() <= now()->toDateString())
            && (!$assignment->ends_at || $assignment->ends_at->toDateString() >= now()->toDateString())
        )->map(fn (TeacherSubjectAssignment $assignment): array => [
            'assignment' => $assignment,
            'questions_count' => $this->bulkCopyQuestionsQuery((string) $assignment->id)->count(),
        ])->values();
    }

    public function openBulkCopyModal(): void
    {
        $this->assertCanAccess();
        $this->resetValidation();
        $sourceRows = $this->copySourceRows();
        $this->showBulkCopyModal = true;
        $this->copyTargetAssignmentId = null;
        $this->bulkCopyFilter = 'ALL';

        if ($sourceRows->isEmpty()) {
            $this->copySourceAcademicYearId = $this->copySourceSemester = null;
            $this->copySourceSubjectId = $this->copySourceGradeLevel = $this->copySourceAssignmentId = null;
            $this->addError('copySourceAssignmentId', 'Belum ada penugasan resmi milik Anda yang memiliki soal.');
            return;
        }

        $source = $sourceRows->first()['assignment'];
        $this->copySourceAcademicYearId = (string) $source->academic_year_id;
        $this->copySourceSemester = (string) $source->semester_id;
        $this->copySourceSubjectId = (string) $source->subject_id;
        $this->copySourceGradeLevel = (string) $source->rombel->grade_level_id;
        $this->copySourceAssignmentId = (string) $source->id;
        $this->syncCopyTargetSelection();
    }

    public function updatedCopySourceAssignmentId(): void
    {
        $this->syncCopyTargetSelection();
    }

    private function bulkCopyPreviewCount(): int
    {
        if (!$this->copySourceAssignmentId) {
            return 0;
        }

        $query = $this->bulkCopyQuestionsQuery($this->copySourceAssignmentId);
        if ($this->bulkCopyFilter === 'PUBLISHED') {
            $query->where('questions.status', 'PUBLISHED')
                ->whereHas('currentVersion', fn ($version) => $version->where('status', 'PUBLISHED'));
        }

        return $query->count();
    }

    public function confirmBulkCopy(): void
    {
        $this->validate([
            'copySourceAcademicYearId' => ['required', 'uuid'],
            'copySourceSemester' => ['required', 'uuid'],
            'copySourceSubjectId' => ['required', 'uuid'],
            'copySourceGradeLevel' => ['required', 'uuid'],
            'copySourceAssignmentId' => ['required', 'uuid'],
            'copyTargetSubjectId' => ['required', 'uuid'],
            'copyTargetGradeLevel' => ['required', 'uuid'],
            'copyTargetAssignmentId' => ['required', 'uuid'],
            'bulkCopyFilter' => ['required', 'in:ALL,PUBLISHED'],
        ]);

        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);
        $copiedCount = DB::transaction(function () use ($user, $profile): int {
            $sourceAssignment = TeacherSubjectAssignment::withoutGlobalScopes()
                ->where('teacher_profile_id', $profile->id)
                ->whereHas('teacher', fn ($query) => $query->withoutGlobalScopes()->where('user_id', $profile->user_id))
                ->whereKey($this->copySourceAssignmentId)
                ->with([
                    'subject' => fn ($query) => $query->withoutGlobalScopes(),
                    'rombel' => fn ($query) => $query->withoutGlobalScopes()->with([
                        'gradeLevel' => fn ($gradeQuery) => $gradeQuery->withoutGlobalScopes(),
                    ]),
                ])
                ->lockForUpdate()
                ->first();

            if (!$sourceAssignment || !$sourceAssignment->subject || !$sourceAssignment->rombel?->grade_level_id
                || (string) $sourceAssignment->academic_year_id !== (string) $this->copySourceAcademicYearId
                || (string) $sourceAssignment->semester_id !== (string) $this->copySourceSemester
                || (string) $sourceAssignment->subject_id !== (string) $this->copySourceSubjectId
                || (string) $sourceAssignment->rombel->grade_level_id !== (string) $this->copySourceGradeLevel) {
                throw ValidationException::withMessages([
                    'copySourceAssignmentId' => 'Penugasan sumber tidak valid atau tingkat kelasnya tidak dapat diverifikasi.',
                ]);
            }

            $period = $this->activeCopyPeriod();
            $targetAssignment = TeacherSubjectAssignment::withoutGlobalScopes()
                ->where('teacher_profile_id', $profile->id)
                ->whereHas('teacher', fn ($query) => $query->withoutGlobalScopes()->where('user_id', $profile->user_id))
                ->whereKey($this->copyTargetAssignmentId)
                ->where('status', 'ACTIVE')
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
                ->with([
                    'subject' => fn ($query) => $query->withoutGlobalScopes(),
                    'rombel' => fn ($query) => $query->withoutGlobalScopes()->with([
                        'gradeLevel' => fn ($gradeQuery) => $gradeQuery->withoutGlobalScopes(),
                    ]),
                    'academicYear' => fn ($query) => $query->withoutGlobalScopes(),
                    'semester' => fn ($query) => $query->withoutGlobalScopes(),
                ])
                ->lockForUpdate()
                ->first();

            if (!$period['year'] || !$period['semester'] || !$targetAssignment
                || (string) $targetAssignment->id === (string) $sourceAssignment->id
                || (string) $targetAssignment->rombel_id === (string) $sourceAssignment->rombel_id
                || mb_strtolower(trim((string) ($targetAssignment->rombel?->code ?: $targetAssignment->rombel?->name))) === mb_strtolower(trim((string) ($sourceAssignment->rombel?->code ?: $sourceAssignment->rombel?->name)))
                || (string) $targetAssignment->subject_id !== (string) $sourceAssignment->subject_id
                || (string) $targetAssignment->subject_id !== (string) $this->copyTargetSubjectId
                || (string) $targetAssignment->rombel?->grade_level_id !== (string) $sourceAssignment->rombel->grade_level_id
                || (string) $targetAssignment->rombel?->grade_level_id !== (string) $this->copyTargetGradeLevel
                || !$targetAssignment->rombel?->gradeLevel
                || !$targetAssignment->academicYear?->is_active
                || !$targetAssignment->semester?->is_active
                || (string) $targetAssignment->academic_year_id !== (string) $period['year']->id
                || (string) $targetAssignment->semester_id !== (string) $period['semester']->id
                || (string) $targetAssignment->semester->academic_year_id !== (string) $targetAssignment->academic_year_id
            ) {
                throw ValidationException::withMessages([
                    'copyTargetAssignmentId' => 'Penyalinan ditolak. Tujuan wajib merupakan penugasan aktif milik Anda pada periode aktif, dengan mata pelajaran serta tingkatan kelas yang sama; rombel sumber tidak boleh dipilih.',
                ]);
            }

            $sourceQuestionsQuery = $this->bulkCopyQuestionsQuery((string) $sourceAssignment->id)
                ->with(['currentVersion.options', 'currentVersion.media'])
                ->orderBy('questions.created_at')
                ->orderBy('questions.id')
                ->lockForUpdate();

            if ($this->bulkCopyFilter === 'PUBLISHED') {
                $sourceQuestionsQuery->where('questions.status', 'PUBLISHED')
                    ->whereHas('currentVersion', fn ($version) => $version->where('status', 'PUBLISHED'));
            }

            $sourceQuestions = $sourceQuestionsQuery->get();
            if ($sourceQuestions->isEmpty()) {
                throw ValidationException::withMessages([
                    'copySourceAssignmentId' => 'Tidak ada soal yang sesuai dengan filter pada penugasan sumber.',
                ]);
            }

            if ($sourceQuestions->contains(fn (Question $question): bool =>
                (string) $question->subject_id !== (string) $sourceAssignment->subject_id
                || (string) $question->grade_level_id !== (string) $sourceAssignment->rombel->grade_level_id
            )) {
                throw ValidationException::withMessages([
                    'copySourceAssignmentId' => 'Paket sumber berisi soal dengan mata pelajaran atau tingkatan kelas yang tidak konsisten dengan penugasannya. Penyalinan dihentikan.',
                ]);
            }

            $tenantId = (string) ($user->tenant_id ?? '');
            foreach ($sourceQuestions as $source) {
                    $sourceVersion = $source->currentVersion;
                    if (!$sourceVersion) {
                        continue;
                    }

                    $metadata = (array) ($sourceVersion->metadata ?? []);
                    $metadata['curriculum_mapping'] = array_merge(
                        (array) ($metadata['curriculum_mapping'] ?? []),
                        [
                            'teacher_subject_assignment_id' => $targetAssignment->id,
                            'academic_year_id' => $targetAssignment->academic_year_id,
                            'semester_id' => $targetAssignment->semester_id,
                        ]
                    );
                    $metadata['copy_context'] = [
                        'teacher_subject_assignment_id' => $targetAssignment->id,
                        'academic_year_id' => $targetAssignment->academic_year_id,
                        'semester_id' => $targetAssignment->semester_id,
                        'source_question_id' => $source->id,
                    ];
                    foreach (['docx_import', 'source_file_sha256', 'source_batch_sha256', 'import_batch_id', 'import_batch_sha256', 'batch_sha256'] as $key) {
                        unset($metadata[$key]);
                    }
                    if (isset($metadata['rich_content']) && is_array($metadata['rich_content'])) {
                        unset($metadata['rich_content']['source_file_sha256'], $metadata['rich_content']['batch_sha256']);
                    }

                    $code = 'SALIN-' . Str::upper(Str::random(12));
                    while (Question::query()->where('question_code', $code)->exists()) {
                        $code = 'SALIN-' . Str::upper(Str::random(12));
                    }

                    $question = Question::create([
                        'owner_type' => 'SUBJECT',
                        'owner_user_id' => null,
                        'question_code' => $code,
                        'status' => 'DRAFT',
                        'visibility' => $source->visibility,
                        'curriculum_id' => $source->curriculum_id,
                        'subject_id' => $sourceAssignment->subject_id,
                        'phase_id' => $targetAssignment->rombel->gradeLevel->phase_id,
                        'grade_level_id' => $targetAssignment->rombel->grade_level_id,
                        'created_by' => $user->id,
                        'updated_by' => $user->id,
                    ]);

                    $version = QuestionVersion::create([
                        'question_id' => $question->id,
                        'major_version' => 1,
                        'minor_version' => 0,
                        'question_type' => $sourceVersion->question_type,
                        'stem' => $sourceVersion->stem,
                        'explanation' => $sourceVersion->explanation,
                        'difficulty' => $sourceVersion->difficulty,
                        'cognitive_level' => $sourceVersion->cognitive_level,
                        'estimated_time' => $sourceVersion->estimated_time,
                        'default_points' => $sourceVersion->default_points,
                        'element_id' => null,
                        'learning_outcome_id' => null,
                        'learning_objective_id' => null,
                        'metadata' => $metadata,
                        'status' => 'DRAFT',
                        'is_current' => true,
                        'created_by' => $user->id,
                    ]);

                    foreach ($sourceVersion->options as $option) {
                        QuestionOption::create([
                            'question_version_id' => $version->id,
                            'option_key' => $option->option_key,
                            'matching_key' => $option->matching_key,
                            'content' => $option->content,
                            'is_correct' => $option->is_correct,
                            'sequence' => $option->sequence,
                            'metadata' => $option->metadata,
                            'score_weight' => $option->score_weight,
                        ]);
                    }

                    $media = [];
                    foreach ($sourceVersion->media as $asset) {
                        $media[$asset->id] = [
                            'id' => (string) Str::uuid(),
                            'tenant_id' => $tenantId,
                            'role' => $asset->pivot->role,
                            'sequence' => $asset->pivot->sequence,
                        ];
                    }
                    if ($media !== []) {
                        $version->media()->attach($media);
                    }

                    app(AuditService::class)->log(
                        'COPY_QUESTION_ASSIGNMENT_PACKAGE',
                        Question::class,
                        (string) $question->id,
                        ['source_question_id' => $source->id, 'source_assignment_id' => $sourceAssignment->id],
                        ['target_assignment_id' => $targetAssignment->id, 'question_code' => $code, 'status' => 'DRAFT']
                    );
            }

            return $sourceQuestions->count();
        });

        $this->showBulkCopyModal = false;
        session()->flash('message', "Berhasil menyalin {$copiedCount} soal ke rombel tujuan sebagai DRAFT.");
    }

    public function confirmCopyQuestion(): void
    {
        $this->validate([
            'copyingQuestionId' => ['required', 'uuid'],
            'copySourceAcademicYearId' => ['required', 'uuid'],
            'copySourceSemester' => ['required', 'uuid'],
            'copySourceSubjectId' => ['required', 'uuid'],
            'copySourceGradeLevel' => ['required', 'uuid'],
            'copySourceAssignmentId' => ['required', 'uuid'],
            'copyTargetSubjectId' => ['required', 'uuid'],
            'copyTargetGradeLevel' => ['required', 'uuid'],
            'copyTargetAssignmentId' => ['required', 'uuid'],
        ]);

        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);
        $newQuestion = DB::transaction(function () use ($user, $profile) {
            $source = Question::query()->with([
                'currentVersion.options', 'currentVersion.media',
                'currentVersion.curriculumMappings', 'currentVersion.tenantOutcomeMappings',
                'currentVersion.structureMappings',
            ])->whereKey($this->copyingQuestionId)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $source);
            $this->authorizeTeacherQuestionAccess((string) $source->subject_id);
            $sourceVersion = $source->currentVersion;
            if (!$sourceVersion) {
                throw ValidationException::withMessages(['copyTargetAssignmentId' => 'Soal sumber tidak memiliki versi aktif.']);
            }

            $period = $this->activeCopyPeriod();
            $sourceAssignment = TeacherSubjectAssignment::withoutGlobalScopes()
                ->where('teacher_profile_id', $profile->id)
                ->whereHas('teacher', fn ($query) => $query->withoutGlobalScopes()->where('user_id', $profile->user_id))
                ->whereKey($this->copySourceAssignmentId)
                ->with([
                    'subject' => fn ($query) => $query->withoutGlobalScopes(),
                    'rombel' => fn ($query) => $query->withoutGlobalScopes()->with(['gradeLevel' => fn ($gradeQuery) => $gradeQuery->withoutGlobalScopes()]),
                    'academicYear' => fn ($query) => $query->withoutGlobalScopes(),
                    'semester' => fn ($query) => $query->withoutGlobalScopes(),
                ])->lockForUpdate()->first();
            $sourceGradeLevelId = $sourceAssignment?->rombel?->grade_level_id;
            $sourceQuestionIsMapped = $sourceAssignment
                && $this->bulkCopyQuestionsQuery((string) $sourceAssignment->id)->whereKey($source->id)->exists();

            $target = $period['year'] && $period['semester']
                ? TeacherSubjectAssignment::withoutGlobalScopes()
                    ->where('teacher_profile_id', $profile->id)
                    ->whereHas('teacher', fn ($query) => $query->withoutGlobalScopes()->where('user_id', $profile->user_id))
                    ->whereKey($this->copyTargetAssignmentId)
                    ->where('status', 'ACTIVE')
                    ->where('subject_id', $source->subject_id)
                    ->where('academic_year_id', $period['year']->id)
                    ->where('semester_id', $period['semester']->id)
                    ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
                    ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
                    ->with([
                        'subject' => fn ($query) => $query->withoutGlobalScopes(),
                        'rombel' => fn ($query) => $query->withoutGlobalScopes()->with(['gradeLevel' => fn ($gradeQuery) => $gradeQuery->withoutGlobalScopes()]),
                        'academicYear' => fn ($query) => $query->withoutGlobalScopes(),
                        'semester' => fn ($query) => $query->withoutGlobalScopes(),
                    ])->lockForUpdate()->first()
                : null;

            if (!$sourceAssignment || !$sourceQuestionIsMapped || !$sourceGradeLevelId
                || !$sourceAssignment->subject || !$sourceAssignment->rombel?->gradeLevel
                || !$sourceAssignment->academicYear || !$sourceAssignment->semester
                || (string) $sourceAssignment->rombel->academic_year_id !== (string) $sourceAssignment->academic_year_id
                || (string) $sourceAssignment->semester->academic_year_id !== (string) $sourceAssignment->academic_year_id
                || ($source->grade_level_id && (string) $source->grade_level_id !== (string) $sourceGradeLevelId)
                || (string) $sourceAssignment->subject_id !== (string) $source->subject_id
                || (string) $sourceAssignment->academic_year_id !== (string) $this->copySourceAcademicYearId
                || (string) $sourceAssignment->semester_id !== (string) $this->copySourceSemester
                || (string) $sourceAssignment->subject_id !== (string) $this->copySourceSubjectId
                || (string) $sourceGradeLevelId !== (string) $this->copySourceGradeLevel
                || !$target || !$target->subject || !$target->rombel?->gradeLevel
                || !$target->rombel?->grade_level_id
                || (string) $target->rombel_id === (string) $sourceAssignment?->rombel_id
                || (string) $target->subject_id !== (string) $this->copyTargetSubjectId
                || (string) $target->rombel->grade_level_id !== (string) $this->copyTargetGradeLevel
                || (string) $target->rombel->grade_level_id !== (string) $sourceGradeLevelId
                || (string) $target->academic_year_id !== (string) ($period['year']?->id ?? '')
                || (string) $target->semester_id !== (string) ($period['semester']?->id ?? '')
                || (string) $target->semester?->academic_year_id !== (string) $target->academic_year_id) {
                throw ValidationException::withMessages([
                    'copyTargetAssignmentId' => 'Penyalinan ditolak. Tujuan wajib merupakan penugasan aktif milik Anda dengan mata pelajaran dan tingkat kelas yang persis sama dengan soal sumber.',
                ]);
            }
            if ((string) $target->id === (string) $sourceAssignment->id) {
                throw ValidationException::withMessages(['copyTargetAssignmentId' => 'Pilih rombel paralel yang berbeda dari rombel asal.']);
            }

            $metadata = (array) ($sourceVersion->metadata ?? []);
            $metadata['curriculum_mapping'] = array_merge(
                (array) ($metadata['curriculum_mapping'] ?? []),
                [
                    'teacher_subject_assignment_id' => $target->id,
                    'academic_year_id' => $target->academic_year_id,
                    'semester_id' => $target->semester_id,
                ]
            );
            $metadata['copy_context'] = [
                'teacher_subject_assignment_id' => $target->id,
                'academic_year_id' => $target->academic_year_id,
                'semester_id' => $target->semester_id,
            ];
            foreach (['docx_import', 'source_file_sha256', 'source_batch_sha256', 'import_batch_id', 'import_batch_sha256', 'batch_sha256'] as $key) {
                unset($metadata[$key]);
            }
            if (isset($metadata['rich_content']) && is_array($metadata['rich_content'])) {
                unset($metadata['rich_content']['source_file_sha256'], $metadata['rich_content']['batch_sha256']);
            }

            $tenantId = (string) ($user->tenant_id ?? $source->tenant_id);
            $code = 'SALIN-' . Str::upper(Str::random(12));
            while (Question::query()->where('question_code', $code)->exists()) {
                $code = 'SALIN-' . Str::upper(Str::random(12));
            }

            $question = Question::create([
                'owner_type' => 'SUBJECT', 'owner_user_id' => null,
                'question_code' => $code, 'status' => 'DRAFT',
                'visibility' => $source->visibility, 'curriculum_id' => $source->curriculum_id,
                'subject_id' => $source->subject_id, 'phase_id' => $source->phase_id ?? $target->rombel->gradeLevel->phase_id,
                'grade_level_id' => $sourceGradeLevelId,
                'created_by' => $user->id, 'updated_by' => $user->id,
            ]);
            $version = QuestionVersion::create([
                'question_id' => $question->id, 'major_version' => 1, 'minor_version' => 0,
                'question_type' => $sourceVersion->question_type, 'stem' => $sourceVersion->stem,
                'explanation' => $sourceVersion->explanation, 'difficulty' => $sourceVersion->difficulty,
                'cognitive_level' => $sourceVersion->cognitive_level, 'estimated_time' => $sourceVersion->estimated_time,
                'default_points' => $sourceVersion->default_points, 'element_id' => $sourceVersion->element_id,
                'learning_outcome_id' => $sourceVersion->learning_outcome_id,
                'learning_objective_id' => $sourceVersion->learning_objective_id,
                'metadata' => $metadata, 'status' => 'DRAFT', 'is_current' => true, 'created_by' => $user->id,
            ]);

            foreach ($sourceVersion->options as $option) {
                QuestionOption::create([
                    'question_version_id' => $version->id, 'option_key' => $option->option_key,
                    'matching_key' => $option->matching_key, 'content' => $option->content,
                    'is_correct' => $option->is_correct, 'sequence' => $option->sequence,
                    'metadata' => $option->metadata, 'score_weight' => $option->score_weight,
                ]);
            }
            $media = [];
            foreach ($sourceVersion->media as $asset) {
                $media[$asset->id] = [
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'role' => $asset->pivot->role, 'sequence' => $asset->pivot->sequence,
                ];
            }
            if ($media !== []) {
                $version->media()->attach($media);
            }

            foreach ($sourceVersion->curriculumMappings as $mapping) {
                $attributes = $mapping->getAttributes();
                unset($attributes['id'], $attributes['question_version_id'], $attributes['created_at'], $attributes['updated_at']);
                $attributes['tenant_id'] = $tenantId;
                $attributes['teacher_subject_assignment_id'] = $target->id;
                $attributes['tenant_curriculum_registration_id'] = $target->tenant_curriculum_registration_id;
                $attributes['multi_curriculum_version_id'] = $target->multi_curriculum_version_id;
                $attributes['curriculum_owner_id'] = $target->curriculum_owner_id;
                $attributes['academic_year_id'] = $target->academic_year_id;
                $attributes['semester_id'] = $target->semester_id;
                $attributes['material_id'] = null;
                $attributes['material_topic_id'] = null;
                $attributes['created_by'] = $user->id;
                QuestionVersionCurriculumMapping::create($attributes + ['question_version_id' => $version->id]);
            }
            foreach ($sourceVersion->tenantOutcomeMappings as $mapping) {
                $attributes = $mapping->getAttributes();
                unset($attributes['id'], $attributes['question_version_id'], $attributes['created_at'], $attributes['updated_at']);
                $attributes['tenant_id'] = $tenantId;
                $attributes['teacher_subject_assignment_id'] = $target->id;
                $attributes['tenant_curriculum_registration_id'] = $target->tenant_curriculum_registration_id;
                $attributes['multi_curriculum_version_id'] = $target->multi_curriculum_version_id;
                $attributes['curriculum_owner_id'] = $target->curriculum_owner_id;
                $attributes['academic_year_id'] = $target->academic_year_id;
                $attributes['semester_id'] = $target->semester_id;
                $attributes['material_id'] = null;
                $attributes['material_topic_id'] = null;
                $attributes['created_by'] = $user->id;
                QuestionVersionTenantOutcomeMapping::create($attributes + ['question_version_id' => $version->id]);
            }
            foreach ($sourceVersion->structureMappings as $mapping) {
                $attributes = $mapping->getAttributes();
                unset($attributes['id'], $attributes['question_version_id'], $attributes['created_at'], $attributes['updated_at']);
                $attributes['tenant_id'] = $tenantId;
                $attributes['teacher_subject_assignment_id'] = $target->id;
                $attributes['tenant_curriculum_registration_id'] = $target->tenant_curriculum_registration_id;
                $attributes['multi_curriculum_version_id'] = $target->multi_curriculum_version_id;
                $attributes['curriculum_owner_id'] = $target->curriculum_owner_id;
                $attributes['academic_year_id'] = $target->academic_year_id;
                $attributes['semester_id'] = $target->semester_id;
                $attributes['created_by'] = $user->id;
                QuestionVersionStructureMapping::create($attributes + ['question_version_id' => $version->id]);
            }

            app(AuditService::class)->log(
                'COPY_QUESTION_PARALLEL_ROMBEL', Question::class, (string) $question->id,
                ['source_question_id' => $source->id, 'source_assignment_id' => $sourceAssignment->id],
                ['target_assignment_id' => $target->id, 'question_code' => $question->question_code, 'status' => 'DRAFT']
            );
            return $question;
        });

        $this->showCopyModal = false;
        $this->copyingQuestionId = null;
        $this->copyTargetAssignmentId = null;
        session()->flash('message', 'Soal berhasil disalin sebagai Draf dengan kode ' . $newQuestion->question_code . '.');
    }

    public function confirmDeleteQuestion($questionId)
    {
        $question = Question::findOrFail($questionId);
        Gate::authorize('update', $question);
        $this->authorizeTeacherQuestionAccess($question->subject_id);
        $this->deletingQuestionId = $question->id;
        $this->deletingQuestionCode = $question->question_code;
        $this->showDeleteModal = true;
    }

    public function deleteQuestion()
    {
        if ($this->deletingQuestionId) {
            $question = Question::findOrFail($this->deletingQuestionId);
            Gate::authorize('update', $question);
            $this->authorizeTeacherQuestionAccess($question->subject_id);
            DB::transaction(function () use ($question) {
                $locked = Question::query()->whereKey($question->id)->lockForUpdate()->firstOrFail();
                Gate::authorize('update', $locked);
                // Archive + soft-delete the question identity only. Keep all
                // versions/options because exam snapshots and scoring history
                // retain source references to these rows.
                $oldValues = [
                    'question_code' => $locked->question_code,
                    'status' => $locked->status,
                    'current_version_id' => $locked->currentVersion?->id,
                ];
                $locked->update(['status' => 'ARCHIVED', 'updated_by' => auth()->id()]);
                $locked->delete();

                app(AuditService::class)->log(
                    'ARCHIVE_QUESTION',
                    Question::class,
                    (string) $locked->id,
                    $oldValues,
                    ['status' => 'ARCHIVED', 'soft_deleted' => true]
                );
            });

            session()->flash('message', "Soal {$this->deletingQuestionCode} berhasil diarsipkan. Histori ujian dipertahankan.");
        }
        $this->showDeleteModal = false;
        $this->deletingQuestionId = null;
    }

    private function authorizeTeacherQuestionAccess(string $subjectId): void
    {
        $user = auth()->user();
        if (!$user || $user->roles()->count() !== 1 || !$user->hasRole('GURU') || !$user->hasPermission('question.manage')
            || !$subjectId || !TeacherAccess::canManageSubject($user, $subjectId)) {
            abort(403, 'Hanya Guru dengan permission dan penugasan aktif yang dapat mengelola soal mata pelajaran ini.');
        }
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingAssignmentFilter()
    {
        $this->resetPage();
    }

    public function updatingStatusFilter()
    {
        $this->resetPage();
    }

    public function render()
    {
        $user = auth()->user();
        app(TeacherPortalAccess::class)->profile($user);
        $teacherSubjectIds = TeacherAccess::assignedSubjectIds($user);

        $assignmentRows = app(TeacherPortalDataService::class)->assignmentOptions($user);
        if ($this->selectedAssignmentId === '' && $this->showModal && $assignmentRows !== []) {
            $preferredRow = collect($assignmentRows)->first(
                fn (array $row) => (string) $row['assignment']->subject_id === (string) $this->selectedSubjectId
            ) ?? $assignmentRows[0];
            $this->selectedAssignmentId = (string) $preferredRow['assignment']->id;
            $this->selectedSubjectId = (string) $preferredRow['assignment']->subject_id;
            $this->initializeCurriculumSelectionForAssignment();
        }

        $selectedAssignmentRow = collect($assignmentRows)->first(
            fn (array $row) => (string) $row['assignment']->id === (string) $this->selectedAssignmentId
        );
        $copySourceOptions = $this->showBulkCopyModal ? $this->copySourceOptions() : [
            'years' => collect(), 'semesters' => collect(), 'subjects' => collect(),
            'grades' => collect(), 'assignments' => collect(),
        ];
        $copyTargetRows = $this->showBulkCopyModal ? $this->copyTargetAssignmentsForSource() : collect();
        $copyTargetAssignments = $copyTargetRows->pluck('assignment');
        $copyActivePeriod = $this->activeCopyPeriod();

        $selectedAssignment = $selectedAssignmentRow['assignment'] ?? null;
        $curriculumContext = $selectedAssignmentRow['curriculum_context'] ?? [];

        $canManageCurriculum = $user->hasPermission('curriculum.manage');
        // Reading the assignment's official curriculum options is separate
        // from permission to change/persist a mapping. Keep the option list
        // visible to question managers; mutation handlers and the mapping
        // service continue to enforce curriculum.manage fail-closed.
        $curriculumChoices = $selectedAssignment
            ? app(CurriculumAutoMappingResolver::class)->availableOptionsForAssignment($selectedAssignment)
            : ['cp_options' => [], 'outcome_options' => []];
        $cpOptions = collect($curriculumChoices['cp_options'] ?? []);
        $outcomes = collect($curriculumChoices['outcome_options'] ?? [])
            ->when($this->selectedCpIds !== [], fn ($options) => $options->filter(
                fn (array $outcome): bool => in_array(
                    (string) $outcome['parent_cp_id'],
                    array_map('strval', $this->selectedCpIds),
                    true
                )
            ))
            ->values();

        $materials = $selectedAssignment
            ? Material::query()
                    ->where('teacher_subject_assignment_id', $selectedAssignment->id)
                ->where('status', 'PUBLISHED')
                ->orderBy('material_code')
                ->get()
            : collect();

        $topics = $this->selectedMaterialId !== ''
            ? MaterialTopic::query()
                    ->where('material_id', $this->selectedMaterialId)
                ->where('status', 'PUBLISHED')
                ->orderBy('code')
                ->get()
            : collect();

        $questions = Question::with([
                'subject',
                'currentVersion.options',
                'currentVersion.media',
                'currentVersion.curriculumMappings.learningOutcome.source',
                'currentVersion.tenantOutcomeMappings.learningOutcome',
                'currentVersion.structureMappings.structure',
            ])
            ->where(function ($q) use ($user, $teacherSubjectIds) {
                $q->where(function ($personal) use ($user, $teacherSubjectIds) {
                    $personal->where('owner_type', 'PERSONAL')
                        ->where('owner_user_id', $user->id)
                        ->where(function ($subjectScope) use ($teacherSubjectIds) {
                            $subjectScope->whereNull('subject_id')
                                ->orWhereIn('subject_id', $teacherSubjectIds ?? []);
                        });
                })->orWhere(function ($subject) use ($teacherSubjectIds) {
                    $subject->where('owner_type', 'SUBJECT')
                        ->whereIn('subject_id', $teacherSubjectIds ?? []);
                });
            })
            ->when($this->assignmentFilter, function ($q) {
                $assignmentId = $this->assignmentFilter;
                $q->where(function ($assignmentScope) use ($assignmentId): void {
                    $assignmentScope->whereHas('currentVersion', function ($versionQuery) use ($assignmentId): void {
                        $versionQuery->where('metadata->curriculum_mapping->teacher_subject_assignment_id', $assignmentId)
                            ->orWhereHas('curriculumMappings', fn ($mappingQuery) => $mappingQuery->where('teacher_subject_assignment_id', $assignmentId))
                            ->orWhereHas('tenantOutcomeMappings', fn ($mappingQuery) => $mappingQuery->where('teacher_subject_assignment_id', $assignmentId));
                    });
                });
            })
            ->when($this->statusFilter === 'NEEDS_REPAIR', fn ($q) => $q->whereHas('currentVersion', fn ($versionQuery) => $versionQuery->where('metadata->docx_import->state', 'NEEDS_REPAIR')))
            ->when($this->statusFilter !== '' && $this->statusFilter !== 'NEEDS_REPAIR', fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->search, function ($q) {
                $q->where(function ($searchQuery) {
                    $searchQuery->where('question_code', 'like', '%' . $this->search . '%')
                        ->orWhereHas('currentVersion', function ($sq) {
                            $sq->where('stem', 'like', '%' . $this->search . '%');
                        });
                });
            })
            // Keep the Bank Soal in a stable, human-readable order.
            // DOCX rows are inserted one-by-one, so questions.created_at can
            // differ within a single import. Use the persisted batch timestamp
            // first, then the parser's original source sequence. Legacy/manual
            // questions fall back to their own creation timestamp.
            ->orderByRaw("COALESCE((SELECT batches.created_at FROM question_docx_import_batches batches INNER JOIN question_versions batch_qv ON batch_qv.question_id = questions.id AND batch_qv.is_current = 1 WHERE batches.file_sha256 = JSON_UNQUOTE(JSON_EXTRACT(batch_qv.metadata, '$.source_file_sha256')) AND batches.teacher_subject_assignment_id = JSON_UNQUOTE(JSON_EXTRACT(batch_qv.metadata, '$.curriculum_mapping.teacher_subject_assignment_id')) LIMIT 1), questions.created_at) ASC")
            ->orderByRaw("(SELECT JSON_UNQUOTE(JSON_EXTRACT(qv.metadata, '$.source_file_sha256')) FROM question_versions qv WHERE qv.question_id = questions.id AND qv.is_current = 1 LIMIT 1) ASC")
            ->orderByRaw("COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT((SELECT qv.metadata FROM question_versions qv WHERE qv.question_id = questions.id AND qv.is_current = 1 LIMIT 1), '$.source_locator.sequence')) AS UNSIGNED), 2147483647) ASC")
            ->orderByRaw("COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT((SELECT qv.metadata FROM question_versions qv WHERE qv.question_id = questions.id AND qv.is_current = 1 LIMIT 1), '$.source_question_number')) AS UNSIGNED), 2147483647) ASC")
            ->orderBy('questions.id', 'asc')
            ->paginate(12);

        $docxImportScope = Question::query()
            ->where('owner_type', 'SUBJECT')
            ->whereIn('subject_id', $teacherSubjectIds)
            ->whereHas('currentVersion', fn ($query) => $query->where('metadata->import_source', 'DOCX'));
        if ($this->assignmentFilter) {
            $docxImportScope->whereHas('currentVersion', fn ($query) => $query->where(
                'metadata->docx_import->teacher_subject_assignment_id',
                (string) $this->assignmentFilter
            ));
        }
        $docxQuestions = (clone $docxImportScope)->with('currentVersion')->get();

        // Structurally invalid parsed rows have no Question record by design.
        // Count them from the batch item ledger so the total never hides source
        // items that still need repair.
        $docxBatchIds = DB::table('question_docx_import_batches as batches')
            ->join('teacher_subject_assignments as assignments', 'assignments.id', '=', 'batches.teacher_subject_assignment_id')
            ->whereIn('assignments.subject_id', $teacherSubjectIds)
            ->when($this->assignmentFilter, fn ($query) => $query->where('batches.teacher_subject_assignment_id', (string) $this->assignmentFilter))
            ->select('batches.id');
        $unmaterializedRepairCount = DB::table('question_docx_import_items')
            ->whereNull('question_id')
            ->where('state', 'NEEDS_REPAIR')
            ->whereIn('batch_id', $docxBatchIds)
            ->count();

        $docxImportCounts = [
            'total' => $docxQuestions->count() + $unmaterializedRepairCount,
            'ready' => $docxQuestions->filter(fn ($question) => $question->status === 'PUBLISHED'
                && $question->currentVersion?->status === 'PUBLISHED')->count(),
            'repair' => $docxQuestions->filter(fn ($question) => data_get($question->currentVersion?->metadata, 'docx_import.state') === 'NEEDS_REPAIR')->count()
                + $unmaterializedRepairCount,
            'draft' => $docxQuestions->filter(fn ($question) => $question->status === 'DRAFT')->count(),
        ];

        $bulkCopyCount = $this->showBulkCopyModal ? $this->bulkCopyPreviewCount() : 0;

        $editingVersionMedia = collect();
        if ($this->editingQuestionId && $this->editingQuestionVersionId) {
            $editingVersion = QuestionVersion::query()
                ->whereKey($this->editingQuestionVersionId)
                ->where('question_id', $this->editingQuestionId)
                    ->with('media')
                ->first();

            $editingVersionMedia = $editingVersion?->media ?? collect();
        }

        return view('livewire.admin.question-bank', [
            'questions' => $questions,
            'assignmentRows' => $assignmentRows,
            'copyTargetAssignments' => $copyTargetAssignments,
            'copyTargetRows' => $copyTargetRows,
            'copySourceOptions' => $copySourceOptions,
            'copyActivePeriod' => $copyActivePeriod,
            'selectedAssignment' => $selectedAssignment,
            'curriculumContext' => $curriculumContext,
            'cpOptions' => $cpOptions,
            'outcomes' => $outcomes,
            'canManageCurriculum' => $canManageCurriculum,
            'materials' => $materials,
            'topics' => $topics,
            'editingVersionMedia' => $editingVersionMedia,
            'docxImportCounts' => $docxImportCounts,
            'bulkCopyCount' => $bulkCopyCount,
        ])->layout('layouts.teacher');
    }
}