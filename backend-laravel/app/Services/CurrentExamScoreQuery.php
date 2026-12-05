<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\ExamAttemptScore;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builds the authoritative score population for an exam or student.
 * Only the current score pointer is considered, and RESET attempts are excluded.
 */
class CurrentExamScoreQuery
{
    public function forExam(Exam $exam): Builder
    {
        return ExamAttemptScore::query()
            ->join('exam_attempt_score_current as current_pointer', function ($join): void {
                $join->on('current_pointer.current_score_id', '=', 'exam_attempt_scores.id')
                    ->on('current_pointer.attempt_id', '=', 'exam_attempt_scores.attempt_id')
                    ->on('current_pointer.scoring_version', '=', 'exam_attempt_scores.scoring_version');
            })
            ->join('exam_attempts as current_attempt', function ($join): void {
                $join->on('current_attempt.id', '=', 'current_pointer.attempt_id')
                    ->on('current_attempt.exam_id', '=', 'exam_attempt_scores.exam_id');
            })
            ->where('exam_attempt_scores.exam_id', $exam->id)
            ->where('current_attempt.status', '!=', 'RESET')
            ->select('exam_attempt_scores.*');
    }

    public function forStudent(User $student): Builder
    {
        return ExamAttemptScore::query()
            ->join('exam_attempt_score_current as current_pointer', function ($join): void {
                $join->on('current_pointer.current_score_id', '=', 'exam_attempt_scores.id')
                    ->on('current_pointer.attempt_id', '=', 'exam_attempt_scores.attempt_id')
                    ->on('current_pointer.scoring_version', '=', 'exam_attempt_scores.scoring_version');
            })
            ->join('exam_attempts as current_attempt', function ($join): void {
                $join->on('current_attempt.id', '=', 'current_pointer.attempt_id')
                    ->on('current_attempt.exam_id', '=', 'exam_attempt_scores.exam_id');
            })
            ->where('exam_attempt_scores.student_id', $student->id)
            ->where('current_attempt.status', '!=', 'RESET')
            ->select('exam_attempt_scores.*');
    }
}
