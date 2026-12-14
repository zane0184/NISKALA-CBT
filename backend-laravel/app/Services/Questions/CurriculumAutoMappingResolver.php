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
     * The dropdown and automatic mapping use this one canonical option set.
     *
     * @return array{cp_options: array<int, array{id: string, label: string}>, outcome_options: array<int, array{id: string, label: string}>}
     */
    public function optionsForAssignment(TeacherSubjectAssignment $assignment): array
    {
        if (!$assignment->exists || !$assignment->tenant_id || !$assignment->subject_id) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $assignment->loadMissing(['rombel.gradeLevel.phase', 'subject']);
        $tenantId = (string) $assignment->tenant_id;
        $registration = TenantCurriculumRegistration::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'ACTIVE')
            ->when($assignment->tenant_curriculum_registration_id, fn ($query) => $query->whereKey($assignment->tenant_curriculum_registration_id))
            ->when($assignment->multi_curriculum_version_id, fn ($query) => $query->where('multi_curriculum_version_id', (string) $assignment->multi_curriculum_version_id))
            ->orderByDesc('registered_at')
            ->first();

        $context = app(TeacherCurriculumContextService::class)->forAssignment($assignment);
        $versionId = $assignment->multi_curriculum_version_id
            ?: $registration?->multi_curriculum_version_id
            ?: data_get($context, 'curriculum_version_id');
        $ownerId = $assignment->curriculum_owner_id
            ?: $registration?->curriculum_owner_id
            ?: data_get($context, 'curriculum_owner_id');
        $subjectNodeId = data_get($context, 'subject_node.id');

        if ($registration && $versionId) {
            $phaseCode = strtoupper((string) ($assignment->rombel?->gradeLevel?->phase?->code ?? ''));
            $phaseCode = preg_replace('/[^A-Z0-9]/', '', $phaseCode) ?? '';
            $phaseCode = preg_replace('/^FASE/', '', $phaseCode) ?? $phaseCode;
            $phaseNode = $phaseCode === '' ? null : MultiCurriculumStructure::query()
                ->where('tenant_id', $ownerId)
                ->where('multi_curriculum_version_id', $versionId)
                ->where('node_type', 'PHASE')
                ->whereRaw("REPLACE(REPLACE(REPLACE(UPPER(code), '_', ''), '-', ''), ' ', '') IN (?, ?)", [$phaseCode, 'FASE'.$phaseCode])
                ->where('status', 'ACTIVE')
                ->first();

            $mapping = TenantCurriculumSubjectMapping::query()
                ->where('tenant_id', $tenantId)
                ->where('subject_id', (string) $assignment->subject_id)
                ->where('multi_curriculum_version_id', $versionId)
                ->where('status', 'ACTIVE')
                ->with('curriculumStructure')
                ->get()
                ->first(fn (TenantCurriculumSubjectMapping $row): bool => $row->curriculumStructure
                    && (!$phaseNode || (string) $row->curriculumStructure->parent_id === (string) $phaseNode->id));
            $subjectNodeId = $mapping?->multi_curriculum_structure_id ?: $subjectNodeId;
        }

        $outcomes = TenantLearningOutcome::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($assignment, $subjectNodeId): void {
                $query->where('teacher_subject_assignment_id', (string) $assignment->id);
                if ($subjectNodeId) {
                    $query->orWhere(function ($subjectScope) use ($assignment, $subjectNodeId): void {
                        $subjectScope->where('subject_id', (string) $assignment->subject_id)
                            ->where('multi_curriculum_structure_id', (string) $subjectNodeId);
                    });
                }
            })
            ->where('subject_id', (string) $assignment->subject_id)
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->with('parentCp')
            ->orderBy('sequence_number')
            ->orderBy('id')
            ->get()
            ->filter(fn (TenantLearningOutcome $outcome): bool => $outcome->parentCp
                && $outcome->parentCp->outcome_type === 'CP'
                && $outcome->parentCp->status === 'ACTIVE')
            ->values();

        $referencedCpIds = $outcomes->pluck('parent_cp_id')->filter()->map('strval')->unique()->values();
        $officialCps = ($subjectNodeId || $referencedCpIds->isNotEmpty())
            ? MultiLearningOutcome::query()
                ->when($ownerId, fn ($query) => $query->where('tenant_id', (string) $ownerId))
                ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', (string) $versionId))
                ->where('outcome_type', 'CP')
                ->where('status', 'ACTIVE')
                ->where(function ($query) use ($subjectNodeId, $referencedCpIds): void {
                    if ($subjectNodeId) {
                        $query->where('multi_curriculum_structure_id', (string) $subjectNodeId);
                    }
                    if ($referencedCpIds->isNotEmpty()) {
                        $query->orWhereIn('id', $referencedCpIds->all());
                    }
                })
                ->orderBy('code')
                ->get(['id', 'code', 'description'])
            : collect();

        // Parent CPs referenced by published TP/ATP remain selectable even when
        // their registration/version metadata was not copied onto the assignment.
        $referencedCps = $referencedCpIds->isEmpty()
            ? collect()
            : MultiLearningOutcome::query()
                ->whereIn('id', $referencedCpIds->all())
                ->where('outcome_type', 'CP')
                ->where('status', 'ACTIVE')
                ->get(['id', 'code', 'description']);

        $cps = $officialCps->concat($referencedCps)->unique('id')->sortBy('code')->values();
        return [
            'cp_options' => $cps->map(fn (MultiLearningOutcome $cp): array => [
                'id' => (string) $cp->id,
                'label' => trim((string) $cp->code.' — '.(string) $cp->description),
            ])->all(),
            'outcome_options' => $outcomes->map(fn (TenantLearningOutcome $outcome): array => [
                'id' => (string) $outcome->id,
                'label' => trim((string) $outcome->code.' — '.(string) $outcome->title.' ('.$outcome->outcome_type.')'),
            ])->all(),
        ];
    }

    /**
     * @return array{cp_ids: array<int, string>, outcome_ids: array<int, string>}
     */
    public function resolveUnlessManuallySelected(
        TeacherSubjectAssignment $assignment,
        string $questionText,
        array $cpIds,
        array $outcomeIds
    ): array {
        if ($cpIds !== [] || $outcomeIds !== []) {
            return [
                'cp_ids' => array_values(array_unique($cpIds)),
                'outcome_ids' => array_values(array_unique($outcomeIds)),
            ];
        }

        return $this->resolve($assignment, $questionText);
    }

    /**
     * Select a valid CP and its published TP/ATP from the same dropdown option set.
     *
     * @return array{cp_ids: array<int, string>, outcome_ids: array<int, string>}
     */
    public function resolve(TeacherSubjectAssignment $assignment, string $questionText = ''): array
    {
        $options = $this->optionsForAssignment($assignment);
        if ($options['cp_options'] === [] || $options['outcome_options'] === []) {
            return ['cp_ids' => [], 'outcome_ids' => []];
        }

        $cpIds = collect($options['cp_options'])->pluck('id')->all();
        $outcomes = TenantLearningOutcome::withoutGlobalScopes()
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->whereIn('id', collect($options['outcome_options'])->pluck('id')->all())
            ->whereIn('parent_cp_id', $cpIds)
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->orderBy('sequence_number')
            ->orderBy('id')
            ->get();

        if ($outcomes->isEmpty()) {
            return ['cp_ids' => [], 'outcome_ids' => []];
        }

        $text = mb_strtolower(trim($questionText));
        $selectedCpId = $outcomes->groupBy('parent_cp_id')->keys()->sortByDesc(function ($id) use ($options, $text): int {
            $cp = collect($options['cp_options'])->firstWhere('id', (string) $id);
            return $cp ? $this->keywordScore($text, $cp['label']) : 0;
        })->first();
        $selected = $outcomes->where('parent_cp_id', $selectedCpId);
        $selectedOutcomes = collect(['TP', 'ATP'])
            ->map(fn (string $type) => $selected->firstWhere('outcome_type', $type))
            ->filter()
            ->values();
        if ($selectedOutcomes->isEmpty()) {
            $selectedOutcomes = collect([$selected->first()]);
        }

        return [
            'cp_ids' => [(string) $selectedCpId],
            'outcome_ids' => $selectedOutcomes->pluck('id')->map('strval')->all(),
        ];
    }

    public function keywordScore(string $question, string $candidate): int
    {
        $question = mb_strtolower(trim($question));
        if ($question === '') {
            return 0;
        }
        $terms = array_unique(array_filter(
            explode(' ', preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($candidate)) ?? $candidate),
            fn (string $term): bool => mb_strlen($term) >= 3
        ));
        $score = 0;
        foreach ($terms as $term) {
            if (mb_strpos($question, $term) !== false) {
                $score += min(mb_strlen($term), 12);
            }
        }
        return $score;
    }
}
