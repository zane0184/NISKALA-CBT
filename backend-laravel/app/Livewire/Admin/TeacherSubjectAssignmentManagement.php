<?php

namespace App\Livewire\Admin;

use App\Models\AcademicYear;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\MultiCurriculumStructure;
use App\Models\TenantCurriculumSubjectMapping;
use App\Services\Curriculum\IntegratedCurriculumPackageGuard;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class TeacherSubjectAssignmentManagement extends Component
{
    public string $selectedTeacherProfileId = '';
    public string $selectedAcademicYearId = '';
    public string $selectedRombelId = '';
    public string $selectedSemesterId = '';
    public array $selectedSubjectIds = [];
    public string $startsAt = '';
    public string $endsAt = '';
    private bool $bulkCreating = false;

    private function authorizeAcademicManagement(): void
    {
        $user = auth()->user();
        $roles = $user?->roles()->pluck('name')->all() ?? [];

        abort_unless($user && $user->tenant_id && (bool) $user->is_active && count($roles) === 1, 403, 'Akses penugasan ditolak. Akun harus aktif dan memiliki tepat satu role portal.');

        if ($roles[0] === 'GURU') {
            app(\App\Support\Security\TeacherPortalAccess::class)->profile($user);
            return;
        }

        abort_unless(
            $roles[0] === 'ADMIN_MADRASAH' && $user->hasPermission('academic.manage'),
            403,
            'Akses ditolak. Halaman ini hanya tersedia untuk Guru dan Admin Madrasah berizin.'
        );
    }

    private function isTeacherUser(): bool
    {
        $user = auth()->user();

        return $user !== null
            && $user->roles()->count() === 1
            && $user->roles()->where('name', 'GURU')->exists();
    }

    private function authenticatedTeacherProfile(): TeacherProfile
    {
        abort_unless($this->isTeacherUser(), 403, 'Aksi ini hanya tersedia untuk Guru.');

        return app(\App\Support\Security\TeacherPortalAccess::class)->profile(auth()->user());
    }

    public function mount(): void
    {
        $this->authorizeAcademicManagement();
        $this->startsAt = now()->format('Y-m-d\\TH:i');
        $this->endsAt = now()->addMonths(6)->format('Y-m-d\\TH:i');

        if ($this->isTeacherUser()) {
            $this->selectedTeacherProfileId = (string) $this->authenticatedTeacherProfile()->id;
        }

        $activeYear = AcademicYear::withoutGlobalScopes()
            ->where('is_active', true)
            ->orderByDesc('name')
            ->first();

        $this->selectedAcademicYearId = (string) ($activeYear?->id ?? '');
        $this->syncSemesterSelection();
    }

    public function updatedSelectedAcademicYearId(): void
    {
        $this->selectedRombelId = '';
        $this->syncSemesterSelection();
    }

    public function updatedSelectedRombelId(): void
    {
        $rombel = $this->selectedRombelId !== ''
            ? Rombel::withoutGlobalScopes()->whereKey($this->selectedRombelId)->first()
            : null;

        if ($rombel) {
            $this->selectedAcademicYearId = (string) $rombel->academic_year_id;
        }

        $this->syncSemesterSelection();
    }

    private function syncSemesterSelection(): void
    {
        $semester = $this->selectedAcademicYearId !== ''
            ? Semester::withoutGlobalScopes()
                ->where('academic_year_id', $this->selectedAcademicYearId)
                ->where('is_active', true)
                ->orderByRaw("CASE WHEN term = 'GANJIL' THEN 0 ELSE 1 END")
                ->first()
            : null;

        $this->selectedSemesterId = (string) ($semester?->id ?? '');
    }

    private function assignmentTeacherProfile(): TeacherProfile
    {
        if ($this->isTeacherUser()) {
            return $this->authenticatedTeacherProfile();
        }

        return TeacherProfile::withoutGlobalScopes()
            ->whereKey($this->selectedTeacherProfileId)
            ->with('user.roles')
            ->firstOrFail();
    }

    public function createAssignment(): void
    {
        // This page is visible to admins for monitoring, but mutations are teacher-only.
        $teacherProfile = $this->authenticatedTeacherProfile();
        $this->selectedTeacherProfileId = (string) $teacherProfile->id;

        $this->validate([
            'selectedTeacherProfileId' => ['required', 'uuid', Rule::exists('teacher_profiles', 'id')],
            'selectedSubjectIds' => ['required', 'array', 'min:1'],
            'selectedSubjectIds.*' => ['required', 'uuid', 'distinct', Rule::exists('subjects', 'id')],
            'selectedAcademicYearId' => ['required', 'uuid', Rule::exists('academic_years', 'id')],
            'selectedRombelId' => ['required', 'uuid', Rule::exists('rombels', 'id')],
            'selectedSemesterId' => ['required', 'uuid', Rule::exists('semesters', 'id')],
            'startsAt' => ['nullable', 'date'],
            'endsAt' => ['nullable', 'date', 'after_or_equal:startsAt'],
        ]);

        $teacherId = $this->selectedTeacherProfileId;
        $subjectIds = array_values(array_unique($this->selectedSubjectIds));
        $rombelId = $this->selectedRombelId;
        $semesterId = $this->selectedSemesterId;
        $startsAt = $this->startsAt ?: null;
        $endsAt = $this->endsAt ?: null;

        DB::transaction(function () use ($teacherId, $subjectIds, $rombelId, $semesterId, $startsAt, $endsAt): void {
            $teacher = TeacherProfile::withoutGlobalScopes()
                ->whereKey($teacherId)
                ->with('user.roles')
                ->lockForUpdate()
                ->firstOrFail();

            if (!$teacher->user
                || $teacher->user->roles->count() !== 1
                || !$teacher->user->roles->contains('name', 'GURU')
                || !(bool) $teacher->user->is_active
                || $teacher->user->deleted_at !== null) {
                throw ValidationException::withMessages([
                    'selectedTeacherProfileId' => 'Penugasan hanya dapat diberikan kepada akun Guru aktif dengan tepat satu role GURU.',
                ]);
            }

            $rombel = Rombel::withoutGlobalScopes()
                ->whereKey($rombelId)
                ->with(['gradeLevel.phase', 'academicYear'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($rombel->status !== 'ACTIVE' || !$rombel->gradeLevel || !$rombel->gradeLevel->phase) {
                throw ValidationException::withMessages([
                    'selectedRombelId' => 'Rombel harus aktif dan memiliki tingkat kelas serta fase yang valid.',
                ]);
            }

            if ((string) $rombel->academic_year_id !== (string) $this->selectedAcademicYearId) {
                throw ValidationException::withMessages([
                    'selectedAcademicYearId' => 'Tahun ajaran harus sesuai dengan tahun ajaran rombel.',
                ]);
            }

            $semester = Semester::withoutGlobalScopes()->whereKey($semesterId)->firstOrFail();
            if ((string) $semester->academic_year_id !== (string) $rombel->academic_year_id) {
                throw ValidationException::withMessages([
                    'selectedSemesterId' => 'Semester harus berada pada tahun ajaran yang sama dengan rombel.',
                ]);
            }

            $gradeNumber = (int) $rombel->gradeLevel->level;
            $phase = $rombel->gradeLevel->phase;
            $phaseCode = strtoupper(str_replace('FASE_', '', (string) $phase->code));
            if (!in_array($phaseCode, ['A', 'B', 'C'], true) || $gradeNumber < 1 || $gradeNumber > 6) {
                throw ValidationException::withMessages([
                    'selectedRombelId' => 'Fase/kelas rombel belum cocok dengan struktur Fase A, B, C kelas MI 1–6.',
                ]);
            }

            foreach ($subjectIds as $subjectId) {
                $subject = Subject::withoutGlobalScopes()->whereKey($subjectId)->firstOrFail();
                $duplicate = TeacherSubjectAssignment::withoutGlobalScopes()
                    ->where('teacher_profile_id', $teacher->id)
                    ->where('subject_id', $subject->id)
                    ->where('rombel_id', $rombel->id)
                    ->where('academic_year_id', $rombel->academic_year_id)
                    ->where('semester_id', $semester->id)
                    ->where('status', 'ACTIVE')
                    ->exists();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'selectedSubjectIds' => 'Penugasan aktif untuk mapel, rombel, tahun ajaran, dan semester tersebut sudah tersedia.',
                    ]);
                }

                $tenantId = (string) auth()->user()->tenant_id;
                $packageGuard = app(IntegratedCurriculumPackageGuard::class);
                $activePackageRegistrations = $packageGuard->activeIntegratedRegistrations($tenantId);

                if ($activePackageRegistrations->count() > 1) {
                    throw ValidationException::withMessages([
                        'selectedRombelId' => 'Terdapat lebih dari satu registrasi aktif Kurikulum Merdeka + KBC. Admin harus menyelesaikan ambiguitas sebelum penugasan dibuat.',
                    ]);
                }

                $registration = $activePackageRegistrations->count() === 1
                    ? $activePackageRegistrations->first()
                    : null;
                $versionId = $registration?->multi_curriculum_version_id;
                $ownerId = $registration?->curriculum_owner_id;
                $phaseNode = $registration ? MultiCurriculumStructure::query()
                    ->where('tenant_id', (string) $ownerId)
                    ->where('multi_curriculum_version_id', (string) $versionId)
                    ->where('node_type', 'PHASE')
                    ->where('code', 'FASE_'.$phaseCode)
                    ->where('status', 'ACTIVE')
                    ->where('is_official', true)
                    ->where('is_editable', false)
                    ->first() : null;

                $subjectCandidates = ($registration && $phaseNode) ? TenantCurriculumSubjectMapping::query()
                    ->where('tenant_id', $tenantId)
                    ->where('subject_id', (string) $subject->id)
                    ->where('multi_curriculum_version_id', (string) $versionId)
                    ->where('status', 'ACTIVE')
                    ->with('curriculumStructure')
                    ->get()
                    ->filter(fn (TenantCurriculumSubjectMapping $mapping): bool =>
                        $mapping->curriculumStructure
                        && (string) $mapping->curriculumStructure->tenant_id === (string) $ownerId
                        && (string) $mapping->curriculumStructure->multi_curriculum_version_id === (string) $versionId
                        && $mapping->curriculumStructure->node_type === 'SUBJECT'
                        && $mapping->curriculumStructure->status === 'ACTIVE'
                        && $mapping->curriculumStructure->is_official
                        && !$mapping->curriculumStructure->is_editable
                        && (!$phaseNode || (string) $mapping->curriculumStructure->parent_id === (string) $phaseNode->id)
                    )
                    ->values() : collect();
                $subjectNode = $subjectCandidates->count() === 1
                    ? $subjectCandidates->first()->curriculumStructure
                    : null;

                $contextSnapshot = [
                    'registration_id' => $registration?->id,
                    'curriculum_owner_id' => $ownerId,
                    'curriculum_version_id' => $versionId,
                    'curriculum_status' => $registration ? ($subjectNode ? 'BOUND' : 'SUBJECT_MAPPING_PENDING') : 'DEFERRED',
                    'phase' => ['id' => $phase->id, 'code' => $phase->code, 'title' => $phase->name ?? $phase->code],
                    'grade' => ['id' => $rombel->gradeLevel->id, 'code' => $rombel->gradeLevel->code ?? null, 'title' => $rombel->gradeLevel->name, 'level' => $gradeNumber],
                    'subject' => [
                        'local_id' => $subject->id,
                        'local_code' => $subject->code,
                        'local_name' => $subject->name,
                        'official_structure_id' => $subjectNode?->id,
                        'official_code' => $subjectNode?->code,
                        'official_name' => $subjectNode?->title,
                    ],
                    'academic_period' => ['academic_year_id' => $rombel->academic_year_id, 'academic_year_name' => $rombel->academicYear?->name, 'semester_id' => $semester->id, 'semester_name' => $semester->name],
                    'captured_at' => now()->toISOString(),
                ];

                $assignment = TeacherSubjectAssignment::query()->create([
                    'tenant_id' => $tenantId,
                    'teacher_profile_id' => $teacher->id,
                    'created_by' => auth()->id(),
                    'subject_id' => $subject->id,
                    'rombel_id' => $rombel->id,
                    'academic_year_id' => $rombel->academic_year_id,
                    'semester_id' => $semester->id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => 'ACTIVE',
                    'tenant_curriculum_registration_id' => $registration?->id,
                    'multi_curriculum_version_id' => $versionId,
                    'curriculum_owner_id' => $ownerId,
                    'curriculum_context_snapshot' => $contextSnapshot,
                ]);

                app(AuditService::class)->log(
                    'TEACHER_SUBJECT_ASSIGNMENT_CREATED',
                    'TeacherSubjectAssignment',
                    $assignment->id,
                    null,
                    ['teacher_profile_id' => $teacher->id, 'subject_id' => $subject->id, 'rombel_id' => $rombel->id, 'academic_year_id' => $rombel->academic_year_id, 'semester_id' => $semester->id, 'curriculum_context_snapshot' => $contextSnapshot]
                );
            }
        }, 3);

        if (!$this->bulkCreating) {
            $this->reset(['selectedSubjectIds', 'selectedRombelId', 'selectedSemesterId']);
            $this->dispatch('notify', ['type' => 'success', 'message' => count($subjectIds) . ' penugasan Guru berhasil disimpan.']);
        }
    }

    public function createBulkAssignments(): void
    {
        // Enforce the same teacher-only boundary before entering the bulk save flow.
        $this->authenticatedTeacherProfile();
        $this->bulkCreating = true;

        try {
            $this->createAssignment();
        } finally {
            $this->bulkCreating = false;
        }

        $this->reset(['selectedSubjectIds', 'selectedRombelId', 'selectedSemesterId']);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Penugasan Guru berhasil disimpan.']);
    }

    public function deleteAssignment(string $assignmentId): void
    {
        // Admins may view assignments, but cannot mutate them.
        $profile = $this->authenticatedTeacherProfile();
        $tenantId = (string) auth()->user()->tenant_id;

        try {
            DB::transaction(function () use ($assignmentId, $profile, $tenantId): void {
                $assignment = TeacherSubjectAssignment::withoutGlobalScopes()
                    ->where('teacher_profile_id', $profile->id)
                    ->whereKey($assignmentId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $hasOperationalReferences = DB::table('assessments')->where('tenant_id', $tenantId)->where('teacher_subject_assignment_id', $assignment->id)->exists()
                    || DB::table('question_docx_import_batches')->where('tenant_id', $tenantId)->where('teacher_subject_assignment_id', $assignment->id)->exists()
                    || DB::table('question_versions')->where('tenant_id', $tenantId)->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.curriculum_mapping.teacher_subject_assignment_id')) = ?", [$assignment->id])->exists()
                    || DB::table('materials')->where('tenant_id', $tenantId)->where('teacher_subject_assignment_id', $assignment->id)->exists()
                    || DB::table('material_topics')->where('tenant_id', $tenantId)->where('teacher_subject_assignment_id', $assignment->id)->exists();

                if ($hasOperationalReferences) {
                    throw ValidationException::withMessages([
                        'assignment' => 'Penugasan sudah dipakai oleh asesmen, soal, impor DOCX, materi, atau histori CBT sehingga tidak dapat dihapus. Riwayat tetap dipertahankan.',
                    ]);
                }

                $before = ['status' => $assignment->status, 'teacher_profile_id' => $assignment->teacher_profile_id, 'subject_id' => $assignment->subject_id, 'rombel_id' => $assignment->rombel_id];
                $assignment->delete();

                app(AuditService::class)->log('TEACHER_SUBJECT_ASSIGNMENT_DELETED', 'TeacherSubjectAssignment', $assignment->id, $before, ['deleted' => true]);
            }, 3);
        } catch (\Illuminate\Database\QueryException $exception) {
            throw ValidationException::withMessages([
                'assignment' => 'Kelas ini sudah dipakai pada asesmen atau data akademik lain sehingga tidak dapat dihapus. Riwayatnya dipertahankan.',
            ]);
        }

        session()->flash('message', 'Penugasan kelas berhasil dihapus.');
    }

    public function render()
    {
        $this->authorizeAcademicManagement();
        $isTeacher = $this->isTeacherUser();

        if ($isTeacher) {
            $this->selectedTeacherProfileId = (string) $this->authenticatedTeacherProfile()->id;
        }

        $teachers = TeacherProfile::withoutGlobalScopes()
            ->with('user.roles')
            ->orderBy('full_name')
            ->get()
            ->filter(fn (TeacherProfile $profile) => $profile->user
                && $profile->user->roles->count() === 1
                && $profile->user->roles->contains('name', 'GURU'))
            ->values();

        $academicYears = AcademicYear::withoutGlobalScopes()->orderByDesc('is_active')->orderByDesc('name')->get();
        if ($this->selectedAcademicYearId === '' && $academicYears->isNotEmpty()) {
            $this->selectedAcademicYearId = (string) ($academicYears->firstWhere('is_active', true)?->id ?? $academicYears->first()->id);
        }

        $subjects = Subject::withoutGlobalScopes()
            ->where('status', 'ACTIVE')
            ->where('code', '!=', 'MUATAN_LOKAL')
            ->orderBy('name')
            ->get();

        $rombels = Rombel::withoutGlobalScopes()
            ->where('status', 'ACTIVE')
            ->when($this->selectedAcademicYearId !== '', fn ($query) => $query->where('academic_year_id', $this->selectedAcademicYearId))
            ->with(['gradeLevel.phase', 'academicYear'])
            ->orderBy('name')
            ->get();

        $selectedRombel = $this->selectedRombelId !== '' ? $rombels->firstWhere('id', $this->selectedRombelId) : null;
        $yearId = (string) ($selectedRombel?->academic_year_id ?? $this->selectedAcademicYearId);

        $semesters = Semester::withoutGlobalScopes()
            ->when($yearId !== '', fn ($query) => $query->where('academic_year_id', $yearId))
            ->with('academicYear:id,name')
            ->orderByRaw("CASE WHEN term = 'GANJIL' THEN 0 ELSE 1 END")
            ->get();

        $assignments = TeacherSubjectAssignment::withoutGlobalScopes()
            ->when($isTeacher, fn ($query) => $query->where('teacher_profile_id', $this->selectedTeacherProfileId))
            ->with(['teacher.user', 'subject', 'rombel.gradeLevel.phase', 'academicYear', 'semester', 'curriculumVersion'])
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('livewire.admin.teacher-subject-assignment-management', compact(
            'teachers',
            'academicYears',
            'subjects',
            'rombels',
            'semesters',
            'assignments',
            'isTeacher'
        ))->layout($isTeacher ? 'layouts.teacher' : 'layouts.app');
    }
}
