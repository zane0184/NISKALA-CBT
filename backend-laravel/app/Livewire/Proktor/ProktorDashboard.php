<?php

namespace App\Livewire\Proktor;

use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\ExamProctorAssignment;
use Livewire\Component;

/**
 * Temporary proctor assignment view inside the existing Guru portal.
 * This component is not a separate role or permanent portal.
 */
class ProktorDashboard extends Component
{
    public function mount(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->tenant_id && $user->hasExactRole('GURU') && $user->hasPermission('exam.monitor'),
            403,
            'Menu Proktor hanya tersedia bagi Guru yang berwenang.'
        );
    }

    public function render()
    {
        $user = auth()->user();
        $tenantId = (string) $user->tenant_id;
        $now = now();

        // Keep completed assignments visible as operational history; revoked duties stay hidden.
        $assignments = ExamProctorAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('proctor_user_id', $user->id)
            ->where('status', 'ACTIVE')
            ->whereNull('revoked_at')
            ->with(['exam:id,title,status,start_at,end_at'])
            ->get()
            ->filter(fn ($assignment) => $assignment->exam)
            ->map(function ($assignment) use ($tenantId, $now) {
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
                    ->where('tenant_id', $tenantId)
                    ->where('exam_id', $exam->id)
                    ->selectRaw('status, COUNT(*) as aggregate')
                    ->groupBy('status')
                    ->pluck('aggregate', 'status');

                $assignment->setAttribute('operational_priority', $priority);
                $assignment->setAttribute('operational_state', $state);
                $assignment->setAttribute('monitoring_available', $state === 'ongoing');
                $assignment->setAttribute('participant_total', ExamParticipant::query()
                    ->where('tenant_id', $tenantId)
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

        $allExams = $assignments->pluck('exam')->unique('id')->values();
        $inProgressAttempts = (int) $assignments->sum('participant_in_progress');
        $submittedAttempts = (int) $assignments->sum('participant_submitted');

        return view('livewire.proktor.proktor-dashboard', compact(
            'assignments',
            'allExams',
            'inProgressAttempts',
            'submittedAttempts'
        ))->layout('layouts.teacher');
    }
}
