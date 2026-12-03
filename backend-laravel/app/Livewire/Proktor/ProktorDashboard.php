<?php

namespace App\Livewire\Proktor;

use App\Models\ExamAttempt;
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

        $assignments = ExamProctorAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('proctor_user_id', $user->id)
            ->where('status', 'ACTIVE')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->with(['exam:id,title,status,start_at,end_at'])
            ->orderBy('starts_at')
            ->get();

        $examIds = $assignments->pluck('exam_id')->all();
        $allExams = $assignments->pluck('exam')->filter()->unique('id')->values();

        $inProgressAttempts = $examIds === [] ? 0 : ExamAttempt::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('exam_id', $examIds)
            ->where('status', 'IN_PROGRESS')
            ->count();

        $submittedAttempts = $examIds === [] ? 0 : ExamAttempt::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('exam_id', $examIds)
            ->where('status', 'SUBMITTED')
            ->count();

        return view('livewire.proktor.proktor-dashboard', compact(
            'assignments',
            'allExams',
            'inProgressAttempts',
            'submittedAttempts'
        ))->layout('layouts.teacher');
    }
}
