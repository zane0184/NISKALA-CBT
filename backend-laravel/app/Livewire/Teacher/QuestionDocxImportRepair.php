<?php

namespace App\Livewire\Teacher;

use App\Models\TeacherSubjectAssignment;
use App\Services\Questions\DocxQuestionDraftImporter;
use App\Services\TeacherPortal\TeacherPortalDataService;
use App\Support\Security\TeacherAccess;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class QuestionDocxImportRepair extends Component
{
    public array $items = [];
    public ?string $editingItemId = null;
    public array $form = [];

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->refreshItems();
    }

    private function authorizeAccess(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->tenant_id && $user->hasExactRole('GURU')
            && $user->hasPermission('question.view') && $user->hasPermission('question.manage'),
            403,
            'Antrean perbaikan DOCX hanya dapat diakses Guru yang berwenang.'
        );
        app(TeacherPortalAccess::class)->profile($user);
    }

    public function refreshItems(): void
    {
        $this->authorizeAccess();
        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);
        // Do not disclose source question text in the queue for assignments that
        // have expired or whose subject-management permission has been revoked.
        $allowedAssignmentIds = TeacherSubjectAssignment::query()
            ->where('tenant_id', (string) $user->tenant_id)
            ->where('teacher_profile_id', (string) $profile->id)
            ->activeForDate()
            ->get(['id', 'subject_id'])
            ->filter(fn ($assignment): bool => TeacherAccess::canManageSubject($user, (string) $assignment->subject_id))
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $this->items = DB::table('question_docx_import_items as items')
            ->join('question_docx_import_batches as batches', function ($join): void {
                $join->on('batches.id', '=', 'items.batch_id')
                    ->on('batches.tenant_id', '=', 'items.tenant_id');
            })
            ->join('teacher_subject_assignments as assignments', function ($join): void {
                $join->on('assignments.id', '=', 'batches.teacher_subject_assignment_id')
                    ->on('assignments.tenant_id', '=', 'batches.tenant_id');
            })
            ->where('items.tenant_id', (string) $user->tenant_id)
            ->where('assignments.teacher_profile_id', (string) $profile->id)
            ->whereIn('assignments.id', $allowedAssignmentIds)
            ->where('assignments.status', 'ACTIVE')
            ->where('items.state', 'NEEDS_REPAIR')
            ->whereNull('items.question_id')
            ->orderBy('items.created_at')
            ->limit(200)
            ->get([
                'items.id', 'items.batch_id', 'items.source_sequence',
                'items.source_question_number', 'items.source_payload',
                'items.repair_reasons', 'items.created_at',
            ])
            ->map(function ($item): array {
                $payload = json_decode((string) $item->source_payload, true) ?: [];
                $reasons = json_decode((string) $item->repair_reasons, true) ?: [];
                return [
                    'id' => (string) $item->id,
                    'batch_id' => (string) $item->batch_id,
                    'sequence' => (int) $item->source_sequence,
                    'number' => $item->source_question_number,
                    'type' => (string) ($payload['question_type'] ?? 'Belum dikenali'),
                    'stem' => (string) ($payload['stem'] ?? ''),
                    'reasons' => array_values(array_filter($reasons, 'is_string')),
                    'created_at' => (string) $item->created_at,
                ];
            })->all();
    }

    public function editItem(string $itemId): void
    {
        $this->authorizeAccess();
        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);

        // Scope reads to the Guru's own active assignment before exposing source
        // question text. Tenant isolation alone is insufficient for assignment-
        // scoped academic data.
        $item = DB::table('question_docx_import_items as items')
            ->join('question_docx_import_batches as batches', function ($join): void {
                $join->on('batches.id', '=', 'items.batch_id')
                    ->on('batches.tenant_id', '=', 'items.tenant_id');
            })
            ->join('teacher_subject_assignments as assignments', function ($join): void {
                $join->on('assignments.id', '=', 'batches.teacher_subject_assignment_id')
                    ->on('assignments.tenant_id', '=', 'batches.tenant_id');
            })
            ->where('items.tenant_id', (string) $user->tenant_id)
            ->where('items.id', $itemId)
            ->where('items.state', 'NEEDS_REPAIR')
            ->whereNull('items.question_id')
            ->where('assignments.teacher_profile_id', (string) $profile->id)
            ->where('assignments.status', 'ACTIVE')
            ->first([
                'items.id',
                'items.source_payload',
                'batches.teacher_subject_assignment_id',
            ]);
        abort_unless($item, 404, 'Item perbaikan tidak ditemukan pada penugasan Guru ini.');

        $assignment = TeacherSubjectAssignment::query()
            ->where('tenant_id', (string) $user->tenant_id)
            ->whereKey((string) $item->teacher_subject_assignment_id)
            ->where('teacher_profile_id', (string) $profile->id)
            ->where('status', 'ACTIVE')
            ->activeForDate()
            ->first();
        abort_unless(
            $assignment && TeacherAccess::canManageSubject($user, (string) $assignment->subject_id),
            403,
            'Item perbaikan tidak berada dalam penugasan aktif Guru.'
        );

        $payload = json_decode((string) $item->source_payload, true) ?: [];
        $this->editingItemId = (string) $item->id;
        $this->form = [
            'question_type' => (string) ($payload['question_type'] ?? 'MULTIPLE_CHOICE'),
            'stem' => (string) ($payload['stem'] ?? ''),
            'difficulty' => (string) ($payload['difficulty'] ?? 'MEDIUM'),
            'default_points' => (float) ($payload['default_points'] ?? 10),
            'explanation' => (string) ($payload['explanation'] ?? ''),
            'answer_key_confirmed' => (bool) ($payload['answer_key_confirmed'] ?? false),
            'options' => array_values(array_map(fn (array $option): array => [
                'option_key' => (string) ($option['option_key'] ?? ''),
                'content' => (string) ($option['content'] ?? ''),
                'is_correct' => (bool) ($option['is_correct'] ?? false),
                'source_fragments' => (array) ($option['source_fragments'] ?? []),
            ], (array) ($payload['options'] ?? []))),
            'statements' => array_values(array_map(fn (array $statement): array => [
                'id' => (string) ($statement['id'] ?? ''),
                'text' => (string) ($statement['text'] ?? ''),
                'is_true' => $statement['is_true'] ?? null,
            ], (array) ($payload['statements'] ?? []))),
            'matching_pairs' => array_values(array_map(fn (array $pair): array => [
                'key' => (string) ($pair['key'] ?? ''),
                'left' => (string) ($pair['left'] ?? ''),
                'right' => (string) ($pair['right'] ?? ''),
            ], (array) ($payload['matching_pairs'] ?? []))),
            'accepted_answers' => array_values(array_filter(
                (array) ($payload['accepted_answers'] ?? []),
                fn ($answer): bool => is_string($answer) && trim($answer) !== ''
            )),
        ];
    }

    public function addOption(): void
    {
        abort_unless(count($this->form['options'] ?? []) < 4, 422, 'Maksimal empat opsi.');
        $used = collect($this->form['options'] ?? [])->pluck('option_key')->all();
        $key = collect(['A', 'B', 'C', 'D'])->first(fn ($candidate) => !in_array($candidate, $used, true));
        if ($key !== null) {
            $this->form['options'][] = ['option_key' => $key, 'content' => '', 'is_correct' => false, 'source_fragments' => []];
        }
    }

    public function removeOption(int $index): void
    {
        if (isset($this->form['options'][$index])) {
            unset($this->form['options'][$index]);
            $this->form['options'] = array_values($this->form['options']);
        }
    }

    public function addStatement(): void
    {
        abort_unless(count($this->form['statements'] ?? []) < 3, 422, 'Maksimal tiga pernyataan.');
        $this->form['statements'][] = [
            'id' => 'repair-' . substr((string) \Illuminate\Support\Str::uuid(), 0, 12),
            'text' => '',
            'is_true' => null,
        ];
    }

    public function removeStatement(int $index): void
    {
        if (isset($this->form['statements'][$index])) {
            unset($this->form['statements'][$index]);
            $this->form['statements'] = array_values($this->form['statements']);
        }
    }

    public function addMatchingPair(): void
    {
        abort_unless(count($this->form['matching_pairs'] ?? []) < 50, 422, 'Maksimal 50 pasangan.');
        $index = count($this->form['matching_pairs'] ?? []) + 1;
        $this->form['matching_pairs'][] = [
            'key' => 'P' . $index,
            'left' => '',
            'right' => '',
        ];
    }

    public function removeMatchingPair(int $index): void
    {
        if (isset($this->form['matching_pairs'][$index])) {
            unset($this->form['matching_pairs'][$index]);
            $this->form['matching_pairs'] = array_values($this->form['matching_pairs']);
        }
    }

    public function addAcceptedAnswer(): void
    {
        abort_unless(count($this->form['accepted_answers'] ?? []) < 20, 422, 'Maksimal 20 variasi jawaban.');
        $this->form['accepted_answers'][] = '';
    }

    public function removeAcceptedAnswer(int $index): void
    {
        if (isset($this->form['accepted_answers'][$index])) {
            unset($this->form['accepted_answers'][$index]);
            $this->form['accepted_answers'] = array_values($this->form['accepted_answers']);
        }
    }

    public function saveRepair(): void
    {
        $this->authorizeAccess();
        abort_unless($this->editingItemId, 422, 'Pilih item yang akan diperbaiki.');

        $validated = validator(['form' => $this->form], [
            'form.question_type' => ['required', 'in:MULTIPLE_CHOICE,MULTIPLE_RESPONSE,TRUE_FALSE,TRUE_FALSE_GROUP,MATCHING,SHORT_ANSWER,ESSAY'],
            'form.stem' => ['required', 'string', 'max:12000'],
            'form.difficulty' => ['required', 'in:EASY,MEDIUM,HARD'],
            'form.default_points' => ['required', 'numeric', 'min:0', 'max:1000'],
            'form.explanation' => ['nullable', 'string', 'max:12000'],
            'form.answer_key_confirmed' => ['required', 'boolean'],
            'form.options' => ['sometimes', 'array', 'max:4'],
            'form.options.*.option_key' => ['required', 'in:A,B,C,D'],
            'form.options.*.content' => ['required', 'string', 'max:12000'],
            'form.options.*.is_correct' => ['required', 'boolean'],
            'form.statements' => ['sometimes', 'array', 'max:3'],
            'form.statements.*.id' => ['required', 'string', 'max:40'],
            'form.statements.*.text' => ['required', 'string', 'max:12000'],
            'form.statements.*.is_true' => ['required', 'boolean'],
            'form.matching_pairs' => ['sometimes', 'array', 'max:50'],
            'form.matching_pairs.*.key' => ['required', 'string', 'max:40'],
            'form.matching_pairs.*.left' => ['required', 'string', 'max:12000'],
            'form.matching_pairs.*.right' => ['required', 'string', 'max:12000'],
            'form.accepted_answers' => ['sometimes', 'array', 'max:20'],
            'form.accepted_answers.*' => ['required', 'string', 'max:12000'],
        ])->validate();

        $payload = $validated['form'];
        if (in_array($payload['question_type'], ['ESSAY', 'TRUE_FALSE_GROUP', 'MATCHING', 'SHORT_ANSWER'], true)) {
            $payload['options'] = [];
        }
        if ($payload['question_type'] !== 'TRUE_FALSE_GROUP') {
            $payload['statements'] = [];
        }
        if ($payload['question_type'] !== 'MATCHING') {
            $payload['matching_pairs'] = [];
        }
        if ($payload['question_type'] !== 'SHORT_ANSWER') {
            $payload['accepted_answers'] = [];
        }
        try {
            $result = app(DocxQuestionDraftImporter::class)->repairItem($this->editingItemId, $payload);
        } catch (ValidationException $exception) {
            throw $exception;
        }

        $this->editingItemId = null;
        $this->form = [];
        $this->refreshItems();
        session()->flash('message', 'Soal berhasil diperbaiki dan disimpan sebagai DRAFT di Bank Soal. Silakan tinjau sebelum diterbitkan.');
        $this->dispatch('docx-repair-saved', questionId: $result['question_id']);
    }

    public function cancelEdit(): void
    {
        $this->editingItemId = null;
        $this->form = [];
    }

    public function render()
    {
        return view('livewire.teacher.question-docx-import-repair', [
            'assignmentRows' => app(TeacherPortalDataService::class)->assignmentOptions(auth()->user()),
        ])->layout('layouts.teacher');
    }
}
