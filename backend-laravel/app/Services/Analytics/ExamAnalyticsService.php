<?php

namespace App\Services\Analytics;

use App\Models\Exam;
use App\Services\CurrentExamScoreQuery;
use Illuminate\Support\Facades\DB;

class ExamAnalyticsService
{
    public function __construct(protected CurrentExamScoreQuery $currentScores) {}

    public function getSummary(Exam $exam): array
    {
        $query = $this->officialCurrentScores($exam);
        $stats = (clone $query)->select([
            DB::raw('COUNT(*) as participant_count'),
            DB::raw('AVG(exam_attempt_scores.percentage) as average_percentage'),
            DB::raw('MAX(exam_attempt_scores.percentage) as highest_percentage'),
            DB::raw('MIN(exam_attempt_scores.percentage) as lowest_percentage'),
            DB::raw('STDDEV_POP(exam_attempt_scores.percentage) as std_dev_percentage'),
            DB::raw('AVG(exam_attempt_scores.raw_score) as average_raw_score'),
            DB::raw('MAX(exam_attempt_scores.raw_score) as highest_raw_score'),
            DB::raw('MIN(exam_attempt_scores.raw_score) as lowest_raw_score'),
        ])->first();
        // Use a fresh clone of the unaggregated base query. The aggregate select above
        // must not leak into pluck(), otherwise percentage is absent from the result row.
        $percentages = (clone $query)->orderBy('exam_attempt_scores.percentage')
            ->pluck('exam_attempt_scores.percentage')->toArray();
        $median = $this->calculateMedian($percentages);

        return [
            'participant_count' => (int) ($stats->participant_count ?? 0),
            'average_percentage' => $stats->average_percentage !== null ? round((float) $stats->average_percentage, 2) : null,
            'median_percentage' => $median !== null ? round($median, 2) : null,
            'highest_percentage' => $stats->highest_percentage !== null ? round((float) $stats->highest_percentage, 2) : null,
            'lowest_percentage' => $stats->lowest_percentage !== null ? round((float) $stats->lowest_percentage, 2) : null,
            'standard_deviation_percentage' => $stats->std_dev_percentage !== null ? round((float) $stats->std_dev_percentage, 2) : null,
            'average_raw_score' => $stats->average_raw_score !== null ? round((float) $stats->average_raw_score, 2) : null,
            'highest_raw_score' => $stats->highest_raw_score !== null ? round((float) $stats->highest_raw_score, 2) : null,
            'lowest_raw_score' => $stats->lowest_raw_score !== null ? round((float) $stats->lowest_raw_score, 2) : null,
        ];
    }

    public function getDistribution(Exam $exam): array
    {
        $results = $this->officialCurrentScores($exam)->pluck('exam_attempt_scores.percentage')->toArray();
        $participantCount = count($results);
        $buckets = [];
        for ($i = 0; $i < 10; $i++) {
            $lower = $i * 10;
            $buckets[] = ['label' => $i === 9 ? '90-100' : $lower . '-' . ($lower + 9.99), 'lower' => $lower, 'upper' => $lower + 10, 'count' => 0];
        }
        foreach ($results as $value) {
            $value = (float) $value;
            $index = $value >= 100 ? 9 : (int) floor(max(0, $value) / 10);
            if (isset($buckets[$index]) && $value >= 0 && $value <= 100) $buckets[$index]['count']++;
        }
        return array_map(function ($bucket) use ($participantCount) {
            $bucket['percentage_of_participants'] = $participantCount > 0 ? round(($bucket['count'] / $participantCount) * 100, 2) : 0;
            return $bucket;
        }, $buckets);
    }

    protected function officialCurrentScores(Exam $exam)
    {
        return $this->currentScores->forExam($exam)
            ->where('exam_attempt_scores.grading_status', 'FINALIZED')
            ->whereIn('current_attempt.status', ['SUBMITTED', 'EXPIRED']);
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
