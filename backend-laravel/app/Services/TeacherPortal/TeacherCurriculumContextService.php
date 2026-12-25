<?php

namespace App\Services\TeacherPortal;

use App\Models\MultiCurriculumStructure;
use App\Models\MultiLearningOutcome;
use App\Models\TeacherSubjectAssignment;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantCurriculumSubjectMapping;
use App\Models\TenantLearningOutcome;
use App\Services\Curriculum\IntegratedCurriculumPackageGuard;
use Illuminate\Support\Collection;

class TeacherCurriculumContextService
{
    private function sourceMetadataVerified($source): bool
    {
        return $source
            && in_array($source->verification_status, ['METADATA_VERIFIED', 'ARTIFACT_CHECKSUM_VERIFIED'], true);
    }

    public function normalizeOfficialCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code))) ?? '';
    }

    public function statusLabel(string $status): string
    {
        return match ($status) {
            'READY' => 'Kurikulum Terpetakan',
            'READY_LOCAL_MULOK' => 'Kurikulum Mulok Terpetakan',
            'CP_REGISTRY_PENDING' => 'Menunggu Pemetaan Kurikulum',
            'NOT_REGISTERED' => 'Kurikulum Belum Terdaftar',
            'CURRICULUM_OPTIONAL' => 'Pemetaan Kurikulum Belum Diperlukan',
            default => 'Status Kurikulum Perlu Ditinjau',
        };
    }

    private function supportsCurriculumRegistry(TenantCurriculumRegistration $registration): bool
    {
        $registration->loadMissing(['version.curriculum', 'version.source', 'owner']);
        $version = $registration->version;
        $source = $version?->source;

        return $registration->status === 'ACTIVE'
            && $registration->owner
            && (string) $registration->owner->id === (string) $registration->curriculum_owner_id
            && $version
            && (string) $version->tenant_id === (string) $registration->curriculum_owner_id
            && $version->status === 'ACTIVE'
            && $version->is_official
            && !$version->is_editable
            && strtoupper((string) $version->curriculum?->code) === 'KURIKULUM_MERDEKA'
            && $source
            && (string) $source->tenant_id === (string) $registration->curriculum_owner_id
            && in_array($source->verification_status, ['METADATA_VERIFIED', 'ARTIFACT_CHECKSUM_VERIFIED'], true);
    }

    private function outcomeArtifactVerified(MultiLearningOutcome $outcome): bool
    {
        $source = $outcome->source;

        return $source
            && $source->verification_status === 'ARTIFACT_CHECKSUM_VERIFIED'
            && $source->checksum_sha256
            && $outcome->source_checksum
            && hash_equals((string) $source->checksum_sha256, (string) $outcome->source_checksum);
    }

    private function nodePayload(MultiCurriculumStructure $node): array
    {
        return [
            'id' => $node->id,
            'code' => $node->code,
            'title' => $node->title,
            'node_type' => $node->node_type,
            'source_id' => $node->source_id,
            'source_document' => $node->source?->document_number,
            'source_title' => $node->source?->title,
            'verification_status' => $node->source?->verification_status ?? $node->verification_status,
            'is_official' => (bool) $node->is_official,
            'is_editable' => (bool) $node->is_editable,
            'metadata' => $node->metadata ?? [],
        ];
    }

    public function forTenant(string $tenantId): array
    {
        $registrations = app(IntegratedCurriculumPackageGuard::class)
            ->activeIntegratedRegistrations($tenantId)
            ->sortByDesc('registered_at')
            ->values();

        $versionIds = $registrations->pluck('multi_curriculum_version_id')->unique()->values();
        $structures = collect();
        $officialOutcomes = collect();

        if ($versionIds->isNotEmpty()) {
            $ownersByVersion = $registrations->keyBy('multi_curriculum_version_id');

            foreach ($ownersByVersion as $versionId => $registration) {
                $structures = $structures->merge(
                    MultiCurriculumStructure::query()
                        ->where('tenant_id', $registration->curriculum_owner_id)
                        ->where('multi_curriculum_version_id', $versionId)
                        ->where('status', 'ACTIVE')
                        ->where('is_official', true)
                        ->with('source')
                        ->orderBy('sort_order')
                        ->get()
                );

                $officialOutcomes = $officialOutcomes->merge(
                    MultiLearningOutcome::query()
                        ->where('tenant_id', $registration->curriculum_owner_id)
                        ->where('multi_curriculum_version_id', $versionId)
                        ->where('outcome_type', 'CP')
                        ->where('status', 'ACTIVE')
                        ->where('is_official', true)
                        ->with(['source', 'structure'])
                        ->orderBy('code')
                        ->get()
                );
            }
        }

        $byType = $structures->groupBy('node_type');
        $pancaCinta = $byType->get('PANCA_CINTA', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $pmPrinciples = $byType->get('PM_PRINCIPLE', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $pmOlah = $byType->get('PM_OLAH', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $pmFramework = $byType->get('PM_FRAMEWORK', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $graduateDimensions = $byType->get('DIMENSI_PROFIL_LULUSAN', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $phases = $byType->get('PHASE', collect())->values();
        $grades = $byType->get('GRADE_LEVEL', collect())->values();
        $subjects = $byType->get('SUBJECT', collect())->values();
        $elements = $byType->get('ELEMENT', collect())->values();

        $verifiedCp = $officialOutcomes->filter(fn (MultiLearningOutcome $outcome) => $this->outcomeArtifactVerified($outcome))->values();

        return [
            'status' => $registrations->isEmpty()
                ? 'NOT_REGISTERED'
                : ($verifiedCp->isEmpty() ? 'CP_REGISTRY_PENDING' : 'READY'),
            'status_label' => $this->statusLabel($registrations->isEmpty()
                ? 'NOT_REGISTERED'
                : ($verifiedCp->isEmpty() ? 'CP_REGISTRY_PENDING' : 'READY')),
            'has_registered_reference' => $registrations->isNotEmpty(),
            'versions' => $registrations->map(fn ($registration) => [
                'registration_id' => $registration->id,
                'version_id' => $registration->multi_curriculum_version_id,
                'version_code' => $registration->version?->version_code,
                'title' => $registration->version?->title,
                'effective_year' => $registration->version?->effective_year,
                'curriculum_owner_id' => $registration->curriculum_owner_id,
                'source_document' => $registration->version?->source?->document_number,
                'source_title' => $registration->version?->source?->title,
                'source_verification_status' => $registration->version?->source?->verification_status,
                'verification_status' => $registration->version?->verification_status,
            ])->all(),
            'counts' => [
                'registered_versions' => $registrations->count(),
                'phase' => $phases->count(),
                'grade_level' => $grades->count(),
                'subject' => $subjects->count(),
                'element' => $elements->count(),
                'cp' => $officialOutcomes->count(),
                'cp_artifact_verified' => $verifiedCp->count(),
                'panca_cinta' => $pancaCinta->count(),
                'pm_principle' => $pmPrinciples->count(),
                'pm_olah' => $pmOlah->count(),
                'pm_framework' => $pmFramework->count(),
                'graduate_dimension' => $graduateDimensions->count(),
            ],
            'official_cp_verified' => $verifiedCp->isNotEmpty(),
            'panca_cinta_available' => $pancaCinta->count() === 5,
            'deep_learning_available' => $pmPrinciples->count() === 4 && $pmOlah->count() === 4 && $pmFramework->count() === 4,
            'graduate_dimensions_available' => $graduateDimensions->count() === 8,
            'panca_cinta' => $pancaCinta->map(fn ($node) => $this->nodePayload($node))->all(),
            'deep_learning_principles' => $pmPrinciples->map(fn ($node) => $this->nodePayload($node))->all(),
            'deep_learning_olah' => $pmOlah->map(fn ($node) => $this->nodePayload($node))->all(),
            'deep_learning_framework' => $pmFramework->map(fn ($node) => $this->nodePayload($node))->all(),
            'graduate_dimensions' => $graduateDimensions->map(fn ($node) => $this->nodePayload($node))->all(),
            'phases' => $phases->map(fn ($node) => $this->nodePayload($node))->all(),
            'grade_levels' => $grades->map(fn ($node) => $this->nodePayload($node))->all(),
            'subjects' => $subjects->map(fn ($node) => $this->nodePayload($node))->all(),
            'elements' => $elements->map(fn ($node) => $this->nodePayload($node))->all(),
            'sources' => $structures->pluck('source')->filter()->unique('id')->map(fn ($source) => [
                'id' => $source->id,
                'document_number' => $source->document_number,
                'title' => $source->title,
                'verification_status' => $source->verification_status,
                'source_uri' => $source->source_uri,
            ])->values()->all(),
            'notice' => $registrations->isEmpty()
                ? 'Admin belum mendaftarkan versi kurikulum resmi pada instalasi ini.'
                : ($verifiedCp->isEmpty()
                    ? 'Struktur kurikulum telah tersedia, tetapi CP resmi belum dapat dipilih sampai konten dan checksum sumber diverifikasi.'
                    : null),
        ];
    }

    /**
     * Confirm that an official subject node belongs to the assignment's exact
     * active phase, including curriculum packages nested through grade nodes.
     */
    private function subjectNodeBelongsToPhase(
        MultiCurriculumStructure $subjectNode,
        ?MultiCurriculumStructure $phaseNode,
        string $ownerId,
        string $versionId
    ): bool {
        if (!$phaseNode || $ownerId === '' || $versionId === '') {
            return false;
        }

        $ancestorId = $subjectNode->parent_id;
        $visited = [];
        while ($ancestorId && count($visited) < 8) {
            $ancestorId = (string) $ancestorId;
            if (in_array($ancestorId, $visited, true)) {
                return false;
            }
            $visited[] = $ancestorId;
            $ancestor = MultiCurriculumStructure::query()
                ->whereKey($ancestorId)
                ->where('tenant_id', $ownerId)
                ->where('multi_curriculum_version_id', $versionId)
                ->where('status', 'ACTIVE')
                ->where('is_official', true)
                ->where('is_editable', false)
                ->first();
            if (!$ancestor) {
                return false;
            }
            if ($ancestor->node_type === 'PHASE') {
                return (string) $ancestor->id === (string) $phaseNode->id;
            }
            $ancestorId = $ancestor->parent_id;
        }

        return false;
    }

    public function forAssignment(TeacherSubjectAssignment $assignment): array
    {
        $assignment->loadMissing([
            'subject',
            'rombel.gradeLevel.phase',
            'academicYear',
            'semester',
            'curriculumVersion.source',
            'curriculumRegistration',
        ]);

        $snapshot = $assignment->curriculum_context_snapshot ?? [];
        $phaseCode = $this->normalizeOfficialCode((string) ($assignment->rombel?->gradeLevel?->phase?->code ?? $snapshot['phase']['code'] ?? ''));
        $phaseCode = preg_replace('/^FASE/', '', $phaseCode) ?? $phaseCode;
        $gradeNumber = (int) ($assignment->rombel?->gradeLevel?->level ?? $snapshot['grade']['level'] ?? 0);
        $versionId = $assignment->multi_curriculum_version_id
            ?: data_get($snapshot, 'curriculum_version_id')
            ?: data_get($snapshot, 'version.id');
        $ownerId = $assignment->curriculum_owner_id ?: data_get($snapshot, 'curriculum_owner_id');
        $registrationId = $assignment->tenant_curriculum_registration_id
            ?: data_get($snapshot, 'registration_id')
            ?: data_get($snapshot, 'registration.id');

        // CP registry access is independent from integrated framework readiness.
        // Registration identity, official version, owner, and source provenance
        // remain mandatory; TP/ATP options are separately filtered by their own
        // Panca Cinta, PM, and graduate-dimension mappings below.
        $registration = null;
        $registrationQuery = TenantCurriculumRegistration::query()
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->where('status', 'ACTIVE')
            ->with(['version.curriculum', 'version.source', 'owner']);

        if ($registrationId) {
            $candidate = (clone $registrationQuery)->whereKey($registrationId)->first();

            if ($candidate
                && (!$versionId || (string) $candidate->multi_curriculum_version_id === (string) $versionId)
                && (!$ownerId || (string) $candidate->curriculum_owner_id === (string) $ownerId)
                && $this->supportsCurriculumRegistry($candidate)) {
                $registration = $candidate;
            }
        } elseif ($versionId) {
            $candidates = (clone $registrationQuery)
                ->where('multi_curriculum_version_id', (string) $versionId)
                ->when($ownerId, fn ($query) => $query->where('curriculum_owner_id', (string) $ownerId))
                ->get()
                ->filter(fn (TenantCurriculumRegistration $candidate): bool => $this->supportsCurriculumRegistry($candidate))
                ->values();
            $registration = $candidates->count() === 1 ? $candidates->first() : null;
        } else {
            $candidates = $registrationQuery->get()
                ->filter(fn (TenantCurriculumRegistration $candidate): bool => $this->supportsCurriculumRegistry($candidate))
                ->values();
            $registration = $candidates->count() === 1 ? $candidates->first() : null;
        }

        if ($registration) {
            $registrationId = (string) $registration->id;
            $versionId = (string) $registration->multi_curriculum_version_id;
            $ownerId = (string) $registration->curriculum_owner_id;
        } else {
            // An invalid or ambiguous registration must not fall through to an
            // unscoped/global curriculum lookup.
            $registrationId = null;
            $versionId = '__NO_SUPPORTED_ACTIVE_CURRICULUM__';
            $ownerId = null;
        }

        // Each madrasah is a standalone installation. Resolve operational
        // curriculum records from this database without requiring a tenant
        // registration or filtering records by a cross-install tenant owner.
        $phaseNode = MultiCurriculumStructure::query()
            ->where('node_type', 'PHASE')
            ->whereRaw("REPLACE(REPLACE(REPLACE(UPPER(code), '_', ''), '-', ''), ' ', '') IN (?, ?)", [$phaseCode, 'FASE'.$phaseCode])
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
            ->with('source')
            ->first();

        $gradeNode = MultiCurriculumStructure::query()
            ->where('node_type', 'GRADE_LEVEL')
            ->whereIn('code', ['MI_'.$gradeNumber, (string) $gradeNumber])
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
            ->when($phaseNode, fn ($query) => $query->where('parent_id', $phaseNode->id))
            ->with('source')
            ->first();

        $subjectCode = $this->normalizeOfficialCode((string) ($assignment->subject?->code ?? ''));

        // The active subject mapping is authoritative. A persisted assignment
        // snapshot can outlive a subject change and must never override the
        // current subject_id (e.g. IPAS inheriting a Bahasa Indonesia node).
        $subjectMapping = TenantCurriculumSubjectMapping::query()
            ->where('tenant_id', (string) $assignment->tenant_id)
            ->where('subject_id', (string) $assignment->subject_id)
            ->where('status', 'ACTIVE')
            ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
            ->with('curriculumStructure.source')
            ->get()
            ->first(function (TenantCurriculumSubjectMapping $mapping) use ($phaseNode, $ownerId, $versionId): bool {
                $node = $mapping->curriculumStructure;
                return $node
                    && in_array($node->node_type, ['SUBJECT', 'MATA_PELAJARAN'], true)
                    && (string) $node->tenant_id === (string) $ownerId
                    && (string) $node->multi_curriculum_version_id === (string) $versionId
                    && $node->status === 'ACTIVE'
                    && $node->is_official
                    && !$node->is_editable
                    && $this->subjectNodeBelongsToPhase($node, $phaseNode, (string) $ownerId, (string) $versionId);
            });
        $subjectNode = $subjectMapping?->curriculumStructure;

        // A snapshot is only a fallback when no active subject mapping exists,
        // and its subject identity must still match the current assignment.
        if (!$subjectNode) {
            $snapshotSubjectId = (string) (data_get($snapshot, 'subject.id') ?: data_get($snapshot, 'subject_id', ''));
            $snapshotNodeId = data_get($snapshot, 'subject.official_structure_id')
                ?: data_get($snapshot, 'subject_node.id');
            $snapshotNode = $snapshotNodeId
                ? MultiCurriculumStructure::query()
                    ->whereKey($snapshotNodeId)
                    ->where('tenant_id', (string) $ownerId)
                    ->where('multi_curriculum_version_id', (string) $versionId)
                    ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                    ->where('status', 'ACTIVE')
                    ->where('is_official', true)
                    ->where('is_editable', false)
                    ->with('source')
                    ->first()
                : null;
            $snapshotNodeCode = $this->normalizeOfficialCode((string) ($snapshotNode?->code ?? ''));
            $snapshotIdentityMatches = $snapshotSubjectId === (string) $assignment->subject_id
                || ($subjectCode !== '' && $snapshotNodeCode === $subjectCode);
            if ($snapshotNode && $snapshotIdentityMatches
                && $this->subjectNodeBelongsToPhase($snapshotNode, $phaseNode, (string) $ownerId, (string) $versionId)) {
                $subjectNode = $snapshotNode;
            }
        }

        // Last-resort registry lookup is exact to the assignment's subject
        // code, registered owner/version, and active phase ancestry.
        if (!$subjectNode && $subjectCode !== '') {
            $subjectNode = MultiCurriculumStructure::query()
                ->where('tenant_id', (string) $ownerId)
                ->where('multi_curriculum_version_id', (string) $versionId)
                ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                ->whereRaw("REPLACE(REPLACE(REPLACE(UPPER(code), '_', ''), '-', ''), ' ', '') = ?", [$subjectCode])
                ->where('status', 'ACTIVE')
                ->where('is_official', true)
                ->where('is_editable', false)
                ->with('source')
                ->get()
                ->first(fn (MultiCurriculumStructure $node): bool =>
                    $this->subjectNodeBelongsToPhase($node, $phaseNode, (string) $ownerId, (string) $versionId)
                );
        }

        $cpQuery = MultiLearningOutcome::query()
            ->where('outcome_type', 'CP')
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
            ->when($subjectNode, fn ($query) => $query->where('multi_curriculum_structure_id', $subjectNode->id))
            ->with(['source', 'structure'])
            ->orderBy('code');

        $cpOutcomes = $subjectNode ? $cpQuery->get() : collect();

        $verifiedCp = $cpOutcomes->filter(fn (MultiLearningOutcome $outcome) => $this->outcomeArtifactVerified($outcome))->values();

        $cpOptions = $cpOutcomes->map(fn (MultiLearningOutcome $outcome) => [
            'id' => $outcome->id,
            'code' => $outcome->code,
            'title' => data_get($outcome->metadata, 'title') ?: $outcome->code,
            'description' => $outcome->description,
            'source_document' => $outcome->source?->document_number,
            'source_verification_status' => $outcome->source?->verification_status,
            // Checksum verification is useful provenance metadata, not a
            // prerequisite for selecting an otherwise active official CP.
            'selectable' => true,
        ])->all();

        $localCpOptions = MultiLearningOutcome::query()
            ->where('tenant_id', $assignment->tenant_id)
            ->where('outcome_type', 'CP')
            ->where('status', 'ACTIVE')
            ->where('is_official', false)
            ->where('is_editable', true)
            ->where(fn ($local) => $local->where('metadata->is_local_mulok_anchor', true)->orWhere('metadata->is_local_authored_anchor', true))
            ->where('metadata->subject_id', $assignment->subject_id)
            ->where('metadata->grade_level', $gradeNumber)
            ->orderBy('code')
            ->get()
            ->map(fn (MultiLearningOutcome $outcome) => [
                'id' => $outcome->id,
                'code' => $outcome->code,
                'title' => data_get($outcome->metadata, 'title') ?: $outcome->code,
                'description' => $outcome->description,
                'selectable' => true,
                'is_local_mulok' => true,
                'is_local_authored' => true,
                'source_document' => 'Dokumen lokal madrasah',
                'source_verification_status' => 'LOCAL_AUTHORED',
            ])->values()->all();

        $tenantOutcomes = TenantLearningOutcome::query()->withoutGlobalScope('tenant')
            ->where(function ($query) use ($assignment, $gradeNumber): void {
                $query->where('teacher_subject_assignment_id', $assignment->id)
                    ->orWhere(function ($masterQuery) use ($assignment, $gradeNumber): void {
                        $masterQuery->whereNull('teacher_subject_assignment_id')
                            ->where('metadata->is_kbc_master', true)
                            ->where('metadata->grade_level', 'MI_'.$gradeNumber)
                            ->where('subject_id', $assignment->subject_id);
                    });
            })
            ->when($subjectNode, fn ($query) => $query->where(function ($scope) use ($subjectNode, $assignment): void {
                $scope->where('multi_curriculum_structure_id', $subjectNode->id)
                    ->orWhere(fn ($local) => $local->where('teacher_subject_assignment_id', $assignment->id)->where(fn ($local) => $local->where('metadata->is_local_mulok_outcome', true)->orWhere('metadata->is_local_authored_outcome', true)));
            }))
            ->when($versionId, fn ($query) => $query->where(function ($scope) use ($versionId, $assignment): void {
                $scope->where('multi_curriculum_version_id', $versionId)
                    ->orWhere(fn ($local) => $local->where('teacher_subject_assignment_id', $assignment->id)->where('metadata->is_local_mulok_outcome', true));
            }))
            ->where('status', '!=', 'ARCHIVED')
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->with([
                'parentCp.source',
                'parentTp',
                'structureMappings.structure.source',
            ])
            ->orderBy('outcome_type')
            ->orderBy('sequence_number')
            ->orderBy('code')
            ->get();

        $structures = MultiCurriculumStructure::query()
            ->where('status', 'ACTIVE')
            ->where('is_official', true)
            ->when($versionId, fn ($query) => $query->where('multi_curriculum_version_id', $versionId))
            ->with('source')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('node_type');

        $pancaCinta = $structures->get('PANCA_CINTA', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $pmPrinciples = $structures->get('PM_PRINCIPLE', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $pmOlah = $structures->get('PM_OLAH', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $pmFramework = $structures->get('PM_FRAMEWORK', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();
        $graduateDimensions = $structures->get('DIMENSI_PROFIL_LULUSAN', collect())->filter(fn ($node) => $this->sourceMetadataVerified($node->source))->values();

        $status = $cpOutcomes->isEmpty() && $tenantOutcomes->isEmpty() ? ($localCpOptions !== [] ? 'READY_LOCAL_MULOK' : 'CURRICULUM_OPTIONAL')
            : ($cpOutcomes->isEmpty() ? 'CP_REGISTRY_PENDING' : 'READY');

        return [
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'assignment' => [
                'id' => $assignment->id,
                'subject' => $assignment->subject?->name,
                'rombel' => $assignment->rombel?->name,
                'academic_year' => $assignment->academicYear?->name,
                'semester' => $assignment->semester?->name,
                'version_code' => $assignment->curriculumVersion?->version_code,
                'version_title' => $assignment->curriculumVersion?->title,
                'phase' => $phaseNode?->title,
                'grade' => $gradeNode?->title,
                'official_subject' => $subjectNode?->title,
            ],
            'registration_id' => $registrationId,
            'curriculum_version_id' => $versionId,
            'curriculum_owner_id' => $ownerId,
            'phase' => $phaseNode ? $this->nodePayload($phaseNode) : null,
            'grade' => $gradeNode ? $this->nodePayload($gradeNode) : null,
            'subject_node' => $subjectNode ? $this->nodePayload($subjectNode) : null,
            'cp_options' => $cpOptions,
            'local_cp_options' => $localCpOptions,
            'official_cp_verified' => $cpOutcomes->isNotEmpty() && $verifiedCp->count() === $cpOutcomes->count(),
            'teacher_outcomes' => $tenantOutcomes->map(fn (TenantLearningOutcome $outcome) => [
                'id' => $outcome->id,
                'outcome_type' => $outcome->outcome_type,
                'code' => $outcome->code,
                'title' => $outcome->title,
                'description' => $outcome->description,
                'version_code' => $outcome->version_code,
                'sequence_number' => $outcome->sequence_number,
                'status' => $outcome->status,
                'parent_cp' => $outcome->parentCp?->code,
                'parent_cp_id' => $outcome->parent_cp_id,
                'parent_tp' => $outcome->parentTp?->code,
                'parent_tp_id' => $outcome->parent_tp_id,
                'is_current' => (bool) $outcome->is_current,
                'metadata' => $outcome->metadata ?? [],
                'mappings' => $outcome->structureMappings->map(fn ($mapping) => [
                    'role' => $mapping->mapping_role,
                    'code' => $mapping->structure?->code,
                    'title' => $mapping->structure?->title,
                ])->all(),
            ])->all(),
            'panca_cinta' => $pancaCinta->map(fn ($node) => $this->nodePayload($node))->all(),
            'deep_learning_principles' => $pmPrinciples->map(fn ($node) => $this->nodePayload($node))->all(),
            'deep_learning_olah' => $pmOlah->map(fn ($node) => $this->nodePayload($node))->all(),
            'deep_learning_framework' => $pmFramework->map(fn ($node) => $this->nodePayload($node))->all(),
            'graduate_dimensions' => $graduateDimensions->map(fn ($node) => $this->nodePayload($node))->all(),
            'panca_cinta_available' => $pancaCinta->count() === 5,
            'deep_learning_available' => $pmPrinciples->count() === 4 && $pmOlah->count() === 4 && $pmFramework->count() === 4,
            'graduate_dimensions_available' => $graduateDimensions->count() === 8,
            'notice' => $cpOutcomes->isEmpty() && $tenantOutcomes->isEmpty()
                ? ($localCpOptions !== [] ? 'CP Induk Mulok lokal tersedia untuk mapel dan tingkat kelas ini.' : 'CP, TP, dan ATP belum tersedia untuk penugasan ini. Jadwal ujian tetap dapat disimpan tanpa pemetaan kurikulum.')
                : ($cpOutcomes->isEmpty()
                    ? 'CP untuk mapel dan kelas ini belum tersedia. Jadwal ujian tetap dapat disimpan tanpa pemetaan CP.'
                    : null),
        ];
    }
}
