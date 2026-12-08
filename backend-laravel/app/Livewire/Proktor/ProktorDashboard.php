<?php

namespace App\Livewire\Proktor;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\ExamProctorAssignment;
use Livewire\Component;

/**
 * Teacher exam monitoring and temporary centralized-exam proctor assignments.
 */
class ProktorDashboard extends Component
{
    public function mount(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->hasExactRole('GURU') && $user->hasPermission('exam.monitor'),
            403,
            'Menu monitoring hanya tersedia bagi Guru yang berwenang.'
        );
    }

    public function render()
    {
        $user = auth()->user();
        $now = now();
        $scopeAssigned = request()->query('scope') === 'assigned';

        if ($scopeAssigned) {
            $assignments = ExamProctorAssignment::query()
                ->where('proctor_user_id', $user->id)
                ->where('status', 'ACTIVE')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', $now)
                ->with(['exam:id,title,status,start_at,end_at'])
                ->get()
                ->filter(fn ($assignment) => $assignment->exam)
                ->map(function ($assignment) use ($now) {
                    $exam = $assignment->exam;
                    $examStarted = $exam->start_at && $exam->start_at->lte($now);
                    $examEnded = $exam->end_at && $exam->end_at->lte($now);
                    $dutyStarted = $assignment->starts_at && $assignment->starts_at->lte($now);
                    $dutyEnded = $assignment->expires_at && $assignment->expires_at->lte($now);

                    if ($examStarted && !$examEnded && $dutyStarted && !$dutyEnded) {
                        $priority = 1;
                        $state = 'ongoing';
                    } elseif (!$examEnded && !$dutyEnded) {
                        $priority = 2;
                        $state = 'upcoming';
                    } else {
                        $priority = 3;
                        $state = 'completed';
                    }

                    $attemptStats = ExamAttempt::query()
                        ->where('exam_id', $exam->id)
                        ->selectRaw('status, COUNT(*) as aggregate')
                        ->groupBy('status')
                        ->pluck('aggregate', 'status');

                    $assignment->setAttribute('operational_priority', $priority);
                    $assignment->setAttribute('operational_state', $state);
                    $assignment->setAttribute('monitoring_available', $state === 'ongoing');
                    $assignment->setAttribute('participant_total', ExamParticipant::query()
                        ->where('exam_id', $exam->id)
                        ->count());
                    $assignment->setAttribute('participant_in_progress', (int) $attemptStats->get('IN_PROGRESS', 0));
                    $assignment->setAttribute('participant_submitted', (int) $attemptStats->get('SUBMITTED', 0));

                    return $assignment;
                })
                ->sort(function ($left, $right) {
                    $priority = $left->operational_priority <=> $right->operational_priority;
                    if ($priority !== 0) {
                        return $priority;
                    }

                    return ($left->exam->start_at?->timestamp ?? PHP_INT_MAX)
                        <=> ($right->exam->start_at?->timestamp ?? PHP_INT_MAX);
                })
                ->values();

            $dailyExams = collect();
            $allExams = $assignments->pluck('exam')->unique('id')->values();
            $inProgressAttempts = (int) $assignments->sum('participant_in_progress');
            $submittedAttempts = (int) $assignments->sum('participant_submitted');
        } else {
            $centralizedScopeCodes = ['AKHIR_SEMESTER', 'AKHIR_TAHUN_AJARAN', 'AKHIR_JENJANG'];
            $dailyExams = Exam::query()
                ->where('created_by', $user->id)
                ->where('is_school_wide', false)
                ->whereNotNull('locked_at')
                ->whereIn('status', ['PUBLISHED', 'CLOSED'])
                ->with(['assessment.assessmentScopeOption'])
                ->orderByDesc('start_at')
                ->get()
                ->filter(function (Exam $exam) use ($centralizedScopeCodes) {
                    $assessment = $exam->assessment;
                    $scopeCode = $assessment?->assessmentScopeOption?->code;
                    $scopeLabel = mb_strtolower((string) ($assessment?->assessmentScopeOption?->label ?? ''));
                    $activity = mb_strtolower((string) ($assessment?->activity_name ?? ''));
                    $title = mb_strtolower((string) $exam->title);

                    return !in_array($scopeCode, $centralizedScopeCodes, true)
                        && !str_contains($scopeLabel, 'akhir semester')
                        && !str_contains($scopeLabel, 'akhir tahun')
                        && !str_contains($scopeLabel, 'akhir jenjang')
                        && preg_match('/\b(asts|asas|asat|am|try\s*out\s*tka|try\s*out\s*am)\b/u', $activity . ' ' . $title) !== 1;
                })
                ->map(function (Exam $exam) {
                    $attemptStats = ExamAttempt::query()
                        ->where('exam_id', $exam->id)
                        ->selectRaw('status, COUNT(*) as aggregate')
                        ->groupBy('status')
                        ->pluck('aggregate', 'status');

                    $exam->setAttribute('participant_total', ExamParticipant::query()
                        ->where('exam_id', $exam->id)
                        ->count());
                    $exam->setAttribute('participant_in_progress', (int) $attemptStats->get('IN_PROGRESS', 0));
                    $exam->setAttribute('participant_submitted', (int) $attemptStats->get('SUBMITTED', 0));

                    return $exam;
                })
                ->values();

            $assignments = collect();
            $allExams = $dailyExams;
            $inProgressAttempts = (int) $dailyExams->sum('participant_in_progress');
            $submittedAttempts = (int) $dailyExams->sum('participant_submitted');
        }

        return view('livewire.proktor.proktor-dashboard', compact(
            'scopeAssigned',
            'assignments',
            'dailyExams',
            'allExams',
            'inProgressAttempts',
            'submittedAttempts'
        ))->layout('layouts.teacher');
    }
}