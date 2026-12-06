<?php

namespace App\Services\Analytics;

use App\Models\Exam;
use App\Models\ExamQuestionSnapshot;
use App\Services\CurrentExamScoreQuery;
use Illuminate\Support\Facades\DB;

class ItemAnalysisService
{
    public function __construct(protected CurrentExamScoreQuery $currentScores) {}

    public function getAnalysis(Exam $exam): array
    {
        $snapshots = $exam->snapshots()->orderBy('sequence')->get();
        if ($snapshots->isEmpty()) return [];

        // One row per attempt: the score must be FINALIZED and selected by its valid current pointer.
        $population = $this->currentScores->forExam($exam)
            ->where('exam_attempt_scores.grading_status', 'FINALIZED')
            ->whereIn('current_attempt.status', ['SUBMITTED', 'EXPIRED'])
            ->orderByDesc('exam_attempt_scores.percentage')
            ->orderBy('exam_attempt_scores.attempt_id')
            ->get(['exam_attempt_scores.id', 'exam_attempt_scores.attempt_id', 'exam_attempt_scores.student_id', 'exam_attempt_scores.percentage', 'exam_attempt_scores.scoring_version']);

        $n = $population->count();
        if ($n === 0) return $snapshots->map(fn ($snapshot) => $this->emptyAnalysis($snapshot, 'no_participants'))->all();

        $canCalculateDiscrimination = $n >= 20;
        $groupSize = $canCalculateDiscrimination ? max(1, (int) round($n * 0.27)) : 0;
        $topAttemptIds = $canCalculateDiscrimination ? $population->take($groupSize)->pluck('attempt_id')->all() : [];
        $bottomAttemptIds = $canCalculateDiscrimination ? $population->take(-$groupSize)->pluck('attempt_id')->all() : [];
        $attemptIds = $population->pluck('attempt_id')->all();
        $versionsByAttempt = $population->pluck('scoring_version', 'attempt_id');

        $itemScores = DB::table('exam_question_scores as question_score')
            ->join('exam_attempt_score_current as current_pointer', function ($join): void {
                $join->on('current_pointer.attempt_id', '=', 'question_score.attempt_id')
                    ->on('current_pointer.tenant_id', '=', 'question_score.tenant_id')
                    ->on('current_pointer.scoring_version', '=', 'question_score.scoring_version');
            })
            ->join('exam_attempt_scores as current_score', function ($join): void {
                $join->on('current_score.id', '=', 'current_pointer.current_score_id')
                    ->on('current_score.attempt_id', '=', 'current_pointer.attempt_id')
                    ->on('current_score.tenant_id', '=', 'current_pointer.tenant_id')
                    ->on('current_score.scoring_version', '=', 'current_pointer.scoring_version');
            })
            ->join('exam_attempts as attempt', function ($join): void {
                $join->on('attempt.id', '=', 'question_score.attempt_id')
                    ->on('attempt.tenant_id', '=', 'question_score.tenant_id')
                    ->on('attempt.exam_id', '=', 'question_score.exam_id');
            })
            ->where('question_score.tenant_id', $exam->tenant_id)
            ->where('question_score.exam_id', $exam->id)
            ->where('current_score.grading_status', 'FINALIZED')
            ->whereIn('attempt.status', ['SUBMITTED', 'EXPIRED'])
            ->whereIn('question_score.attempt_id', $attemptIds);

        $difficultyStats = (clone $itemScores)
            ->groupBy('question_score.snapshot_id')
            ->select('question_score.snapshot_id', DB::raw('SUM(question_score.awarded_score) as total_awarded'))
            ->get()->keyBy('snapshot_id');

        $topStats = collect();
        $bottomStats = collect();
        if ($canCalculateDiscrimination) {
            $topStats = (clone $itemScores)->whereIn('question_score.attempt_id', $topAttemptIds)
                ->groupBy('question_score.snapshot_id')
                ->select('question_score.snapshot_id', DB::raw('SUM(question_score.awarded_score) as total_awarded'))
                ->get()->keyBy('snapshot_id');
            $bottomStats = (clone $itemScores)->whereIn('question_score.attempt_id', $bottomAttemptIds)
                ->groupBy('question_score.snapshot_id')
                ->select('question_score.snapshot_id', DB::raw('SUM(question_score.awarded_score) as total_awarded'))
                ->get()->keyBy('snapshot_id');
        }

        // Count only ANSWERED responses from exactly the same official current-score attempt population.
        $responseCounts = DB::table('exam_attempt_answers as answer')
            ->join('exam_attempts as attempt', function ($join): void {
                $join->on('attempt.id', '=', 'answer.exam_attempt_id')
                    ->on('attempt.tenant_id', '=', 'answer.tenant_id')
                    ->on('attempt.exam_id', '=', 'answer.exam_id');
            })
            ->join('exam_attempt_score_current as current_pointer', function ($join): void {
                $join->on('current_pointer.attempt_id', '=', 'attempt.id')
                    ->on('current_pointer.tenant_id', '=', 'attempt.tenant_id');
            })
            ->join('exam_attempt_scores as current_score', function ($join): void {
                $join->on('current_score.id', '=', 'current_pointer.current_score_id')
                    ->on('current_score.attempt_id', '=', 'current_pointer.attempt_id')
                    ->on('current_score.tenant_id', '=', 'current_pointer.tenant_id')
                    ->on('current_score.scoring_version', '=', 'current_pointer.scoring_version');
            })
            ->where('answer.tenant_id', $exam->tenant_id)
            ->where('answer.exam_id', $exam->id)
            ->where('answer.answer_state', 'ANSWERED')
            ->where('current_score.grading_status', 'FINALIZED')
            ->whereIn('attempt.status', ['SUBMITTED', 'EXPIRED'])
            ->whereIn('attempt.id', $attemptIds)
            ->groupBy('answer.exam_question_snapshot_id')
            ->select('answer.exam_question_snapshot_id', DB::raw('COUNT(DISTINCT answer.exam_attempt_id) as count'))
            ->get()->keyBy('exam_question_snapshot_id');

        return $snapshots->map(function ($snapshot) use ($n, $groupSize, $canCalculateDiscrimination, $difficultyStats, $topStats, $bottomStats, $responseCounts) {
            $maxPoints = (float) $snapshot->points;
            $diffStat = $difficultyStats->get($snapshot->id);
            $difficulty = ($maxPoints > 0) ? round((float) ($diffStat->total_awarded ?? 0) / $n / $maxPoints, 3) : null;
            $discrimination = null;
            $discriminationStatus = $canCalculateDiscrimination ? 'success' : 'insufficient_sample';
            if ($canCalculateDiscrimination && $maxPoints > 0) {
                $pTop = (float) ($topStats->get($snapshot->id)->total_awarded ?? 0) / $groupSize / $maxPoints;
                $pBottom = (float) ($bottomStats->get($snapshot->id)->total_awarded ?? 0) / $groupSize / $maxPoints;
                $discrimination = round($pTop - $pBottom, 3);
            }
            return [
                'question_snapshot_id' => $snapshot->id,
                'sequence' => $snapshot->sequence + 1,
                'question_type' => $snapshot->metadata['question_type'] ?? 'MC',
                'max_points' => $maxPoints,
                'response_count' => (int) ($responseCounts->get($snapshot->id)->count ?? 0),
                'difficulty_index' => $difficulty,
                'difficulty_status' => $this->interpretDifficulty($difficulty),
                'discrimination_index' => $discrimination,
                'discrimination_status' => $discriminationStatus,
            ];
        })->all();
    }

    protected function emptyAnalysis(ExamQuestionSnapshot $snapshot, string $status): array
    {
        return [
            'question_snapshot_id' => $snapshot->id,
            'sequence' => $snapshot->sequence + 1,
            'question_type' => $snapshot->metadata['question_type'] ?? 'MC',
            'max_points' => (float) $snapshot->points,
            'response_count' => 0,
            'difficulty_index' => null,
            'difficulty_status' => null,
            'discrimination_index' => null,
            'discrimination_status' => $status,
        ];
    }

    protected function interpretDifficulty(?float $p): ?string
    {
        if ($p === null) return null;
        if ($p < 0.30) return 'Sulit';
        if ($p <= 0.70) return 'Sedang';
        return 'Mudah';
    }
}
