<?php

namespace App\Services\TeacherPortal;

use App\Models\Material;
use App\Models\MaterialTopic;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiLearningOutcome;
use App\Models\QuestionVersion;
use App\Models\QuestionVersionCurriculumMapping;
use App\Models\QuestionVersionStructureMapping;
use App\Models\QuestionVersionTenantOutcomeMapping;
use App\Models\TeacherSubjectAssignment;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantCurriculumSubjectMapping;
use App\Models\TenantLearningOutcome;
use App\Services\AuditService;
use App\Services\TeacherPortal\TeacherCurriculumContextService;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuestionVersionCurriculumMappingService
{
    public function sync(
        QuestionVersion $version,
        string $assignmentId,
        array $cpIds,
        array $outcomeIds,
        ?string $materialId = null,
        ?string $topicId = null
    ): array {
        $user = auth()->user();
        if (!$user || !$user->tenant_id || !$user->hasPermission('question.manage')) {
            throw new AuthorizationException('Akun tidak memiliki izin untuk mengelola pemetaan soal.');
        }

        $tenantId = (string) $user->tenant_id;
        $cpIds = array_values(array_unique($cpIds));
        $outcomeIds = array_values(array_unique($outcomeIds));
        $isMapped = $cpIds !== [] && $outcomeIds !== [];

        if ($isMapped && !$user->hasPermission('curriculum.manage')) {
            throw new AuthorizationException('Pemetaan CP/TP/ATP memerlukan izin curriculum.manage. Soal tetap dapat disimpan sebagai DRAFT dengan status pemetaan tertunda.');
        }

        $profile = app(TeacherPortalAccess::class)->profile($user);

        if (($cpIds === []) !== ($outcomeIds === [])) {
            throw ValidationException::withMessages([
                'curriculumMapping' => 'Pemetaan harus lengkap: pilih CP dan TP/ATP sekaligus, atau kosongkan keduanya untuk soal tanpa pemetaan CP/TP/ATP.',
            ]);
        }

        if (!$isMapped && ($materialId || $topicId)) {
            throw ValidationException::withMessages([
                'curriculumMapping' => 'Materi dan topik hanya dapat dipilih jika soal dipetakan ke CP dan TP/ATP.',
            ]);
        }

        return DB::transaction(function () use ($version, $assignmentId, $cpIds, $outcomeIds, $materialId, $topicId, $user, $profile, $tenantId, $isMapped): array {
            $version = QuestionVersion::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($version->id)
                ->with('question')
                ->lockForUpdate()
                ->firstOrFail();

            if ($version->status !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'curriculumMapping' => 'Pemetaan hanya dapat diubah pada versi soal DRAFT. Versi PUBLISHED bersifat immutable.',
                ]);
            }

            $assignment = TeacherSubjectAssignment::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($assignmentId)
                ->where('teacher_profile_id', $profile->id)
                ->activeForDate()
                ->with('curriculumRegistration')
                ->lockForUpdate()
                ->firstOrFail();

            if (!$version->question || $version->question->subject_id !== $assignment->subject_id) {
                throw ValidationException::withMessages([
                    'selectedAssignmentId' => 'Penugasan Guru tidak sesuai dengan mata pelajaran soal.',
                ]);
            }

            if (!$isMapped) {
                // NOT_MAPPED is a version-wide state. Remove every mapping row
                // for this tenant/version, including any legacy rows attached to
                // another assignment, so publication cannot see a mixed state.
                QuestionVersionCurriculumMapping::query()
                    ->where('tenant_id', $tenantId)
                    ->where('question_version_id', $version->id)
                    ->delete();

                QuestionVersionTenantOutcomeMapping::query()
                    ->where('tenant_id', $tenantId)
                    ->where('question_version_id', $version->id)
                    ->delete();

                QuestionVersionStructureMapping::query()
                    ->where('tenant_id', $tenantId)
                    ->where('question_version_id', $version->id)
                    ->delete();

                app(AuditService::class)->log(
                    'QUESTION_VERSION_CURRICULUM_NOT_MAPPED',
                    QuestionVersion::class,
                    $version->id,
                    null,
                    [
                        'teacher_subject_assignment_id' => $assignment->id,
                        'mapping_status' => 'NOT_MAPPED',
                        'reason' => 'CURRICULUM_MAPPING_NOT_SELECTED',
                    ]
                );

                return [
                    'status' => 'NOT_MAPPED',
                    'cp_count' => 0,
                    'outcome_count' => 0,
                    'structure_count' => 0,
                    'material_id' => null,
                    'topic_id' => null,
                ];
            }

            // A question without CP/TP/ATP mapping must not depend on a curriculum
            // registration being configured. Assignment authorization above is
            // still mandatory; curriculum registration is only needed when mapping.
            $curriculumContext = app(TeacherCurriculumContextService::class)->forAssignment($assignment);
            $snapshot = $assignment->curriculum_context_snapshot ?? [];
            $registrationId = $assignment->tenant_curriculum_registration_id
                ?: data_get($snapshot, 'registration_id')
                ?: data_get($snapshot, 'registration.id')
                ?: data_get($curriculumContext, 'registration_id');
            $versionId = $assignment->multi_curriculum_version_id
                ?: data_get($snapshot, 'curriculum_version_id')
                ?: data_get($snapshot, 'version.id')
                ?: data_get($curriculumContext, 'curriculum_version_id');
            $ownerId = $assignment->curriculum_owner_id
                ?: data_get($snapshot, 'curriculum_owner_id')
                ?: data_get($curriculumContext, 'curriculum_owner_id');

            $registrationQuery = TenantCurriculumRegistration::query()
                ->where('tenant_id', $tenantId)
                ->where('status', 'ACTIVE');
            if ($registrationId) {
                $registrationQuery->whereKey($registrationId);
            } elseif ($versionId) {
                $registrationQuery->where('multi_curriculum_version_id', $versionId)
                    ->when($ownerId, fn ($query) => $query->where('curriculum_owner_id', $ownerId));
            }
            $registrations = $registrationQuery->orderByDesc('registered_at')->get();
            $registration = $registrations->count() === 1
                ? $registrations->first()
                : ($registrationId ? $registrations->first() : null);

            if (!$registration
                || ($versionId && (string) $registration->multi_curriculum_version_id !== (string) $versionId)
                || ($ownerId && (string) $registration->curriculum_owner_id !== (string) $ownerId)) {
                throw ValidationException::withMessages([
                    'curriculumMapping' => 'Registrasi kurikulum aktif tidak dapat dipastikan dari penugasan dan snapshot.',
                ]);
            }

            $versionId = (string) $registration->multi_curriculum_version_id;
            $ownerId = (string) $registration->curriculum_owner_id;
            // Match the resolver's authority order: live assignment context first,
            // then a snapshot only after validating the referenced official node.
            // A stale snapshot ID must never override the current subject registry node.
            $subjectStructureId = data_get($curriculumContext, 'subject_node.id')
                ?: data_get($snapshot, 'subject.official_structure_id')
                ?: data_get($snapshot, 'subject_node.id');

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

            // If both live context and historical snapshot are stale, recover
            // only from one unambiguous active subject mapping in this tenant,
            // registration version, and official curriculum owner.
            if (!$subjectStructure) {
                $mappedStructureIds = TenantCurriculumSubjectMapping::query()
                    ->where('tenant_id', $tenantId)
                    ->where('subject_id', (string) $assignment->subject_id)
                    ->where('multi_curriculum_version_id', $versionId)
                    ->where('status', 'ACTIVE')
                    ->whereHas('curriculumStructure', fn ($query) => $query
                        ->where('tenant_id', $ownerId)
                        ->where('multi_curriculum_version_id', $versionId)
                        ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                        ->where('status', 'ACTIVE')
                        ->where('is_official', true)
                        ->where('is_editable', false))
                    ->distinct()
                    ->pluck('multi_curriculum_structure_id')
                    ->map('strval')
                    ->unique()
                    ->values();

                if ($mappedStructureIds->count() === 1) {
                    $subjectStructure = MultiCurriculumStructure::query()
                        ->whereKey($mappedStructureIds->first())
                        ->where('tenant_id', $ownerId)
                        ->where('multi_curriculum_version_id', $versionId)
                        ->whereIn('node_type', ['SUBJECT', 'MATA_PELAJARAN'])
                        ->where('status', 'ACTIVE')
                        ->where('is_official', true)
                        ->where('is_editable', false)
                        ->first();
                }
            }

            if (!$subjectStructure) {
                throw ValidationException::withMessages([
                    'selectedAssignmentId' => 'Node mapel resmi tidak dapat dipastikan dari konteks aktif atau pemetaan mapel madrasah.',
                ]);
            }
            $subjectStructureId = (string) $subjectStructure->id;

            $cps = MultiLearningOutcome::query()
                ->where('tenant_id', $registration->curriculum_owner_id)
                ->where('multi_curriculum_version_id', $registration->multi_curriculum_version_id)
                ->where('multi_curriculum_structure_id', $subjectStructureId)
                ->whereIn('id', $cpIds)
                ->where('outcome_type', 'CP')
                ->where('status', 'ACTIVE')
                ->where('is_official', true)
                ->where('is_editable', false)
                ->with('source')
                ->get();

            if ($cps->count() !== count($cpIds)) {
                throw ValidationException::withMessages([
                    'selectedCpIds' => 'CP harus berasal dari registry resmi untuk mapel dan fase pada penugasan ini.',
                ]);
            }

            foreach ($cps as $cp) {
                if (!$cp->source
                    || $cp->source->verification_status !== 'ARTIFACT_CHECKSUM_VERIFIED'
                    || !$cp->source->checksum_sha256
                    || !$cp->source_checksum
                    || !hash_equals((string) $cp->source->checksum_sha256, (string) $cp->source_checksum)) {
                    throw ValidationException::withMessages([
                        'selectedCpIds' => 'Sumber atau checksum CP belum terverifikasi. CP ini tidak dapat dipetakan ke soal.',
                    ]);
                }
            }

            $outcomes = TenantLearningOutcome::query()
                ->where('tenant_id', $tenantId)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->where(fn ($query) => $query
                    ->where('tenant_curriculum_registration_id', $registration->id)
                    ->orWhereNull('tenant_curriculum_registration_id'))
                ->where('multi_curriculum_version_id', $registration->multi_curriculum_version_id)
                ->where('curriculum_owner_id', $registration->curriculum_owner_id)
                ->whereIn('id', $outcomeIds)
                ->whereIn('outcome_type', ['TP', 'ATP'])
                ->where('status', 'PUBLISHED')
                ->where('is_current', true)
                ->with(['parentCp.source', 'structureMappings.structure.source'])
                ->get();

            if ($outcomes->count() !== count($outcomeIds)) {
                throw ValidationException::withMessages([
                    'selectedOutcomeIds' => 'TP/ATP harus sudah dipublikasikan dan berasal dari penugasan aktif ini.',
                ]);
            }

            $selectedCpIds = $cps->pluck('id')->all();
            foreach ($outcomes as $outcome) {
                if (!in_array($outcome->parent_cp_id, $selectedCpIds, true)) {
                    throw ValidationException::withMessages([
                        'selectedOutcomeIds' => 'Setiap TP/ATP yang dipilih harus terhubung ke salah satu CP yang dipetakan pada soal.',
                    ]);
                }

                if ($outcome->structureMappings->isEmpty()) {
                    throw ValidationException::withMessages([
                        'selectedOutcomeIds' => 'TP/ATP terpilih belum memiliki pemetaan Panca Cinta, Pembelajaran Mendalam, dan dimensi profil lulusan.',
                    ]);
                }

                $verifiedFrameworkRoles = [];
                foreach ($outcome->structureMappings as $frameworkMapping) {
                    $node = $frameworkMapping->structure;
                    if (!$node
                        || (string) $node->tenant_id !== (string) $registration->curriculum_owner_id
                        || (string) $node->multi_curriculum_version_id !== (string) $registration->multi_curriculum_version_id
                        || !$node->is_official || $node->is_editable
                        || (string) $frameworkMapping->mapping_role !== (string) $node->node_type
                        || !$node->source
                        || !in_array($node->source->verification_status, ['METADATA_VERIFIED', 'ARTIFACT_CHECKSUM_VERIFIED'], true)) {
                        throw ValidationException::withMessages([
                            'selectedOutcomeIds' => 'Pemetaan KBC/PM/profil lulusan pada TP/ATP tidak memiliki provenance resmi yang valid.',
                        ]);
                    }

                    $verifiedFrameworkRoles[] = (string) $frameworkMapping->mapping_role;
                }

                foreach (['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'] as $requiredRole) {
                    if (!in_array($requiredRole, $verifiedFrameworkRoles, true)) {
                        throw ValidationException::withMessages([
                            'selectedOutcomeIds' => 'Setiap TP/ATP terpilih wajib memiliki ketiga role framework resmi yang terverifikasi: PANCA_CINTA, PM_PRINCIPLE, dan DIMENSI_PROFIL_LULUSAN.',
                        ]);
                    }
                }
            }

            $material = null;
            $topic = null;
            if ($materialId) {
                $material = Material::query()
                    ->where('tenant_id', $tenantId)
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->where('tenant_curriculum_registration_id', $registration->id)
                    ->where('status', 'PUBLISHED')
                    ->whereKey($materialId)
                    ->first();

                if (!$material) {
                    throw ValidationException::withMessages([
                        'selectedMaterialId' => 'Materi tidak terdaftar pada penugasan dan registrasi kurikulum aktif.',
                    ]);
                }
            }

            if ($topicId) {
                if (!$material) {
                    throw ValidationException::withMessages([
                        'selectedMaterialTopicId' => 'Pilih materi induk sebelum memilih topik.',
                    ]);
                }

                $topic = MaterialTopic::query()
                    ->where('tenant_id', $tenantId)
                    ->where('material_id', $material->id)
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->where('tenant_curriculum_registration_id', $registration->id)
                    ->where('status', 'PUBLISHED')
                    ->whereKey($topicId)
                    ->first();

                if (!$topic) {
                    throw ValidationException::withMessages([
                        'selectedMaterialTopicId' => 'Topik tidak terdaftar pada materi dan registrasi kurikulum aktif.',
                    ]);
                }
            }

            QuestionVersionCurriculumMapping::query()
                ->where('tenant_id', $tenantId)
                ->where('question_version_id', $version->id)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->delete();

            QuestionVersionTenantOutcomeMapping::query()
                ->where('tenant_id', $tenantId)
                ->where('question_version_id', $version->id)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->delete();

            QuestionVersionStructureMapping::query()
                ->where('tenant_id', $tenantId)
                ->where('question_version_id', $version->id)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->delete();

            foreach ($cps->values() as $index => $cp) {
                QuestionVersionCurriculumMapping::query()->create([
                    'tenant_id' => $tenantId,
                    'question_version_id' => $version->id,
                    'teacher_subject_assignment_id' => $assignment->id,
                    'tenant_curriculum_registration_id' => $registration->id,
                    'multi_curriculum_version_id' => $registration->multi_curriculum_version_id,
                    'curriculum_owner_id' => $registration->curriculum_owner_id,
                    'multi_learning_outcome_id' => $cp->id,
                    'material_id' => $material?->id,
                    'material_topic_id' => $topic?->id,
                    'academic_year_id' => $assignment->academic_year_id,
                    'semester_id' => $assignment->semester_id,
                    'mapping_role' => 'CP',
                    'weight' => 1,
                    'is_primary' => $index === 0,
                    'created_by' => $user->id,
                    'metadata' => ['cp_code' => $cp->code, 'source_document' => $cp->source?->document_number],
                ]);
            }

            foreach ($outcomes->values() as $index => $outcome) {
                QuestionVersionTenantOutcomeMapping::query()->create([
                    'tenant_id' => $tenantId,
                    'question_version_id' => $version->id,
                    'teacher_subject_assignment_id' => $assignment->id,
                    'tenant_curriculum_registration_id' => $registration->id,
                    'multi_curriculum_version_id' => $registration->multi_curriculum_version_id,
                    'curriculum_owner_id' => $registration->curriculum_owner_id,
                    'tenant_learning_outcome_id' => $outcome->id,
                    'material_id' => $material?->id,
                    'material_topic_id' => $topic?->id,
                    'academic_year_id' => $assignment->academic_year_id,
                    'semester_id' => $assignment->semester_id,
                    'mapping_role' => $outcome->outcome_type,
                    'weight' => 1,
                    'is_primary' => $index === 0,
                    'created_by' => $user->id,
                    'metadata' => [
                        'outcome_code' => $outcome->code,
                        'parent_cp_id' => $outcome->parent_cp_id,
                        'parent_tp_id' => $outcome->parent_tp_id,
                    ],
                ]);
            }

            $frameworkNodes = $outcomes
                ->flatMap(fn (TenantLearningOutcome $outcome) => $outcome->structureMappings)
                ->unique('multi_curriculum_structure_id')
                ->values();

            $frameworkRoles = $frameworkNodes->pluck('mapping_role')->unique()->all();
            foreach (['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'] as $requiredRole) {
                if (!in_array($requiredRole, $frameworkRoles, true)) {
                    throw ValidationException::withMessages([
                        'selectedOutcomeIds' => 'Pemetaan soal wajib membawa nilai Panca Cinta, prinsip Pembelajaran Mendalam, dan dimensi profil lulusan.',
                    ]);
                }
            }

            foreach ($frameworkNodes as $mapping) {
                QuestionVersionStructureMapping::query()->create([
                    'tenant_id' => $tenantId,
                    'question_version_id' => $version->id,
                    'teacher_subject_assignment_id' => $assignment->id,
                    'tenant_curriculum_registration_id' => $registration->id,
                    'multi_curriculum_version_id' => $registration->multi_curriculum_version_id,
                    'curriculum_owner_id' => $registration->curriculum_owner_id,
                    'multi_curriculum_structure_id' => $mapping->multi_curriculum_structure_id,
                    'academic_year_id' => $assignment->academic_year_id,
                    'semester_id' => $assignment->semester_id,
                    'mapping_role' => $mapping->mapping_role,
                    'weight' => $mapping->weight,
                    'created_by' => $user->id,
                    'metadata' => ['inherited_from_outcome_id' => $mapping->tenant_learning_outcome_id],
                ]);
            }

            app(AuditService::class)->log(
                'QUESTION_VERSION_CURRICULUM_MAPPED',
                QuestionVersion::class,
                $version->id,
                null,
                [
                    'teacher_subject_assignment_id' => $assignment->id,
                    'cp_ids' => $cps->pluck('id')->all(),
                    'outcome_ids' => $outcomes->pluck('id')->all(),
                    'material_id' => $material?->id,
                    'material_topic_id' => $topic?->id,
                    'structure_mapping_count' => $frameworkNodes->count(),
                ]
            );

            return [
                'cp_count' => $cps->count(),
                'outcome_count' => $outcomes->count(),
                'structure_count' => $frameworkNodes->count(),
                'material_id' => $material?->id,
                'topic_id' => $topic?->id,
            ];
        }, 3);
    }
}
