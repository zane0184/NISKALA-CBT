<?php

namespace App\Services\Analytics;

use App\Models\Subject;
use App\Models\Exam;
use App\Services\CurrentExamScoreQuery;
use Illuminate\Support\Facades\DB;

class SubjectAnalyticsService
{
    public function __construct(protected CurrentExamScoreQuery $currentScores) {}

    public function getSubjectAnalytics(Subject $subject, array $filters = []): array
    {
        $exams = Exam::query()
            ->where('tenant_id', $subject->tenant_id)
            ->whereHas('assessment', function ($q) use ($subject, $filters) {
                $q->where('tenant_id', $subject->tenant_id)->where('subject_id', $subject->id)
                    ->when($filters['academic_year_id'] ?? null, fn ($sq, $id) => $sq->where('academic_year_id', $id))
                    ->when($filters['semester_id'] ?? null, fn ($sq, $id) => $sq->where('semester_id', $id));
            })->get();

        $examData = $exams->map(function ($exam) {
            $stats = $this->currentScores->forExam($exam)
                ->where('exam_attempt_scores.grading_status', 'FINALIZED')
                ->whereIn('current_attempt.status', ['SUBMITTED', 'EXPIRED'])
                ->select([
                    DB::raw('AVG(exam_attempt_scores.percentage) as average_percentage'),
                    DB::raw('COUNT(*) as participant_count'),
                ])->first();
            return [
                'exam_id' => $exam->id,
                'title' => $exam->title,
                'average_percentage' => $stats->average_percentage !== null ? round((float) $stats->average_percentage, 2) : null,
                'participant_count' => (int) ($stats->participant_count ?? 0),
                'date' => $exam->published_at?->toIso8601String(),
            ];
        })->filter(fn ($row) => $row['participant_count'] > 0)->values();

        return [
            'subject_name' => $subject->name,
            'exam_count' => $examData->count(),
            'average_percentage' => round((float) $examData->avg('average_percentage'), 2),
            'exams' => $examData,
        ];
    }
}
