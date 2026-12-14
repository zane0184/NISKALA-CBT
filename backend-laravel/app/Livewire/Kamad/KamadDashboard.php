<?php

namespace App\Livewire\Kamad;

use App\Models\Exam;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamParticipant;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use Livewire\Component;

class KamadDashboard extends Component
{
    public string $portalTitle = 'Kepala Madrasah';

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && ($user->hasExactRole('KAMAD') || $user->hasExactRole('PENGAWAS_MADRASAH')),
            403,
            'Akses ditolak. Portal ini khusus Kepala Madrasah dan Pengawas Madrasah.'
        );

        $this->portalTitle = $user->hasExactRole('PENGAWAS_MADRASAH')
            ? 'Pengawas Madrasah'
            : 'Kepala Madrasah';

        abort_unless(auth()->user()->hasPermission('executive.dashboard'), 403);
    }

    public function render()
    {
        $now = now();

        $totalStudents = StudentProfile::query()
            ->active()
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->count();

        $totalTeachers = TeacherProfile::query()
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->count();

        $activeExams = Exam::query()
            ->where('status', 'PUBLISHED')
            ->whereNotNull('start_at')
            ->whereNotNull('end_at')
            ->where('start_at', '<=', $now)
            ->where('end_at', '>', $now)
            ->count();

        $attendanceBase = ExamParticipant::query()
            ->whereIn('attendance_status', [
                ExamParticipant::ATTENDANCE_PRESENT,
                ExamParticipant::ATTENDANCE_ABSENT,
                ExamParticipant::ATTENDANCE_EXCUSED,
            ]);

        $attendanceMarked = (clone $attendanceBase)->count();
        $attendancePresent = (clone $attendanceBase)
            ->where('attendance_status', ExamParticipant::ATTENDANCE_PRESENT)
            ->count();
        $attendanceRate = $attendanceMarked > 0
            ? round(($attendancePresent / $attendanceMarked) * 100, 1)
            : null;

        $currentScores = ExamAttemptScoreCurrent::query()
            ->with('currentScore')
            ->get()
            ->map(fn (ExamAttemptScoreCurrent $pointer) => $pointer->currentScore?->percentage)
            ->filter(fn ($percentage) => is_numeric($percentage));

        $averageExamResult = $currentScores->isNotEmpty()
            ? round((float) $currentScores->avg(), 2)
            : null;

        $exams = Exam::query()
            ->with('subject')
            ->latest()
            ->take(10)
            ->get();

        return view('livewire.kamad.kamad-dashboard', [
            'portalTitle' => $this->portalTitle,
            'totalStudents' => $totalStudents,
            'totalTeachers' => $totalTeachers,
            'activeExams' => $activeExams,
            'attendancePresent' => $attendancePresent,
            'attendanceMarked' => $attendanceMarked,
            'attendanceRate' => $attendanceRate,
            'averageExamResult' => $averageExamResult,
            'exams' => $exams,
        ])->layout('layouts.app');
    }
}
