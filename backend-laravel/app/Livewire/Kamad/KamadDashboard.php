<?php

namespace App\Livewire\Kamad;

use App\Models\Exam;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamParticipant;
use App\Models\Question;
use App\Models\StudentProfile;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Support\SupervisionNotesStore;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;

class KamadDashboard extends Component
{
    public string $portalTitle = 'Kepala Madrasah';
    public string $noteTeacherId = '';
    public string $note = '';
    public string $followUp = '';
    public string $teacherFilter = '';
    public string $subjectFilter = '';
    public string $statusFilter = '';

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->hasExactlyOneOfRoles(['KAMAD', 'PENGAWAS_MADRASAH']), 403);
        $this->portalTitle = $user->hasExactRole('PENGAWAS_MADRASAH') ? 'Pengawas Madrasah' : 'Kepala Madrasah';
        abort_unless($user->hasPermission('executive.dashboard'), 403);
    }

    public function selectTeacher(string $teacherUserId): void
    {
        $this->teacherProfile($teacherUserId);
        $this->noteTeacherId = $teacherUserId;
        $this->note = '';
        $this->followUp = '';
    }

    public function saveSupervisionNote(): void
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->hasExactlyOneOfRoles(['KAMAD', 'PENGAWAS_MADRASAH']), 403);
        $teacher = $this->teacherProfile($this->noteTeacherId);
        $data = Validator::make(
            ['note' => $this->note, 'follow_up' => $this->followUp],
            ['note' => ['required', 'string', 'max:5000'], 'follow_up' => ['nullable', 'string', 'max:5000']]
        )->validate();

        SupervisionNotesStore::append(
            (string) $teacher->user_id,
            $actor->hasExactRole('PENGAWAS_MADRASAH') ? 'PENGAWAS_MADRASAH' : 'KAMAD',
            (string) $actor->name,
            $data['note'],
            $data['follow_up'] ?? null
        );

        $this->reset(['note', 'followUp']);
        session()->flash('supervision-status', 'Catatan pembinaan berhasil disimpan.');
    }

    private function teacherProfile(string $teacherUserId): TeacherProfile
    {
        abort_unless($teacherUserId !== '', 404);

        return TeacherProfile::query()
            ->with(['user', 'subjectAssignments.subject'])
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->where('user_id', $teacherUserId)
            ->firstOrFail();
    }

    private function teacherMetrics(TeacherProfile $teacher): array
    {
        $userId = (string) $teacher->user_id;
        $questions = Question::query()->where('owner_user_id', $userId);
        $questionCount = (clone $questions)->count();
        $mappedCount = (clone $questions)->whereHas('currentVersion', function ($query) {
            $query->where(function ($mapped) {
                $mapped->whereNotNull('learning_outcome_id')
                    ->orWhereNotNull('learning_objective_id')
                    ->orWhereHas('curriculumMappings')
                    ->orWhereHas('structureMappings');
            });
        })->count();

        $assignmentIds = $teacher->subjectAssignments->pluck('id');
        $exams = Exam::query()->where(function ($query) use ($userId, $assignmentIds) {
            $query->where('created_by', $userId);
            if ($assignmentIds->isNotEmpty()) {
                $query->orWhereHas('assessment', fn ($assessment) => $assessment->whereIn('teacher_subject_assignment_id', $assignmentIds));
            }
        });
        $examCount = (clone $exams)->count();
        $completedExams = (clone $exams)->where(function ($query) {
            $query->where('status', 'CLOSED')
                ->orWhere(function ($published) {
                    $published->where('status', 'PUBLISHED')->whereNotNull('end_at')->where('end_at', '<=', now('Asia/Jakarta'));
                });
        })->count();
        $activeExams = (clone $exams)->where('status', 'PUBLISHED')->whereNotNull('start_at')
            ->where('start_at', '<=', now('Asia/Jakarta'))->where('end_at', '>', now('Asia/Jakarta'))->count();

        $examIds = (clone $exams)->pluck('id');
        $scores = ExamAttemptScoreCurrent::query()->with(['currentScore', 'attempt'])
            ->whereHas('attempt', fn ($query) => $query->whereIn('exam_id', $examIds))
            ->get()->map(fn ($pointer) => $pointer->currentScore)
            ->filter(fn ($score) => $score && is_numeric($score->percentage));
        $average = $scores->isNotEmpty() ? round((float) $scores->avg('percentage'), 2) : null;
        $passCount = $scores->filter(fn ($score) => in_array(strtoupper((string) $score->grading_status), ['PASS', 'PASSED', 'TUNTAS'], true)
            || (float) $score->percentage >= 75)->count();

        return [
            'question_count' => $questionCount,
            'mapped_percent' => $questionCount > 0 ? round($mappedCount / $questionCount * 100, 1) : 0,
            'mapped_count' => $mappedCount,
            'exam_count' => $examCount,
            'completed_exams' => $completedExams,
            'active_exams' => $activeExams,
            'analysis_available' => $examCount > 0 && $scores->isNotEmpty(),
            'average_score' => $average,
            'completion_percent' => $scores->isNotEmpty() ? round($passCount / $scores->count() * 100, 1) : null,
            'subjects' => $teacher->subjectAssignments->pluck('subject.name')->filter()->unique()->values()->all(),
            'notes' => SupervisionNotesStore::forTeacher($userId),
        ];
    }

    public function render()
    {
        $page = request()->route()?->getName() ?? 'kamad.dashboard';
        $now = now('Asia/Jakarta');

        $totalStudents = StudentProfile::query()->active()->whereHas('user', fn ($q) => $q->where('is_active', true))->count();
        $totalTeachers = TeacherProfile::query()->whereHas('user', fn ($q) => $q->where('is_active', true))->count();
        $activeExams = Exam::query()->where('status', 'PUBLISHED')->whereNotNull('start_at')
            ->whereNotNull('end_at')->where('start_at', '<=', $now)->where('end_at', '>', $now)->count();
        $attendanceBase = ExamParticipant::query()->whereIn('attendance_status', [
            ExamParticipant::ATTENDANCE_PRESENT, ExamParticipant::ATTENDANCE_ABSENT, ExamParticipant::ATTENDANCE_EXCUSED,
        ]);
        $attendanceMarked = (clone $attendanceBase)->count();
        $attendancePresent = (clone $attendanceBase)->where('attendance_status', ExamParticipant::ATTENDANCE_PRESENT)->count();
        $attendanceRate = $attendanceMarked > 0 ? round($attendancePresent / $attendanceMarked * 100, 1) : null;
        $currentScores = ExamAttemptScoreCurrent::query()->with('currentScore')->get()
            ->map(fn ($pointer) => $pointer->currentScore?->percentage)->filter(fn ($score) => is_numeric($score));
        $averageExamResult = $currentScores->isNotEmpty() ? round((float) $currentScores->avg(), 2) : null;

        $teachers = collect();
        if (in_array($page, ['kamad.teachers', 'pengawas.teachers'], true)) {
            $teachers = TeacherProfile::query()->with(['user', 'subjectAssignments.subject'])
                ->whereHas('user', fn ($q) => $q->where('is_active', true))->orderBy('full_name')->get()
                ->map(fn ($teacher) => ['profile' => $teacher, 'metrics' => $this->teacherMetrics($teacher)]);
        }

        $examsQuery = Exam::query()->with(['assessment.subject', 'assessment.teacherSubjectAssignment.teacher.user', 'participants']);
        if ($this->teacherFilter !== '') {
            $examsQuery->where(function ($q) {
                $q->where('created_by', $this->teacherFilter)->orWhereHas('assessment.teacherSubjectAssignment.teacher', fn ($teacher) => $teacher->where('user_id', $this->teacherFilter));
            });
        }
        if ($this->subjectFilter !== '') {
            $examsQuery->whereHas('assessment', fn ($q) => $q->where('subject_id', $this->subjectFilter));
        }
        if ($this->statusFilter !== '') {
            $examsQuery->where('status', $this->statusFilter);
        }
        $exams = in_array($page, ['kamad.reports', 'pengawas.reports'], true) ? $examsQuery->latest()->get() : Exam::query()->with('subject')->latest()->take(10)->get();

        $activeTeacherIds = TeacherProfile::query()
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->pluck('user_id');
        $mappedTeacherIds = Question::query()->whereIn('owner_user_id', $activeTeacherIds)
            ->whereHas('currentVersion', function ($query) {
                $query->where(function ($mapped) {
                    $mapped->whereNotNull('learning_outcome_id')
                        ->orWhereNotNull('learning_objective_id')
                        ->orWhereHas('curriculumMappings')
                        ->orWhereHas('structureMappings');
                });
            })->distinct()->pluck('owner_user_id');
        $readiness = [
            'mapped_teacher_count' => $mappedTeacherIds->count(),
            'mapped_teacher_percent' => $activeTeacherIds->isNotEmpty() ? round($mappedTeacherIds->count() / $activeTeacherIds->count() * 100, 1) : 0,
            'completed_exams' => Exam::query()->where('status', 'CLOSED')->count(),
            'minutes_available' => Exam::query()->whereIn('status', ['PUBLISHED', 'CLOSED'])->whereNotNull('locked_at')->count(),
            'analysis_available' => $currentScores->isNotEmpty(),
            'completion_rate' => $currentScores->isNotEmpty() ? round($currentScores->filter(fn ($score) => (float) $score >= 75)->count() / $currentScores->count() * 100, 1) : null,
        ];

        $teacherOptions = TeacherProfile::query()->with('user')->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->orderBy('full_name')->get(['user_id', 'full_name']);
        $subjectOptions = Subject::query()->orderBy('name')->get(['id', 'name']);
        $recentSupervisionNotes = $activeTeacherIds->flatMap(function ($teacherUserId) use ($teacherOptions) {
            return collect(SupervisionNotesStore::forTeacher((string) $teacherUserId))
                ->filter(fn (array $entry) => ($entry['author_role'] ?? null) === 'PENGAWAS_MADRASAH')
                ->map(function (array $entry) use ($teacherOptions, $teacherUserId) {
                $teacher = $teacherOptions->firstWhere('user_id', $teacherUserId);
                $entry['teacher_name'] = $teacher?->full_name ?: $teacher?->user?->name ?: 'Guru';
                return $entry;
            });
        })->sortByDesc('created_at')->take(8)->values();

        $selectedTeacher = $this->noteTeacherId !== '' ? $this->teacherProfile($this->noteTeacherId) : null;
        $selectedNotes = $selectedTeacher ? SupervisionNotesStore::forTeacher((string) $selectedTeacher->user_id) : [];

        return view('livewire.kamad.kamad-dashboard', compact(
            'page', 'totalStudents', 'totalTeachers', 'activeExams', 'attendancePresent',
            'attendanceMarked', 'attendanceRate', 'averageExamResult', 'exams', 'teachers',
            'readiness', 'selectedTeacher', 'selectedNotes', 'teacherOptions', 'subjectOptions', 'recentSupervisionNotes'
        ))->with('portalTitle', $this->portalTitle)->layout('layouts.app');
    }
}
