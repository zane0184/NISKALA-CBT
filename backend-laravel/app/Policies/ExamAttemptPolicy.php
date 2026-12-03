<?php

namespace App\Policies;

use App\Models\ExamAttempt;
use App\Models\User;
use App\Support\Security\TeacherAccess;

class ExamAttemptPolicy
{
    public function view(User $user, ExamAttempt $attempt): bool
    {
        return $user->hasExactRole('GURU')
            && $user->hasPermission('report.view')
            && TeacherAccess::canViewExam($user, $attempt->exam);
    }

    public function viewScore(User $user, ExamAttempt $attempt): bool
    {
        if ($user->hasExactRole('GURU')) {
            return $user->hasPermission('report.view') && TeacherAccess::canViewExam($user, $attempt->exam);
        }

        if (!$user->hasExactRole('SISWA')) {
            return false;
        }

        // Student results are visible only through the authoritative current-score pointer.
        $participant = $attempt->participant;
        $exam = $attempt->exam;
        $currentScore = $attempt->resolvedCurrentScore();

        return $participant
            && $participant->user_id === $user->id
            && $exam
            && $exam->show_result
            && in_array($attempt->status, ['SUBMITTED', 'EXPIRED'], true)
            && $currentScore
            && $currentScore->attempt_id === $attempt->id
            && in_array($currentScore->grading_status, ['AUTO_SCORED', 'FINALIZED'], true);
    }

    public function score(User $user, ExamAttempt $attempt): bool
    {
        if (!$user->hasExactRole('GURU')) return false;

        $exam = $attempt->exam;
        $assessment = $exam?->assessment;
        if (!$exam || !$assessment) return false;

        return $user->hasPermission('exam.grade')
            && TeacherAccess::canManageAssessment($user, $assessment)
            && TeacherAccess::canViewExam($user, $exam);
    }

    public function grade(User $user, ExamAttempt $attempt): bool
    {
        return $this->score($user, $attempt);
    }

    public function finalize(User $user, ExamAttempt $attempt): bool
    {
        if (!$user->hasExactRole('GURU')) return false;

        $exam = $attempt->exam;
        $assessment = $exam?->assessment;
        if (!$exam || !$assessment) return false;

        return $user->hasPermission('exam.grade')
            && TeacherAccess::canManageAssessment($user, $assessment)
            && TeacherAccess::canViewExam($user, $exam);
    }

    /**
     * Reopen applies to a FINALIZED SCORE, not to the student's exam attempt.
     * It is an audited correction action for the Guru responsible for the assessment.
     */
    public function reopen(User $user, ExamAttempt $attempt): bool
    {
        if (!$user->hasExactRole('GURU')) {
            return false;
        }

        $exam = $attempt->exam;
        $assessment = $exam?->assessment;
        if (!$exam || !$assessment) return false;

        return $user->hasPermission('exam.reopen')
            && TeacherAccess::canManageAssessment($user, $assessment)
            && TeacherAccess::canViewExam($user, $exam);
    }
}
