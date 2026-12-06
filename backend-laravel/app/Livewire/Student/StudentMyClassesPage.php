<?php

namespace App\Livewire\Student;

use App\Contexts\TenantContext;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptAnswer;
use App\Models\ExamParticipant;
use App\Models\ExamQuestionSnapshot;
use App\Models\StudentProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\User;
use App\Services\SchoolProfileResolver;
use Illuminate\Support\Collection;
use Livewire\Component;

class StudentMyClassesPage extends Component
{
    public ?string $subjectId = null;
    public ?string $selectedAttemptId = null;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->hasExactRole('SISWA') && $user->tenant_id, 403);

        $tenantId = (string) $user->tenant_id;
        $context = app(TenantContext::class);
        $contextTenantId = $context->getTenantId();
        abort_if($contextTenantId && (string) $contextTenantId !== $tenantId, 403);
        $context->setTenantId($tenantId);
        TenantContext::getInstance()?->setTenantId($tenantId);

        abort_unless(
            User::query()->whereKey($user->id)->where('tenant_id', $tenantId)->whereNull('deleted_at')->exists(),
            403,
            'Akun Siswa tidak aktif.'
        );
    }

    public function mount(?string $subject = null): void
    {
        $this->subjectId = $subject;
        $this->studentProfile();
        if ($subject !== null) {
            abort_unless($this->availableSubjectIds()->contains($subject), 404);
        }
    }

    public function openDiscussion(string $attemptId): void
    {
        $attempt = $this->ownedAttemptForCurrentSubject($attemptId);
        $exam = $attempt->exam;

        abort_unless(
            $exam && $exam->status === 'CLOSED' && (bool) $exam->show_correct_answer
            && in_array($attempt->status, ['SUBMITTED', 'EXPIRED'], true),
            404
        );

        $this->selectedAttemptId = $attempt->id;
    }

    public function closeDiscussion(): void
    {
        $this->selectedAttemptId = null;
    }

    private function studentProfile(): StudentProfile
    {
        $user = auth()->user();
        $profiles = StudentProfile::query()
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->limit(2)
            ->get();

        abort_unless($profiles->count() === 1, 403, 'Profil siswa tidak ditemukan atau tidak unik.');
        return $profiles->first();
    }

    private function activeRombels(StudentProfile $profile): Collection
    {
        return $profile->rombels()
            ->where('rombels.status', 'ACTIVE')
            ->whereHas('academicYear', fn ($query) => $query->where('is_active', true))
            ->with('academicYear')
            ->orderBy('rombels.name')
            ->get();
    }

    private function assignmentQuery(Collection $rombels)
    {
        return TeacherSubjectAssignment::query()
            ->activeForDate()
            ->whereIn('rombel_id', $rombels->pluck('id'))
            ->whereIn('academic_year_id', $rombels->pluck('academic_year_id')->unique())
            ->where(function ($query) {
                $query->whereNull('semester_id')
                    ->orWhereHas('semester', fn ($semester) => $semester->where('is_active', true));
            });
    }

    private function availableSubjectIds(): Collection
    {
        $rombels = $this->activeRombels($this->studentProfile());
        if ($rombels->isEmpty()) {
            return collect();
        }

        return $this->assignmentQuery($rombels)->whereHas('subject')->distinct()->pluck('subject_id');
    }

    private function ownedAttemptForCurrentSubject(string $attemptId): ExamAttempt
    {
        abort_unless($this->subjectId && $this->availableSubjectIds()->contains($this->subjectId), 404);

        $user = auth()->user();
        $participant = ExamParticipant::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
            ->whereHas('exam', fn ($query) => $query
                ->whereIn('status', ['PUBLISHED', 'CLOSED'])
                ->whereNotNull('locked_at')
                ->whereHas('assessment', fn ($assessment) => $assessment->where('subject_id', $this->subjectId)))
            ->with('exam.assessment')
            ->get()
            ->first(fn (ExamParticipant $item) => $item->attempts()->whereKey($attemptId)->exists());

        abort_unless($participant, 404);

        return ExamAttempt::query()
            ->whereKey($attemptId)
            ->where('participant_id', $participant->id)
            ->where('exam_id', $participant->exam_id)
            ->with(['exam.assessment', 'participant'])
            ->firstOrFail();
    }

    private function discussionFor(ExamAttempt $attempt): array
    {
        $exam = $attempt->exam;
        $user = auth()->user();
        $isOwned = $attempt->participant
            && (string) $attempt->participant->user_id === (string) $user->id
            && (string) $attempt->participant_id === (string) $attempt->participant->id;

        $canReveal = $isOwned && $exam && $exam->status === 'CLOSED'
            && (bool) $exam->show_correct_answer
            && in_array($attempt->status, ['SUBMITTED', 'EXPIRED'], true);

        if (!$canReveal) {
            return [
                'unlocked' => false,
                'message' => 'Pembahasan dan kunci jawaban belum dibuka oleh guru / ujian belum ditutup.',
                'items' => [],
            ];
        }

        $answers = ExamAttemptAnswer::query()
            ->where('exam_attempt_id', $attempt->id)
            ->where('exam_id', $exam->id)
            ->where('student_id', $user->id)
            ->with('snapshot')
            ->get()
            ->keyBy('exam_question_snapshot_id');

        $snapshots = ExamQuestionSnapshot::query()
            ->where('exam_id', $exam->id)
            ->orderBy('sequence')
            ->get();

        $items = $snapshots->map(function (ExamQuestionSnapshot $snapshot) use ($answers) {
            $answer = $answers->get($snapshot->id);
            $options = collect($snapshot->snapshot_options ?? [])->map(function ($option) {
                $option = (array) $option;
                return [
                    'id' => (string) ($option['id'] ?? $option['key'] ?? $option['value'] ?? ''),
                    'label' => (string) ($option['text'] ?? $option['label'] ?? $option['content'] ?? $option['option_text'] ?? ''),
                    'correct' => (bool) ($option['is_correct'] ?? $option['correct'] ?? false),
                ];
            });

            $payload = $answer?->answer_payload;
            $selected = $this->selectedOptionIds($payload);
            $selectedLabels = $options
                ->filter(fn (array $option) => $option['id'] !== '' && in_array($option['id'], $selected, true))
                ->pluck('label')->filter()->values();
            $studentAnswer = $selectedLabels->isNotEmpty() ? $selectedLabels->implode(', ') : $this->answerText($payload);
            $correctLabels = $options->where('correct', true)->pluck('label')->filter()->values();
            $hasOptionKey = $correctLabels->isNotEmpty();
            $isCorrect = $hasOptionKey && $selected !== []
                ? $options->filter(fn (array $option) => $option['id'] !== '' && in_array($option['id'], $selected, true))->every(fn (array $option) => $option['correct'])
                    && $options->where('correct', true)->every(fn (array $option) => in_array($option['id'], $selected, true))
                : null;

            return [
                'sequence' => $snapshot->sequence,
                'stem' => (string) $snapshot->snapshot_stem,
                'student_answer' => $studentAnswer !== '' ? $studentAnswer : 'Belum ada jawaban tersimpan',
                'correct_answer' => $hasOptionKey ? $correctLabels->implode(', ') : 'Kunci jawaban tidak tersedia dalam snapshot',
                'status' => $isCorrect === null ? 'Perlu pemeriksaan' : ($isCorrect ? 'Benar' : 'Salah'),
                'options' => $options->map(fn (array $option) => [
                    'label' => $option['label'],
                    'correct' => $option['correct'],
                    'selected' => $option['id'] !== '' && in_array($option['id'], $selected, true),
                ])->values()->all(),
            ];
        })->values()->all();

        return ['unlocked' => true, 'message' => null, 'items' => $items];
    }

    private function selectedOptionIds(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }
        foreach (['selected_option_ids', 'selected_options', 'option_ids'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return array_map('strval', $payload[$key]);
            }
        }
        foreach (['selected_option_id', 'option_id', 'selected_option', 'answer_id'] as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key])) {
                return [(string) $payload[$key]];
            }
        }
        return [];
    }

    private function answerText(mixed $payload): string
    {
        if (is_string($payload) || is_numeric($payload)) {
            return trim((string) $payload);
        }
        if (is_array($payload)) {
            foreach (['text', 'value', 'answer', 'response'] as $key) {
                if (isset($payload[$key]) && is_scalar($payload[$key])) {
                    return trim((string) $payload[$key]);
                }
            }
            return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }
        return '';
    }

    public function render()
    {
        $user = auth()->user();
        $profile = $this->studentProfile();
        $rombels = $this->activeRombels($profile);
        $assignments = $rombels->isNotEmpty()
            ? $this->assignmentQuery($rombels)->with(['subject', 'teacherProfile', 'rombel'])->get()
                ->filter(fn (TeacherSubjectAssignment $assignment) => $assignment->subject)
            : collect();

        $subjects = $assignments->groupBy('subject_id')->map(function (Collection $items) {
            $first = $items->first();
            return [
                'subject' => $first->subject,
                'teachers' => $items->pluck('teacherProfile.full_name')->filter()->unique()->values(),
                'rombel_names' => $items->pluck('rombel.name')->filter()->unique()->values(),
            ];
        })->values();

        $availableIds = $subjects->pluck('subject.id');
        if ($this->subjectId !== null) {
            abort_unless($availableIds->contains($this->subjectId), 404);
        }

        $participantRows = ExamParticipant::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
            ->whereHas('exam', fn ($query) => $query->whereIn('status', ['PUBLISHED', 'CLOSED'])->whereNotNull('locked_at'))
            ->with(['exam.assessment.subject', 'attempts'])
            ->get();

        $examRowsBySubject = $participantRows
            ->filter(fn (ExamParticipant $participant) => $participant->exam?->assessment?->subject_id)
            ->groupBy(fn (ExamParticipant $participant) => $participant->exam->assessment->subject_id);

        $subjectRows = $subjects->map(function (array $row) use ($examRowsBySubject) {
            $exams = $examRowsBySubject->get($row['subject']->id, collect());
            $row['active_count'] = $exams->filter(fn (ExamParticipant $participant) =>
                $participant->exam->isOngoing()
                || $participant->attempts->contains(fn ($attempt) => $attempt->status === 'IN_PROGRESS'))->count();
            $row['completed_count'] = $exams->filter(fn (ExamParticipant $participant) =>
                $participant->exam->isCompleted()
                || $participant->attempts->contains(fn ($attempt) => in_array($attempt->status, ['SUBMITTED', 'EXPIRED'], true)))->count();
            return $row;
        });

        $selectedSubject = $this->subjectId
            ? $subjectRows->first(fn (array $row) => (string) $row['subject']->id === (string) $this->subjectId)
            : null;

        $examRows = $selectedSubject
            ? $examRowsBySubject->get($selectedSubject['subject']->id, collect())->map(function (ExamParticipant $participant) {
                $exam = $participant->exam;
                $activeAttempt = $participant->attempts->first(fn ($attempt) => $attempt->status === 'IN_PROGRESS');
                $finishedAttempt = $participant->attempts
                    ->filter(fn ($attempt) => in_array($attempt->status, ['SUBMITTED', 'EXPIRED'], true))
                    ->sortByDesc('attempt_number')->first();
                $isOngoing = $exam->isOngoing() || (bool) $activeAttempt;
                $isFinished = $exam->isCompleted() || (bool) $finishedAttempt;
                return [
                    'exam' => $exam,
                    'active_attempt' => $activeAttempt,
                    'finished_attempt' => $finishedAttempt,
                    'is_ongoing' => $isOngoing,
                    'is_finished' => $isFinished,
                    'is_scheduled' => !$isOngoing && !$isFinished,
                ];
            })->values()
            : collect();

        $discussion = null;
        if ($this->selectedAttemptId && $selectedSubject) {
            $discussion = $this->discussionFor($this->ownedAttemptForCurrentSubject($this->selectedAttemptId));
        }

        $schoolProfile = app(SchoolProfileResolver::class)->resolve();

        return view('livewire.student.my-classes', [
            'user' => $user,
            'profile' => $profile,
            'rombels' => $rombels,
            'subjects' => $subjectRows,
            'selectedSubject' => $selectedSubject,
            'examRows' => $examRows,
            'discussion' => $discussion,
            'schoolProfile' => $schoolProfile,
        ])->layout('layouts.student', ['schoolProfile' => $schoolProfile]);
    }
}
