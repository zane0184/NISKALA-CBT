<?php

namespace App\Services\Analytics;

use App\Models\Rombel;
use App\Models\Exam;
use App\Services\CurrentExamScoreQuery;
use Illuminate\Support\Facades\DB;

class RombelAnalyticsService
{
    public function __construct(protected CurrentExamScoreQuery $currentScores) {}

    public function getRombelExamAnalytics(Rombel $rombel, Exam $exam): array
    {
        abort_unless((string) $rombel->tenant_id === (string) $exam->tenant_id, 404);
        $query = $this->currentScores->forExam($exam)
            ->join('exam_participants as historical_participant', function ($join): void {
                $join->on('historical_participant.id', '=', 'current_attempt.participant_id')
                    ->on('historical_participant.tenant_id', '=', 'current_attempt.tenant_id');
            })
            ->where('historical_participant.roster_snapshot->rombel_id', (string) $rombel->id)
            ->where('exam_attempt_scores.grading_status', 'FINALIZED')
            ->whereIn('current_attempt.status', ['SUBMITTED', 'EXPIRED']);

        $stats = $query->select([
            DB::raw('COUNT(*) as participant_count'),
            DB::raw('AVG(exam_attempt_scores.percentage) as average_percentage'),
            DB::raw('MAX(exam_attempt_scores.percentage) as highest_percentage'),
            DB::raw('MIN(exam_attempt_scores.percentage) as lowest_percentage'),
            DB::raw('STDDEV_POP(exam_attempt_scores.percentage) as std_dev_percentage'),
        ])->first();
        $percentages = $query->clone()->orderBy('exam_attempt_scores.percentage')->pluck('exam_attempt_scores.percentage')->toArray();

        return [
            'rombel_name' => $rombel->name,
            'exam_title' => $exam->title,
            'participant_count' => (int) ($stats->participant_count ?? 0),
            'average_percentage' => $stats->average_percentage !== null ? round((float) $stats->average_percentage, 2) : null,
            'median_percentage' => $this->calculateMedian($percentages),
            'highest_percentage' => $stats->highest_percentage !== null ? round((float) $stats->highest_percentage, 2) : null,
            'lowest_percentage' => $stats->lowest_percentage !== null ? round((float) $stats->lowest_percentage, 2) : null,
            'standard_deviation_percentage' => $stats->std_dev_percentage !== null ? round((float) $stats->std_dev_percentage, 2) : null,
        ];
    }

    protected function calculateMedian(array $values): ?float
    {
        $n = count($values);
        if ($n === 0) return null;
        sort($values, SORT_NUMERIC);
        $middle = (int) floor(($n - 1) / 2);
        return $n % 2 ? (float) $values[$middle] : ((float) $values[$middle] + (float) $values[$middle + 1]) / 2;
    }
}
