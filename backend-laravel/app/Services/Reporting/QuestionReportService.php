<?php

namespace App\Services\Reporting;

use App\Models\Exam;
use App\Models\ExamAttemptAnswer;
use App\Models\ExamQuestionScore;
use Illuminate\Support\Facades\DB;

class QuestionReportService
{
    /**
     * Get basic report for all questions in an exam.
     */
    public function getQuestionReport(Exam $exam): array
    {
        $snapshots = $exam->snapshots()->orderBy('sequence')->get();

        return $snapshots->map(function ($snapshot) use ($exam) {
            $latestValidAttempt = function ($query) use ($exam): void {
                $query->whereColumn('newer_attempt.participant_id', 'exam_attempts.participant_id')
                    ->whereColumn('newer_attempt.exam_id', 'exam_attempts.exam_id')
                    ->where('newer_attempt.exam_id', $exam->id)
                    ->where('newer_attempt.status', '!=', 'RESET')
                    ->where(function ($newer) {
                        $newer->whereColumn('newer_attempt.created_at', '>', 'exam_attempts.created_at')
                            ->orWhere(function ($sameTime) {
                                $sameTime->whereColumn('newer_attempt.created_at', '=', 'exam_attempts.created_at')
                                    ->whereColumn('newer_attempt.id', '>', 'exam_attempts.id');
                            });
                    });
            };

            $stats = ExamQuestionScore::query()
                ->join('exam_attempts', 'exam_attempts.id', '=', 'exam_question_scores.attempt_id')
                ->join('exam_attempt_score_current as current_pointer', function ($join): void {
                    $join->on('current_pointer.attempt_id', '=', 'exam_attempts.id')
                        ->on('current_pointer.scoring_version', '=', 'exam_question_scores.scoring_version');
                })
                ->where('exam_question_scores.exam_id', $exam->id)
                ->where('exam_question_scores.snapshot_id', $snapshot->id)
                ->where('exam_attempts.status', '!=', 'RESET')
                ->whereNotExists(function ($query) use ($latestValidAttempt) {
                    $query->selectRaw('1')->from('exam_attempts as newer_attempt');
                    $latestValidAttempt($query);
                })
                ->select([
                    DB::raw('COUNT(DISTINCT exam_attempts.participant_id) as total_responses'),
                    DB::raw('COUNT(DISTINCT CASE WHEN exam_question_scores.awarded_score > 0 THEN exam_attempts.participant_id END) as correct_count'),
                    DB::raw('AVG(exam_question_scores.awarded_score) as average_score'),
                ])
                ->first();

            $answeredCount = ExamAttemptAnswer::query()
                ->join('exam_attempts', 'exam_attempts.id', '=', 'exam_attempt_answers.exam_attempt_id')
                ->join('exam_participants', 'exam_participants.id', '=', 'exam_attempts.participant_id')
                ->where('exam_attempt_answers.exam_id', $exam->id)
                ->where('exam_attempt_answers.exam_question_snapshot_id', $snapshot->id)
                ->where('exam_attempt_answers.answer_state', 'ANSWERED')
                ->where('exam_attempts.status', '!=', 'RESET')
                ->whereNotExists(function ($query) use ($latestValidAttempt) {
                    $query->selectRaw('1')->from('exam_attempts as newer_attempt');
                    $latestValidAttempt($query);
                })
                ->distinct()
                ->count('exam_participants.user_id');

            $participantCount = $exam->participants()->count();
            $notAnsweredCount = max(0, $participantCount - $answeredCount);

            return [
                'snapshot_id' => $snapshot->id,
                'sequence' => $snapshot->sequence + 1,
                'question_type' => $snapshot->metadata['question_type'] ?? 'MC',
                'max_points' => $snapshot->points,
                'total_responses' => (int) ($stats->total_responses ?? 0),
                'answered_count' => $answeredCount,
                'not_answered_count' => $notAnsweredCount,
                'correct_count' => (int) ($stats->correct_count ?? 0),
                'average_score' => round((float) ($stats->average_score ?? 0), 2),
            ];
        })->toArray();
    }
}
