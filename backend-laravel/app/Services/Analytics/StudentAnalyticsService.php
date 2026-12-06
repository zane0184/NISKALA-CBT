<?php

namespace App\Services\Analytics;

use App\Models\User;
use App\Services\CurrentExamScoreQuery;

class StudentAnalyticsService
{
    public function __construct(protected CurrentExamScoreQuery $currentScores) {}

    public function getStudentSummary(User $student, array $filters = []): array
    {
        $query = $this->currentScores->forStudent($student)
            ->where('exam_attempt_scores.grading_status', 'FINALIZED')
            ->whereIn('current_attempt.status', ['SUBMITTED', 'EXPIRED'])
            ->whereHas('exam', fn ($q) => $q->where('show_result', true))
            ->with(['exam.assessment.subject']);

        if (array_key_exists('allowed_exam_ids', $filters)) $query->whereIn('exam_attempt_scores.exam_id', $filters['allowed_exam_ids']);
        if (!empty($filters['subject_id'])) $query->whereHas('exam.assessment', fn ($q) => $q->where('subject_id', $filters['subject_id']));
        if (!empty($filters['academic_year_id'])) $query->whereHas('exam.assessment', fn ($q) => $q->where('academic_year_id', $filters['academic_year_id']));
        if (!empty($filters['semester_id'])) $query->whereHas('exam.assessment', fn ($q) => $q->where('semester_id', $filters['semester_id']));

        $scores = $query->orderBy('exam_attempt_scores.calculated_at', 'asc')->get();
        return [
            'total_exams' => $scores->count(),
            'average_percentage' => round((float) $scores->avg('percentage'), 2),
            'highest_percentage' => round((float) $scores->max('percentage'), 2),
            'lowest_percentage' => round((float) $scores->min('percentage'), 2),
            'history' => $scores->map(fn ($score) => [
                'exam_id' => $score->exam_id,
                'exam_title' => $score->exam->title,
                'subject_name' => $score->exam->assessment->subject->name ?? '-',
                'percentage' => (float) $score->percentage,
                'raw_score' => (float) $score->raw_score,
                'max_score' => (float) $score->max_score,
                'date' => $score->calculated_at?->toIso8601String(),
            ]),
        ];
    }
}
