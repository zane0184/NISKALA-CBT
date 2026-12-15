<?php

namespace App\Services\Reporting;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class ExamResultReportService
{
    /**
     * Return one compatible attempt-shaped row for every registered participant.
     * A participant's latest non-RESET attempt is authoritative for this report.
     */
    public function getResults(Exam $exam, array $filters = []): LengthAwarePaginator
    {
        $rows = $this->buildParticipantRows($exam, $filters);
        $perPage = max(1, min(200, (int) ($filters['per_page'] ?? 25)));
        $page = LengthAwarePaginator::resolveCurrentPage();
        $total = $rows->count();

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $total,
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()]
        );
    }

    /**
     * Get all participant rows for export without pagination.
     */
    public function getAllResultsForExport(Exam $exam, array $filters = []): Collection
    {
        return $this->buildParticipantRows($exam, $filters);
    }

    protected function buildParticipantRows(Exam $exam, array $filters = []): Collection
    {
        $exam->loadMissing(['assessment.subject', 'assessment.academicYear', 'assessment.semester']);

        $participants = ExamParticipant::query()
            ->where('exam_id', $exam->id)
            ->with('user')
            ->get();

        if ($participants->isEmpty()) {
            return collect();
        }

        $attemptsByParticipant = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->whereIn('participant_id', $participants->pluck('id'))
            ->where('status', '!=', 'RESET')
            ->with('score')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('participant_id');

        $search = trim((string) ($filters['search'] ?? ''));
        $statusFilter = strtoupper(trim((string) ($filters['status'] ?? '')));
        $gradingStatus = strtoupper(trim((string) ($filters['grading_status'] ?? '')));
        $rombelId = trim((string) ($filters['rombel_id'] ?? ''));

        return $participants->map(function (ExamParticipant $participant) use (
            $exam,
            $attemptsByParticipant,
            $search,
            $statusFilter,
            $gradingStatus,
            $rombelId
        ): ?ExamAttempt {
            $name = (string) ($participant->user?->name ?? '');
            $roster = $participant->roster_snapshot ?? [];

            if ($search !== '' && mb_stripos($name, $search) === false) {
                return null;
            }

            if ($rombelId !== '' && (string) ($roster['rombel_id'] ?? '') !== $rombelId) {
                return null;
            }

            /** @var ExamAttempt|null $attempt */
            $attempt = $attemptsByParticipant->get($participant->id)?->first();

            if (!$attempt) {
                $attempt = new ExamAttempt([
                    // Stable row key for existing list consumers; status distinguishes this from a real attempt.
                    'id' => $participant->id,
                    'exam_id' => $exam->id,
                    'participant_id' => $participant->id,
                    'attempt_number' => null,
                    'status' => 'NOT_ATTEMPTED',
                    'started_at' => null,
                    'submitted_at' => null,
                ]);
                $attempt->exists = false;
                $attempt->setRelation('score', null);
            }

            $attempt->setRelation('participant', $participant);
            $attempt->setRelation('exam', $exam);
            $attempt->setAttribute('attendance_status', $participant->attendance_status);
            $attempt->setAttribute('is_makeup', $participant->eligible_until !== null);

            if ($statusFilter !== '') {
                if ($statusFilter === 'NOT_SCORED') {
                    if ($attempt->status === 'NOT_ATTEMPTED' || $attempt->score !== null) {
                        return null;
                    }
                } elseif ($attempt->status !== $statusFilter) {
                    return null;
                }
            }

            if ($gradingStatus !== '') {
                if ($gradingStatus === 'NOT_SCORED') {
                    if ($attempt->status === 'NOT_ATTEMPTED' || $attempt->score !== null) {
                        return null;
                    }
                } elseif (!$attempt->score || strtoupper((string) $attempt->score->grading_status) !== $gradingStatus) {
                    return null;
                }
            }

            return $attempt;
        })->filter()->sort(function (ExamAttempt $left, ExamAttempt $right): int {
            $leftTime = $left->created_at?->getTimestamp() ?? 0;
            $rightTime = $right->created_at?->getTimestamp() ?? 0;

            return $rightTime <=> $leftTime;
        })->values();
    }
}
