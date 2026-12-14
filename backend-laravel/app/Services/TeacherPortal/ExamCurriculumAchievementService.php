<?php

namespace App\Services\TeacherPortal;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamQuestionScore;
use App\Models\ExamQuestionSnapshot;
use App\Models\MultiLearningOutcome;
use App\Models\QuestionVersionCurriculumMapping;
use App\Models\QuestionVersionTenantOutcomeMapping;
use App\Models\TenantLearningOutcome;
use App\Services\Questions\CurriculumAutoMappingResolver;

class ExamCurriculumAchievementService
{
    public const DEFAULT_THRESHOLD = 70.0;

    /**
     * Summarize curriculum achievement from the authoritative active scoring
     * version. Historical scoring versions and unsubmitted attempts are excluded.
     */
    public function forExam(Exam $exam, ?ExamAttempt $onlyAttempt = null): array
    {
        $tenantId = (string) $exam->tenant_id;
        $snapshots = ExamQuestionSnapshot::query()
            ->where('exam_id', $exam->id)
            ->where('tenant_id', $tenantId)
            ->orderBy('sequence')
            ->get()
            ->keyBy('id');

        $attempts = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->where('tenant_id', $tenantId)
            ->where('status', 'SUBMITTED')
            ->when($onlyAttempt, fn ($query) => $query->whereKey($onlyAttempt->id))
            ->with('participant')
            ->get();

        $attemptIds = $attempts->modelKeys();
        $pointers = $attemptIds === []
            ? collect()
            : ExamAttemptScoreCurrent::query()
                ->whereIn('attempt_id', $attemptIds)
                ->where('tenant_id', $tenantId)
                ->get()
                ->keyBy('attempt_id');

        $scoreRowsByAttemptAndVersion = $attemptIds === []
            ? collect()
            : ExamQuestionScore::query()
                ->whereIn('attempt_id', $attemptIds)
                ->where('exam_id', $exam->id)
                ->where('tenant_id', $tenantId)
                ->whereIn('scoring_status', ['AUTO_SCORED', 'GRADED'])
                ->with('snapshot')
                ->get()
                ->groupBy(fn (ExamQuestionScore $row) => $row->attempt_id.'|'.$row->scoring_version);

        $activeScores = [];
        foreach ($attempts as $attempt) {
            $pointer = $pointers->get($attempt->id);
            if (!$pointer) {
                continue;
            }

            $scoreRows = $scoreRowsByAttemptAndVersion->get(
                $attempt->id.'|'.$pointer->scoring_version,
                collect()
            );

            // An attempt is reportable only when its active-version score rows
            // cover every exam snapshot exactly once.
            if ($scoreRows->count() !== $snapshots->count()
                || $scoreRows->pluck('snapshot_id')->unique()->count() !== $snapshots->count()
                || $scoreRows->contains(fn (ExamQuestionScore $row) => !$row->snapshot
                    || !isset($snapshots[$row->snapshot_id]))) {
                continue;
            }

            $activeScores[$attempt->id] = [
                'attempt' => $attempt,
                'rows' => $scoreRows->keyBy('snapshot_id'),
            ];
        }

        $questionVersionIds = $snapshots->pluck('source_question_version_id')->filter()->unique();

        $cpMappings = QuestionVersionCurriculumMapping::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('question_version_id', $questionVersionIds)
            ->where('mapping_role', 'CP')
            ->get()
            ->groupBy('question_version_id');

        $outcomeMappings = QuestionVersionTenantOutcomeMapping::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('question_version_id', $snapshots->pluck('source_question_version_id')->filter()->unique())
            ->whereIn('mapping_role', ['TP', 'ATP'])
            ->get()
            ->groupBy('question_version_id');

        $cpIds = $cpMappings->flatten()->pluck('multi_learning_outcome_id')->unique();
        $cpOutcomes = MultiLearningOutcome::query()->whereIn('id', $cpIds)->get()->keyBy('id');
        $tenantOutcomeIds = $outcomeMappings->flatten()->pluck('tenant_learning_outcome_id')->unique();
        $tenantOutcomes = TenantLearningOutcome::query()->where('tenant_id', $tenantId)->whereIn('id', $tenantOutcomeIds)->get()->keyBy('id');

        // Legacy assessments may predate explicit question-version mappings. Keep
        // fallback resolution read-only: it is used for this report only and never
        // writes curriculum mapping rows back to the question version.
        $assignment = $exam->assessment?->teacherSubjectAssignment;
        $autoMapper = $assignment && (string) $assignment->tenant_id === $tenantId
            ? app(CurriculumAutoMappingResolver::class)
            : null;

        $groups = ['CP' => [], 'TP' => [], 'ATP' => []];
        $unmapped = ['question_count' => 0, 'total_max_score' => 0.0, 'total_awarded_score' => 0.0];

        foreach ($snapshots as $snapshot) {
            $versionId = (string) $snapshot->source_question_version_id;
            $cpRows = $cpMappings->get($versionId, collect());
            $outcomeRows = $outcomeMappings->get($versionId, collect());
            $resolvedCpOutcomes = collect();
            $resolvedTenantOutcomes = collect();

            if ($cpRows->isEmpty() && $outcomeRows->isEmpty() && $autoMapper) {
                $resolution = $autoMapper->resolve($assignment, (string) $snapshot->snapshot_stem);
                if ($resolution['cp_ids'] !== []) {
                    $resolvedCpOutcomes = MultiLearningOutcome::query()
                        ->whereIn('id', $resolution['cp_ids'])
                        ->where('outcome_type', 'CP')
                        ->where('status', 'ACTIVE')
                        ->get()
                        ->keyBy('id');
                }
                if ($resolution['outcome_ids'] !== []) {
                    $resolvedTenantOutcomes = TenantLearningOutcome::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $resolution['outcome_ids'])
                        ->whereIn('outcome_type', ['TP', 'ATP'])
                        ->where('status', 'PUBLISHED')
                        ->where('is_current', true)
                        ->get()
                        ->keyBy('id');
                }
            }

            $hasMapping = $cpRows->isNotEmpty()
                || $outcomeRows->isNotEmpty()
                || $resolvedCpOutcomes->isNotEmpty()
                || $resolvedTenantOutcomes->isNotEmpty();

            if (!$hasMapping) {
                $unmapped['question_count']++;
            }

            foreach ($activeScores as $attemptId => $data) {
                /** @var ExamQuestionScore|null $row */
                $row = $data['rows']->get($snapshot->id);
                if (!$row) {
                    continue;
                }

                if (!$hasMapping) {
                    $unmapped['total_max_score'] += (float) $row->max_score;
                    $unmapped['total_awarded_score'] += (float) $row->awarded_score;
                }

                foreach ($cpRows as $mapping) {
                    $outcome = $cpOutcomes->get($mapping->multi_learning_outcome_id);
                    if ($outcome instanceof MultiLearningOutcome) {
                        $this->accumulate($groups['CP'], $outcome, $snapshot, $row, $attemptId);
                    }
                }
                foreach ($resolvedCpOutcomes as $outcome) {
                    $this->accumulate($groups['CP'], $outcome, $snapshot, $row, $attemptId);
                }

                foreach ($outcomeRows as $mapping) {
                    $outcome = $tenantOutcomes->get($mapping->tenant_learning_outcome_id);
                    if (!$outcome instanceof TenantLearningOutcome) {
                        continue;
                    }

                    $type = strtoupper((string) $mapping->mapping_role);
                    if (isset($groups[$type])) {
                        $this->accumulate($groups[$type], $outcome, $snapshot, $row, $attemptId);
                    }
                }
                foreach ($resolvedTenantOutcomes as $outcome) {
                    $type = strtoupper((string) $outcome->outcome_type);
                    if (isset($groups[$type])) {
                        $this->accumulate($groups[$type], $outcome, $snapshot, $row, $attemptId);
                    }
                }
            }
        }

        return [
            'threshold' => self::DEFAULT_THRESHOLD,
            'graded_student_count' => count($activeScores),
            'sections' => [
                'CP' => $this->finalize($groups['CP']),
                'TP' => $this->finalize($groups['TP']),
                'ATP' => $this->finalize($groups['ATP']),
            ],
            'unmapped' => [
                'question_count' => $unmapped['question_count'],
                'total_max_score' => round($unmapped['total_max_score'], 2),
                'total_awarded_score' => round($unmapped['total_awarded_score'], 2),
                'achievement_percentage' => $unmapped['total_max_score'] > 0
                    ? round($unmapped['total_awarded_score'] / $unmapped['total_max_score'] * 100, 2)
                    : null,
            ],
        ];
    }

    private function accumulate(
        array &$groups,
        MultiLearningOutcome|TenantLearningOutcome $outcome,
        ExamQuestionSnapshot $snapshot,
        ExamQuestionScore $row,
        string $attemptId
    ): void {
        $id = (string) $outcome->id;
        $groups[$id] ??= [
            'id' => $id,
            'code' => (string) ($outcome->code ?? ''),
            'description' => (string) ($outcome->description ?? $outcome->title ?? ''),
            'question_ids' => [],
            'students' => [],
            'total_awarded_score' => 0.0,
            'total_max_score' => 0.0,
        ];

        $groups[$id]['question_ids'][$snapshot->id] = true;
        $groups[$id]['students'][$attemptId]['awarded'] =
            ($groups[$id]['students'][$attemptId]['awarded'] ?? 0.0) + (float) $row->awarded_score;
        $groups[$id]['students'][$attemptId]['maximum'] =
            ($groups[$id]['students'][$attemptId]['maximum'] ?? 0.0) + (float) $row->max_score;
        $groups[$id]['total_awarded_score'] += (float) $row->awarded_score;
        $groups[$id]['total_max_score'] += (float) $row->max_score;
    }

    private function finalize(array $groups): array
    {
        return collect($groups)->map(function (array $group): array {
            $studentCount = count($group['students']);
            $percentage = $group['total_max_score'] > 0
                ? $group['total_awarded_score'] / $group['total_max_score'] * 100
                : 0.0;
            $passed = collect($group['students'])->filter(function (array $student): bool {
                return $student['maximum'] > 0
                    && ($student['awarded'] / $student['maximum'] * 100) >= self::DEFAULT_THRESHOLD;
            })->count();

            return [
                'id' => $group['id'],
                'code' => $group['code'],
                'description' => $group['description'],
                'question_count' => count($group['question_ids']),
                'student_count' => $studentCount,
                'passed_student_count' => $passed,
                'average_achievement' => round($percentage, 2),
                'status' => $percentage >= self::DEFAULT_THRESHOLD ? 'Tercapai' : 'Perlu Penguatan',
                'total_awarded_score' => round($group['total_awarded_score'], 2),
                'total_max_score' => round($group['total_max_score'], 2),
            ];
        })->values()->all();
    }
}
