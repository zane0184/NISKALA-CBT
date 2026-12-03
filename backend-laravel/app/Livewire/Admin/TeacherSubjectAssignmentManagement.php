<?php

namespace App\Livewire\Admin;

use App\Models\AcademicYear;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class TeacherSubjectAssignmentManagement extends Component
{
    public string $selectedTeacherProfileId = '';
    public string $selectedSubjectId = '';
    public array $selectedSubjectIds = [];
    private bool $bulkCreating = false;
    public string $selectedRombelId = '';
    public string $selectedSemesterId = '';
    public string $startsAt = '';
    public string $endsAt = '';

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
        return $user !== null && $user->roles()->count() === 1 && $user->roles()->where('name', 'GURU')->exists();
    }

    private function authenticatedTeacherProfile(): TeacherProfile
    {
        abort_unless($this->isTeacherUser(), 403, 'Aksi ini hanya tersedia untuk Guru.');
        return app(\App\Support\Security\TeacherPortalAccess::class)->profile(auth()->user());
    }

    public function mount(): void
    {
        $this->authorizeAcademicManagement();
        $this->startsAt = now()->toDateString();
        $this->endsAt = now()->addMonths(6)->toDateString();

        if ($this->isTeacherUser()) {
            $profile = $this->authenticatedTeacherProfile();
            $this->selectedTeacherProfileId = (string) $profile->id;
        }
    }

    public function updatedSelectedRombelId(): void
    {
        $this->selectedSemesterId = '';
    }

    public function createAssignment(): void
    {
        $this->authorizeAcademicManagement();
        $tenantId = (string) auth()->user()->tenant_id;
        $profile = $this->authenticatedTeacherProfile();
        $this->selectedTeacherProfileId = (string) $profile->id;
        $this->validate([
            'selectedTeacherProfileId' => ['required', 'uuid', Rule::exists('teacher_profiles', 'id')->where('tenant_id', $tenantId)],
            'selectedSubjectId' => ['required', 'uuid', Rule::exists('subjects', 'id')->where('tenant_id', $tenantId)],
            'selectedRombelId' => ['required', 'uuid', Rule::exists('rombels', 'id')->where('tenant_id', $tenantId)],
            'selectedSemesterId' => ['required', 'uuid', Rule::exists('semesters', 'id')->where('tenant_id', $tenantId)],
            'startsAt' => ['required', 'date'],
            'endsAt' => ['required', 'date', 'after_or_equal:startsAt'],
        ]);

        DB::transaction(function () use ($tenantId): void {
            $teacher = TeacherProfile::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($this->selectedTeacherProfileId)
                ->with('user.roles')
                ->lockForUpdate()
                ->firstOrFail();

            if (!$teacher->user
                || $teacher->user->tenant_id !== $tenantId
                || $teacher->user->roles->count() !== 1
                || !$teacher->user->roles->contains('name', 'GURU')
                || !(bool) $teacher->user->is_active
                || $teacher->user->deleted_at !== null) {
                throw ValidationException::withMessages([
                    'selectedTeacherProfileId' => 'Penugasan hanya dapat diberikan kepada akun Guru aktif dengan tepat satu role GURU.',
                ]);
            }

            $subject = Subject::query()->where('tenant_id', $tenantId)->whereKey($this->selectedSubjectId)->firstOrFail();
            $rombel = Rombel::query()->where('tenant_id', $tenantId)->whereKey($this->selectedRombelId)
                ->with(['gradeLevel.phase', 'academicYear'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($rombel->status !== 'ACTIVE' || !$rombel->gradeLevel || !$rombel->gradeLevel->phase) {
                throw ValidationException::withMessages([
                    'selectedRombelId' => 'Rombel harus aktif dan memiliki tingkat kelas serta fase yang valid.',
                ]);
            }

            $semester = Semester::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($this->selectedSemesterId)
                ->firstOrFail();

            if ($semester->academic_year_id !== $rombel->academic_year_id) {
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

            $duplicate = TeacherSubjectAssignment::query()
                ->where('tenant_id', $tenantId)
                ->where('teacher_profile_id', $teacher->id)
                ->where('subject_id', $subject->id)
                ->where('rombel_id', $rombel->id)
                ->where('academic_year_id', $rombel->academic_year_id)
                ->where('semester_id', $semester->id)
                ->where('status', 'ACTIVE')
                ->whereDate('starts_at', '<=', $this->endsAt)
                ->whereDate('ends_at', '>=', $this->startsAt)
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'selectedTeacherProfileId' => 'Penugasan aktif yang sama sudah tersedia untuk Guru, mapel, rombel, tahun ajaran, dan semester ini.',
                ]);
            }

            $contextSnapshot = [
                'registration_id' => null,
                'curriculum_owner_id' => null,
                'curriculum_version_id' => null,
                'curriculum_status' => 'DEFERRED',
                'phase' => [
                    'id' => $phase->id,
                    'code' => $phase->code,
                    'title' => $phase->name ?? $phase->code,
                ],
                'grade' => [
                    'id' => $rombel->gradeLevel->id,
                    'code' => $rombel->gradeLevel->code ?? null,
                    'title' => $rombel->gradeLevel->name,
                    'level' => $gradeNumber,
                ],
                'subject' => [
                    'local_id' => $subject->id,
                    'local_code' => $subject->code,
                    'local_name' => $subject->name,
                    'official_structure_id' => null,
                    'official_code' => null,
                    'official_name' => null,
                ],
                'academic_period' => [
                    'academic_year_id' => $rombel->academic_year_id,
                    'academic_year_name' => $rombel->academicYear?->name,
                    'semester_id' => $semester->id,
                    'semester_name' => $semester->name,
                ],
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
                'starts_at' => $this->startsAt,
                'ends_at' => $this->endsAt,
                'status' => 'ACTIVE',
                'tenant_curriculum_registration_id' => null,
                'multi_curriculum_version_id' => null,
                'curriculum_owner_id' => null,
                'curriculum_context_snapshot' => $contextSnapshot,
            ]);

            app(AuditService::class)->log(
                'TEACHER_SUBJECT_ASSIGNMENT_CREATED',
                'TeacherSubjectAssignment',
                $assignment->id,
                null,
                [
                    'teacher_profile_id' => $teacher->id,
                    'subject_id' => $subject->id,
                    'rombel_id' => $rombel->id,
                    'academic_year_id' => $rombel->academic_year_id,
                    'semester_id' => $semester->id,
                    'curriculum_context_snapshot' => $contextSnapshot,
                ]
            );
        }, 3);

        $this->reset(['selectedTeacherProfileId', 'selectedSubjectId', 'selectedRombelId', 'selectedSemesterId']);
        if (!$this->bulkCreating) {
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Penugasan Guru berhasil disimpan. Metadata kurikulum ditangguhkan sementara.']);
        }
    }

    /**
     * Create several subject assignments for one teacher and rombel atomically.
     * Every subject is still validated by the canonical single-assignment path,
     * including tenant, local phase/grade, active teacher and overlap checks; curriculum provenance is optional.
     */
    public function createBulkAssignments(): void
    {
        $this->authorizeAcademicManagement();
        $tenantId = (string) auth()->user()->tenant_id;
        $profile = $this->authenticatedTeacherProfile();
        $this->selectedTeacherProfileId = (string) $profile->id;
        $this->validate([
            'selectedTeacherProfileId' => ['required', 'uuid', Rule::exists('teacher_profiles', 'id')->where('tenant_id', $tenantId)],
            'selectedSubjectIds' => ['required', 'array', 'min:1'],
            'selectedSubjectIds.*' => ['required', 'uuid', 'distinct', Rule::exists('subjects', 'id')->where('tenant_id', $tenantId)],
            'selectedRombelId' => ['required', 'uuid', Rule::exists('rombels', 'id')->where('tenant_id', $tenantId)],
            'selectedSemesterId' => ['required', 'uuid', Rule::exists('semesters', 'id')->where('tenant_id', $tenantId)],
            'startsAt' => ['required', 'date'],
            'endsAt' => ['required', 'date', 'after_or_equal:startsAt'],
        ]);

        $teacherId = $this->selectedTeacherProfileId;
        $rombelId = $this->selectedRombelId;
        $semesterId = $this->selectedSemesterId;
        $startsAt = $this->startsAt;
        $endsAt = $this->endsAt;
        $subjectIds = array_values(array_unique($this->selectedSubjectIds));
        $createdCount = count($subjectIds);

        $this->bulkCreating = true;
        try {
            DB::transaction(function () use ($teacherId, $rombelId, $semesterId, $startsAt, $endsAt, $subjectIds): void {
                foreach ($subjectIds as $subjectId) {
                    $this->selectedTeacherProfileId = $teacherId;
                    $this->selectedSubjectId = $subjectId;
                    $this->selectedRombelId = $rombelId;
                    $this->selectedSemesterId = $semesterId;
                    $this->startsAt = $startsAt;
                    $this->endsAt = $endsAt;
                    $this->createAssignment();
                }
            }, 3);
        } finally {
            $this->bulkCreating = false;
        }

        $this->reset([
            'selectedTeacherProfileId',
            'selectedSubjectId',
            'selectedSubjectIds',
            'selectedRombelId',
            'selectedSemesterId',
        ]);
        $this->dispatch('notify', [
            'type' => 'success',
            'message' => $createdCount . ' penugasan Guru berhasil disimpan sekaligus.',
        ]);
    }

    /** Delete an unused class/subject assignment while preserving referenced academic history. */
    public function deleteAssignment(string $assignmentId): void
    {
        $this->authorizeAcademicManagement();
        $profile = $this->authenticatedTeacherProfile();
        $tenantId = (string) auth()->user()->tenant_id;

        try {
            DB::transaction(function () use ($assignmentId, $profile, $tenantId): void {
                $assignment = TeacherSubjectAssignment::query()
                    ->where('tenant_id', $tenantId)
                    ->where('teacher_profile_id', $profile->id)
                    ->whereKey($assignmentId)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Several legacy composite foreign keys include nullable curriculum
                // columns. MySQL can skip those composite checks when any component
                // is NULL, so protect CBT references explicitly before deletion.
                $hasOperationalReferences = DB::table('assessments')
                    ->where('tenant_id', $tenantId)
                    ->where('teacher_subject_assignment_id', $assignment->id)
                    ->exists()
                    || DB::table('question_docx_import_batches')
                        ->where('tenant_id', $tenantId)
                        ->where('teacher_subject_assignment_id', $assignment->id)
                        ->exists()
                    || DB::table('question_versions')
                        ->where('tenant_id', $tenantId)
                        ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.curriculum_mapping.teacher_subject_assignment_id')) = ?", [$assignment->id])
                        ->exists()
                    || DB::table('materials')
                        ->where('tenant_id', $tenantId)
                        ->where('teacher_subject_assignment_id', $assignment->id)
                        ->exists()
                    || DB::table('material_topics')
                        ->where('tenant_id', $tenantId)
                        ->where('teacher_subject_assignment_id', $assignment->id)
                        ->exists();

                if ($hasOperationalReferences) {
                    throw ValidationException::withMessages([
                        'assignment' => 'Penugasan sudah dipakai oleh asesmen, soal, impor DOCX, materi, atau histori CBT sehingga tidak dapat dihapus. Riwayat tetap dipertahankan.',
                    ]);
                }

                $before = [
                    'status' => $assignment->status,
                    'teacher_profile_id' => $assignment->teacher_profile_id,
                    'subject_id' => $assignment->subject_id,
                    'rombel_id' => $assignment->rombel_id,
                ];

                // FK restrictions protect assignments already referenced by academic/exam history.
                $assignment->delete();

                app(AuditService::class)->log(
                    'TEACHER_SUBJECT_ASSIGNMENT_DELETED',
                    'TeacherSubjectAssignment',
                    $assignment->id,
                    $before,
                    ['deleted' => true]
                );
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
        $tenantId = (string) auth()->user()->tenant_id;
        $isTeacher = $this->isTeacherUser();
        if ($isTeacher) {
            $profile = $this->authenticatedTeacherProfile();
            $this->selectedTeacherProfileId = (string) $profile->id;
        }

        $teachers = $isTeacher
            ? TeacherProfile::query()->where('tenant_id', $tenantId)->whereKey($this->selectedTeacherProfileId)->get()
            : TeacherProfile::query()
                ->where('tenant_id', $tenantId)
                ->with('user.roles')
                ->orderBy('full_name')
                ->get()
                ->filter(fn (TeacherProfile $profile) => $profile->user
                    && $profile->user->tenant_id === $tenantId
                    && $profile->user->roles->count() === 1
                    && $profile->user->roles->contains('name', 'GURU'))
                ->values();

        $subjects = Subject::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'ACTIVE')
            ->where('code', '!=', 'MUATAN_LOKAL')
            ->orderBy('name')
            ->get();
        $rombels = Rombel::query()->where('tenant_id', $tenantId)->where('status', 'ACTIVE')->with(['gradeLevel.phase', 'academicYear'])->orderBy('name')->get();
        $selectedRombel = $this->selectedRombelId !== ''
            ? $rombels->firstWhere('id', $this->selectedRombelId)
            : null;
        $semesters = Semester::query()
            ->where('tenant_id', $tenantId)
            ->when($selectedRombel, fn ($query) => $query->where('academic_year_id', $selectedRombel->academic_year_id))
            ->with('academicYear:id,name')
            ->orderByDesc(AcademicYear::select('name')->whereColumn('academic_years.id', 'semesters.academic_year_id'))
            ->orderByRaw("CASE WHEN term = 'GANJIL' THEN 0 ELSE 1 END")
            ->get();
        $assignments = TeacherSubjectAssignment::query()
            ->where('tenant_id', $tenantId)
            ->when($isTeacher, fn ($query) => $query->where('teacher_profile_id', $this->selectedTeacherProfileId))
            ->with(['teacher.user', 'subject', 'rombel.gradeLevel.phase', 'academicYear', 'semester', 'curriculumVersion'])
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('livewire.admin.teacher-subject-assignment-management', compact(
            'teachers',
            'subjects',
            'rombels',
            'semesters',
            'assignments',
            'isTeacher'
        ))->layout($isTeacher ? 'layouts.teacher' : 'layouts.app');
    }
}
