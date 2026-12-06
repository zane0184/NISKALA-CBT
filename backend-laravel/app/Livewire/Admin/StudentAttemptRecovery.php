<?php

namespace App\Livewire\Admin;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\GradeLevel;
use App\Models\Rombel;
use App\Models\StudentProfile;
use App\Services\ExamAttemptControlService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class StudentAttemptRecovery extends Component
{
    public string $gradeLevelId = '';
    public string $rombelId = '';
    public string $studentProfileId = '';
    public string $examId = '';
    public string $attemptId = '';
    public string $reason = '';

    private function authorizeRecovery(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->tenant_id
            && $user->roles()->count() === 1
            && $user->hasExactRole('ADMIN_MADRASAH')
            && $user->hasPermission('exam.attempt.recover'),
            403,
            'Akses ditolak. Pemulihan attempt hanya untuk Admin Madrasah dengan permission exam.attempt.recover.'
        );
    }

    public function mount(): void
    {
        $this->authorizeRecovery();
    }

    public function updatedGradeLevelId(): void
    {
        $this->rombelId = '';
        $this->studentProfileId = '';
        $this->examId = '';
        $this->attemptId = '';
    }

    public function updatedRombelId(): void
    {
        $this->studentProfileId = '';
        $this->examId = '';
        $this->attemptId = '';
    }

    public function updatedStudentProfileId(): void
    {
        $this->attemptId = '';
    }

    public function updatedExamId(): void
    {
        $this->attemptId = '';
    }

    public function resetFilters(): void
    {
        $this->authorizeRecovery();
        $this->reset(['gradeLevelId', 'rombelId', 'studentProfileId', 'examId', 'attemptId', 'reason']);
    }

    public function resetSelectedAttempt(): void
    {
        $this->authorizeRecovery();

        $this->validate([
            'gradeLevelId' => ['required', 'uuid'],
            'rombelId' => ['required', 'uuid'],
            'studentProfileId' => ['required', 'uuid'],
            'examId' => ['required', 'uuid'],
            'attemptId' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'reason.required' => 'Alasan pemulihan wajib diisi untuk audit.',
            'reason.min' => 'Alasan minimal 10 karakter.',
        ]);

        $tenantId = (string) auth()->user()->tenant_id;

        $rombel = Rombel::query()
            ->where('tenant_id', $tenantId)
            ->where('grade_level_id', $this->gradeLevelId)
            ->whereKey($this->rombelId)
            ->firstOrFail();

        $student = StudentProfile::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($this->studentProfileId)
            ->whereHas('rombels', fn ($query) => $query->where('rombels.id', $rombel->id))
            ->with('user')
            ->firstOrFail();

        abort_unless($student->user && (string) $student->user->tenant_id === $tenantId, 404);

        $exam = Exam::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($this->examId)
            ->whereNotNull('locked_at')
            ->whereIn('status', ['PUBLISHED', 'CLOSED'])
            ->whereHas('assessment.teacherSubjectAssignment', fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->where('rombel_id', $rombel->id))
            ->firstOrFail();

        $attempt = ExamAttempt::query()
            ->where('tenant_id', $tenantId)
            ->where('exam_id', $exam->id)
            ->whereKey($this->attemptId)
            ->whereHas('participant', fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->where('exam_id', $exam->id)
                ->where('user_id', $student->user_id))
            ->firstOrFail();

        if (!in_array($attempt->status, ['IN_PROGRESS', 'SUBMITTED', 'EXPIRED', 'ABANDONED'], true)) {
            throw ValidationException::withMessages([
                'attemptId' => 'Attempt ini tidak berada pada status yang dapat dipulihkan.',
            ]);
        }

        app(ExamAttemptControlService::class)->resetAttempt(
            auth()->user(),
            $exam,
            $attempt,
            trim($this->reason),
        );

        $this->attemptId = '';
        $this->reason = '';
        session()->flash('message', 'Attempt berhasil direset. Siswa dapat memulai ulang ujian sesuai jadwal dan aturan ujian.');
    }

    public function render()
    {
        $this->authorizeRecovery();
        $tenantId = (string) auth()->user()->tenant_id;

        $gradeLevels = GradeLevel::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('level')
            ->orderBy('name')
            ->get();

        $rombels = $this->gradeLevelId !== ''
            ? Rombel::query()->where('tenant_id', $tenantId)
                ->where('grade_level_id', $this->gradeLevelId)
                ->where('status', 'ACTIVE')
                ->with('gradeLevel')
                ->orderBy('name')->get()
            : collect();

        $students = $this->rombelId !== ''
            ? StudentProfile::query()->where('tenant_id', $tenantId)
                ->whereHas('rombels', fn ($query) => $query->where('rombels.id', $this->rombelId))
                ->whereHas('user', fn ($query) => $query->where('tenant_id', $tenantId)->where('is_active', true))
                ->with('user')->orderBy('full_name')->get()
            : collect();

        $exams = $this->rombelId !== ''
            ? Exam::query()->where('tenant_id', $tenantId)
                ->whereNotNull('locked_at')
                ->whereIn('status', ['PUBLISHED', 'CLOSED'])
                ->whereHas('assessment.teacherSubjectAssignment', fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('rombel_id', $this->rombelId))
                ->with('assessment.subject')
                ->orderByDesc('start_at')->get()
            : collect();

        $attempts = collect();
        if ($this->studentProfileId !== '' && $this->examId !== '') {
            $student = StudentProfile::query()->where('tenant_id', $tenantId)
                ->whereKey($this->studentProfileId)->first();
            if ($student) {
                $attempts = ExamAttempt::query()->where('tenant_id', $tenantId)
                    ->where('exam_id', $this->examId)
                    ->whereIn('status', ['IN_PROGRESS', 'SUBMITTED', 'EXPIRED', 'ABANDONED'])
                    ->whereHas('participant', fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->where('user_id', $student->user_id))
                    ->with('participant')
                    ->orderByDesc('attempt_number')->get();
            }
        }

        return view('livewire.admin.student-attempt-recovery', [
            'gradeLevels' => $gradeLevels,
            'rombels' => $rombels,
            'students' => $students,
            'exams' => $exams,
            'attempts' => $attempts,
        ])->layout('layouts.app');
    }
}
