<?php

namespace App\Services\TeacherPortal;

use App\Models\Assessment;
use App\Models\AssessmentCurriculumMapping;
use App\Models\Material;
use App\Models\MaterialTopic;
use App\Models\MultiLearningOutcome;
use App\Models\TeacherSubjectAssignment;
use App\Models\TenantLearningOutcome;
use App\Models\TenantCurriculumRegistration;
use App\Services\AuditService;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class AssessmentCurriculumMappingService
{
    public function sync(
        Assessment $assessment,
        TeacherSubjectAssignment $assignment,
        array $cpIds,
        array $outcomeIds,
        ?string $materialId = null,
        ?string $topicId = null
    ): array {
        $user = auth()->user();
        abort_unless($user && $user->hasPermission('exam.manage'), 403);
        $profile = app(TeacherPortalAccess::class)->profile($user);

        $cpIds = array_values(array_unique(array_filter($cpIds)));
        $outcomeIds = array_values(array_unique(array_filter($outcomeIds)));

        $auditPayload = null;

        $result = DB::transaction(function () use (
            $assessment, $assignment, $cpIds, $outcomeIds, $materialId, $topicId, $user, $profile, &$auditPayload
        ): array {
            $lockedAssignment = TeacherSubjectAssignment::query()->withoutGlobalScopes()
                ->where('teacher_profile_id', $profile->id)
                ->whereKey($assignment->id)
                ->where('status', 'ACTIVE')
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAssessment = Assessment::query()->withoutGlobalScopes()
                ->whereKey($assessment->id)
                ->where('teacher_subject_assignment_id', $lockedAssignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $curriculumContext = app(TeacherCurriculumContextService::class)->forAssignment($lockedAssignment);
            $snapshot = $lockedAssignment->curriculum_context_snapshot ?? [];
            $registrationId = $lockedAssignment->tenant_curriculum_registration_id
                ?: data_get($snapshot, 'registration_id')
                ?: data_get($snapshot, 'registration.id')
                ?: data_get($curriculumContext, 'registration_id');
            $versionId = $lockedAssignment->multi_curriculum_version_id
                ?: data_get($snapshot, 'curriculum_version_id')
                ?: data_get($snapshot, 'version.id')
                ?: data_get($curriculumContext, 'curriculum_version_id');
            $ownerId = $lockedAssignment->curriculum_owner_id
                ?: data_get($snapshot, 'curriculum_owner_id')
                ?: data_get($curriculumContext, 'curriculum_owner_id');
            $registrationQuery = TenantCurriculumRegistration::query()
                ->where('tenant_id', (string) $lockedAssignment->tenant_id)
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
            if ($registration
                && (($versionId && (string) $registration->multi_curriculum_version_id !== (string) $versionId)
                    || ($ownerId && (string) $registration->curriculum_owner_id !== (string) $ownerId))) {
                $registration = null;
            }

            if ($outcomeIds !== [] && !$registration) {
                throw ValidationException::withMessages([
                    'selectedOutcomeIds' => 'Registrasi kurikulum aktif tidak dapat dipastikan untuk TP/ATP yang dipilih.',
                ]);
            }

            $subjectStructureId = data_get($snapshot, 'subject.official_structure_id')
                ?: data_get($snapshot, 'subject_node.id')
                ?: data_get($curriculumContext, 'subject_node.id');

            $cps = collect();
            if ($cpIds !== []) {
                if (!$registration || !$subjectStructureId) {
                    throw ValidationException::withMessages([
                        'selectedCpIds' => 'Registrasi aktif dan node mapel resmi tidak dapat dipastikan dari penugasan ini.',
                    ]);
                }

                $cpQuery = MultiLearningOutcome::query()
                    ->where('tenant_id', (string) $registration->curriculum_owner_id)
                    ->where('multi_curriculum_version_id', (string) $registration->multi_curriculum_version_id)
                    ->where('multi_curriculum_structure_id', (string) $subjectStructureId)
                    ->whereIn('id', $cpIds)
                    ->where('outcome_type', 'CP')
                    ->where('status', 'ACTIVE')
                    ->where('is_official', true)
                    ->with('structure');

                $cps = $cpQuery->get();
                if ($cps->count() !== count($cpIds)) {
                    throw ValidationException::withMessages([
                        'selectedCpIds' => 'CP yang dipilih tidak tersedia untuk instalasi dan penugasan ini.',
                    ]);
                }

                if (!$subjectStructureId && $lockedAssignment->subject?->code) {
                    $subjectCode = strtoupper((string) $lockedAssignment->subject->code);
                    if ($cps->contains(function (MultiLearningOutcome $cp) use ($subjectCode): bool {
                        $metadataSubjectCode = strtoupper(trim((string) data_get($cp->metadata, 'subject_code')));
                        $structureCode = strtoupper(trim((string) $cp->structure?->code));

                        return $metadataSubjectCode !== $subjectCode
                            && !str_contains($structureCode, $subjectCode);
                    })) {
                        throw ValidationException::withMessages([
                            'selectedCpIds' => 'CP tidak sesuai dengan mata pelajaran penugasan.',
                        ]);
                    }
                }
            }

            $outcomes = collect();
            if ($outcomeIds !== []) {
                $outcomes = TenantLearningOutcome::query()->withoutGlobalScopes()
                    ->where('tenant_id', (string) $lockedAssignment->tenant_id)
                    ->where('tenant_curriculum_registration_id', (string) $registration->id)
                    ->where('multi_curriculum_version_id', (string) $registration->multi_curriculum_version_id)
                    ->where('curriculum_owner_id', (string) $registration->curriculum_owner_id)
                    ->where(function ($query) use ($lockedAssignment): void {
                        $query->where('teacher_subject_assignment_id', $lockedAssignment->id)
                            ->orWhere(function ($masterQuery) use ($lockedAssignment): void {
                                $masterQuery->whereNull('teacher_subject_assignment_id')
                                    ->where('subject_id', $lockedAssignment->subject_id);
                            });
                    })
                    ->whereIn('id', $outcomeIds)
                    ->whereIn('outcome_type', ['TP', 'ATP'])
                    ->where('status', 'PUBLISHED')
                    ->where('is_current', true)
                    ->with('parentCp')
                    ->get();

                if ($outcomes->count() !== count($outcomeIds)) {
                    throw ValidationException::withMessages([
                        'selectedOutcomeIds' => 'TP/ATP yang dipilih harus terbit dan berasal dari penugasan ini.',
                    ]);
                }
            }

            $material = null;
            $topic = null;
            if ($materialId) {
                $material = Material::query()
                    ->where('teacher_subject_assignment_id', $lockedAssignment->id)
                    ->where('status', 'PUBLISHED')
                    ->whereKey($materialId)
                    ->firstOrFail();
            }
            if ($topicId) {
                if (!$material) {
                    throw ValidationException::withMessages([
                        'selectedMaterialTopicId' => 'Pilih materi sebelum memilih topik.',
                    ]);
                }
                $topic = MaterialTopic::query()
                    ->where('material_id', $material->id)
                    ->where('teacher_subject_assignment_id', $lockedAssignment->id)
                    ->where('status', 'PUBLISHED')
                    ->whereKey($topicId)
                    ->firstOrFail();
            }

            AssessmentCurriculumMapping::query()->withoutGlobalScopes()
                ->where('assessment_id', $lockedAssessment->id)
                ->delete();

            $firstCp = $cps->first();
            $firstOutcome = $outcomes->first();

            $baseAttributes = [
                'tenant_id' => $lockedAssignment->tenant_id ?? $lockedAssessment->tenant_id ?? $user->tenant_id,
                'assessment_id' => $lockedAssessment->id,
                'teacher_subject_assignment_id' => $lockedAssignment->id,
                'tenant_curriculum_registration_id' => $registration?->id
                    ?? $lockedAssignment->tenant_curriculum_registration_id
                    ?? $firstOutcome?->tenant_curriculum_registration_id,
                'multi_curriculum_version_id' => $registration?->multi_curriculum_version_id
                    ?? $lockedAssignment->multi_curriculum_version_id
                    ?? $firstOutcome?->multi_curriculum_version_id
                    ?? $firstCp?->multi_curriculum_version_id,
                'curriculum_owner_id' => $registration?->curriculum_owner_id
                    ?? $lockedAssignment->curriculum_owner_id
                    ?? $firstOutcome?->curriculum_owner_id
                    ?? $firstCp?->tenant_id,
                'material_id' => $material?->id,
                'material_topic_id' => $topic?->id,
                'academic_year_id' => $lockedAssignment->academic_year_id,
                'semester_id' => $lockedAssignment->semester_id,
                'weight' => 1,
                'created_by' => $user->id,
            ];

            $rows = [];
            foreach ($cps as $index => $cp) {
                $rows[] = [
                    ...$baseAttributes,
                    'multi_learning_outcome_id' => $cp->id,
                    'tenant_learning_outcome_id' => null,
                    'mapping_role' => 'CP',
                    'is_primary' => $index === 0,
                    'metadata' => ['cp_code' => $cp->code, 'outcome_code' => null],
                ];
            }

            foreach ($outcomes as $index => $outcome) {
                $rows[] = [
                    ...$baseAttributes,
                    'multi_learning_outcome_id' => $outcome->parent_cp_id,
                    'tenant_learning_outcome_id' => $outcome->id,
                    'mapping_role' => $outcome->outcome_type,
                    'is_primary' => $cps->isEmpty() && $index === 0,
                    'metadata' => [
                        'cp_code' => $outcome->parentCp?->code,
                        'outcome_code' => $outcome->code,
                        'outcome_version' => $outcome->version_code,
                    ],
                ];
            }

            foreach ($rows as $row) {
                AssessmentCurriculumMapping::query()->withoutGlobalScopes()->create($row);
            }

            $mappingStatus = $rows === [] ? 'NOT_MAPPED' : 'MAPPED';
            $snapshot = $lockedAssessment->curriculum_context_snapshot ?? [];
            $lockedAssessment->update([
                'curriculum_context_snapshot' => [
                    ...$snapshot,
                    'assessment' => [
                        'activity_name' => $lockedAssessment->activity_name,
                        'assessment_origin' => $lockedAssessment->assessment_origin,
                        'assessment_function_option_id' => $lockedAssessment->assessment_function_option_id,
                        'assessment_scope_option_id' => $lockedAssessment->assessment_scope_option_id,
                        'instrument_type_option_id' => $lockedAssessment->instrument_type_option_id,
                        'delivery_mode_option_id' => $lockedAssessment->delivery_mode_option_id,
                        'cp_ids' => $cps->pluck('id')->all(),
                        'outcome_ids' => $outcomes->pluck('id')->all(),
                        'material_id' => $material?->id,
                        'material_topic_id' => $topic?->id,
                        'mapping_status' => $mappingStatus,
                        'captured_at' => now()->toISOString(),
                    ],
                ],
            ]);

            $auditPayload = [
                'action' => $rows === [] ? 'ASSESSMENT_CURRICULUM_UNMAPPED' : 'ASSESSMENT_CURRICULUM_MAPPED',
                'assessment_id' => $lockedAssessment->id,
                'teacher_subject_assignment_id' => $lockedAssignment->id,
                'cp_ids' => $cps->pluck('id')->all(),
                'outcome_ids' => $outcomes->pluck('id')->all(),
                'mapping_status' => $mappingStatus,
            ];

            return [
                'cp_count' => $cps->count(),
                'outcome_count' => $outcomes->count(),
                'material_id' => $material?->id,
                'topic_id' => $topic?->id,
                'mapping_status' => $mappingStatus,
            ];
        }, 3);

        // Audit logging is secondary to mapping persistence. Run it after the
        // transaction so an audit failure cannot roll back mappings/snapshot.
        if ($auditPayload !== null) {
            try {
                app(AuditService::class)->log(
                    $auditPayload['action'],
                    Assessment::class,
                    $auditPayload['assessment_id'],
                    null,
                    [
                        'teacher_subject_assignment_id' => $auditPayload['teacher_subject_assignment_id'],
                        'cp_ids' => $auditPayload['cp_ids'],
                        'outcome_ids' => $auditPayload['outcome_ids'],
                        'mapping_status' => $auditPayload['mapping_status'],
                    ]
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $result;
    }
}
