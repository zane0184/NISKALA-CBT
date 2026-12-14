<?php

namespace App\Policies;

use App\Models\Exam;
use App\Models\ExamProctorAssignment;
use App\Models\User;
use App\Support\Security\TeacherAccess;

class ExamPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasExactlyOneOfRoles(['ADMIN_MADRASAH', 'GURU', 'SISWA']);
    }

    public function view(User $user, Exam $exam): bool
    {
        if ($user->hasExactRole('GURU')) {
            return TeacherAccess::canManageExam($user, $exam);
        }

        // Admin may view the exam register; operational actions remain separately authorized.
        if ($user->hasExactRole('ADMIN_MADRASAH')) {
            return $exam->locked_at !== null && in_array($exam->status, ['PUBLISHED', 'CLOSED'], true);
        }

        if ($user->hasExactRole('SISWA')) {
            $roster = app(\App\Services\TeacherPortal\ExamRosterService::class);
            $hasHistoricalAttempt = $exam->participants()
                ->where('user_id', $user->id)
                ->whereHas('attempts')
                ->exists();

            return in_array($exam->status, ['PUBLISHED', 'CLOSED'], true)
                && $exam->locked_at !== null
                && $exam->participants()
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
                    ->exists()
                && ($roster->isCurrentMember($exam, $user) || $roster->hasActiveAttempt($exam, $user) || $hasHistoricalAttempt);
        }

        return false;
    }

    public function preview(User $user, Exam $exam): bool
    {
        if (!$user->hasExactRole('GURU')) {
            return false;
        }

        $assessment = $exam->assessment;
        if (!$assessment
            || !$user->hasPermission('exam.manage')
            || (string) $assessment->created_by !== (string) $user->id) {
            return false;
        }

        return TeacherAccess::canManageAssessment($user, $assessment)
            && TeacherAccess::canManageExam($user, $exam);
    }

    public function create(User $user): bool
    {
        return $user->hasExactRole('GURU') && $user->hasPermission('exam.manage');
    }

    public function update(User $user, Exam $exam): bool
    {
        if ($exam->isLocked()) {
            return false;
        }

        return $user->hasExactRole('GURU')
            && $user->hasPermission('exam.manage')
            && $exam->assessment
            && (string) $exam->assessment->created_by === (string) $user->id
            && TeacherAccess::canManageExam($user, $exam);
    }

    public function delete(User $user, Exam $exam): bool
    {
        if ($exam->isLocked()) {
            return false;
        }

        return $user->hasExactRole('GURU')
            && $user->hasPermission('exam.manage')
            && $exam->assessment
            && (string) $exam->assessment->created_by === (string) $user->id
            && TeacherAccess::canManageExam($user, $exam);
    }

    public function manageQuestions(User $user, Exam $exam): bool
    {
        return $user->hasExactRole('GURU')
            && $user->hasPermission('question.manage')
            && $this->update($user, $exam);
    }

    public function manageParticipants(User $user, Exam $exam): bool
    {
        return $this->update($user, $exam) && $user->hasPermission('exam.assign');
    }

    public function generateToken(User $user, Exam $exam): bool
    {
        if ($exam->status !== 'PUBLISHED' || !$exam->locked_at) {
            return false;
        }

        return $user->hasExactRole('GURU')
            && $user->hasPermission('exam.token')
            && $exam->assessment
            && (string) $exam->assessment->created_by === (string) $user->id
            && TeacherAccess::canManageAssessment($user, $exam->assessment)
            && TeacherAccess::canViewExam($user, $exam);
    }

    public function lock(User $user, Exam $exam): bool
    {
        return $this->update($user, $exam);
    }

    /** Closing an exam is exclusively a Guru lifecycle operation. */
    public function close(User $user, Exam $exam): bool
    {
        if (!$exam->locked_at
            || !in_array($exam->status, ['PUBLISHED', 'CLOSED'], true)) {
            return false;
        }

        return $user->hasExactRole('GURU')
            && $user->hasPermission('exam.manage')
            && $exam->assessment
            && (string) $exam->assessment->created_by === (string) $user->id
            && TeacherAccess::canManageExam($user, $exam);
    }

    public function startAttempt(User $user, Exam $exam): bool
    {
        if (!$user->hasExactRole('SISWA')
            || !in_array($exam->status, ['PUBLISHED', 'CLOSED'], true)
            || !$exam->locked_at) {
            return false;
        }

        $now = now();
        $roster = app(\App\Services\TeacherPortal\ExamRosterService::class);
        if (!$roster->isCurrentMember($exam, $user) && !$roster->hasActiveAttempt($exam, $user)) {
            return false;
        }

        $participant = $exam->participants()
            ->where('user_id', $user->id)
            ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
            ->where(function ($query) use ($now) {
                $query->whereNull('eligible_from')->orWhere('eligible_from', '<=', $now);
            })
            ->where(function ($query) use ($now) {
                $query->whereNull('eligible_until')->orWhere('eligible_until', '>=', $now);
            })
            ->first();

        if (!$participant) {
            return false;
        }

        $hasActiveAttempt = $participant->attempts()
            ->where('status', 'IN_PROGRESS')
            ->where('expires_at', '>', $now)
            ->exists();

        // An active Attempt may be resumed after the teacher closes the exam;
        // closing prevents new Attempts, not continuation of an already valid one.
        if ($participant->status === 'STARTED') {
            return $hasActiveAttempt;
        }
        if ($hasActiveAttempt) {
            return true;
        }

        // A participant-specific makeup window is authoritative for this
        // participant only; it never mutates or extends the global exam schedule.
        $makeupWindow = $exam->status === 'PUBLISHED'
            && $participant->eligible_until !== null
            && $now->lte($participant->eligible_until);
        $attemptLimit = $participant->attempt_limit_override ?? $exam->attempt_limit;
        $attemptsUsed = $participant->attempts()
            ->where('status', '!=', 'RESET')
            ->count();

        return $exam->status === 'PUBLISHED'
            && $attemptsUsed < $attemptLimit
            && ($makeupWindow || $exam->canStartAttempt());
    }

    public function assignProctor(User $user, Exam $exam): bool
    {
        if (!$user->hasExactRole('ADMIN_MADRASAH')
            || !$user->hasPermission('exam.proctor.assign')
            || $exam->status !== 'PUBLISHED'
            || !$exam->locked_at
            || !$exam->end_at) {
            return false;
        }

        return $exam->end_at->isFuture();
    }

    public function revokeProctor(User $user, Exam $exam): bool
    {
        return $user->hasExactRole('ADMIN_MADRASAH')
            && $user->hasPermission('exam.proctor.assign');
    }

    public function monitor(User $user, Exam $exam): bool
    {
        if (!$user->hasPermission('exam.monitor')) {
            return false;
        }

        // Madrasah leadership and supervisors have read-only operational monitoring.
        if ($user->hasExactlyOneOfRoles(['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH'])) {
            return $exam->locked_at !== null && in_array($exam->status, ['PUBLISHED', 'CLOSED'], true);
        }

        if (!$user->hasExactRole('GURU')) {
            return false;
        }

        if ($exam->locked_at === null || !in_array($exam->status, ['PUBLISHED', 'CLOSED'], true)) {
            return false;
        }

        $assessment = $exam->assessment;
        if (!$assessment) {
            return false;
        }

        $scopeCode = $assessment->assessmentScopeOption?->code;
        $scopeLabel = mb_strtolower((string) ($assessment->assessmentScopeOption?->label ?? ''));
        $activity = mb_strtolower((string) ($assessment->activity_name ?? ''));
        $title = mb_strtolower((string) $exam->title);
        $isCentralizedExam = (bool) $exam->is_school_wide
            || in_array($scopeCode, ['AKHIR_SEMESTER', 'AKHIR_TAHUN_AJARAN', 'AKHIR_JENJANG'], true)
            || str_contains($scopeLabel, 'akhir semester')
            || str_contains($scopeLabel, 'akhir tahun')
            || str_contains($scopeLabel, 'akhir jenjang')
            || preg_match('/\\b(asts|asas|asat|am|try\\s*out\\s*tka|try\\s*out\\s*am)\\b/u', $activity . ' ' . $title) === 1;

        $hasActiveProctorAssignment = ExamProctorAssignment::query()
            ->activeNow()
            ->where('exam_id', $exam->id)
            ->where('proctor_user_id', $user->id)
            ->exists();

        if ($isCentralizedExam) {
            // Centralized/simultaneous sessions are monitorable by teachers only
            // when an administrator has explicitly assigned that room to them.
            return $hasActiveProctorAssignment;
        }

        // Daily/independent exams may be monitored by their creator or by
        // the teacher holding the exact active subject/rombel assignment.
        $profileIds = TeacherAccess::profileIds($user);
        $isAssessmentCreator = (string) $assessment->created_by === (string) $user->id;
        $isProfileOwner = isset($assessment->teacher_id)
            && in_array((string) $assessment->teacher_id, array_map('strval', $profileIds), true);
        $isExamCreator = (string) $exam->created_by === (string) $user->id;

        return $hasActiveProctorAssignment
            || $isExamCreator
            || $isAssessmentCreator
            || $isProfileOwner
            || TeacherAccess::canManageAssessment($user, $assessment);
    }

    public function viewExamResults(User $user, Exam $exam): bool
    {
        return app(\App\Policies\ReportPolicy::class)->viewExamResults($user, $exam);
    }

    public function publishResults(User $user, Exam $exam): bool
    {
        if (!$user->hasExactRole('GURU')) {
            return false;
        }

        return $user->hasExactRole('GURU')
            && $user->hasPermission('exam.grade')
            && $exam->assessment
            && (string) $exam->assessment->created_by === (string) $user->id
            && TeacherAccess::canManageAssessment($user, $exam->assessment)
            && TeacherAccess::canViewExam($user, $exam);
    }
    /**
     * Operational attempt controls are limited to the tenant administrator,
     * the assigned teacher, or a currently assigned temporary proctor.
     */
    public function controlAttempt(User $user, Exam $exam): bool
    {
        if (!$exam->locked_at
            || !in_array($exam->status, ['PUBLISHED', 'CLOSED'], true)) {
            return false;
        }

        // The assigned teacher's exact management scope is sufficient for
        // lifecycle controls; exam.monitor remains required for admin/proctor access.
        if ($user->hasExactRole('GURU') && TeacherAccess::canManageExam($user, $exam)) {
            return true;
        }

        if (!$user->hasPermission('exam.monitor')) {
            return false;
        }

        if ($user->hasExactRole('ADMIN_MADRASAH')) {
            return true;
        }

        if (!$user->hasExactRole('GURU')) {
            return false;
        }

        return ExamProctorAssignment::query()
            ->activeNow()
            ->where('exam_id', $exam->id)
            ->where('proctor_user_id', $user->id)
            ->exists();
    }

    /**
     * Reset and time extension are administrative recovery operations.
     * A temporary proctor may monitor and force-submit, but cannot reset
     * a student's attempt or alter its scheduled allowance.
     */
    public function resetAttempt(User $user, Exam $exam): bool
    {
        return $user->hasExactRole('ADMIN_MADRASAH')
            && $user->hasPermission('exam.attempt.recover')
            && $exam->locked_at !== null
            && in_array($exam->status, ['PUBLISHED', 'CLOSED'], true);
    }

    public function extendAttemptTime(User $user, Exam $exam): bool
    {
        return $user->hasExactRole('ADMIN_MADRASAH')
            && $user->hasPermission('exam.manage')
            && $exam->locked_at !== null;
    }

}
