<?php

namespace App\Services\Reporting;

use App\Models\Exam;
use App\Services\CurrentExamScoreQuery;
use Illuminate\Support\Facades\DB;

class ExamSummaryReportService
{
    public function __construct(protected CurrentExamScoreQuery $currentScores) {}

    public function getSummary(Exam $exam): array
    {
        $participantQuery = $exam->participants();
        $participantCount = (clone $participantQuery)->count();
        $attemptCount = $exam->attempts()->where('status', '!=', 'RESET')->count();
        $notAttemptedCount = (clone $participantQuery)
            ->whereDoesntHave('attempts', fn ($query) => $query->where('status', '!=', 'RESET'))
            ->count();
        $stats = $this->summaryStats($exam);

        return [
            'exam_title' => $exam->title,
            'participant_count' => $participantCount,
            'attempt_count' => $attemptCount,
            'not_attempted_count' => $notAttemptedCount,
            ...$stats,
        ];
    }

    public function getRombelSummary(Exam $exam, string $rombelId): array
    {
        $rombel = \App\Models\Rombel::withTrashed()->findOrFail($rombelId);

        // Historical reports use the immutable roster snapshot captured when participants were assigned.
        $participantQuery = $exam->participants()
            ->where('exam_participants.roster_snapshot->rombel_id', (string) $rombel->id);

        $participantIds = (clone $participantQuery)->pluck('exam_participants.id');
        $attemptCount = $exam->attempts()
            ->whereIn('participant_id', $participantIds)
            ->where('status', '!=', 'RESET')
            ->count();
        $notAttemptedCount = (clone $participantQuery)
            ->whereDoesntHave('attempts', fn ($query) => $query->where('status', '!=', 'RESET'))
            ->count();

        $stats = $this->currentScores->forExam($exam)
            ->whereIn('current_attempt.participant_id', $participantIds)
            ->select([
                DB::raw('COUNT(*) as total_scored'),
                DB::raw('SUM(CASE WHEN exam_attempt_scores.grading_status = "FINALIZED" THEN 1 ELSE 0 END) as finalized_count'),
                DB::raw('SUM(CASE WHEN exam_attempt_scores.grading_status = "MANUAL_REVIEW" THEN 1 ELSE 0 END) as pending_manual_count'),
                DB::raw('AVG(exam_attempt_scores.percentage) as average_percentage'),
                DB::raw('MAX(exam_attempt_scores.percentage) as highest_percentage'),
                DB::raw('MIN(exam_attempt_scores.percentage) as lowest_percentage'),
                DB::raw('AVG(exam_attempt_scores.raw_score) as average_score'),
                DB::raw('MAX(exam_attempt_scores.raw_score) as highest_score'),
                DB::raw('MIN(exam_attempt_scores.raw_score) as lowest_score'),
            ])->first();

        return [
            'exam_title' => $exam->title,
            'rombel_name' => $rombel->name,
            'participant_count' => $participantQuery->count(),
            'attempt_count' => $attemptCount,
            'not_attempted_count' => $notAttemptedCount,
            'legacy_participants_without_roster_snapshot' => $exam->participants()
                ->whereNull('exam_participants.roster_snapshot->rombel_id')
                ->count(),
            ...$this->formatStats($stats),
        ];
    }

    public function getSubjectSummary(string $subjectId, array $filters = []): \Illuminate\Support\Collection
    {
        $subject = \App\Models\Subject::query()->findOrFail($subjectId);
        $exams = Exam::query()
            ->whereHas('assessment', function ($q) use ($subject) {
                $q->where('subject_id', $subject->id);
            })
            ->when($filters['academic_year_id'] ?? null, fn ($q, $id) => $q->whereHas('assessment', fn ($sq) => $sq->where('academic_year_id', $id)))
            ->when($filters['semester_id'] ?? null, fn ($q, $id) => $q->whereHas('assessment', fn ($sq) => $sq->where('semester_id', $id)))
            ->get();

        return $exams->map(fn ($exam) => $this->getSummary($exam));
    }

    protected function summaryStats(Exam $exam): array
    {
        $stats = $this->currentScores->forExam($exam)->select([
            DB::raw('COUNT(*) as total_scored'),
            DB::raw('SUM(CASE WHEN exam_attempt_scores.grading_status = "FINALIZED" THEN 1 ELSE 0 END) as finalized_count'),
            DB::raw('SUM(CASE WHEN exam_attempt_scores.grading_status = "MANUAL_REVIEW" THEN 1 ELSE 0 END) as pending_manual_count'),
            DB::raw('AVG(exam_attempt_scores.percentage) as average_percentage'),
            DB::raw('MAX(exam_attempt_scores.percentage) as highest_percentage'),
            DB::raw('MIN(exam_attempt_scores.percentage) as lowest_percentage'),
            DB::raw('AVG(exam_attempt_scores.raw_score) as average_score'),
            DB::raw('MAX(exam_attempt_scores.raw_score) as highest_score'),
            DB::raw('MIN(exam_attempt_scores.raw_score) as lowest_score'),
        ])->first();

        return $this->formatStats($stats);
    }

    protected function formatStats($stats): array
    {
        return [
            'total_scored' => (int) ($stats->total_scored ?? 0),
            'finalized_count' => (int) ($stats->finalized_count ?? 0),
            'pending_manual_count' => (int) ($stats->pending_manual_count ?? 0),
            'average_percentage' => round((float) ($stats->average_percentage ?? 0), 2),
            'highest_percentage' => round((float) ($stats->highest_percentage ?? 0), 2),
            'lowest_percentage' => round((float) ($stats->lowest_percentage ?? 0), 2),
            'average_score' => round((float) ($stats->average_score ?? 0), 2),
            'highest_score' => round((float) ($stats->highest_score ?? 0), 2),
            'lowest_score' => round((float) ($stats->lowest_score ?? 0), 2),
        ];
    }
}
