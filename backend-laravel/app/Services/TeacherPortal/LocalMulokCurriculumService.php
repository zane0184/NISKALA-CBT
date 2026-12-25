<?php

namespace App\Services\TeacherPortal;

use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiLearningOutcome;
use App\Models\TeacherSubjectAssignment;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantLearningOutcome;
use App\Services\AuditService;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LocalMulokCurriculumService
{
    public function createCpAnchor(string $assignmentId, string $code, string $title, string $description): MultiLearningOutcome
    {
        [$user, $profile] = $this->actor();

        return DB::transaction(function () use ($assignmentId, $code, $title, $description, $user, $profile): MultiLearningOutcome {
            $assignment = $this->assignment($assignmentId, $profile);
            $subject = $assignment->subject;
            $gradeLevel = (int) $assignment->rombel?->gradeLevel?->level;
            [$version, $structure] = $this->localStructure($assignment, (string) $user->tenant_id);

            $code = strtoupper(trim($code));
            if (MultiLearningOutcome::query()->where('multi_curriculum_structure_id', $structure->id)->where('outcome_type', 'CP')->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'Kode CP Induk Mulok sudah digunakan untuk mata pelajaran ini.']);
            }

            $cp = MultiLearningOutcome::query()->create([
                'tenant_id' => $user->tenant_id,
                'multi_curriculum_structure_id' => $structure->id,
                'multi_curriculum_version_id' => $version->id,
                'code' => $code,
                'outcome_type' => 'CP',
                'description' => trim($description),
                'status' => 'ACTIVE',
                'source_id' => null,
                'verification_status' => 'LOCAL_AUTHORED',
                'source_checksum' => null,
                'is_official' => false,
                'is_editable' => true,
                'metadata' => [
                    'is_local_mulok_anchor' => true,
                    'is_local_authored_anchor' => true,
                    'title' => trim($title),
                    'subject_id' => $subject->id,
                    'subject_code' => $subject->code,
                    'grade_level' => $gradeLevel,
                    'rombel_id' => $assignment->rombel_id,
                    'created_by' => $user->id,
                    'provenance' => 'MADRASAH_LOCAL_MULOK',
                ],
            ]);

            app(AuditService::class)->log('LOCAL_MULOK_CP_ANCHOR_CREATED', 'MultiLearningOutcome', $cp->id, null, [
                'subject_id' => $subject->id,
                'grade_level' => $gradeLevel,
                'code' => $cp->code,
                'national_cp_modified' => false,
            ]);

            return $cp;
        }, 3);
    }

    public function editCpAnchor(string $assignmentId, string $cpId, string $code, string $title, string $description): MultiLearningOutcome
    {
        [$user, $profile] = $this->actor();

        return DB::transaction(function () use ($assignmentId, $cpId, $code, $title, $description, $user, $profile): MultiLearningOutcome {
            $assignment = $this->assignment($assignmentId, $profile);
            $cp = $this->localCp($cpId, $assignment, (string) $user->tenant_id);
            if ((string) data_get($cp->metadata, 'created_by') !== (string) $user->id) {
                throw ValidationException::withMessages(['cp' => 'Hanya Guru pembuat CP lokal pada penugasan ini yang dapat mengubahnya.']);
            }

            $code = strtoupper(trim($code));
            if (MultiLearningOutcome::query()->where('tenant_id', $user->tenant_id)
                ->where('multi_curriculum_structure_id', $cp->multi_curriculum_structure_id)
                ->where('outcome_type', 'CP')->where('code', $code)->whereKeyNot($cp->id)->exists()) {
                throw ValidationException::withMessages(['code' => 'Kode CP sudah digunakan pada mata pelajaran ini.']);
            }

            $metadata = $cp->metadata ?? [];
            $metadata['title'] = trim($title);
            $metadata['updated_by'] = $user->id;
            $cp->update(['code' => $code, 'description' => trim($description), 'metadata' => $metadata]);

            app(AuditService::class)->log('LOCAL_AUTHORED_CP_UPDATED', 'MultiLearningOutcome', $cp->id, null, [
                'teacher_subject_assignment_id' => $assignment->id,
                'subject_id' => $assignment->subject_id,
                'grade_level' => $assignment->rombel?->gradeLevel?->level,
            ]);

            return $cp->fresh();
        }, 3);
    }

    public function editOutcome(string $assignmentId, string $outcomeId, string $code, string $title, string $description, ?int $sequenceNumber = null): TenantLearningOutcome
    {
        [$user, $profile] = $this->actor();

        return DB::transaction(function () use ($assignmentId, $outcomeId, $code, $title, $description, $sequenceNumber, $user, $profile): TenantLearningOutcome {
            $assignment = $this->assignment($assignmentId, $profile);
            $outcome = TenantLearningOutcome::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->whereKey($outcomeId)
                ->whereIn('outcome_type', ['TP', 'ATP'])
                ->where('metadata->is_local_authored_outcome', true)
                ->where('author_user_id', $user->id)
                ->where('status', 'DRAFT')
                ->where('is_current', true)
                ->lockForUpdate()->firstOrFail();

            $cp = $this->localCp((string) $outcome->parent_cp_id, $assignment, (string) $user->tenant_id);
            if ($outcome->outcome_type === 'ATP') {
                TenantLearningOutcome::query()->withoutGlobalScope('tenant')
                    ->where('tenant_id', $user->tenant_id)->whereKey($outcome->parent_tp_id)
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->where('parent_cp_id', $cp->id)->where('outcome_type', 'TP')
                    ->where('metadata->is_local_authored_outcome', true)->firstOrFail();
            }

            $code = strtoupper(trim($code));
            if (TenantLearningOutcome::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)->where('teacher_subject_assignment_id', $assignment->id)
                ->where('parent_cp_id', $cp->id)->where('outcome_type', $outcome->outcome_type)
                ->where('code', $code)->where('version_code', '1')->whereKeyNot($outcome->id)->exists()) {
                throw ValidationException::withMessages(['code' => 'Kode tujuan pembelajaran sudah digunakan pada penugasan ini.']);
            }

            $outcome->update([
                'code' => $code,
                'title' => trim($title),
                'description' => trim($description),
                'sequence_number' => $outcome->outcome_type === 'ATP' ? $sequenceNumber : null,
            ]);

            app(AuditService::class)->log('LOCAL_AUTHORED_OUTCOME_UPDATED', 'TenantLearningOutcome', $outcome->id, null, [
                'teacher_subject_assignment_id' => $assignment->id,
                'parent_cp_id' => $cp->id,
                'outcome_type' => $outcome->outcome_type,
            ]);

            return $outcome->fresh(['parentCp', 'parentTp']);
        }, 3);
    }

    public function createTp(string $assignmentId, string $parentCpId, string $code, string $title, string $description): TenantLearningOutcome
    {
        [$user, $profile] = $this->actor();

        return DB::transaction(function () use ($assignmentId, $parentCpId, $code, $title, $description, $user, $profile): TenantLearningOutcome {
            $assignment = $this->assignment($assignmentId, $profile);
            $cp = $this->localCp($parentCpId, $assignment, (string) $user->tenant_id);
            $code = strtoupper(trim($code));

            if (TenantLearningOutcome::query()->withoutGlobalScope('tenant')->where('teacher_subject_assignment_id', $assignment->id)->where('parent_cp_id', $cp->id)->where('outcome_type', 'TP')->where('code', $code)->where('version_code', '1')->exists()) {
                throw ValidationException::withMessages(['code' => 'Kode TP sudah digunakan pada CP Induk Mulok ini.']);
            }

            return $this->persistOutcome($assignment, $cp, $user, null, 'TP', $code, $title, $description, null);
        }, 3);
    }

    public function createAtp(string $assignmentId, string $parentTpId, string $code, string $title, string $description, int $sequenceNumber): TenantLearningOutcome
    {
        [$user, $profile] = $this->actor();

        return DB::transaction(function () use ($assignmentId, $parentTpId, $code, $title, $description, $sequenceNumber, $user, $profile): TenantLearningOutcome {
            $assignment = $this->assignment($assignmentId, $profile);
            $parentTp = TenantLearningOutcome::query()->withoutGlobalScope('tenant')
                ->whereKey($parentTpId)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->where('outcome_type', 'TP')
                ->where('metadata->is_local_mulok_outcome', true)
                ->lockForUpdate()
                ->firstOrFail();
            $cp = $this->localCp((string) $parentTp->parent_cp_id, $assignment, (string) $user->tenant_id);
            $code = strtoupper(trim($code));

            if (TenantLearningOutcome::query()->withoutGlobalScope('tenant')->where('teacher_subject_assignment_id', $assignment->id)->where('parent_tp_id', $parentTp->id)->where('outcome_type', 'ATP')->where('code', $code)->where('version_code', '1')->exists()) {
                throw ValidationException::withMessages(['code' => 'Kode ATP sudah digunakan pada TP Mulok ini.']);
            }

            return $this->persistOutcome($assignment, $cp, $user, $parentTp->id, 'ATP', $code, $title, $description, $sequenceNumber);
        }, 3);
    }

    public function publish(string $outcomeId): TenantLearningOutcome
    {
        [$user, $profile] = $this->actor();

        return DB::transaction(function () use ($outcomeId, $user, $profile): TenantLearningOutcome {
            $target = TenantLearningOutcome::query()->withoutGlobalScope('tenant')->whereKey($outcomeId)->where('metadata->is_local_mulok_outcome', true)->firstOrFail();
            $assignment = $this->assignment((string) $target->teacher_subject_assignment_id, $profile);
            $outcome = TenantLearningOutcome::query()->withoutGlobalScope('tenant')
                ->whereKey($outcomeId)
                ->where('teacher_subject_assignment_id', $assignment->id)
                ->where('metadata->is_local_mulok_outcome', true)
                ->lockForUpdate()
                ->firstOrFail();

            $cp = $this->localCp((string) $outcome->parent_cp_id, $assignment, (string) $user->tenant_id);
            if ($outcome->outcome_type === 'ATP') {
                $parentTp = TenantLearningOutcome::query()->withoutGlobalScope('tenant')
                    ->whereKey($outcome->parent_tp_id)
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->where('parent_cp_id', $cp->id)
                    ->where('outcome_type', 'TP')
                    ->where('metadata->is_local_mulok_outcome', true)
                    ->first();
                if (!$parentTp) {
                    throw ValidationException::withMessages(['outcome' => 'Relasi TP induk Mulok tidak valid.']);
                }
            }

            $before = $outcome->only(['status', 'is_current']);
            $outcome->update(['status' => 'PUBLISHED', 'is_current' => true]);
            app(AuditService::class)->log('LOCAL_MULOK_OUTCOME_PUBLISHED', 'TenantLearningOutcome', $outcome->id, $before, [
                'outcome_type' => $outcome->outcome_type,
                'parent_cp_id' => $cp->id,
                'national_cp_modified' => false,
            ]);

            return $outcome->fresh(['parentCp', 'parentTp']);
        }, 3);
    }

    private function actor(): array
    {
        $user = auth()->user();
        abort_unless($user && $user->hasPermission('curriculum.manage'), 403, 'CURRICULUM_PERMISSION_DENIED');
        $profile = app(TeacherPortalAccess::class)->profile($user);

        return [$user, $profile];
    }

    private function assignment(string $assignmentId, $profile): TeacherSubjectAssignment
    {
        $assignment = TeacherSubjectAssignment::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', (string) auth()->user()->tenant_id)
            ->where('teacher_profile_id', $profile->id)
            ->whereKey($assignmentId)
            ->where('status', 'ACTIVE')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->with(['subject', 'rombel.gradeLevel'])
            ->lockForUpdate()
            ->firstOrFail();

        if (!$assignment->rombel?->gradeLevel || (int) $assignment->rombel->gradeLevel->level < 1 || (int) $assignment->rombel->gradeLevel->level > 6) {
            throw ValidationException::withMessages(['assignment' => 'Rombel Muatan Lokal harus memiliki tingkat kelas MI 1–6 yang valid.']);
        }

        return $assignment;
    }

    private function localStructure(TeacherSubjectAssignment $assignment, string $tenantId): array
    {
        $curricula = MultiCurriculum::query()->where('tenant_id', $tenantId)->where('code', 'LOCAL_MULOK')->limit(2)->get();
        if ($curricula->count() > 1) {
            throw ValidationException::withMessages(['assignment' => 'Konteks kurikulum lokal Muatan Lokal ambigu.']);
        }
        $curriculum = $curricula->first() ?: MultiCurriculum::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'LOCAL_MULOK',
            'name' => 'Kurikulum Lokal Muatan Lokal',
            'description' => 'Anchor CP lokal madrasah; terpisah dari registry CP nasional.',
            'status' => 'ACTIVE',
        ]);
        if ((string) $curriculum->tenant_id !== $tenantId) {
            throw ValidationException::withMessages(['assignment' => 'Owner kurikulum lokal tidak cocok dengan instalasi madrasah.']);
        }

        $versions = MultiCurriculumVersion::query()
            ->where('multi_curriculum_id', $curriculum->id)
            ->where('version_code', 'LOCAL_MULOK_V1')
            ->limit(2)->get();
        if ($versions->count() > 1) {
            throw ValidationException::withMessages(['assignment' => 'Versi kurikulum lokal Muatan Lokal ambigu.']);
        }
        $version = $versions->first() ?: MultiCurriculumVersion::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => 'LOCAL_MULOK_V1',
            'title' => 'CP Induk Muatan Lokal',
            'effective_year' => now()->year,
            'status' => 'ACTIVE',
            'verification_status' => 'LOCAL_AUTHORED',
            'is_official' => false,
            'is_editable' => true,
            'metadata' => ['provenance' => 'MADRASAH_LOCAL_MULOK'],
        ]);
        if ((string) $version->tenant_id !== $tenantId) {
            throw ValidationException::withMessages(['assignment' => 'Owner versi kurikulum lokal tidak cocok dengan instalasi madrasah.']);
        }

        $registrations = TenantCurriculumRegistration::query()
            ->withoutGlobalScope('tenant')
            ->where('multi_curriculum_version_id', $version->id)
            ->where('curriculum_owner_id', $tenantId)
            ->limit(2)
            ->get();
        if ($registrations->count() > 1) {
            throw ValidationException::withMessages(['assignment' => 'Registrasi versi kurikulum lokal Muatan Lokal ambigu.']);
        }
        $registration = $registrations->first() ?: TenantCurriculumRegistration::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $tenantId,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        if ((string) $registration->tenant_id !== $tenantId || (string) $registration->curriculum_owner_id !== $tenantId) {
            throw ValidationException::withMessages(['assignment' => 'Registrasi kurikulum lokal tidak cocok dengan instalasi madrasah.']);
        }

        $subjectCode = strtoupper((string) ($assignment->subject?->code ?: substr((string) $assignment->subject_id, 0, 8)));
        $structureCode = 'MULOK_' . substr(preg_replace('/[^A-Z0-9_]/', '_', $subjectCode), 0, 40);
        $structures = MultiCurriculumStructure::query()
            ->where('tenant_id', $tenantId)
            ->where('multi_curriculum_version_id', $version->id)
            ->where('code', $structureCode)
            ->limit(2)->get();
        if ($structures->count() > 1) {
            throw ValidationException::withMessages(['assignment' => 'Struktur mata pelajaran Muatan Lokal ambigu.']);
        }
        $structure = $structures->first() ?: MultiCurriculumStructure::query()->create([
            'tenant_id' => $tenantId,
            'multi_curriculum_version_id' => $version->id,
            'parent_id' => null,
            'node_type' => 'SUBJECT',
            'code' => $structureCode,
            'title' => $assignment->subject->name,
            'sort_order' => 0,
            'status' => 'ACTIVE',
            'verification_status' => 'LOCAL_AUTHORED',
            'is_official' => false,
            'is_editable' => true,
            'metadata' => ['subject_id' => $assignment->subject_id, 'provenance' => 'MADRASAH_LOCAL_MULOK'],
        ]);
        if ((string) $structure->tenant_id !== $tenantId || (string) $structure->multi_curriculum_version_id !== (string) $version->id) {
            throw ValidationException::withMessages(['assignment' => 'Owner struktur Muatan Lokal tidak cocok dengan instalasi madrasah.']);
        }

        return [$version, $structure];
    }

    private function localCp(string $cpId, TeacherSubjectAssignment $assignment, string $tenantId): MultiLearningOutcome
    {
        $cp = MultiLearningOutcome::query()
            ->whereKey($cpId)
            ->where('outcome_type', 'CP')
            ->where('status', 'ACTIVE')
            ->where('is_official', false)
            ->where('is_editable', true)
            ->where('metadata->is_local_mulok_anchor', true)
            ->lockForUpdate()
            ->first();

        if (!$cp
            || (string) $cp->tenant_id !== $tenantId
            || (string) data_get($cp->metadata, 'subject_id') !== (string) $assignment->subject_id
            || (int) data_get($cp->metadata, 'grade_level') !== (int) $assignment->rombel?->gradeLevel?->level) {
            throw ValidationException::withMessages(['parentCpId' => 'CP Induk Mulok tidak ditemukan pada mata pelajaran dan tingkat kelas penugasan ini.']);
        }

        return $cp;
    }

    private function persistOutcome(
        TeacherSubjectAssignment $assignment,
        MultiLearningOutcome $cp,
        $user,
        ?string $parentTpId,
        string $type,
        string $code,
        string $title,
        string $description,
        ?int $sequenceNumber
    ): TenantLearningOutcome {
        $outcome = TenantLearningOutcome::query()->withoutGlobalScope('tenant')->create([
            'tenant_id' => $user->tenant_id,
            'tenant_curriculum_registration_id' => TenantCurriculumRegistration::query()->withoutGlobalScope('tenant')->where('multi_curriculum_version_id', $cp->multi_curriculum_version_id)->where('curriculum_owner_id', $user->tenant_id)->value('id'),
            'multi_curriculum_version_id' => $cp->multi_curriculum_version_id,
            'curriculum_owner_id' => $user->tenant_id,
            'subject_id' => $assignment->subject_id,
            'multi_curriculum_structure_id' => $cp->multi_curriculum_structure_id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $assignment->academic_year_id,
            'semester_id' => $assignment->semester_id,
            'parent_cp_id' => $cp->id,
            'parent_tp_id' => $parentTpId,
            'outcome_type' => $type,
            'code' => $code,
            'title' => trim($title),
            'description' => trim($description),
            'sequence_number' => $sequenceNumber,
            'version_code' => '1',
            'supersedes_id' => null,
            'is_current' => true,
            'status' => 'DRAFT',
            'author_user_id' => $user->id,
            'metadata' => [
                'is_local_mulok_outcome' => true,
                'is_local_authored_outcome' => true,
                'local_cp_code' => $cp->code,
                'provenance' => 'MADRASAH_LOCAL_MULOK',
            ],
        ]);

        app(AuditService::class)->log('LOCAL_MULOK_OUTCOME_CREATED', 'TenantLearningOutcome', $outcome->id, null, [
            'outcome_type' => $type,
            'code' => $outcome->code,
            'parent_cp_id' => $cp->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'national_cp_modified' => false,
        ]);

        return $outcome->load(['parentCp', 'parentTp']);
    }
}
