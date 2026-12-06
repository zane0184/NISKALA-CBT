<?php

namespace App\Livewire\Student;

use App\Contexts\TenantContext;
use App\Models\ExamAttempt;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\SchoolProfileResolver;
use Illuminate\Support\Collection;
use Livewire\Component;

class StudentGradeRecapPage extends Component
{
    public ?string $academicYearId = null;
    public ?string $semesterId = null;
    public ?string $rombelId = null;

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

    public function mount(): void
    {
        $rombels = $this->studentRombels();
        $activeRombel = $rombels->first(fn ($rombel) => $rombel->status === 'ACTIVE' && $rombel->academicYear?->is_active);

        if ($activeRombel) {
            $this->rombelId = (string) $activeRombel->id;
            $this->academicYearId = (string) $activeRombel->academic_year_id;
            $this->semesterId = $activeRombel->academicYear?->semesters
                ?->first(fn ($semester) => (bool) $semester->is_active)?->id;
        } elseif ($rombels->isNotEmpty()) {
            $latest = $rombels->sortByDesc(fn ($rombel) => $rombel->academicYear?->created_at)->first();
            $this->rombelId = (string) $latest->id;
            $this->academicYearId = (string) $latest->academic_year_id;
        }
    }

    public function updatedAcademicYearId(): void
    {
        $available = $this->studentRombels()->where('academic_year_id', $this->academicYearId);
        $this->rombelId = $available->first()?->id;
        $this->semesterId = $available->first()?->academicYear?->semesters
            ?->first(fn ($semester) => (bool) $semester->is_active)?->id;
    }

    public function updatedRombelId(): void
    {
        $rombel = $this->studentRombels()->firstWhere('id', $this->rombelId);
        if (!$rombel) {
            $this->rombelId = null;
            return;
        }

        $this->academicYearId = (string) $rombel->academic_year_id;
        $this->semesterId = $rombel->academicYear?->semesters
            ?->first(fn ($semester) => (bool) $semester->is_active)?->id;
    }

    private function studentProfile(): StudentProfile
    {
        $profiles = StudentProfile::query()
            ->where('user_id', auth()->id())
            ->whereNull('deleted_at')
            ->limit(2)
            ->get();

        abort_unless($profiles->count() === 1, 403, 'Profil siswa tidak ditemukan atau tidak unik.');

        return $profiles->first();
    }

    private function studentRombels(): Collection
    {
        return $this->studentProfile()->rombels()
            ->with(['academicYear.semesters'])
            ->orderByDesc('academic_year_id')
            ->orderBy('name')
            ->get()
            ->filter(fn ($rombel) => $rombel->academicYear !== null)
            ->values();
    }

    private function activityLabel(?string $type): string
    {
        $value = mb_strtolower(trim((string) $type));

        return match (true) {
            str_contains($value, 'sumatif') && (str_contains($value, 'harian') || str_contains($value, 'lingkup')) => 'Sumatif Harian',
            str_contains($value, 'sts') || str_contains($value, 'tengah semester') => 'STS',
            str_contains($value, 'asas') || str_contains($value, 'akhir semester') => 'ASAS',
            str_contains($value, 'tka') || str_contains($value, 'try out') => 'Try Out TKA',
            $value !== '' => trim((string) $type),
            default => 'Lainnya',
        };
    }

    private function scoreValue(object $score): ?float
    {
        $value = $score->normalized_score ?? $score->percentage;

        return is_numeric($value) ? (float) $value : null;
    }

    public function render()
    {
        $user = auth()->user();
        $rombels = $this->studentRombels();

        if ($this->rombelId && !$rombels->contains(fn ($rombel) => (string) $rombel->id === (string) $this->rombelId)) {
            $this->rombelId = null;
        }

        $academicYears = $rombels->pluck('academicYear')->unique('id')->sortByDesc('created_at')->values();
        if ($this->academicYearId && !$academicYears->contains(fn ($year) => (string) $year->id === (string) $this->academicYearId)) {
            $this->academicYearId = null;
        }

        $filteredRombels = $rombels->when($this->academicYearId, fn (Collection $items) =>
            $items->filter(fn ($rombel) => (string) $rombel->academic_year_id === (string) $this->academicYearId)->values()
        );
        $semesters = $academicYears->first(fn ($year) => (string) $year->id === (string) $this->academicYearId)?->semesters ?? collect();
        if ($this->semesterId && !$semesters->contains(fn ($semester) => (string) $semester->id === (string) $this->semesterId)) {
            $this->semesterId = null;
        }

        $attempts = ExamAttempt::query()
            ->whereIn('status', ['SUBMITTED', 'EXPIRED'])
            ->whereHas('participant', fn ($query) => $query->where('user_id', $user->id))
            ->whereHas('exam', fn ($query) => $query->where('show_result', true)
                ->whereHas('assessment', fn ($assessment) => $assessment
                    ->whereNotNull('subject_id')
                    ->when($this->academicYearId, fn ($q) => $q->where('academic_year_id', $this->academicYearId))
                    ->when($this->semesterId, fn ($q) => $q->where('semester_id', $this->semesterId))
                    ->when($this->rombelId, fn ($q) => $q->whereHas('teacherSubjectAssignment', fn ($assignment) => $assignment->where('rombel_id', $this->rombelId)))
                )
            )
            ->with(['participant', 'exam.assessment.subject'])
            ->orderByDesc('submitted_at')
            ->get();

        $rows = $attempts->map(function (ExamAttempt $attempt) use ($user) {
            if (!$attempt->participant || (string) $attempt->participant->user_id !== (string) $user->id) {
                return null;
            }

            $exam = $attempt->exam;
            $assessment = $exam?->assessment;
            if (!$exam || !$assessment || !$exam->show_result || !$assessment->subject) {
                return null;
            }

            $score = $attempt->resolvedCurrentScore();
            if (!$score
                || !in_array($score->grading_status, ['AUTO_SCORED', 'FINALIZED'], true)
                || (string) $score->attempt_id !== (string) $attempt->id
                || (string) $score->exam_id !== (string) $exam->id
                || (string) $score->student_id !== (string) $user->id) {
                return null;
            }

            $value = $this->scoreValue($score);
            if ($value === null) {
                return null;
            }

            return [
                'attempt' => $attempt,
                'exam' => $exam,
                'assessment' => $assessment,
                'subject' => $assessment->subject,
                'activity' => $this->activityLabel($assessment->assessment_type),
                'grading_status' => $score->grading_status,
                'score' => $value,
                'date' => $attempt->submitted_at ?? $attempt->updated_at,
            ];
        })->filter()->values();

        $average = $rows->isNotEmpty() ? round($rows->avg('score'), 2) : null;
        $stats = [
            'total' => $rows->count(),
            'average' => $average,
            'highest' => $rows->isNotEmpty() ? round((float) $rows->max('score'), 2) : null,
            'lowest' => $rows->isNotEmpty() ? round((float) $rows->min('score'), 2) : null,
        ];

        $activityStats = $rows->groupBy('activity')->map(fn (Collection $items, string $label) => [
            'label' => $label,
            'total' => $items->count(),
            'average' => round($items->avg('score'), 2),
        ])->sortBy('label')->values();

        $subjectStats = $rows->groupBy(fn (array $row) => (string) $row['subject']->id)->map(function (Collection $items) {
            return [
                'name' => $items->first()['subject']->name,
                'total' => $items->count(),
                'average' => round($items->avg('score'), 2),
            ];
        })->sortBy('name')->values();

        $schoolProfile = app(SchoolProfileResolver::class)->resolve();

        return view('livewire.student.grade-recap', [
            'user' => $user,
            'academicYears' => $academicYears,
            'semesters' => $semesters,
            'rombels' => $filteredRombels,
            'stats' => $stats,
            'activityStats' => $activityStats,
            'subjectStats' => $subjectStats,
            'gradeRows' => $rows,
            'schoolProfile' => $schoolProfile,
        ])->layout('layouts.student', ['schoolProfile' => $schoolProfile]);
    }
}
