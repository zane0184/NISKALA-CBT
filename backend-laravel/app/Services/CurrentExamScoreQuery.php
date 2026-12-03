<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\ExamAttemptScore;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builds the single authoritative score population for an exam.
 * A score is current only when the pointer, attempt, tenant and version all agree.
 */
class CurrentExamScoreQuery
{
    public function forExam(Exam $exam): Builder
    {
        return ExamAttemptScore::query()
            ->join('exam_attempt_score_current as current_pointer', function ($join): void {
                $join->on('current_pointer.current_score_id', '=', 'exam_attempt_scores.id')
                    ->on('current_pointer.attempt_id', '=', 'exam_attempt_scores.attempt_id')
                    ->on('current_pointer.tenant_id', '=', 'exam_attempt_scores.tenant_id')
                    ->on('current_pointer.scoring_version', '=', 'exam_attempt_scores.scoring_version');
            })
            ->join('exam_attempts as current_attempt', function ($join): void {
                $join->on('current_attempt.id', '=', 'current_pointer.attempt_id')
                    ->on('current_attempt.tenant_id', '=', 'current_pointer.tenant_id')
                    ->on('current_attempt.exam_id', '=', 'exam_attempt_scores.exam_id');
            })
            ->where('exam_attempt_scores.tenant_id', $exam->tenant_id)
            ->where('exam_attempt_scores.exam_id', $exam->id)
            ->where('current_pointer.tenant_id', $exam->tenant_id)
            ->where('current_attempt.tenant_id', $exam->tenant_id)
            ->select('exam_attempt_scores.*');
    }

    public function forStudent(\App\Models\User $student): Builder
    {
        return ExamAttemptScore::query()
            ->join('exam_attempt_score_current as current_pointer', function ($join): void {
                $join->on('current_pointer.current_score_id', '=', 'exam_attempt_scores.id')
                    ->on('current_pointer.attempt_id', '=', 'exam_attempt_scores.attempt_id')
                    ->on('current_pointer.tenant_id', '=', 'exam_attempt_scores.tenant_id')
                    ->on('current_pointer.scoring_version', '=', 'exam_attempt_scores.scoring_version');
            })
            ->join('exam_attempts as current_attempt', function ($join): void {
                $join->on('current_attempt.id', '=', 'current_pointer.attempt_id')
                    ->on('current_attempt.tenant_id', '=', 'current_pointer.tenant_id')
                    ->on('current_attempt.exam_id', '=', 'exam_attempt_scores.exam_id');
            })
            ->where('exam_attempt_scores.tenant_id', $student->tenant_id)
            ->where('exam_attempt_scores.student_id', $student->id)
            ->where('current_pointer.tenant_id', $student->tenant_id)
            ->where('current_attempt.tenant_id', $student->tenant_id)
            ->select('exam_attempt_scores.*');
    }

}
