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
     * A candidate is visible only when subject, grade and phase are explicit and exact.
     * Legacy rows without either grade or phase metadata are deliberately hidden.
     */
    public function candidateMatchesAssignmentScope(
        array $metadata,
        string $candidateSubjectId,
        string $assignmentSubjectId,
        int $gradeLevel,
        string $phaseCode
    ): bool {
        $grade = strtoupper(trim((string) data_get($metadata, 'grade_level', '')));
        $grades = data_get($metadata, 'grade_levels', []);
        $grades = is_array($grades) ? array_map(
            static fn ($value): string => strtoupper(trim((string) $value)),
            $grades
        ) : [];
        if ($grade !== '') {
            $grades[] = $grade;
        }
        $phase = strtoupper((string) (data_get($metadata, 'phase_code') ?: data_get($metadata, 'phase', '')));
        $phase = preg_replace('/[^A-Z0-9]/', '', $phase) ?? '';
        $phase = preg_replace('/^FASE/', '', $phase) ?? '';
        $expectedPhase = preg_replace('/^FASE/', '', strtoupper(trim($phaseCode))) ?? '';

        return $candidateSubjectId !== ''
            && $candidateSubjectId === $assignmentSubjectId
            && $gradeLevel > 0
            && array_intersect($grades, [(string) $gradeLevel, 'MI_'.$gradeLevel]) !== []
            && $expectedPhase !== ''
            && $phase === $expectedPhase;
    }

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
        if (!data_get($context, 'registration_id')) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $versionId = (string) data_get($context, 'curriculum_version_id');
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

        // No structure mapping means no trustworthy subject/phase context.
        // Never fall back to a same-named subject or globally referenced CP.
        if (!$subjectNodeId || $phaseCode === '' || (int) ($grade?->level ?? 0) < 1) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $subjectNode = MultiCurriculumStructure::query()
            ->whereKey($subjectNodeId)
            ->where('multi_curriculum_version_id', $versionId)
            ->where('status', 'ACTIVE')
            ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
            ->first();
        if (!$subjectNode) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $gradeNumber = (int) $grade->level;
        $phaseNode = MultiCurriculumStructure::query()
            ->where('multi_curriculum_version_id', $versionId)
            ->where('node_type', 'PHASE')
            ->where('status', 'ACTIVE')
            ->whereRaw("REPLACE(REPLACE(REPLACE(UPPER(code), '_', ''), '-', ''), ' ', '') IN (?, ?)", [$phaseCode, 'FASE'.$phaseCode])
            ->first();
        $ancestorId = $subjectNode->parent_id;
        $belongsToPhase = false;
        while ($ancestorId) {
            $ancestor = MultiCurriculumStructure::query()
                ->whereKey($ancestorId)
                ->where('multi_curriculum_version_id', $versionId)
                ->where('status', 'ACTIVE')
                ->first();
            if (!$ancestor) {
                break;
            }
            if ($ancestor->node_type === 'PHASE') {
                $belongsToPhase = $phaseNode && (string) $ancestor->id === (string) $phaseNode->id;
                break;
            }
            $ancestorId = $ancestor->parent_id;
        }
        if (!$belongsToPhase) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $outcomes = TenantLearningOutcome::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subject_id', $subjectId)
            ->where('multi_curriculum_structure_id', (string) $subjectNodeId)
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->with('parentCp')
            ->orderBy('sequence_number')
            ->orderBy('id')
            ->get()
            ->filter(fn (TenantLearningOutcome $outcome): bool => $this->candidateMatchesAssignmentScope(
                (array) ($outcome->metadata ?? []),
                (string) $outcome->subject_id,
                $subjectId,
                $gradeNumber,
                $phaseCode
            ))
            ->values();

        $cps = MultiLearningOutcome::query()
            ->where('tenant_id', $tenantId)
            ->where('multi_curriculum_version_id', $versionId)
            ->where('multi_curriculum_structure_id', (string) $subjectNodeId)
            ->where('outcome_type', 'CP')
            ->where('status', 'ACTIVE')
            ->orderBy('code')
            ->get(['id', 'code', 'description', 'metadata'])
            ->filter(fn (MultiLearningOutcome $cp): bool => $this->candidateMatchesAssignmentScope(
                (array) ($cp->metadata ?? []),
                $subjectId,
                $subjectId,
                $gradeNumber,
                $phaseCode
            ))
            ->values();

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

    public function validatedOptionsForAssignment(TeacherSubjectAssignment $assignment): array
    {
        if (!$assignment->tenant_id || !$assignment->subject_id) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $tenantId = (string) $assignment->tenant_id;

        // Older/manual assignments may not have a complete curriculum snapshot.
        // Rebuild the same assignment-local context used by the Guru portal,
        // rather than treating missing snapshot fields as proof that no master
        // curriculum exists. Registration and ownership are still required.
        $context = app(TeacherCurriculumContextService::class)->forAssignment($assignment);
        if (!data_get($context, 'registration_id')
            || !data_get($context, 'curriculum_version_id')
            || !data_get($context, 'curriculum_owner_id')) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        // The validated service context is authoritative; stale assignment
        // snapshots cannot override the package guard's registration decision.
        $registrationId = (string) data_get($context, 'registration_id');
        $versionId = (string) data_get($context, 'curriculum_version_id');
        $ownerId = (string) data_get($context, 'curriculum_owner_id');
        $snapshot = $assignment->curriculum_context_snapshot ?? [];
        // Prefer the subject node resolved by the live assignment context.
        // A stale official_structure_id in an older assignment snapshot must
        // not mask a valid active subject node recovered from the local registry.
        $subjectStructureId = data_get($context, 'subject_node.id')
            ?: data_get($snapshot, 'subject.official_structure_id')
            ?: data_get($snapshot, 'subject_node.id');

        // DEFERRED snapshots can omit the assignment FK while the school still
        // has one unambiguous active registration for the captured version.
        // Always scope this lookup to the current tenant; never infer an owner
        // or registration from another school's records.
        $registrationQuery = TenantCurriculumRegistration::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'ACTIVE');

        if ($registrationId) {
            $registrationQuery->whereKey($registrationId);
        } elseif ($versionId) {
            $registrationQuery->where('multi_curriculum_version_id', $versionId)
                ->when($ownerId, fn ($query) => $query->where('curriculum_owner_id', $ownerId));
        } else {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $registrations = $registrationQuery->orderByDesc('registered_at')->get();
        $registration = $registrations->count() === 1
            ? $registrations->first()
            : ($registrationId ? $registrations->first() : null);

        if (!$registration
            || ($versionId && (string) $registration->multi_curriculum_version_id !== (string) $versionId)
            || ($ownerId && (string) $registration->curriculum_owner_id !== (string) $ownerId)) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $versionId = (string) $registration->multi_curriculum_version_id;
        $ownerId = (string) $registration->curriculum_owner_id;

        $subjectStructure = $subjectStructureId
            ? MultiCurriculumStructure::query()
                ->whereKey($subjectStructureId)
                ->where('tenant_id', $ownerId)
                ->where('multi_curriculum_version_id', $versionId)
                ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                ->where('status', 'ACTIVE')
                ->where('is_official', true)
                ->where('is_editable', false)
                ->first()
            : null;

        // A snapshot ID can be present but stale. Validate it before deciding
        // that resolution is complete, then recover only from the active
        // tenant-local subject mapping for this exact version and owner.
        if (!$subjectStructure) {
            $mappedSubjectStructureId = TenantCurriculumSubjectMapping::query()
                ->where('tenant_id', $tenantId)
                ->where('subject_id', (string) $assignment->subject_id)
                ->where('multi_curriculum_version_id', $versionId)
                ->where('status', 'ACTIVE')
                ->whereHas('curriculumStructure', fn ($query) => $query
                    ->where('tenant_id', $ownerId)
                    ->where('multi_curriculum_version_id', $versionId)
                    ->where('node_type', 'SUBJECT')
                    ->where('status', 'ACTIVE')
                    ->where('is_official', true)
                    ->where('is_editable', false))
                ->value('multi_curriculum_structure_id');

            $subjectStructure = $mappedSubjectStructureId
                ? MultiCurriculumStructure::query()
                    ->whereKey($mappedSubjectStructureId)
                    ->where('tenant_id', $ownerId)
                    ->where('multi_curriculum_version_id', $versionId)
                    ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                    ->where('status', 'ACTIVE')
                    ->where('is_official', true)
                    ->where('is_editable', false)
                    ->first()
                : null;
        }

        if (!$subjectStructure) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        $assignment->loadMissing(['subject', 'rombel.gradeLevel.phase']);
        // The live assignment relation is the operational source of grade
        // and phase. Historical snapshots are fallback data only; stale phase
        // metadata must not filter every CP/TP option out of a valid assignment.
        $gradeLevel = (int) (
            $assignment->rombel?->gradeLevel?->level
            ?: data_get($assignment->curriculum_context_snapshot, 'grade.level')
            ?: preg_replace('/\\D+/', '', (string) ($assignment->rombel?->gradeLevel?->code ?? ''))
        );
        $phaseCode = strtoupper((string) (
            $assignment->rombel?->gradeLevel?->phase?->code
            ?: data_get($context, 'phase.code')
            ?: data_get($assignment->curriculum_context_snapshot, 'phase.code')
            ?: ''
        ));
        $phaseCode = preg_replace('/[^A-Z0-9]/', '', $phaseCode) ?? '';
        $phaseCode = preg_replace('/^FASE/', '', $phaseCode) ?? '';
        $subjectId = (string) $assignment->subject_id;
        $ownerId = (string) $registration->curriculum_owner_id;
        $versionId = (string) $registration->multi_curriculum_version_id;

        // Curriculum packages may nest SUBJECT below GRADE_LEVEL rather than
        // directly below PHASE. Walk only the official, active ancestry inside
        // the registered owner/version; do not broaden the subject or phase scope.
        $phaseStructure = null;
        $ancestorId = $subjectStructure->parent_id;
        $visitedAncestors = [];
        while ($ancestorId && count($visitedAncestors) < 8) {
            $ancestorId = (string) $ancestorId;
            if (in_array($ancestorId, $visitedAncestors, true)) {
                break;
            }
            $visitedAncestors[] = $ancestorId;
            $ancestor = MultiCurriculumStructure::query()
                ->whereKey($ancestorId)
                ->where('tenant_id', $ownerId)
                ->where('multi_curriculum_version_id', $versionId)
                ->where('status', 'ACTIVE')
                ->where('is_official', true)
                ->where('is_editable', false)
                ->first();
            if (!$ancestor) {
                break;
            }
            if ($ancestor->node_type === 'PHASE') {
                $phaseStructure = $ancestor;
                break;
            }
            $ancestorId = $ancestor->parent_id;
        }

        $normalizedPhaseStructureCode = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($phaseStructure?->code ?? '')));
        if ($phaseCode === '' || !$phaseStructure
            || ($normalizedPhaseStructureCode !== $phaseCode && $normalizedPhaseStructureCode !== 'FASE'.$phaseCode)) {
            return ['cp_options' => [], 'outcome_options' => []];
        }

        // Require a real SUBJECT node in the exact registered owner/version.
        // An orphaned Fase C structure reference therefore cannot become selectable.
        $cpRows = MultiLearningOutcome::query()
            ->where('tenant_id', $ownerId)
            ->where('multi_curriculum_version_id', $versionId)
            ->where('multi_curriculum_structure_id', $subjectStructure->id)
            ->whereExists(function ($query) use ($subjectStructure, $ownerId, $versionId): void {
                $query->selectRaw('1')
                    ->from('multi_curriculum_structures as cp_subject')
                    ->whereColumn('cp_subject.id', 'multi_learning_outcomes.multi_curriculum_structure_id')
                    ->where('cp_subject.id', $subjectStructure->id)
                    ->where('cp_subject.tenant_id', $ownerId)
                    ->where('cp_subject.multi_curriculum_version_id', $versionId)
                    ->where('cp_subject.node_type', 'SUBJECT')
                    ->where('cp_subject.status', 'ACTIVE')
                    ->where('cp_subject.is_official', true)
                    ->where('cp_subject.is_editable', false);
            })
            ->where('outcome_type', 'CP')
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->where('is_editable', false)
            ->with('source')
            ->orderBy('code')
            ->get()
            ->filter(function (MultiLearningOutcome $cp): bool {
                $source = $cp->source;
                $sourceChecksum = (string) ($source?->checksum_sha256 ?? '');
                $outcomeChecksum = (string) ($cp->source_checksum ?? '');

                return $source
                    && (string) $source->tenant_id === (string) $cp->tenant_id
                    && $source->verification_status === 'ARTIFACT_CHECKSUM_VERIFIED'
                    && preg_match('/^[a-f0-9]{64}$/i', $sourceChecksum) === 1
                    && preg_match('/^[a-f0-9]{64}$/i', $outcomeChecksum) === 1
                    && hash_equals($sourceChecksum, $outcomeChecksum);
            })
            ->values();

        // CP availability is independent from TP/ATP availability. A verified
        // official CP remains selectable even when no validated outcome
        // projection exists yet for this assignment.
        $cpIds = $cpRows->pluck('id')->map('strval')->all();

        // Nullable master TP/ATP rows are source records only. The final
        // QuestionVersionCurriculumMappingService deliberately persists
        // assignment-bound outcome rows, so expose only projections linked
        // to a valid master while retaining its strict final validation.
        $masterOutcomes = TenantLearningOutcome::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', $tenantId)
            ->where('subject_id', $subjectId)
            ->where('multi_curriculum_version_id', $versionId)
            ->where('curriculum_owner_id', $ownerId)
            ->where('multi_curriculum_structure_id', $subjectStructure->id)
            ->whereNull('teacher_subject_assignment_id')
            ->whereNull('tenant_curriculum_registration_id')
            ->whereIn('parent_cp_id', $cpIds)
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->get()
            ->filter(function (TenantLearningOutcome $master) use ($gradeLevel, $phaseCode): bool {
                $metadataGrade = strtoupper((string) data_get($master->metadata, 'grade_level', ''));
                $metadataPhase = strtoupper((string) (data_get($master->metadata, 'phase_code') ?: data_get($master->metadata, 'phase', '')));
                $metadataPhase = preg_replace('/[^A-Z0-9]/', '', $metadataPhase) ?? '';
                $metadataPhase = preg_replace('/^FASE/', '', $metadataPhase) ?? '';
                $validGrades = array_filter([(string) $gradeLevel, 'MI_'.$gradeLevel]);
                $validPhases = array_filter([$phaseCode]);

                return $gradeLevel > 0
                    && in_array($metadataGrade, $validGrades, true)
                    && $phaseCode !== ''
                    && in_array($metadataPhase, $validPhases, true);
            })
            ->values();

        $masterIds = $masterOutcomes->pluck('id')->map('strval')->all();
        $assignment->loadMissing('teacherProfile');
        $assignedTeacherUserId = (string) ($assignment->teacherProfile?->user_id ?? '');
        $outcomes = TenantLearningOutcome::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', $tenantId)
            ->where('subject_id', $subjectId)
            ->where('teacher_subject_assignment_id', $assignment->id)
            ->where(fn ($query) => $query
                ->where('tenant_curriculum_registration_id', $registration->id)
                // Legacy DEFERRED assignments may have assignment-owned
                // projections before their registration FK is backfilled.
                ->orWhereNull('tenant_curriculum_registration_id'))
            ->where('multi_curriculum_version_id', $versionId)
            ->where('curriculum_owner_id', $ownerId)
            ->whereIn('parent_cp_id', $cpIds)
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->where('multi_curriculum_structure_id', $subjectStructure->id)
            ->with(['parentCp.source', 'structureMappings.structure.source'])
            ->orderBy('outcome_type')
            ->orderBy('sequence_number')
            ->orderBy('code')
            ->get()
            ->filter(function (TenantLearningOutcome $outcome) use (
                $cpIds,
                $masterIds,
                $assignedTeacherUserId,
                $registration,
                $subjectStructure
            ): bool {
                $parentCp = $outcome->parentCp;
                $masterId = (string) data_get($outcome->metadata, 'master_outcome_id', '');
                $isVerifiedMasterProjection = $masterId !== '' && in_array($masterId, $masterIds, true);
                // Teacher-authored TP/ATP are valid candidates only when the
                // exact active assignment owns them and their author is the
                // teacher assigned to that assignment. Draft, foreign-owner,
                // and unlinked records remain excluded by the query/guards.
                $isAssignedTeacherAuthored = $assignedTeacherUserId !== ''
                    && (string) $outcome->author_user_id === $assignedTeacherUserId;
                if (!$parentCp
                    || !in_array((string) $parentCp->id, $cpIds, true)
                    || (string) $parentCp->multi_curriculum_version_id !== (string) $registration->multi_curriculum_version_id
                    || (string) $parentCp->tenant_id !== (string) $registration->curriculum_owner_id
                    || (string) $outcome->multi_curriculum_structure_id !== (string) $subjectStructure->id
                    || (!$isVerifiedMasterProjection && !$isAssignedTeacherAuthored)
                    || $outcome->structureMappings->isEmpty()) {
                    return false;
                }

                $roles = $outcome->structureMappings->pluck('mapping_role')->unique()->all();
                foreach (['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'] as $requiredRole) {
                    if (!in_array($requiredRole, $roles, true)) {
                        return false;
                    }
                }

                return $outcome->structureMappings->every(function ($mapping) use ($registration): bool {
                    $node = $mapping->structure;

                    return $node
                        && (string) $node->tenant_id === (string) $registration->curriculum_owner_id
                        && (string) $node->multi_curriculum_version_id === (string) $registration->multi_curriculum_version_id
                        && $node->is_official
                        && !$node->is_editable
                        && $node->source
                        && in_array($node->source->verification_status, [
                            'METADATA_VERIFIED',
                            'ARTIFACT_CHECKSUM_VERIFIED',
                        ], true);
                });
            })
            ->values();

        // Do not derive CP choices from the currently available TP/ATP rows:
        // doing so hides every official CP for subjects whose outcomes have not
        // yet been authored or projected.
        return [
            'cp_options' => $cpRows->map(fn (MultiLearningOutcome $cp): array => [
                'id' => (string) $cp->id,
                'label' => trim((string) $cp->code . ' — ' . (string) $cp->description),
            ])->all(),
            'outcome_options' => $outcomes->map(function (TenantLearningOutcome $outcome) use ($assignedTeacherUserId): array {
                $teacherAuthored = $assignedTeacherUserId !== ''
                    && (string) $outcome->author_user_id === $assignedTeacherUserId;
                $origin = $teacherAuthored ? 'TP/ATP guru' : 'master tervalidasi';

                return [
                    'id' => (string) $outcome->id,
                    'parent_cp_id' => (string) $outcome->parent_cp_id,
                    'status' => (string) $outcome->status,
                    'origin' => $teacherAuthored ? 'TEACHER_AUTHORED' : 'VERIFIED_MASTER',
                    'label' => trim((string) $outcome->code . ' — ' . (string) ($outcome->title ?: $outcome->description)
                        . ' (' . $outcome->outcome_type . '; ' . $origin . '; ' . $outcome->status . ')'),
                ];
            })->all(),
        ];
    }

    /**
     * Return all local curriculum choices available to this exact assignment.
     *
     * The strict resolver remains the source for automatic mapping. Manual
     * dropdowns additionally expose local rows regardless of source checksum,
     * verification metadata, or publication status.
     */
    public function availableOptionsForAssignment(TeacherSubjectAssignment $assignment): array
    {
        $validated = $this->validatedOptionsForAssignment($assignment);
        $local = $this->draftOptionsForAssignment($assignment);

        return [
            'cp_options' => collect($validated['cp_options'] ?? [])
                ->concat($local['cp_draft_options'] ?? [])
                ->unique(fn (array $row): string => (string) $row['id'])
                ->sortBy('label')->values()->all(),
            'outcome_options' => collect($validated['outcome_options'] ?? [])
                ->concat($local['outcome_draft_options'] ?? [])
                ->unique(fn (array $row): string => (string) $row['id'])
                ->sortBy('label')->values()->all(),
        ];
    }

    /**
     * Local candidate options are scoped to the active assignment's tenant,
     * subject, curriculum version, subject node, and phase. CP discovery is
     * intentionally independent from the presence of TP/ATP rows.
     *
     * @return array{cp_draft_options: array<int, array{id: string, label: string, status: string}>, outcome_draft_options: array<int, array{id: string, label: string, parent_cp_id: string, status: string}>}
     */
    public function draftOptionsForAssignment(TeacherSubjectAssignment $assignment): array
    {
        $empty = ['cp_draft_options' => [], 'outcome_draft_options' => []];
        if (!$assignment->tenant_id || !$assignment->subject_id) {
            return $empty;
        }

        $context = app(TeacherCurriculumContextService::class)->forAssignment($assignment);
        $registrationId = (string) data_get($context, 'registration_id', '');
        $versionId = (string) data_get($context, 'curriculum_version_id', '');
        $ownerId = (string) data_get($context, 'curriculum_owner_id', '');
        $subjectNodeId = (string) data_get($context, 'subject_node.id', '');
        if ($registrationId === '' || $versionId === '' || $ownerId === '' || $subjectNodeId === '') {
            return $empty;
        }

        $registration = TenantCurriculumRegistration::query()
            ->whereKey($registrationId)
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->where('curriculum_owner_id', $ownerId)
            ->where('multi_curriculum_version_id', $versionId)
            ->where('status', 'ACTIVE')
            ->first();
        $subjectNode = MultiCurriculumStructure::query()
            ->whereKey($subjectNodeId)
            ->where('tenant_id', $ownerId)
            ->where('multi_curriculum_version_id', $versionId)
            ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->where('is_editable', false)
            ->first();
        if (!$registration || !$subjectNode) {
            return $empty;
        }

        $validated = $this->validatedOptionsForAssignment($assignment);
        $validatedCpIds = collect($validated['cp_options'] ?? [])->pluck('id')->map('strval')->all();
        $validatedOutcomeIds = collect($validated['outcome_options'] ?? [])->pluck('id')->map('strval')->all();

        // Do not gate local CP visibility on source_id, source checksum,
        // verification status, row status, or TP/ATP availability.
        $localCps = MultiLearningOutcome::query()
            ->where('tenant_id', $ownerId)
            ->where('multi_curriculum_version_id', $versionId)
            ->where('multi_curriculum_structure_id', $subjectNode->id)
            ->where('outcome_type', 'CP')
            ->orderBy('code')
            ->get(['id', 'code', 'description']);
        $allCpIds = $localCps->pluck('id')->map('strval')->all();

        $assignment->loadMissing(['rombel.gradeLevel.phase']);
        $gradeLevel = (int) ($assignment->rombel?->gradeLevel?->level ?? 0);
        $phaseCode = strtoupper((string) ($assignment->rombel?->gradeLevel?->phase?->code ?? data_get($context, 'phase.code', '')));
        $phaseCode = preg_replace('/[^A-Z0-9]/', '', $phaseCode) ?? '';
        $phaseCode = preg_replace('/^FASE/', '', $phaseCode) ?? '';

        // Resolve parent TP IDs in a separate, explicitly tenant-scoped query.
        // whereHas('parentTp') invokes the related model's global scopes inside
        // Laravel's aliased EXISTS subquery; the tenant scope emits invalid
        // MySQL ("table as laravel_reserved_N.tenant_id"). This avoids that
        // alias path without weakening any assignment/curriculum boundary.
        $parentTpIds = TenantLearningOutcome::withoutGlobalScopes()
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->where('subject_id', (string) $assignment->subject_id)
            ->whereIn('parent_cp_id', $allCpIds)
            ->where('outcome_type', 'TP')
            ->whereNull('deleted_at')
            ->where('status', 'PUBLISHED')
            ->where('is_current', true)
            ->where(fn ($scope) => $scope->whereNull('teacher_subject_assignment_id')
                ->orWhere('teacher_subject_assignment_id', (string) $assignment->id))
            ->where(fn ($scope) => $scope->whereNull('tenant_curriculum_registration_id')
                ->orWhere('tenant_curriculum_registration_id', $registrationId))
            ->where(fn ($scope) => $scope->whereNull('multi_curriculum_version_id')
                ->orWhere('multi_curriculum_version_id', $versionId))
            ->where(fn ($scope) => $scope->whereNull('curriculum_owner_id')
                ->orWhere('curriculum_owner_id', $ownerId))
            ->where(fn ($scope) => $scope->whereNull('multi_curriculum_structure_id')
                ->orWhere('multi_curriculum_structure_id', $subjectNode->id))
            ->get(['id', 'metadata'])
            ->filter(function (TenantLearningOutcome $parentTp) use ($gradeLevel, $phaseCode): bool {
                $metadataGrade = strtoupper((string) data_get($parentTp->metadata, 'grade_level', ''));
                $metadataPhase = strtoupper((string) (data_get($parentTp->metadata, 'phase_code')
                    ?: data_get($parentTp->metadata, 'phase', '')));
                $metadataPhase = preg_replace('/[^A-Z0-9]/', '', $metadataPhase) ?? '';
                $metadataPhase = preg_replace('/^FASE/', '', $metadataPhase) ?? '';

                return !($gradeLevel > 0 && $metadataGrade !== ''
                        && !in_array($metadataGrade, [(string) $gradeLevel, 'MI_'.$gradeLevel], true))
                    && !($phaseCode !== '' && $metadataPhase !== '' && $metadataPhase !== $phaseCode);
            })
            ->pluck('id')
            ->map('strval')
            ->all();

        // Existing TP/ATP rows remain their original records. Parent CP
        // supplies the curriculum/subject/phase boundary; nullable legacy
        // snapshots are accepted only inside this tenant and assignment.
        $localOutcomes = TenantLearningOutcome::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->where(fn ($query) => $query->where('subject_id', (string) $assignment->subject_id)
                ->orWhere(fn ($assignmentOwned) => $assignmentOwned
                    ->whereNull('subject_id')
                    ->where('teacher_subject_assignment_id', (string) $assignment->id)))
            ->where(fn ($query) => $query->whereIn('parent_cp_id', $allCpIds)
                ->orWhereIn('parent_tp_id', $parentTpIds))
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->where(fn ($query) => $query->whereNull('teacher_subject_assignment_id')
                ->orWhere('teacher_subject_assignment_id', (string) $assignment->id))
            ->where(fn ($query) => $query->whereNull('tenant_curriculum_registration_id')
                ->orWhere('tenant_curriculum_registration_id', $registrationId))
            ->where(fn ($query) => $query->whereNull('multi_curriculum_version_id')
                ->orWhere('multi_curriculum_version_id', $versionId))
            ->where(fn ($query) => $query->whereNull('curriculum_owner_id')
                ->orWhere('curriculum_owner_id', $ownerId))
            ->where(fn ($query) => $query->whereNull('multi_curriculum_structure_id')
                ->orWhere('multi_curriculum_structure_id', $subjectNode->id))
            ->orderBy('sequence_number')
            ->orderBy('code')
            ->get()
            ->filter(function (TenantLearningOutcome $outcome) use ($gradeLevel, $phaseCode): bool {
                $metadataGrade = strtoupper((string) data_get($outcome->metadata, 'grade_level', ''));
                $metadataPhase = strtoupper((string) (data_get($outcome->metadata, 'phase_code') ?: data_get($outcome->metadata, 'phase', '')));
                $metadataPhase = preg_replace('/[^A-Z0-9]/', '', $metadataPhase) ?? '';
                $metadataPhase = preg_replace('/^FASE/', '', $metadataPhase) ?? '';

                if ($gradeLevel > 0 && $metadataGrade !== ''
                    && !in_array($metadataGrade, [(string) $gradeLevel, 'MI_'.$gradeLevel], true)) {
                    return false;
                }
                if ($phaseCode !== '' && $metadataPhase !== '' && $metadataPhase !== $phaseCode) {
                    return false;
                }

                return true;
            })
            ->values();

        $assignment->loadMissing(['subject', 'rombel.gradeLevel.phase']);
        $subjectCode = strtoupper(trim((string) ($assignment->subject?->code ?? '')));
        $catalogGrade = (int) ($assignment->rombel?->gradeLevel?->level ?? 0);
        $catalogPhase = strtoupper((string) ($assignment->rombel?->gradeLevel?->phase?->code ?? data_get($context, 'phase.code', '')));
        $catalogPhase = preg_replace('/[^A-Z0-9]/', '', $catalogPhase) ?? '';
        $catalogPhase = preg_replace('/^FASE/', '', $catalogPhase) ?? '';
        $catalogOptions = [];
        $catalogPath = resource_path('curriculum/catalogs/mi-internal-tp-atp-v0.2.0.json');
        if ($subjectCode !== '' && $catalogGrade > 0 && $catalogPhase !== '' && is_file($catalogPath)) {
            $catalog = json_decode((string) file_get_contents($catalogPath), true);
            if (is_array($catalog)
                && ($catalog['catalog_id'] ?? null) === 'CBT_MI_INTERNAL_TP_ATP_CATALOG'
                && ($catalog['catalog_version'] ?? null) === '0.2.0'
                && ($catalog['database_write_performed'] ?? true) === false
                && data_get($catalog, 'content_policy.tp_atp_are_internal_drafts') === true
                && data_get($catalog, 'content_policy.official_cp_is_not_generated_from_this_catalog') === true) {
                foreach (($catalog['items'] ?? []) as $item) {
                    if (strtoupper((string) ($item['subject_code'] ?? '')) !== $subjectCode
                        || (int) ($item['grade'] ?? 0) !== $catalogGrade
                        || strtoupper((string) ($item['phase'] ?? '')) !== $catalogPhase
                        || ($item['outcome_type'] ?? null) !== 'TP'
                        || ($item['is_official'] ?? true) !== false
                        || ($item['verification_status'] ?? null) !== 'NEEDS_CURATOR_REVIEW') {
                        continue;
                    }
                    $itemId = trim((string) ($item['catalog_item_id'] ?? ''));
                    if ($itemId === '') {
                        continue;
                    }
                    $catalogOptions[] = [
                        'id' => 'catalog:'.$itemId,
                        'catalog_item_id' => $itemId,
                        'catalog_version' => (string) $catalog['catalog_version'],
                        'parent_cp_id' => null,
                        'status' => 'SYSTEM_DRAFT_INTERNAL',
                        'origin' => 'INTERNAL_CATALOG',
                        'label' => trim((string) ($item['tp_sequence'] ?? '').'. '.(string) ($item['title'] ?? '')
                            .' (Katalog internal v'.(string) $catalog['catalog_version'].'; NEEDS_CURATOR_REVIEW; CP belum dipetakan)'),
                    ];
                }
            }
        }

        return [
            'cp_draft_options' => $localCps
                ->reject(fn (MultiLearningOutcome $cp): bool => in_array((string) $cp->id, $validatedCpIds, true))
                ->map(fn (MultiLearningOutcome $cp): array => [
                    'id' => (string) $cp->id,
                    'status' => (string) ($cp->status ?? 'LOCAL'),
                    'label' => trim((string) $cp->code.' — '.(string) $cp->description),
                ])->values()->all(),
            'outcome_draft_options' => $localOutcomes
                ->reject(fn (TenantLearningOutcome $outcome): bool => in_array((string) $outcome->id, $validatedOutcomeIds, true))
                ->map(fn (TenantLearningOutcome $outcome): array => [
                    'id' => (string) $outcome->id,
                    'parent_cp_id' => (string) ($outcome->parent_cp_id ?: $outcome->parentTp?->parent_cp_id),
                    'status' => (string) ($outcome->status ?? 'LOCAL'),
                    'label' => trim((string) $outcome->code.' — '.(string) ($outcome->title ?: $outcome->description)
                        .' ('.$outcome->outcome_type.')'),
                ])->concat($catalogOptions)->values()->all(),
        ];
    }

    public function resolveValidated(TeacherSubjectAssignment $assignment, string $questionText = ''): array
    {
        $empty = ['cp_ids' => [], 'outcome_ids' => [], 'default_cp_id' => null, 'default_outcome_id' => null];
        $text = trim($questionText);
        if ($text === '') {
            return $empty;
        }

        // Only score options returned by the strict assignment/registration/
        // owner/version/official-subject validator. Never broaden this set.
        $options = $this->validatedOptionsForAssignment($assignment);
        $cp = $this->confidentMatch($text, $options['cp_options']);
        if (!$cp) {
            return $empty;
        }

        $linkedOutcomes = array_values(array_filter(
            $options['outcome_options'],
            static fn (array $row): bool => (string) ($row['parent_cp_id'] ?? '') === (string) $cp['id']
        ));
        $outcome = $this->confidentMatch($text, $linkedOutcomes);
        $cpId = (string) $cp['id'];
        $outcomeId = $outcome ? (string) $outcome['id'] : null;

        return [
            'cp_ids' => [$cpId],
            'outcome_ids' => $outcomeId ? [$outcomeId] : [],
            'default_cp_id' => $cpId,
            'default_outcome_id' => $outcomeId,
        ];
    }

    /**
     * Return a validated candidate only when the text provides a meaningful,
     * unambiguous signal. Ties and weak matches intentionally stay manual.
     *
     * @param array<int, array<string, mixed>> $candidates
     * @return array<string, mixed>|null
     */
    private function confidentMatch(string $questionText, array $candidates): ?array
    {
        if ($candidates === []) {
            return null;
        }

        // A single validated assignment-local option is deterministic: there
        // is no competing CP/TP candidate to disambiguate. Keep the score and
        // margin gate unchanged whenever multiple candidates are available.
        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $ranked = collect($candidates)
            ->map(fn (array $candidate): array => [
                'candidate' => $candidate,
                'score' => $this->keywordScore(
                    $questionText,
                    (string) ($candidate['label'] ?? '')
                ),
            ])
            ->sortByDesc('score')
            ->values();

        $best = $ranked->first();
        $runnerUpScore = (int) ($ranked->get(1)['score'] ?? 0);

        // A meaningful topic overlap and a clear lead are both required.
        if (!$best || $best['score'] < 6 || ($best['score'] - $runnerUpScore) < 3) {
            return null;
        }

        return $best['candidate'];
    }

    /** @return array{cp_ids: array<int, string>, outcome_ids: array<int, string>, default_cp_id: ?string, default_outcome_id: ?string} */
    public function resolveUnlessManuallySelected(TeacherSubjectAssignment $assignment, string $questionText, array $cpIds, array $outcomeIds): array
    {
        if ($cpIds !== [] || $outcomeIds !== []) {
            return ['cp_ids' => array_values(array_unique($cpIds)), 'outcome_ids' => array_values(array_unique($outcomeIds))];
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
            return ['cp_ids' => [], 'outcome_ids' => []];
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
        return ['cp_ids' => [$cpId], 'outcome_ids' => $outcomeId ? [$outcomeId] : [],
            'default_cp_id' => $cpId, 'default_outcome_id' => $outcomeId];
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
