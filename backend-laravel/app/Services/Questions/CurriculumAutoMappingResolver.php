<?php

namespace App\Services\Questions;

use App\Models\MultiLearningOutcome;
use App\Models\TeacherSubjectAssignment;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantLearningOutcome;
use App\Services\TeacherPortal\TeacherCurriculumContextService;

class CurriculumAutoMappingResolver
{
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
     * Resolve only checksum-verified official CP and published local TP/ATP
     * belonging to this exact active registration and teacher assignment.
     *
     * @return array{cp_ids: array<int, string>, outcome_ids: array<int, string>}
     */
    public function resolve(TeacherSubjectAssignment $assignment, string $questionText = ''): array
    {
        $empty = ['cp_ids' => [], 'outcome_ids' => []];

        if (!$assignment->exists || !$assignment->subject_id || !$assignment->tenant_id) {
            return $empty;
        }

        // Standalone madrasah installations may have published assignment outcomes
        // before the teacher assignment is pinned to a registration/version.
        if (!$assignment->tenant_curriculum_registration_id
            || !$assignment->multi_curriculum_version_id || !$assignment->curriculum_owner_id) {
            $context = app(TeacherCurriculumContextService::class)->forAssignment($assignment);
            $subjectNodeId = data_get($context, 'subject_node.id');
            $versionId = data_get($context, 'curriculum_version_id');

            $publishedOutcomes = TenantLearningOutcome::query()
                ->where('tenant_id', (string) $assignment->tenant_id)
                ->where('teacher_subject_assignment_id', (string) $assignment->id)
                ->where('subject_id', (string) $assignment->subject_id)
                ->when($subjectNodeId, fn ($query) => $query->where('multi_curriculum_structure_id', $subjectNodeId))
                ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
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

            if ($publishedOutcomes->isEmpty()) {
                return $empty;
            }

            $firstOutcome = $publishedOutcomes->first();
            $selectedCpId = (string) $firstOutcome->parent_cp_id;
            $selectedOutcomes = $publishedOutcomes
                ->where('parent_cp_id', $selectedCpId)
                ->groupBy('outcome_type')
                ->map(fn ($rows) => $rows->first())
                ->values();

            return [
                'cp_ids' => [$selectedCpId],
                'outcome_ids' => $selectedOutcomes->pluck('id')->map(fn ($id) => (string) $id)->all(),
            ];
        }

        $registration = TenantCurriculumRegistration::query()
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->whereKey($assignment->tenant_curriculum_registration_id)
            ->where('multi_curriculum_version_id', (string) $assignment->multi_curriculum_version_id)
            ->where('curriculum_owner_id', (string) $assignment->curriculum_owner_id)
            ->where('status', 'ACTIVE')
            ->first();

        if (!$registration) {
            return $empty;
        }

        $context = app(TeacherCurriculumContextService::class)->forAssignment($assignment);
        $subjectNodeId = data_get($context, 'subject_node.id');
        if (!$subjectNodeId || (string) data_get($context, 'registration_id') !== (string) $registration->id) {
            return $empty;
        }

        $cps = MultiLearningOutcome::query()
            ->where('tenant_id', $registration->curriculum_owner_id)
            ->where('multi_curriculum_version_id', $registration->multi_curriculum_version_id)
            ->where('multi_curriculum_structure_id', $subjectNodeId)
            ->where('outcome_type', 'CP')
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->where('is_editable', false)
            ->whereHas('source', fn ($query) => $query
                ->where('verification_status', 'ARTIFACT_CHECKSUM_VERIFIED')
                ->whereNotNull('checksum_sha256'))
            ->with(['source', 'structure'])
            ->get()
            ->filter(fn (MultiLearningOutcome $cp): bool => $cp->source
                && $cp->source_checksum
                && hash_equals((string) $cp->source->checksum_sha256, (string) $cp->source_checksum))
            ->sortBy('id')
            ->values();

        if ($cps->isEmpty()) {
            // Recover the parent CP from published TP/ATP provenance when the
            // direct official CP registry query has no selectable rows.
            $publishedOutcomes = TenantLearningOutcome::query()
                ->where('tenant_id', (string) $assignment->tenant_id)
                ->where('teacher_subject_assignment_id', (string) $assignment->id)
                ->where('tenant_curriculum_registration_id', (string) $registration->id)
                ->where('multi_curriculum_version_id', (string) $registration->multi_curriculum_version_id)
                ->where('curriculum_owner_id', (string) $registration->curriculum_owner_id)
                ->where('subject_id', (string) $assignment->subject_id)
                ->where('multi_curriculum_structure_id', (string) $subjectNodeId)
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

            if ($publishedOutcomes->isEmpty()) {
                return $empty;
            }

            $firstOutcome = $publishedOutcomes->first();
            $selectedCpId = (string) $firstOutcome->parent_cp_id;
            $selectedOutcomes = $publishedOutcomes
                ->where('parent_cp_id', $selectedCpId)
                ->groupBy('outcome_type')
                ->map(fn ($rows) => $rows->first())
                ->values();

            return [
                'cp_ids' => [$selectedCpId],
                'outcome_ids' => $selectedOutcomes->pluck('id')->map(fn ($id) => (string) $id)->all(),
            ];
        }

        $outcomes = TenantLearningOutcome::query()
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->where('teacher_subject_assignment_id', (string) $assignment->id)
            ->where('tenant_curriculum_registration_id', (string) $registration->id)
            ->where('multi_curriculum_version_id', (string) $registration->multi_curriculum_version_id)
            ->where('curriculum_owner_id', (string) $registration->curriculum_owner_id)
            ->where('subject_id', (string) $assignment->subject_id)
            ->where('multi_curriculum_structure_id', (string) $subjectNodeId)
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->whereIn('parent_cp_id', $cps->pluck('id')->all())
            ->with(['parentCp.source', 'structureMappings.structure.source'])
            ->orderBy('sequence_number')
            ->orderBy('id')
            ->get()
            ->filter(fn (TenantLearningOutcome $outcome): bool => $this->hasValidFrameworkProvenance($outcome))
            ->values();

        if ($outcomes->isEmpty()) {
            return $empty;
        }

        $text = $this->normalize($questionText);
        $rankedCps = $cps->sort(function (MultiLearningOutcome $left, MultiLearningOutcome $right) use ($text): int {
            $leftScore = $this->keywordScore($text, implode(' ', [$left->code, $left->description, data_get($left->metadata, 'title', '')]));
            $rightScore = $this->keywordScore($text, implode(' ', [$right->code, $right->description, data_get($right->metadata, 'title', '')]));

            return [$rightScore, (string) $left->id] <=> [$leftScore, (string) $right->id];
        })->values();

        $selectedCp = $rankedCps->first();
        $eligibleOutcomes = $outcomes->where('parent_cp_id', $selectedCp->id)->values();

        if ($eligibleOutcomes->isEmpty()) {
            foreach ($rankedCps->skip(1) as $candidateCp) {
                $eligibleOutcomes = $outcomes->where('parent_cp_id', $candidateCp->id)->values();
                if ($eligibleOutcomes->isNotEmpty()) {
                    $selectedCp = $candidateCp;
                    break;
                }
            }
        }

        if ($eligibleOutcomes->isEmpty()) {
            return $empty;
        }

        $rankedOutcomes = $eligibleOutcomes->sort(function (TenantLearningOutcome $left, TenantLearningOutcome $right) use ($text): int {
            $leftScore = $this->keywordScore($text, implode(' ', [$left->code, $left->title, $left->description]));
            $rightScore = $this->keywordScore($text, implode(' ', [$right->code, $right->title, $right->description]));

            return [$rightScore, (int) $left->sequence_number, (string) $left->id]
                <=> [$leftScore, (int) $right->sequence_number, (string) $right->id];
        })->values();

        $selectedOutcomes = collect(['TP', 'ATP'])
            ->map(fn (string $type) => $rankedOutcomes->firstWhere('outcome_type', $type))
            ->filter()
            ->values();

        if ($selectedOutcomes->isEmpty()) {
            $selectedOutcomes = collect([$rankedOutcomes->first()]);
        }

        $frameworkRoles = $selectedOutcomes
            ->flatMap(fn (TenantLearningOutcome $outcome) => $outcome->structureMappings->pluck('mapping_role'))
            ->unique()
            ->all();

        if (count(array_intersect(['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'], $frameworkRoles)) !== 3) {
            return $empty;
        }

        return [
            'cp_ids' => [(string) $selectedCp->id],
            'outcome_ids' => $selectedOutcomes->pluck('id')->map(fn ($id) => (string) $id)->all(),
        ];
    }

    private function hasValidFrameworkProvenance(TenantLearningOutcome $outcome): bool
    {
        if ($outcome->structureMappings->isEmpty()) {
            return false;
        }

        foreach ($outcome->structureMappings as $mapping) {
            $node = $mapping->structure;
            if (!$node || !$node->is_official || $node->is_editable || !$node->source
                || !in_array($node->source->verification_status, ['METADATA_VERIFIED', 'ARTIFACT_CHECKSUM_VERIFIED'], true)) {
                return false;
            }
        }

        return true;
    }

    private function normalize(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u', ' ', $text) ?? $text));
    }

    public function keywordScore(string $question, string $candidate): int
    {
        $question = $this->normalize($question);
        if ($question === '') {
            return 0;
        }

        $candidate = $this->normalize($candidate);
        $terms = array_unique(array_filter(explode(' ', $candidate), fn (string $term): bool => mb_strlen($term) >= 3));
        $score = 0;
        foreach ($terms as $term) {
            if (mb_strpos($question, $term) !== false) {
                $score += min(mb_strlen($term), 12);
            }
        }

        return $score;
    }
}
