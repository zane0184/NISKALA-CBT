<?php

namespace App\Livewire\Admin;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\AssessmentTaxonomyOption;
use App\Models\Assessment;
use App\Models\Material;
use App\Models\MaterialTopic;
use App\Models\Exam;
use App\Models\ExamParticipant;
use App\Models\ExamAttempt;
use App\Services\ExamAttemptControlService;
use App\Models\QuestionVersion;
use App\Models\Rombel;
use App\Models\StudentProfile;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\TeacherSubjectAssignment;
use App\Models\User;
use App\Services\ExamSnapshotService;
use App\Services\TeacherPortal\TeacherPortalDataService;
use App\Services\TeacherPortal\TeacherCurriculumContextService;
use App\Services\TeacherPortal\AssessmentCurriculumMappingService;
use App\Services\AuditService;
use App\Support\Security\TeacherAccess;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Throwable;
use Livewire\Component;
use Livewire\WithPagination;

class ExamManagement extends Component
{
    use WithPagination;

    public $search = '';
    public $statusFilter = '';
    public string $pageMode = 'schedule';
    public string $activeStatusTab = 'ALL';
    public ?string $detailExamId = null;
    public ?string $participantsExamId = null;
    public ?string $rescheduleExamId = null;
    public ?string $pendingStopExamId = null;
    public string $stopMode = 'complete';
    public string $rescheduleStartAt = '';
    public string $rescheduleEndAt = '';
    public int $rescheduleDurationMinutes = 60;

    public function boot(): void
    {
        $this->assertCanAccess();
    }

    public function mount(?string $mode = null): void
    {
        $this->pageMode = in_array($mode, ['results', 'analytics'], true) ? $mode : 'schedule';
        $this->assertCanAccess();
    }

    private function assertCanAccess(): void
    {
        $user = auth()->user();
        abort_unless($user, 403, 'Manajemen ujian hanya dapat diakses Guru sesuai penugasan.');

        // Do not trust a previously loaded role relation after role changes.
        $user->unsetRelation('roles');
        abort_unless($user->hasPermission('exam.manage'), 403, 'Manajemen ujian hanya dapat diakses Guru sesuai penugasan.');

        // Reuse the canonical Portal Guru boundary: exactly one GURU role
        // and exactly one TeacherProfile bound to the authenticated user.
        app(TeacherPortalAccess::class)->profile($user);

        // A valid profile without an active academic assignment is not enough
        // to enter the subject-scoped Guru management screens.
    }

    // Modal State
    public $showModal = false;
    public $editingExamId = null;
    public int $previewQuestionCount = 0;
    public bool $canPreviewCurrentExam = false;
    public string $deliveryMode = 'SEMI_ONLINE';
    public bool $requireCamera = false;
    public bool $isSchoolWide = false;

    public $title = '';
    public bool $titleManuallyEdited = false;
    public $instructions = 'Kerjakan soal dengan jujur dan teliti.';
    public $selectedSubjectId = '';
    public $selectedAssignmentId = '';
    public $activityName = '';
    public $selectedActivityPreset = '';
    public $manualActivityName = '';
    public $assessmentPurpose = '';
    public $autoFilledAssessmentPurpose = '';

    private const ACTIVITY_PURPOSES = [
        'Asesmen Harian / Sumatif Lingkup Materi' => 'Mengukur ketercapaian tujuan pembelajaran pada materi yang telah dipelajari, mengidentifikasi penguasaan konsep, serta menjadi dasar tindak lanjut pembelajaran dan perbaikan.',
        'Asesmen Sumatif Tengah Semester / ASTS' => 'Menilai ketercapaian kompetensi dan tujuan pembelajaran pada lingkup materi selama pertengahan semester, serta memberikan gambaran kemajuan belajar peserta didik.',
        'Asesmen Sumatif Akhir Semester / ASAS' => 'Menilai ketercapaian tujuan pembelajaran dan kompetensi peserta didik pada akhir semester sebagai bahan pelaporan hasil belajar dan perencanaan tindak lanjut.',
        'Asesmen Sumatif Akhir Tahun / ASAT' => 'Menilai ketercapaian tujuan pembelajaran selama satu tahun pembelajaran sebagai bahan evaluasi hasil belajar dan pertimbangan tindak lanjut pendidikan.',
        'Asesmen Madrasah / AM' => 'Mengukur pencapaian kompetensi lulusan madrasah berdasarkan capaian pembelajaran yang telah ditetapkan sebagai salah satu bahan evaluasi akhir jenjang.',
        'Simulasi TKA' => 'Membiasakan peserta didik dengan bentuk, alur, dan kondisi pelaksanaan Tes Kemampuan Akademik (TKA), sekaligus memetakan kesiapan awal dan kebutuhan penguatan belajar.',
        'Uji Coba TKA' => 'Menguji kesiapan teknis dan pelaksanaan Tes Kemampuan Akademik (TKA), memeriksa pemahaman peserta didik terhadap prosedur, serta mengidentifikasi kendala sebelum pelaksanaan sebenarnya.',
        'Try Out TKA' => 'Mengukur kesiapan akademik peserta didik kelas V dan VI Madrasah Ibtidaiyah melalui latihan soal dan kondisi pelaksanaan TKA, memetakan penguasaan literasi dan numerasi, serta menjadi dasar penguatan pembelajaran sebelum TKA.',
        'Try Out AM' => 'Melatih kesiapan peserta didik menghadapi Asesmen Madrasah melalui latihan terstruktur, memetakan penguasaan kompetensi lintas materi, serta menentukan penguatan belajar sebelum asesmen akhir jenjang.',
    ];

    public static function activityPurposeFor(string $activityName): ?string
    {
        return self::ACTIVITY_PURPOSES[$activityName] ?? null;
    }

    public static function isTkaEligibleGradeName(?string $gradeName): bool
    {
        if ($gradeName === null) {
            return false;
        }

        return (bool) preg_match('/^(?:kelas|grade|tingkat)?\\s*(?:5|6|v|vi)$/iu', trim($gradeName));
    }

    private function activeAssignmentForCurrentTeacher(): ?TeacherSubjectAssignment
    {
        $profile = app(TeacherPortalAccess::class)->profile(auth()->user());

        return TeacherSubjectAssignment::query()
            ->where('teacher_profile_id', $profile->id)
            ->whereKey($this->selectedAssignmentId)
            ->where('status', 'ACTIVE')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
            ->with('rombel.gradeLevel')
            ->first();
    }

    public function updatedSelectedActivityPreset($value): void
    {
        if ($value === '__MANUAL__') {
            $this->activityName = trim((string) $this->manualActivityName);
            $this->syncAutoExamTitle();
            return;
        }

        if (in_array($value, ['Simulasi TKA', 'Uji Coba TKA', 'Try Out TKA'], true)) {
            $assignment = $this->activeAssignmentForCurrentTeacher();

            // The activity may be selected before the class. Defer grade
            // eligibility validation until an assignment is actually chosen.
            if ($assignment !== null
                && !self::isTkaEligibleGradeName($assignment?->rombel?->gradeLevel?->name)) {
                $this->selectedActivityPreset = '';
                $this->activityName = '';
                return;
            }
        }

        $this->activityName = (string) $value;
        $this->syncAssessmentPurposeFromActivity();
        $this->syncAutoExamTitle();
    }

    public function updatedTitle(): void
    {
        $this->titleManuallyEdited = true;
    }

    private function buildAutoExamTitle(?TeacherSubjectAssignment $assignment, ?string $activityName = null): ?string
    {
        $activityName = trim((string) ($activityName ?? $this->activityName));
        if (!$assignment || $activityName === '') {
            return null;
        }

        $assignment->loadMissing(['subject', 'rombel.gradeLevel']);
        $subject = trim((string) ($assignment->subject?->name ?? ''));
        $rombelName = trim((string) ($assignment->rombel?->name ?? ''));
        $gradeName = trim((string) ($assignment->rombel?->gradeLevel?->name ?? ''));
        if (preg_match('/^(?:kelas[[:space:]]*)?([0-9]+)[[:space:]]*[- ]?[[:space:]]*([a-z])$/iu', $rombelName, $classMatch) === 1) {
            $class = 'Kelas ' . $classMatch[1] . '-' . strtoupper($classMatch[2]);
        } elseif ($gradeName !== '' && $rombelName !== '' && stripos($rombelName, $gradeName) === false) {
            $class = rtrim($gradeName) . '-' . $rombelName;
        } else {
            $class = $rombelName !== '' ? $rombelName : $gradeName;
        }

        return $subject !== '' && $class !== ''
            ? $activityName . ' ' . $subject . ' - ' . $class
            : null;
    }

    private function syncAutoExamTitle(?TeacherSubjectAssignment $assignment = null): void
    {
        if ($this->titleManuallyEdited || trim((string) $this->activityName) === '' || ($assignment === null && trim((string) $this->selectedAssignmentId) === '')) {
            return;
        }

        $assignment ??= $this->activeAssignmentForCurrentTeacher();
        $generatedTitle = $this->buildAutoExamTitle($assignment);
        if ($generatedTitle !== null) {
            $this->title = $generatedTitle;
        }
    }

    private function syncAssessmentPurposeFromActivity(): void
    {
        $purpose = self::activityPurposeFor(trim((string) $this->activityName));

        if ($purpose !== null
            && (trim((string) $this->assessmentPurpose) === ''
                || $this->assessmentPurpose === $this->autoFilledAssessmentPurpose)) {
            $this->assessmentPurpose = $purpose;
            $this->autoFilledAssessmentPurpose = $purpose;
        }
    }

    public function updatedManualActivityName($value): void
    {
        if ($this->selectedActivityPreset === '__MANUAL__') {
            $this->activityName = trim((string) $value);
            $this->syncAutoExamTitle();
        }
    }

    public function updatedSelectedAssessmentFunctionOptionId($value): void
    {
        $option = $value !== ''
            ? AssessmentTaxonomyOption::query()->whereKey($value)->where('dimension', 'FUNCTION')->first()
            : null;

        // An activity-specific purpose takes precedence over the generic
        // taxonomy purpose regardless of which dropdown the Guru changes first.
        $purpose = self::activityPurposeFor(trim((string) $this->activityName))
            ?? match ($option?->code) {
                'FORMATIF' => 'Memantau proses dan kemajuan belajar peserta didik, mengidentifikasi kebutuhan belajar, serta memberikan umpan balik untuk memperbaiki proses pembelajaran.',
                'SUMATIF' => 'Menilai ketercapaian tujuan pembelajaran dan kompetensi peserta didik pada akhir lingkup atau periode pembelajaran sebagai bahan pelaporan dan tindak lanjut.',
                'DIAGNOSTIK' => 'Mengidentifikasi kesiapan, kebutuhan, kekuatan, dan kesulitan belajar peserta didik sebagai dasar penyesuaian strategi pembelajaran.',
                default => null,
            };

        if ($purpose !== null
            && (trim((string) $this->assessmentPurpose) === ''
                || $this->assessmentPurpose === $this->autoFilledAssessmentPurpose)) {
            $this->assessmentPurpose = $purpose;
            $this->autoFilledAssessmentPurpose = $purpose;
        }
    }
    public $assessmentOrigin = 'INTERNAL';
    public $externalProgramName = '';
    public $selectedAssessmentFunctionOptionId = '';
    public $selectedAssessmentScopeOptionId = '';
    public $selectedInstrumentTypeOptionId = '';
    public $selectedDeliveryModeOptionId = '';
    public array $selectedCpIds = [];
    public array $selectedOutcomeIds = [];
    public $selectedMaterialId = '';
    public $selectedMaterialTopicId = '';
    public $selectedSemesterId = '';
    public $confirmAllStudents = false;
    public $durationMinutes = 60;
    public $attemptLimit = 1;
    public $requireToken = true;
    public $shuffleQuestions = false;
    public $shuffleOptions = false;
    public $startAt = '';
    public $endAt = '';

    public function openCreateModal(): void
    {
        $this->assertCanAccess();
        $this->reset([
            'editingExamId', 'title', 'instructions', 'selectedSubjectId',
            'selectedAssignmentId', 'selectedSemesterId',
            'activityName', 'selectedActivityPreset', 'manualActivityName', 'assessmentPurpose', 'autoFilledAssessmentPurpose', 'externalProgramName',
            'selectedAssessmentFunctionOptionId', 'selectedAssessmentScopeOptionId',
            'selectedInstrumentTypeOptionId', 'selectedDeliveryModeOptionId',
            'selectedCpIds', 'selectedOutcomeIds', 'selectedMaterialId',
            'selectedMaterialTopicId', 'previewQuestionCount', 'canPreviewCurrentExam',
        ]);
        $this->resetPage('questionPickerPage');
        $this->titleManuallyEdited = false;
        $this->assessmentOrigin = 'INTERNAL';
        $this->deliveryMode = 'SEMI_ONLINE';
        $this->requireCamera = false;
        $this->isSchoolWide = false;
        $this->durationMinutes = 60;
        $this->attemptLimit = 1;
        // Preserve source order by default. Randomization is an explicit Guru choice.
        $this->shuffleQuestions = false;
        $this->shuffleOptions = false;
        $this->startAt = now('Asia/Jakarta')->addDay()->startOfHour()->format('Y-m-d\TH:i');
        $this->endAt = now('Asia/Jakarta')->addDay()->addHours(2)->startOfHour()->format('Y-m-d\TH:i');
        $this->showModal = true;
    }

    public function openEditModal($examId): void
    {
        $this->assertCanAccess();
        $exam = Exam::query()
            ->with([
                'assessment.curriculumMappings',
                'assessment.assessmentFunctionOption',
                'assessment.assessmentScopeOption',
                'assessment.instrumentTypeOption',
                'assessment.deliveryModeOption',
                'snapshots' => fn ($query) => $query->orderBy('sequence')->orderBy('id'),
            ])
            ->findOrFail($examId);
        Gate::authorize('update', $exam);
        abort_unless(TeacherAccess::canManageExam(auth()->user(), $exam), 403, 'Ujian berada di luar penugasan Guru ini.');
        abort_unless($exam->canBeEdited(), 403, 'Ujian yang telah diterbitkan tidak dapat diedit.');

        $assessment = $exam->assessment;
        abort_unless($assessment && $assessment->teacher_subject_assignment_id, 409, 'Asesmen lama belum terikat ke penugasan Guru. Buat asesmen baru melalui penugasan Guru yang aktif.');

        $this->editingExamId = $exam->id;
        $this->deliveryMode = in_array($exam->delivery_mode, ['ONLINE', 'SEMI_ONLINE'], true) ? $exam->delivery_mode : 'ONLINE';
        $this->requireCamera = (bool) $exam->require_camera;
        $this->isSchoolWide = (bool) $exam->is_school_wide;
        $this->previewQuestionCount = $exam->snapshots->count();
        $this->canPreviewCurrentExam = Gate::allows('preview', $exam);
        $this->title = $exam->title;
        $this->titleManuallyEdited = true;
        $this->instructions = $exam->instructions ?? '';
        $this->selectedAssignmentId = $assessment->teacher_subject_assignment_id;
        $this->selectedSubjectId = $assessment->subject_id;
        $this->selectedSemesterId = $assessment->semester_id;
        $savedActivityName = $assessment->activity_name ?? '';
        $this->selectedActivityPreset = self::activityPurposeFor($savedActivityName) !== null
            ? $savedActivityName
            : '__MANUAL__';
        $this->manualActivityName = $this->selectedActivityPreset === '__MANUAL__' ? $savedActivityName : '';
        $this->activityName = $savedActivityName;
        // Treat an existing generated title as automatic so a subject change
        // refreshes it; preserve titles that differ because a user customized them.
        $savedAssignment = $this->activeAssignmentForCurrentTeacher();
        $savedGeneratedTitle = $this->buildAutoExamTitle($savedAssignment, $savedActivityName);
        $this->titleManuallyEdited = $savedGeneratedTitle === null
            || trim((string) $this->title) !== $savedGeneratedTitle;
        $this->assessmentPurpose = $assessment->description ?? '';
        $this->autoFilledAssessmentPurpose = '';
        $this->assessmentOrigin = $assessment->assessment_origin ?? 'INTERNAL';
        $this->externalProgramName = $assessment->external_program_name ?? '';
        $this->selectedAssessmentFunctionOptionId = $assessment->assessment_function_option_id ?? '';
        $this->selectedAssessmentScopeOptionId = $assessment->assessment_scope_option_id ?? '';
        $this->selectedInstrumentTypeOptionId = $assessment->instrument_type_option_id ?? '';
        $this->selectedDeliveryModeOptionId = $assessment->delivery_mode_option_id ?? '';
        $this->selectedCpIds = $assessment->curriculumMappings->pluck('multi_learning_outcome_id')->unique()->values()->all();
        $this->selectedOutcomeIds = $assessment->curriculumMappings->pluck('tenant_learning_outcome_id')->filter()->unique()->values()->all();
        $firstMapping = $assessment->curriculumMappings->first();
        $this->selectedMaterialId = $firstMapping?->material_id ?? '';
        $this->selectedMaterialTopicId = $firstMapping?->material_topic_id ?? '';
        $this->durationMinutes = (int) floor($exam->duration_seconds / 60);
        $this->attemptLimit = $exam->attempt_limit;
        $this->shuffleQuestions = (bool) $exam->shuffle_questions;
        $this->shuffleOptions = (bool) $exam->shuffle_options;
        $this->startAt = $exam->start_at?->format('Y-m-d\TH:i');
        $this->endAt = $exam->end_at?->format('Y-m-d\TH:i');
        $this->showModal = true;
    }

    public function updatedSelectedAssignmentId($value): void
    {
        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);
        $assignment = TeacherSubjectAssignment::query()
            ->where('teacher_profile_id', $profile->id)
            ->whereKey($value)
            ->where('status', 'ACTIVE')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
            ->with(['subject', 'rombel.gradeLevel'])
            ->first();

        $this->selectedSubjectId = $assignment?->subject_id ?? '';
        $this->selectedSemesterId = $assignment?->semester_id ?? '';
        $this->syncAutoExamTitle($assignment);

        $curriculumContext = $assignment
            ? app(TeacherCurriculumContextService::class)->forAssignment($assignment)
            : [];
        $this->selectedCpIds = collect($curriculumContext['cp_options'] ?? [])
            ->pluck('id')->filter()->unique()->values()->all();
        $this->selectedOutcomeIds = collect($curriculumContext['teacher_outcomes'] ?? [])
            ->filter(fn (array $outcome) => in_array($outcome['outcome_type'] ?? null, ['TP', 'ATP'], true)
                && ($outcome['status'] ?? null) === 'PUBLISHED'
                && ($outcome['is_current'] ?? false) === true)
            ->pluck('id')->filter()->unique()->values()->all();
        if (in_array($this->selectedActivityPreset, ['Simulasi TKA', 'Uji Coba TKA', 'Try Out TKA'], true)) {
            if (!self::isTkaEligibleGradeName($assignment?->rombel?->gradeLevel?->name)) {
                $this->selectedActivityPreset = '';
                $this->activityName = '';

                if ($this->assessmentPurpose === $this->autoFilledAssessmentPurpose) {
                    $this->assessmentPurpose = '';
                    $this->autoFilledAssessmentPurpose = '';
                }
            } else {
                $this->syncAssessmentPurposeFromActivity();
            }
        }
        $this->selectedMaterialId = '';
        $this->selectedMaterialTopicId = '';
        // A preview belongs to the exact saved assignment snapshot. Do not
        // leave an old preview link active after the form scope changes.
        $this->previewQuestionCount = 0;
        $this->canPreviewCurrentExam = false;
    }

    public function updatedSelectedMaterialId(): void
    {
        $this->selectedMaterialTopicId = '';
    }

    public function updatedDeliveryMode($value): void
    {
        if (!in_array($value, ['ONLINE', 'SEMI_ONLINE'], true)) {
            $this->deliveryMode = 'SEMI_ONLINE';
        }

        $this->requireCamera = $this->deliveryMode === 'ONLINE';
    }

    public function createExam()
    {
        return $this->saveExam();
    }

    public function saveExam(): void
    {
        $this->assertCanAccess();
        $wasEditing = filled($this->editingExamId);

        $this->activityName = $this->selectedActivityPreset === '__MANUAL__'
            ? trim((string) $this->manualActivityName)
            : trim((string) ($this->selectedActivityPreset !== '' ? $this->selectedActivityPreset : $this->activityName));

        // School-wide mode is a database policy; never trust mutable Livewire state.
        $persistedExam = $this->editingExamId ? Exam::query()->findOrFail($this->editingExamId) : null;
        if ($persistedExam) {
            Gate::authorize('update', $persistedExam);
            abort_unless(TeacherAccess::canManageExam(auth()->user(), $persistedExam), 403, 'Ujian berada di luar penugasan Guru ini.');
            abort_unless($persistedExam->canBeEdited(), 403, 'Ujian yang telah diterbitkan tidak dapat diedit.');
        }
        if ($persistedExam?->is_school_wide) {
            $this->deliveryMode = (string) $persistedExam->delivery_mode;
            $this->requireCamera = (bool) $persistedExam->require_camera;
            $this->isSchoolWide = true;
        } else {
            $this->isSchoolWide = false;
            if (!in_array($this->deliveryMode, ['SEMI_ONLINE', 'ONLINE'], true)) {
                throw ValidationException::withMessages(['deliveryMode' => 'Mode pelaksanaan ujian tidak valid.']);
            }
            $this->requireCamera = $this->deliveryMode === 'ONLINE';
        }

        $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'selectedAssignmentId' => ['required', 'uuid'],
            'activityName' => ['nullable', 'string', 'max:255'],
            'assessmentPurpose' => ['nullable', 'string', 'max:5000'],
            'assessmentOrigin' => ['required', 'in:INTERNAL,EXTERNAL'],
            'externalProgramName' => ['nullable', 'string', 'max:255', 'required_if:assessmentOrigin,EXTERNAL'],
            'selectedAssessmentFunctionOptionId' => ['required', 'uuid'],
            'selectedAssessmentScopeOptionId' => ['required', 'uuid'],
            'selectedInstrumentTypeOptionId' => ['required', 'uuid'],
            'selectedDeliveryModeOptionId' => ['required', 'uuid'],
            'selectedCpIds' => ['nullable', 'array'],
            'selectedCpIds.*' => ['required', 'uuid', 'distinct'],
            'selectedOutcomeIds' => ['nullable', 'array'],
            'selectedOutcomeIds.*' => ['required', 'uuid', 'distinct'],
            'selectedMaterialId' => ['nullable', 'uuid'],
            'selectedMaterialTopicId' => ['nullable', 'uuid'],
            'instructions' => ['nullable', 'string', 'max:10000'],
            'durationMinutes' => ['required', 'integer', 'min:1', 'max:600'],
            'attemptLimit' => ['required', 'integer', 'min:1', 'max:10'],
            'deliveryMode' => ['required', 'in:SEMI_ONLINE,ONLINE'],
            'startAt' => ['required', 'date_format:Y-m-d\TH:i'],
            'endAt' => ['required', 'date_format:Y-m-d\TH:i'],
        ]);

        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);
        $tenantId = (string) $user->tenant_id;

        $assignment = TeacherSubjectAssignment::query()
            ->where('teacher_profile_id', $profile->id)
            ->whereKey($this->selectedAssignmentId)
            ->where('status', 'ACTIVE')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
            ->with(['subject', 'rombel.gradeLevel.phase', 'academicYear', 'semester', 'curriculumVersion.source'])
            ->firstOrFail();

        $assignmentGrade = $assignment->rombel?->gradeLevel;
        $assignmentPhase = $assignmentGrade?->phase;
        if (in_array($this->activityName, ['Simulasi TKA', 'Uji Coba TKA', 'Try Out TKA'], true)
            && !self::isTkaEligibleGradeName($assignmentGrade?->name)) {
            throw ValidationException::withMessages([
                'selectedActivityPreset' => 'Simulasi, uji coba, dan try out TKA hanya tersedia untuk penugasan Kelas 5 atau Kelas 6.',
            ]);
        }
        if (!$assignment->subject
            || !$assignment->rombel
            || !$assignmentGrade
            || !$assignmentPhase
            || (string) $assignment->rombel->academic_year_id !== (string) $assignment->academic_year_id
            || (string) $assignment->semester?->academic_year_id !== (string) $assignment->academic_year_id) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'selectedAssignmentId' => 'Penugasan tidak memiliki relasi mapel, kelas, rombel, tahun ajaran, dan semester yang konsisten dalam madrasah ini.',
            ]);
        }

        // Curriculum registration and CP/TP metadata are optional for CBT operations.
        // Keep any existing assignment curriculum metadata, but never block exam creation on it.

        $startAt = \Illuminate\Support\Carbon::createFromFormat('Y-m-d\TH:i', $this->startAt, 'Asia/Jakarta');
        $endAt = \Illuminate\Support\Carbon::createFromFormat('Y-m-d\TH:i', $this->endAt, 'Asia/Jakarta');
        if (!$startAt || !$endAt || $startAt->lt(now('Asia/Jakarta'))) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'startAt' => 'Waktu mulai harus menggunakan WIB dan tidak boleh lebih awal dari waktu server saat ini.',
            ]);
        }
        if ($endAt->lte($startAt)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'endAt' => 'Waktu selesai harus lebih akhir daripada waktu mulai.',
            ]);
        }
        if (($assignment->starts_at && $startAt->toDateString() < $assignment->starts_at->toDateString())
            || ($assignment->ends_at && $endAt->toDateString() > $assignment->ends_at->toDateString())) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'startAt' => 'Jadwal ujian harus berada di dalam masa penugasan Guru.',
            ]);
        }

        $taxonomyOwnerId = Tenant::SYSTEM_TENANT_ID;
        $functionOption = AssessmentTaxonomyOption::query()
            ->where('tenant_id', $taxonomyOwnerId)->whereKey($this->selectedAssessmentFunctionOptionId)
            ->where('dimension', 'FUNCTION')->where('status', 'ACTIVE')->where('is_selectable', true)
            ->where('is_official', true)->where('is_editable', false)->firstOrFail();
        $scopeOption = AssessmentTaxonomyOption::query()
            ->where('tenant_id', $taxonomyOwnerId)->whereKey($this->selectedAssessmentScopeOptionId)
            ->where('dimension', 'SCOPE')->where('status', 'ACTIVE')->where('is_selectable', true)
            ->where('is_official', true)->where('is_editable', false)->firstOrFail();
        $instrumentOption = AssessmentTaxonomyOption::query()
            ->where('tenant_id', $taxonomyOwnerId)->whereKey($this->selectedInstrumentTypeOptionId)
            ->where('dimension', 'INSTRUMENT')->where('status', 'ACTIVE')->where('is_selectable', true)
            ->where('is_official', true)->where('is_editable', false)->firstOrFail();
        $deliveryOption = AssessmentTaxonomyOption::query()
            ->where('tenant_id', $taxonomyOwnerId)->whereKey($this->selectedDeliveryModeOptionId)
            ->where('dimension', 'DELIVERY_MODE')->where('status', 'ACTIVE')->where('is_selectable', true)
            ->where('is_official', true)->where('is_editable', false)->firstOrFail();

        if ($instrumentOption->code !== 'TES_TERTULIS' || $deliveryOption->code !== 'CBT') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'selectedDeliveryModeOptionId' => 'Pembuat ujian CBT hanya menerima instrumen tes tertulis dengan mode CBT. Praktik, proyek, portofolio, dan observasi dicatat sebagai asesmen non-CBT.',
            ]);
        }

        // Question versions are resolved only after the exact assignment is locked in the transaction.
        $selectedVersionIds = [];

        $exam = null;
        $assessment = null;
        DB::transaction(function () use (
            $user, $tenantId, $assignment, $taxonomyOwnerId, $functionOption, $scopeOption,
            $instrumentOption, $deliveryOption, $startAt, $endAt,
            &$selectedVersionIds, &$exam, &$assessment
        ): void {
            $lockedAssignment = TeacherSubjectAssignment::query()
                    ->where('teacher_profile_id', $assignment->teacher_profile_id)
                ->whereKey($assignment->id)
                ->where('status', 'ACTIVE')
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
                ->with(['subject', 'rombel.gradeLevel.phase'])
                ->lockForUpdate()
                ->firstOrFail();

            // Fail closed if the assignment changed between validation and transaction lock.
            abort_unless(
                (string) $lockedAssignment->subject_id === (string) $assignment->subject_id
                && (string) $lockedAssignment->rombel_id === (string) $assignment->rombel_id
                && (string) $lockedAssignment->academic_year_id === (string) $assignment->academic_year_id
                && (string) $lockedAssignment->semester_id === (string) $assignment->semester_id,
                409,
                'Konteks penugasan berubah saat ujian disimpan. Muat ulang form dan pilih penugasan kembali.'
            );

            $lockedGrade = $lockedAssignment->rombel?->gradeLevel;
            $lockedPhase = $lockedGrade?->phase;
            abort_unless(
                $lockedAssignment->subject
                && $lockedAssignment->rombel
                && $lockedGrade
                && $lockedPhase
                && (string) $lockedAssignment->rombel->academic_year_id === (string) $lockedAssignment->academic_year_id,
                409,
                'Relasi mapel, kelas, rombel, dan tahun ajaran penugasan tidak konsisten. Ujian dibatalkan.'
            );

            // Resolve every currently eligible PUBLISHED/current question again
            // under the locked assignment. Browser state never chooses snapshot IDs.
            $selectedVersionIds = $this->eligibleQuestionVersionsQuery($lockedAssignment)
                ->lockForUpdate()
                ->pluck('question_versions.id')
                ->map(fn ($id) => (string) $id)
                ->all();

            // Drafts may be saved with no eligible published questions. The snapshot
            // service clears an old snapshot only while this exam remains an editable draft.
            $assessmentAttributes = [
                'tenant_id' => $tenantId,
                'teacher_subject_assignment_id' => $lockedAssignment->id,
                'subject_id' => $lockedAssignment->subject_id,
                'academic_year_id' => $lockedAssignment->academic_year_id,
                'semester_id' => $lockedAssignment->semester_id,
                'assessment_type' => $functionOption->code,
                'title' => trim($this->title),
                'activity_name' => trim((string) $this->activityName) !== '' ? trim((string) $this->activityName) : trim($this->title),
                'description' => trim((string) $this->assessmentPurpose) !== '' ? trim((string) $this->assessmentPurpose) : null,
                'weight' => 1.0,
                'status' => 'ACTIVE',
                'created_by' => $user->id,
                'assessment_function_option_id' => $functionOption->id,
                'assessment_scope_option_id' => $scopeOption->id,
                'instrument_type_option_id' => $instrumentOption->id,
                'delivery_mode_option_id' => $deliveryOption->id,
                'assessment_taxonomy_owner_id' => $taxonomyOwnerId,
                'assessment_origin' => $this->assessmentOrigin,
                'external_program_name' => $this->assessmentOrigin === 'EXTERNAL' ? trim($this->externalProgramName) : null,
                'tenant_curriculum_registration_id' => $lockedAssignment->tenant_curriculum_registration_id,
                'curriculum_version_id' => $lockedAssignment->multi_curriculum_version_id,
                'curriculum_owner_id' => $lockedAssignment->curriculum_owner_id,
                'curriculum_context_snapshot' => [
                    ...($lockedAssignment->curriculum_context_snapshot ?? []),
                    'assessment' => [
                        'activity_name' => trim((string) $this->activityName) !== '' ? trim((string) $this->activityName) : trim($this->title),
                        'purpose' => trim((string) $this->assessmentPurpose) !== '' ? trim((string) $this->assessmentPurpose) : null,
                        'origin' => $this->assessmentOrigin,
                        'external_program_name' => $this->assessmentOrigin === 'EXTERNAL' ? trim($this->externalProgramName) : null,
                        'function_option_id' => $functionOption->id,
                        'scope_option_id' => $scopeOption->id,
                        'instrument_option_id' => $instrumentOption->id,
                        'delivery_option_id' => $deliveryOption->id,
                    ],
                ],
            ];

            if ($this->editingExamId) {
                $exam = Exam::query()
                            ->whereKey($this->editingExamId)
                    ->with('assessment')
                    ->lockForUpdate()
                    ->firstOrFail();
                Gate::authorize('update', $exam);
                abort_unless($exam->canBeEdited(), 403, 'Ujian yang telah diterbitkan tidak dapat diubah.');
                $previousAssignmentId = $exam->assessment?->teacher_subject_assignment_id;
                $previousAssignment = $previousAssignmentId
                    ? TeacherSubjectAssignment::query()->whereKey($previousAssignmentId)->lockForUpdate()->first()
                    : null;

                // A DRAFT may change subject while retaining the same class and
                // academic period. This keeps the participant roster stable while
                // allowing a Guru to correct a mistaken subject selection.
                abort_unless(
                    $previousAssignment
                    && (string) $previousAssignment->teacher_profile_id === (string) $lockedAssignment->teacher_profile_id
                    && (string) $previousAssignment->rombel_id === (string) $lockedAssignment->rombel_id
                    && (string) $previousAssignment->academic_year_id === (string) $lockedAssignment->academic_year_id
                    && (string) $previousAssignment->semester_id === (string) $lockedAssignment->semester_id,
                    409,
                    'Penugasan hanya dapat diganti untuk mapel lain pada Guru, kelas, tahun ajaran, dan semester yang sama.'
                );

                $assessment = $exam->assessment;
                $assessment->update($assessmentAttributes);
                $effectiveDeliveryMode = $exam->is_school_wide ? (string) $exam->delivery_mode : $this->deliveryMode;
                $exam->update([
                    'title' => trim($this->title),
                    'instructions' => trim($this->instructions),
                    'start_at' => $startAt,
                    'end_at' => $endAt,
                    'timezone' => config('app.timezone', 'Asia/Jakarta'),
                    'duration_seconds' => $this->durationMinutes * 60,
                    'attempt_limit' => $this->attemptLimit,
                    'delivery_mode' => $effectiveDeliveryMode,
                    'require_camera' => $exam->is_school_wide ? (bool) $exam->require_camera : $effectiveDeliveryMode === 'ONLINE',
                    'shuffle_questions' => $this->shuffleQuestions,
                    'shuffle_options' => $this->shuffleOptions,
                ]);
            } else {
                Gate::authorize('create', Assessment::class);
                Gate::authorize('create', Exam::class);
                $assessment = Assessment::query()->create($assessmentAttributes);
                $exam = Exam::query()->create([
                    'tenant_id' => $tenantId,
                    'assessment_id' => $assessment->id,
                    'title' => trim($this->title),
                    'instructions' => trim($this->instructions),
                    'start_at' => $startAt,
                    'end_at' => $endAt,
                    'timezone' => config('app.timezone', 'Asia/Jakarta'),
                    'duration_seconds' => $this->durationMinutes * 60,
                    'attempt_limit' => $this->attemptLimit,
                    'delivery_mode' => $this->deliveryMode,
                    'require_camera' => $this->deliveryMode === 'ONLINE',
                    'is_school_wide' => false,
                    'require_token' => true,
                    'shuffle_questions' => $this->shuffleQuestions,
                    'shuffle_options' => $this->shuffleOptions,
                    'status' => 'DRAFT',
                    'token' => null,
                    'published_at' => null,
                    'locked_at' => null,
                    'created_by' => $user->id,
                ]);
            }

            // Skip snapshot construction for a brand-new empty draft. If an
            // existing mutable draft had snapshots and the Guru clears selection,
            // rebuild with an empty list to remove those snapshots safely.
            if ($selectedVersionIds !== [] || $this->editingExamId !== null) {
                $allowEmptySnapshot = $selectedVersionIds === [] && $this->editingExamId !== null;
                app(ExamSnapshotService::class)->createSnapshots(
                    $exam,
                    $selectedVersionIds,
                    false,
                    $allowEmptySnapshot
                );
            }

            $studentUserIds = DB::table('rombel_student')
                ->join('student_profiles', function ($join): void {
                    $join->on('rombel_student.student_id', '=', 'student_profiles.id')
                        ->whereNull('student_profiles.deleted_at');
                })
                ->join('users', function ($join): void {
                    $join->on('student_profiles.user_id', '=', 'users.id');
                })
                ->where('rombel_student.rombel_id', $lockedAssignment->rombel_id)
                ->whereExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('role_user')
                        ->join('roles', 'role_user.role_id', '=', 'roles.id')
                        ->whereColumn('role_user.user_id', 'users.id')
                        ->where('roles.name', 'SISWA');
                })
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('role_user')
                        ->join('roles', 'role_user.role_id', '=', 'roles.id')
                        ->whereColumn('role_user.user_id', 'users.id')
                        ->where('roles.name', '!=', 'SISWA');
                })
                ->distinct()
                ->pluck('users.id');

            foreach ($studentUserIds as $studentUserId) {
                ExamParticipant::query()->firstOrCreate([
                    'tenant_id' => $tenantId,
                    'exam_id' => $exam->id,
                    'user_id' => $studentUserId,
                ], [
                    'status' => 'ELIGIBLE',
                    'assigned_at' => now(),
                    'assigned_by' => $user->id,
                ]);
            }

            app(AuditService::class)->log(
                $this->editingExamId ? 'EXAM_UPDATED' : 'EXAM_CREATED',
                'Exam',
                $exam->id,
                null,
                [
                    'assessment_id' => $assessment->id,
                    'teacher_subject_assignment_id' => $lockedAssignment->id,
                    'subject_id' => $lockedAssignment->subject_id,
                    'rombel_id' => $lockedAssignment->rombel_id,
                    'question_version_ids' => $selectedVersionIds,
                    'participant_count' => $studentUserIds->count(),
                    'assessment_function' => $functionOption->code,
                    'assessment_scope' => $scopeOption->code,
                    'instrument_type' => $instrumentOption->code,
                    'delivery_mode' => $deliveryOption->code,
                ]
            );
        }, 3);

        // Curriculum mapping is deliberately outside the CBT transaction and
        // non-blocking: a curriculum-data problem must never undo a saved exam.
        try {
            app(AssessmentCurriculumMappingService::class)->sync(
                $assessment,
                $assignment,
                (array) $this->selectedCpIds,
                (array) $this->selectedOutcomeIds,
                $this->selectedMaterialId !== '' ? $this->selectedMaterialId : null,
                $this->selectedMaterialTopicId !== '' ? $this->selectedMaterialTopicId : null
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Jadwal ujian tersimpan, tetapi pemetaan CP/TP/ATP belum berhasil disinkronkan. Anda dapat mengosongkan atau memilih ulang pemetaan lalu menyimpan kembali.',
            ]);
        }

        // New drafts stay open for an immediate preview; successful edits close
        // the modal after persisting the updated schedule and question snapshot.
        $this->editingExamId = $exam->id;
        $this->previewQuestionCount = $exam->snapshots()->count();
        $this->canPreviewCurrentExam = $this->previewQuestionCount > 0 && Gate::allows('preview', $exam);
        $this->showModal = !$wasEditing;
        $message = $this->previewQuestionCount > 0
            ? 'Jadwal dan snapshot soal tersimpan. Preview sudah tersedia.'
            : 'Jadwal tersimpan sebagai DRAFT. Belum ada soal PUBLISHED/current yang memenuhi penugasan ini. Terbitkan soal yang sesuai, lalu simpan ulang untuk membuat snapshot dan membuka preview.';
        $this->dispatch('notify', ['type' => 'success', 'message' => $message]);
    }

    /** Remove only an unused, unlocked DRAFT owned by this Guru in the active madrasah. */
    public function deleteExam(string $examId): void
    {
        $this->assertCanAccess();

        $user = auth()->user();
        abort_unless($user && filled($user->tenant_id), 403, 'Tenant pengguna tidak dapat diverifikasi.');

        $activeTenantId = app(TenantContext::class)->getTenantId();
        abort_unless(
            $activeTenantId !== null
                && (string) $user->tenant_id === (string) $activeTenantId
                && Tenant::query()->whereKey($activeTenantId)
                    ->whereRaw('LOWER(status) = ?', ['active'])->exists(),
            403,
            'Pengguna tidak berada pada tenant madrasah yang aktif.'
        );

        DB::transaction(function () use ($examId, $activeTenantId): void {
            $exam = Exam::query()
                ->whereKey($examId)
                ->where('tenant_id', $activeTenantId)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::authorize('delete', $exam);

            // Do not infer DRAFT from the card label: persisted status and lock
            // timestamp are authoritative and must both permit deletion.
            if ($exam->status !== 'DRAFT' || $exam->locked_at !== null) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'exam' => 'Hanya ujian berstatus DRAFT yang belum dikunci yang dapat dihapus.',
                ]);
            }

            // Any attempt is historical activity, regardless of its current status.
            if ($exam->attempts()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'exam' => 'Ujian sudah memiliki Attempt/jawaban siswa sehingga riwayatnya tidak dapat dihapus.',
                ]);
            }

            $before = ['status' => $exam->status, 'title' => $exam->title];
            $exam->delete(); // Soft delete preserves snapshots, participants, and assessment history.

            app(AuditService::class)->log(
                'EXAM_DELETED', 'Exam', $exam->id, $before,
                ['deleted' => true, 'reason' => 'Unused draft removed by owner Guru']
            );
        }, 3);

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Jadwal ujian DRAFT berhasil dihapus.']);
    }

    public function generateToken($examId)
    {
        $exam = Exam::where('id', $examId)->firstOrFail();
        Gate::authorize('generateToken', $exam);
        abort_unless(TeacherAccess::canManageExam(auth()->user(), $exam), 403, 'Ujian berada di luar penugasan Guru ini.');
        if ($exam->status !== 'PUBLISHED' || !$exam->locked_at) {
            abort(409, 'Token ujian baru tersedia setelah Guru menerbitkan dan mengunci ujian.');
        }
        $newToken = DB::transaction(function () use ($exam) {
            $lockedExam = Exam::query()->whereKey($exam->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('generateToken', $lockedExam);
            abort_unless(TeacherAccess::canManageExam(auth()->user(), $lockedExam), 403, 'Ujian berada di luar penugasan Guru ini.');
            if ($lockedExam->status !== 'PUBLISHED' || !$lockedExam->locked_at) {
                abort(409, 'Token hanya dapat dibuat atau diperbarui setelah ujian diterbitkan.');
            }

            $token = strtoupper(Str::random(6));
            $previousToken = $lockedExam->token;
            $lockedExam->update(['token' => $token, 'require_token' => true]);
            app(\App\Services\AuditService::class)->log(
                'ROTATE_EXAM_TOKEN',
                'Exam',
                $lockedExam->id,
                ['token_present' => !empty($previousToken)],
                ['token_present' => true]
            );

            return $token;
        });

        session()->flash('message', "Token ujian {$exam->title} diperbarui: {$newToken}");
    }

    public function lockExam($examId)
    {
        $exam = Exam::with('snapshots')
            ->where('id', $examId)
            ->firstOrFail();

        Gate::authorize('lock', $exam);
        abort_unless(TeacherAccess::canManageExam(auth()->user(), $exam), 403, 'Ujian berada di luar penugasan Guru ini.');
        abort_unless($exam->assessment_context_snapshot, 409, 'Snapshot konteks asesmen belum tersedia. Simpan ulang draft sebelum menerbitkan.');

        // Minimal 1 explicit question snapshot must exist before locking
        if ($exam->snapshots->isEmpty()) {
            session()->flash('error', "Gagal menerbitkan: belum ada snapshot soal. Pastikan soal PUBLISHED tersedia pada penugasan Guru, lalu simpan ulang draft.");
            return;
        }

        DB::transaction(function () use ($examId) {
            $lockedExam = Exam::with('snapshots')
                    ->whereKey($examId)
                ->lockForUpdate()
                ->firstOrFail();
            Gate::authorize('lock', $lockedExam);

            if ($lockedExam->status !== 'DRAFT' || $lockedExam->locked_at) {
                abort(409, 'Ujian sudah diterbitkan atau tidak lagi berstatus draf.');
            }
            if ($lockedExam->snapshots->isEmpty()) {
                abort(422, 'Ujian tidak dapat diterbitkan tanpa snapshot soal.');
            }

            // Freeze the exact, current assignment roster at publication time.
            // Draft-time participants are provisional and are reconciled here.
            $participantCount = app(\App\Services\TeacherPortal\ExamRosterService::class)
                ->synchronizeForPublication($lockedExam);

            $publishedAt = now();
            $tokenGenerated = !$lockedExam->token;
            $lockedExam->update([
                'status' => 'PUBLISHED',
                'locked_at' => $publishedAt,
                'published_at' => $publishedAt,
                'require_token' => true,
                // Siswa dapat melihat nilai setelah Attempt selesai dan skor current pointer FINALIZED.
                'show_result' => true,
                'token' => $tokenGenerated ? strtoupper(Str::random(6)) : $lockedExam->token,
            ]);

            app(\App\Services\AuditService::class)->log(
                'PUBLISH_EXAM',
                'Exam',
                $lockedExam->id,
                ['status' => 'DRAFT'],
                ['status' => 'PUBLISHED', 'token_generated' => $tokenGenerated, 'participant_count' => $participantCount, 'teacher_subject_assignment_id' => data_get($lockedExam->assessment_context_snapshot, 'assignment.id'), 'rombel_id' => data_get($lockedExam->assessment_context_snapshot, 'assignment.rombel_id')]
            );
        });

        session()->flash('message', "Ujian {$exam->title} berhasil dikunci, di-snapshot, & diterbitkan.");
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    /**
     * Canonical question picker scope shared by display and save-time validation.
     * The assignment must belong to the authenticated Guru and have a valid academic class.
     */
    private function eligibleQuestionVersionsQuery(TeacherSubjectAssignment $assignment)
    {
        $assignment->loadMissing(['subject', 'rombel.gradeLevel.phase']);
        $grade = $assignment->rombel?->gradeLevel;
        $phase = $grade?->phase;

        abort_unless(
            $assignment->subject
            && $assignment->rombel
            && $grade
            && $phase,
            409,
            'Penugasan tidak memiliki konteks akademik yang konsisten.'
        );

        return QuestionVersion::query()
            ->with('question')
            ->where('question_versions.status', 'PUBLISHED')
            ->where('question_versions.is_current', true)
            ->where(function ($provenance) use ($assignment): void {
                $provenance->where('question_versions.metadata->curriculum_mapping->teacher_subject_assignment_id', (string) $assignment->id)
                    ->orWhereHas('curriculumMappings', fn ($mapping) => $mapping
                                    ->where('teacher_subject_assignment_id', $assignment->id))
                    ->orWhereHas('tenantOutcomeMappings', fn ($mapping) => $mapping
                                    ->where('teacher_subject_assignment_id', $assignment->id))
                    ->orWhereHas('structureMappings', fn ($mapping) => $mapping
                                    ->where('teacher_subject_assignment_id', $assignment->id));
            })
            ->whereHas('question', function ($query) use ($assignment, $grade, $phase): void {
                $query->where('subject_id', $assignment->subject_id)
                    ->where('status', 'PUBLISHED')
                    ->where(fn ($gradeQuery) => $gradeQuery->whereNull('grade_level_id')->orWhere('grade_level_id', $grade->id))
                    ->where(fn ($phaseQuery) => $phaseQuery->whereNull('phase_id')->orWhere('phase_id', $phase->id));
            })
            ->orderByRaw("COALESCE((SELECT batches.created_at
                FROM question_docx_import_batches batches
                WHERE batches.file_sha256 = JSON_UNQUOTE(JSON_EXTRACT(question_versions.metadata, '$.source_file_sha256'))
                  AND batches.teacher_subject_assignment_id = JSON_UNQUOTE(JSON_EXTRACT(question_versions.metadata, '$.curriculum_mapping.teacher_subject_assignment_id'))
                LIMIT 1), question_versions.created_at) ASC")
            ->orderByRaw("JSON_UNQUOTE(JSON_EXTRACT(question_versions.metadata, '$.source_file_sha256')) ASC")
            ->orderByRaw("COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(question_versions.metadata, '$.source_locator.sequence')) AS UNSIGNED), 2147483647) ASC")
            ->orderByRaw("COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(question_versions.metadata, '$.source_question_number')) AS UNSIGNED), 2147483647) ASC")
            ->orderBy('question_versions.created_at')
            ->orderBy('question_versions.id');
    }


    private function authorizedCardExam(string $examId): Exam
    {
        $this->assertCanAccess();
        $exam = Exam::query()->with(['assessment.subject', 'participants', 'snapshots', 'attempts'])->findOrFail($examId);
        abort_unless(TeacherAccess::canManageExam(auth()->user(), $exam), 403, 'Ujian berada di luar penugasan Guru ini.');
        return $exam;
    }

    public function updatedActiveStatusTab(): void
    {
        abort_unless(in_array($this->activeStatusTab, ['ALL', 'DRAFT', 'PUBLISHED', 'ONGOING', 'COMPLETED', 'CANCELLED'], true), 422);
        $this->resetPage();
    }

    public function openDetailModal(string $examId): void
    {
        $this->authorizedCardExam($examId);
        $this->detailExamId = $examId;
    }

    public function closeDetailModal(): void { $this->detailExamId = null; }

    public function openParticipantsModal(string $examId): void
    {
        $this->authorizedCardExam($examId);
        $this->participantsExamId = $examId;
    }

    public function closeParticipantsModal(): void { $this->participantsExamId = null; }

    public function syncParticipants(string $examId): void
    {
        $exam = $this->authorizedCardExam($examId);
        abort_unless(in_array($exam->status, ['DRAFT', 'PUBLISHED'], true), 409, 'Sinkronisasi peserta hanya tersedia untuk ujian DRAFT atau PUBLISHED.');

        $assignmentId = $exam->assessment?->teacher_subject_assignment_id;
        abort_unless($assignmentId, 409, 'Ujian belum terikat pada penugasan Guru.');
        $profile = app(TeacherPortalAccess::class)->profile(auth()->user());
        $assignment = TeacherSubjectAssignment::query()
            ->whereKey($assignmentId)
            ->where('teacher_profile_id', $profile->id)
            ->where('status', 'ACTIVE')
            ->firstOrFail();

        $user = auth()->user();
        $tenantId = (string) $user->tenant_id;
        $added = DB::transaction(function () use ($exam, $assignment, $tenantId, $user): int {
            $locked = Exam::query()->whereKey($exam->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['DRAFT', 'PUBLISHED'], true), 409);

            $studentUserIds = DB::table('rombel_student')
                ->join('student_profiles', function ($join): void {
                    $join->on('rombel_student.student_id', '=', 'student_profiles.id')
                        ->whereNull('student_profiles.deleted_at');
                })
                ->join('users', 'student_profiles.user_id', '=', 'users.id')
                ->where('rombel_student.rombel_id', $assignment->rombel_id)
                ->whereExists(function ($query): void {
                    $query->selectRaw('1')->from('role_user')->join('roles', 'role_user.role_id', '=', 'roles.id')
                        ->whereColumn('role_user.user_id', 'users.id')->where('roles.name', 'SISWA');
                })
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('role_user')->join('roles', 'role_user.role_id', '=', 'roles.id')
                        ->whereColumn('role_user.user_id', 'users.id')->where('roles.name', '!=', 'SISWA');
                })
                ->distinct()->pluck('users.id');

            $created = 0;
            foreach ($studentUserIds as $studentUserId) {
                $participant = ExamParticipant::query()->firstOrCreate([
                    'tenant_id' => $tenantId,
                    'exam_id' => $locked->id,
                    'user_id' => $studentUserId,
                ], [
                    'status' => 'ELIGIBLE',
                    'assigned_at' => now(),
                    'assigned_by' => $user->id,
                ]);
                $created += (int) $participant->wasRecentlyCreated;
            }

            app(AuditService::class)->log('EXAM_PARTICIPANTS_SYNCED', 'Exam', $locked->id, null, [
                'roster_count' => $studentUserIds->count(),
                'participants_added' => $created,
            ]);
            return $created;
        }, 3);

        $this->dispatch('notify', ['type' => 'success', 'message' => "Sinkronisasi peserta selesai. {$added} peserta baru ditambahkan; peserta yang sudah terdaftar tetap dipertahankan."]);
    }

    public function openRescheduleModal(string $examId): void
    {
        $exam = $this->authorizedCardExam($examId);
        abort_unless($exam->status === 'PUBLISHED' && $exam->isLocked()
            && $exam->end_at !== null && now()->lt($exam->end_at), 409, 'Hanya ujian terbit yang belum selesai dapat dijadwalkan ulang.');
        $this->rescheduleExamId = $examId;
        $this->rescheduleStartAt = $exam->start_at?->format('Y-m-d\\TH:i') ?? '';
        $this->rescheduleEndAt = $exam->end_at?->format('Y-m-d\\TH:i') ?? '';
        $this->rescheduleDurationMinutes = (int) floor($exam->duration_seconds / 60);
    }

    public function saveReschedule(): void
    {
        abort_unless($this->rescheduleExamId, 422);
        $exam = $this->authorizedCardExam($this->rescheduleExamId);
        abort_unless($exam->status === 'PUBLISHED' && $exam->isLocked()
            && $exam->end_at !== null && now()->lt($exam->end_at), 409, 'Ujian tidak lagi dapat dijadwalkan ulang.');
        $this->validate([
            'rescheduleStartAt' => ['required', 'date_format:Y-m-d\\TH:i'],
            'rescheduleEndAt' => ['required', 'date_format:Y-m-d\\TH:i', 'after:rescheduleStartAt'],
            'rescheduleDurationMinutes' => ['required', 'integer', 'min:1', 'max:600'],
        ]);
        $start = \Illuminate\Support\Carbon::createFromFormat('Y-m-d\\TH:i', $this->rescheduleStartAt, 'Asia/Jakarta');
        $end = \Illuminate\Support\Carbon::createFromFormat('Y-m-d\\TH:i', $this->rescheduleEndAt, 'Asia/Jakarta');
        abort_unless($start && $end && $start->gt(now('Asia/Jakarta')), 422, 'Waktu mulai harus berada di masa depan.');
        \Illuminate\Support\Facades\DB::transaction(function () use ($exam, $start, $end): void {
            $locked = Exam::query()->whereKey($exam->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'PUBLISHED' && $locked->end_at && now()->lt($locked->end_at), 409);
            $locked->update([
                'start_at' => $start,
                'end_at' => $end,
                'duration_seconds' => $this->rescheduleDurationMinutes * 60,
            ]);
            app(AuditService::class)->log('EXAM_RESCHEDULED', 'Exam', $locked->id, null, [
                'start_at' => $start->toDateTimeString(), 'end_at' => $end->toDateTimeString(),
                'duration_seconds' => $this->rescheduleDurationMinutes * 60,
            ]);
        });
        $this->rescheduleExamId = null;
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Jadwal ujian berhasil diperbarui tanpa mengubah snapshot soal.']);
    }

    public function confirmStopExam(string $examId): void
    {
        $exam = $this->authorizedCardExam($examId);
        $this->pendingStopExamId = $examId;
        $this->stopMode = $exam->isOngoing() ? 'complete' : 'cancel';
    }

    public function stopExam(string $mode): void
    {
        $examId = (string) $this->pendingStopExamId;
        abort_unless($examId !== '' && in_array($mode, ['complete', 'cancel'], true), 422);

        // Resolve and authorize the exact ID supplied by the confirmation state.
        $this->authorizedCardExam($examId);

        DB::transaction(function () use ($examId, $mode): void {
            $locked = Exam::query()->whereKey($examId)->lockForUpdate()->firstOrFail();

            if ($mode === 'complete') {
                abort_unless($locked->isOngoing(), 409, 'Hanya ujian yang sedang berlangsung dapat dihentikan.');

                $activeAttempts = ExamAttempt::query()
                    ->where('exam_id', $examId)
                    ->whereIn('status', ['IN_PROGRESS', 'EXPIRED'])
                    ->lockForUpdate()
                    ->get();

                $control = app(ExamAttemptControlService::class);
                foreach ($activeAttempts as $attempt) {
                    $control->forceSubmit(
                        auth()->user(),
                        $locked,
                        $attempt,
                        'Ujian dihentikan oleh guru.'
                    );
                }

                // Persist the terminal state on the already-authorized, row-locked model.
                // saveQuietly keeps unrelated model observers from rewriting the status.
                $locked->forceFill([
                    'status' => 'CLOSED',
                    'end_at' => now('Asia/Jakarta'),
                ])->saveQuietly();

                $locked->refresh();
                abort_unless($locked->status === 'CLOSED', 500, 'Status ujian tidak tersimpan sebagai CLOSED.');
            } else {
                abort_unless($locked->status === 'PUBLISHED' && $locked->isLocked()
                    && !$locked->attempts()->exists(), 409, 'Ujian hanya dapat dibatalkan sebelum ada pengerjaan.');

                $locked->update(['status' => 'CANCELLED']);
            }

            app(AuditService::class)->log('EXAM_STOPPED', 'Exam', $locked->id, null, [
                'mode' => $mode,
                'status' => $locked->status,
            ]);
        });

        $this->pendingStopExamId = null;
        $this->dispatch('notify', [
            'type' => 'success',
            'message' => $mode === 'complete' ? 'Ujian dihentikan.' : 'Ujian dibatalkan.',
        ]);
    }

    public function render()
    {
        $user = auth()->user();
        $this->assertCanAccess();

        $assignmentRows = app(TeacherPortalDataService::class)->assignmentOptions($user) ?? [];
        if ($this->selectedAssignmentId === '' && $this->showModal && $assignmentRows !== []) {
            $preferredRow = collect($assignmentRows)->first(
                fn (array $row) => (string) $row['assignment']->subject_id === (string) $this->selectedSubjectId
            ) ?? $assignmentRows[0];
            $this->selectedAssignmentId = (string) $preferredRow['assignment']->id;
            $this->selectedSubjectId = (string) $preferredRow['assignment']->subject_id;
            $this->selectedSemesterId = (string) $preferredRow['assignment']->semester_id;
        }

        $selectedAssignmentRow = collect($assignmentRows)->first(
            fn (array $row) => (string) $row['assignment']->id === (string) $this->selectedAssignmentId
        );
        $selectedAssignmentRow = $selectedAssignmentRow ?? [];
        $selectedAssignment = data_get($selectedAssignmentRow, 'assignment') ?? null;
        $curriculumContext = data_get($selectedAssignmentRow, 'curriculum_context') ?? [];

        $taxonomyOptions = [
            'function' => AssessmentTaxonomyOption::query()->where('tenant_id', Tenant::SYSTEM_TENANT_ID)->where('dimension', 'FUNCTION')->where('status', 'ACTIVE')->where('is_selectable', true)->orderBy('sort_order')->get(),
            'scope' => AssessmentTaxonomyOption::query()->where('tenant_id', Tenant::SYSTEM_TENANT_ID)->where('dimension', 'SCOPE')->where('status', 'ACTIVE')->where('is_selectable', true)->orderBy('sort_order')->get(),
            'instrument' => AssessmentTaxonomyOption::query()->where('tenant_id', Tenant::SYSTEM_TENANT_ID)->where('dimension', 'INSTRUMENT')->where('status', 'ACTIVE')->where('is_selectable', true)->orderBy('sort_order')->get(),
            'delivery' => AssessmentTaxonomyOption::query()->where('tenant_id', Tenant::SYSTEM_TENANT_ID)->where('dimension', 'DELIVERY_MODE')->where('status', 'ACTIVE')->where('is_selectable', true)->orderBy('sort_order')->get(),
        ];

        if ($this->showModal) {
            $this->selectedAssessmentFunctionOptionId = $this->selectedAssessmentFunctionOptionId
                ?: (string) ($taxonomyOptions['function']->firstWhere('code', 'SUMATIF')?->id ?? $taxonomyOptions['function']->first()?->id ?? '');
            $this->selectedAssessmentScopeOptionId = $this->selectedAssessmentScopeOptionId
                ?: (string) ($taxonomyOptions['scope']->firstWhere('code', 'LINGKUP_MATERI')?->id ?? $taxonomyOptions['scope']->first()?->id ?? '');
            $this->selectedInstrumentTypeOptionId = $this->selectedInstrumentTypeOptionId
                ?: (string) ($taxonomyOptions['instrument']->firstWhere('code', 'TES_TERTULIS')?->id ?? $taxonomyOptions['instrument']->first()?->id ?? '');
            $this->selectedDeliveryModeOptionId = $this->selectedDeliveryModeOptionId
                ?: (string) ($taxonomyOptions['delivery']->firstWhere('code', 'CBT')?->id ?? $taxonomyOptions['delivery']->first()?->id ?? '');
        }

        $cpOptions = collect($curriculumContext['cp_options'] ?? [])
            ->filter(fn (array $cp) => ($cp['selectable'] ?? false) === true)
            ->values();
        $outcomes = collect($curriculumContext['teacher_outcomes'] ?? [])
            ->filter(fn (array $outcome) => ($outcome['status'] ?? null) === 'PUBLISHED'
                && ($outcome['is_current'] ?? false) === true
                && in_array($outcome['outcome_type'] ?? null, ['TP', 'ATP'], true))
            ->values();

        $materials = $selectedAssignment
            ? Material::query()
                ->where('teacher_subject_assignment_id', $selectedAssignment->id)
                ->where('status', 'PUBLISHED')->orderBy('material_code')->get()
            : collect();

        $topics = $this->selectedMaterialId !== ''
            ? MaterialTopic::query()
                ->where('material_id', $this->selectedMaterialId)
                ->where('status', 'PUBLISHED')->orderBy('code')->get()
            : collect();

        $baseQuery = Exam::query()->with([
            'assessment.subject', 'assessment.assessmentFunctionOption', 'assessment.assessmentScopeOption',
            'assessment.instrumentTypeOption', 'assessment.deliveryModeOption', 'participants', 'attempts', 'snapshots',
        ]);
        $profile = app(TeacherPortalAccess::class)->profile($user);
        $activeAssignmentIds = TeacherSubjectAssignment::query()
            ->where('teacher_profile_id', $profile->id)
            ->where('status', 'ACTIVE')
            ->where(fn ($dates) => $dates->whereNull('starts_at')->orWhereDate('starts_at', '<=', now()->toDateString()))
            ->where(fn ($dates) => $dates->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()))
            ->select('id');
        $baseQuery->whereHas('assessment', fn ($assessment) => $assessment
            ->whereIn('teacher_subject_assignment_id', $activeAssignmentIds));

        // Results include published (including currently running) and closed exams.
        // Item analytics are actionable only after an exam has been closed.
        if ($this->pageMode === 'results') {
            $baseQuery->whereIn('status', ['PUBLISHED', 'CLOSED']);
        } elseif ($this->pageMode === 'analytics') {
            $baseQuery->where('status', 'CLOSED');
        }

        if (trim((string) $this->search) !== '') {
            $term = trim((string) $this->search);
            $baseQuery->where(function ($q) use ($term) {
                $q->where('title', 'like', '%' . $term . '%')
                    ->orWhereHas('assessment.subject', fn ($subject) => $subject->where('name', 'like', '%' . $term . '%'));
            });
        }
        $statusCounts = ['ALL' => (clone $baseQuery)->count()];
        foreach (['DRAFT', 'PUBLISHED', 'ONGOING', 'COMPLETED', 'CANCELLED'] as $cardStatus) {
            $statusCounts[$cardStatus] = (clone $baseQuery)->forCardStatus($cardStatus)->count();
        }
        if ($this->pageMode === 'schedule' && $this->activeStatusTab !== 'ALL') {
            $baseQuery->forCardStatus($this->activeStatusTab);
        }
        $exams = $baseQuery->latest()->paginate(10);

        $activeSemester = $selectedAssignment?->semester;
        $availableQuestionVersions = $this->showModal && $selectedAssignment
            ? $this->eligibleQuestionVersionsQuery($selectedAssignment)->get()
            : collect();

        return view('livewire.admin.exam-management', [
            'pageMode' => $this->pageMode,
            'exams' => $exams ?? Exam::query()->whereRaw('1 = 0')->paginate(10),
            'statusCounts' => $statusCounts ?? ['ALL' => 0, 'DRAFT' => 0, 'PUBLISHED' => 0, 'ONGOING' => 0, 'COMPLETED' => 0, 'CANCELLED' => 0],
            'detailExam' => $this->detailExamId ? $this->authorizedCardExam($this->detailExamId) : null,
            'participantsExam' => $this->participantsExamId ? $this->authorizedCardExam($this->participantsExamId) : null,
            'rescheduleExam' => $this->rescheduleExamId ? $this->authorizedCardExam($this->rescheduleExamId) : null,
            'activeSemester' => $activeSemester ?? null,
            'assignmentRows' => $assignmentRows ?? [],
            'selectedAssignment' => $selectedAssignment ?? null,
            'curriculumContext' => $curriculumContext ?? [],
            'taxonomyOptions' => $taxonomyOptions ?? ['function' => collect(), 'scope' => collect(), 'instrument' => collect(), 'delivery' => collect()],
            'cpOptions' => $cpOptions ?? collect(),
            'outcomes' => $outcomes ?? collect(),
            'materials' => $materials ?? collect(),
            'topics' => $topics ?? collect(),
            'availableQuestionVersions' => $availableQuestionVersions ?? collect(),
            'previewQuestionCount' => $this->previewQuestionCount ?? 0,
            'canPreviewCurrentExam' => $this->canPreviewCurrentExam ?? false,
        ])->layout('layouts.teacher');
    }
}
