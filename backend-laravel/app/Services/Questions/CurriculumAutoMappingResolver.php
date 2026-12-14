<?php

namespace App\Services\Questions;

use App\Models\MultiCurriculumStructure;
use App\Models\MultiLearningOutcome;
use App\Models\TeacherSubjectAssignment;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantCurriculumSubjectMapping;
use App\Models\TenantLearningOutcome;
use App\Services\TeacherPortal\TeacherCurriculumContextService;

class CurriculumAutoMappingResolver
{
    /**
     * @return array{cp_options: array<int, array{id: string, label: string}>, outcome_options: array<int, array{id: string, label: string}>}
     */
    public function optionsForAssignment(TeacherSubjectAssignment $assignment): array
    {
        if (!$assignment->tenant_id || !$assignment->subject_id) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $assignment->loadMissing(['rombel.gradeLevel.phase', 'subject']);
        $tenantId = (string) $assignment->tenant_id;
        $subjectId = (string) $assignment->subject_id;
        $grade = $assignment->rombel?->gradeLevel;
        $phaseCode = strtoupper((string) ($grade?->phase?->code ?? ''));
        $phaseCode = preg_replace('/[^A-Z0-9]/', '', $phaseCode) ?? '';
        $phaseCode = preg_replace('/^FASE/', '', $phaseCode) ?? '';
        if ($phaseCode === '') {
            $level = (int) ($grade?->level ?? preg_replace('/\D+/', '', (string) ($grade?->code ?? $grade?->name ?? '')));
            $phaseCode = match (true) {
                $level >= 1 && $level <= 2 => 'A',
                $level >= 3 && $level <= 4 => 'B',
                $level >= 5 && $level <= 6 => 'C',
                default => '',
            };
        }

        $registration = TenantCurriculumRegistration::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'ACTIVE')
            ->when($assignment->tenant_curriculum_registration_id, fn ($query) => $query->whereKey($assignment->tenant_curriculum_registration_id))
            ->when($assignment->multi_curriculum_version_id, fn ($query) => $query->where('multi_curriculum_version_id', (string) $assignment->multi_curriculum_version_id))
            ->orderByDesc('registered_at')
            ->first();
        $context = app(TeacherCurriculumContextService::class)->forAssignment($assignment);
        $versionId = $assignment->multi_curriculum_version_id ?: $registration?->multi_curriculum_version_id ?: data_get($context, 'curriculum_version_id');
        $subjectNodeId = data_get($context, 'subject_node.id');

        if ($versionId) {
            $phaseNode = $phaseCode === '' ? null : MultiCurriculumStructure::query()
                ->where('multi_curriculum_version_id', $versionId)
                ->where('node_type', 'PHASE')
                ->whereRaw("REPLACE(REPLACE(REPLACE(UPPER(code), '_', ''), '-', ''), ' ', '') IN (?, ?)", [$phaseCode, 'FASE'.$phaseCode])
                ->where('status', 'ACTIVE')
                ->first();
            $mapping = TenantCurriculumSubjectMapping::query()
                ->where('tenant_id', $tenantId)
                ->where('subject_id', $subjectId)
                ->where('multi_curriculum_version_id', $versionId)
                ->where('status', 'ACTIVE')
                ->with('curriculumStructure')
                ->get()
                ->first(fn (TenantCurriculumSubjectMapping $row): bool => $row->curriculumStructure
                    && (!$phaseNode || (string) $row->curriculumStructure->parent_id === (string) $phaseNode->id));
            $subjectNodeId = $mapping?->multi_curriculum_structure_id ?: $subjectNodeId;
        }

        if (!$subjectNodeId) {
            $phaseNode = $phaseCode === '' ? null : MultiCurriculumStructure::query()
                ->where('node_type', 'PHASE')
                ->where('status', 'ACTIVE')
                ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
                ->whereRaw("REPLACE(REPLACE(REPLACE(UPPER(code), '_', ''), '-', ''), ' ', '') IN (?, ?)", [$phaseCode, 'FASE'.$phaseCode])
                ->first();
            $subject = $assignment->subject;
            $subjectQuery = MultiCurriculumStructure::query()
                ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                ->where('status', 'ACTIVE')
                ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
                ->where(fn ($query) => $query->where('code', (string) ($subject?->code ?? ''))
                    ->orWhere('title', (string) ($subject?->name ?? '')));
            if ($phaseNode) {
                $subjectNodeId = (clone $subjectQuery)->where('parent_id', $phaseNode->id)->value('id');
            }
            $subjectNodeId ??= $subjectQuery->value('id');
        }

        $outcomesQuery = TenantLearningOutcome::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subject_id', $subjectId)
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->with('parentCp')
            ->orderBy('sequence_number')
            ->orderBy('id');
        if ($subjectNodeId) {
            $scopedOutcomes = (clone $outcomesQuery)->where('multi_curriculum_structure_id', (string) $subjectNodeId)->get();
            $outcomes = $scopedOutcomes->isNotEmpty() ? $scopedOutcomes : $outcomesQuery->get();
        } else {
            // Subject-owned outcomes are valid even when teacher_subject_assignment_id is NULL.
            $outcomes = $outcomesQuery->get();
        }

        $referencedCpIds = $outcomes->pluck('parent_cp_id')->filter()->map('strval')->unique()->values();
        $cpQuery = MultiLearningOutcome::query()->where('outcome_type', 'CP')->where('status', 'ACTIVE');
        if ($subjectNodeId) {
            $cpQuery->where('multi_curriculum_structure_id', (string) $subjectNodeId);
        }
        $cps = $cpQuery->orderBy('code')->get(['id', 'code', 'description']);
        if ($cps->isEmpty()) {
            // Master CP is global across standalone madrasah installations.
            $cps = MultiLearningOutcome::query()
                ->where('outcome_type', 'CP')
                ->where('status', 'ACTIVE')
                ->when($referencedCpIds->isNotEmpty(), fn ($query) => $query->whereIn('id', $referencedCpIds->all()))
                ->orderBy('code')
                ->get(['id', 'code', 'description']);
        }
        if ($referencedCpIds->isNotEmpty()) {
            $referenced = MultiLearningOutcome::query()->whereIn('id', $referencedCpIds->all())
                ->where('outcome_type', 'CP')->where('status', 'ACTIVE')->get(['id', 'code', 'description']);
            $cps = $cps->concat($referenced)->unique('id')->sortBy('code')->values();
        }

        return [
            'cp_options' => $cps->map(fn (MultiLearningOutcome $cp): array => [
                'id' => (string) $cp->id, 'label' => trim((string) $cp->code.' — '.(string) $cp->description),
            ])->all(),
            'outcome_options' => $outcomes->map(fn (TenantLearningOutcome $outcome): array => [
                'id' => (string) $outcome->id,
                'label' => trim((string) $outcome->code.' — '.(string) ($outcome->title ?: $outcome->description).' ('.$outcome->outcome_type.')'),
            ])->all(),
        ];
    }

    /** @return array{cp_ids: array<int, string>, outcome_ids: array<int, string>, default_cp_id: ?string, default_outcome_id: ?string} */
    public function resolveUnlessManuallySelected(TeacherSubjectAssignment $assignment, string $questionText, array $cpIds, array $outcomeIds): array
    {
        if ($cpIds !== [] || $outcomeIds !== []) {
            $resolved = ['cp_ids' => array_values(array_unique($cpIds)), 'outcome_ids' => array_values(array_unique($outcomeIds))];
            if ($assignment->tenant_id) {
                $resolved['default_cp_id'] = $cpIds[0] ?? null;
                $resolved['default_outcome_id'] = $outcomeIds[0] ?? null;
            }
            return $resolved;
        }
        return $this->resolve($assignment, $questionText);
    }

    /** @return array{cp_ids: array<int, string>, outcome_ids: array<int, string>, default_cp_id: ?string, default_outcome_id: ?string} */
    public function resolve(TeacherSubjectAssignment $assignment, string $questionText = ''): array
    {
        $options = $this->optionsForAssignment($assignment);
        $cpOptions = collect($options['cp_options']);
        $outcomeOptions = collect($options['outcome_options']);
        if ($cpOptions->isEmpty()) {
            $empty = ['cp_ids' => [], 'outcome_ids' => []];
            if ($assignment->tenant_id) {
                $empty['default_cp_id'] = null;
                $empty['default_outcome_id'] = null;
            }
            return $empty;
        }
        $text = mb_strtolower(trim($questionText));
        $cp = $cpOptions->sortByDesc(fn (array $row): int => $this->keywordScore($text, $row['label']))->first();
        $cpId = (string) $cp['id'];
        $outcomes = TenantLearningOutcome::withoutGlobalScopes()
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->whereIn('id', $outcomeOptions->pluck('id')->all())
            ->where('status', 'PUBLISHED')->where('is_current', true)
            ->orderBy('sequence_number')->orderBy('id')->get();
        $linked = $outcomes->where('parent_cp_id', $cpId);
        $outcome = $linked->sortByDesc(fn (TenantLearningOutcome $row): int =>
            $this->keywordScore($text, (string) $row->code.' '.(string) $row->title.' '.(string) $row->description)
        )->first() ?: $outcomes->first();
        $outcomeId = $outcome ? (string) $outcome->id : null;
        $resolved = ['cp_ids' => [$cpId], 'outcome_ids' => $outcomeId ? [$outcomeId] : []];
        if ($assignment->tenant_id) {
            $resolved['default_cp_id'] = $cpId;
            $resolved['default_outcome_id'] = $outcomeId;
        }
        return $resolved;
    }

    public function keywordScore(string $question, string $candidate): int
    {
        $question = mb_strtolower(trim($question));
        if ($question === '') return 0;
        $terms = array_unique(array_filter(
            explode(' ', preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($candidate)) ?? $candidate),
            fn (string $term): bool => mb_strlen($term) >= 3
        ));
        $score = 0;
        foreach ($terms as $term) if (mb_strpos($question, $term) !== false) $score += min(mb_strlen($term), 12);
        return $score;
    }
}
