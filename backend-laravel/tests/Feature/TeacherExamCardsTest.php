<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\ExamManagement;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherExamCardsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private TeacherProfile $profile;
    private TeacherSubjectAssignment $assignment;
    private Rombel $rombel;
    private Subject $subject;
    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-04 10:00:00', 'Asia/Jakarta'));

        Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $this->tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();
        $context = new TenantContext();
        $context->setTenantId($this->tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $this->teacher = User::factory()->create(['is_active' => true]);
        $guru = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permissions = [
            Permission::create(['name' => 'exam.manage', 'label' => 'Kelola Ujian']),
            Permission::create(['name' => 'report.view', 'label' => 'Lihat Laporan']),
        ];
        $guru->permissions()->attach(array_map(fn (Permission $permission) => $permission->id, $permissions));
        $this->teacher->roles()->attach($guru->id);
        $this->profile = TeacherProfile::create([
            'user_id' => $this->teacher->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Kartu Ujian',
        ]);

        $curriculum = \App\Models\Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 5]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $this->subject = Subject::factory()->create(['name' => 'Matematika']);
        $this->rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-A',
        ]);
        $this->assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $this->profile->id,
            'subject_id' => $this->subject->id,
            'rombel_id' => $this->rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $this->teacher->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);
        $this->actingAs($this->teacher);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::resetInstance();
        parent::tearDown();
    }

    private function makeExam(
        string $title,
        string $status = 'DRAFT',
        ?Carbon $start = null,
        ?Carbon $end = null,
        bool $locked = false,
        ?Subject $subject = null,
    ): Exam {
        $year = $this->assignment->academicYear;
        $assessment = Assessment::create([
            'academic_year_id' => $year->id,
            'semester_id' => $this->assignment->semester_id,
            'subject_id' => ($subject ?? $this->subject)->id,
            'title' => $title,
            'assessment_type' => 'SUMATIF',
            'status' => 'ACTIVE',
            'created_by' => $this->teacher->id,
            'teacher_subject_assignment_id' => $this->assignment->id,
            'assessment_origin' => 'INTERNAL',
        ]);

        return Exam::create([
            'assessment_id' => $assessment->id,
            'title' => $title,
            'status' => $status,
            'duration_seconds' => 3600,
            'start_at' => $start ?? now()->addDay(),
            'end_at' => $end ?? now()->addDay()->addHour(),
            'timezone' => 'Asia/Jakarta',
            'attempt_limit' => 1,
            'created_by' => $this->teacher->id,
            'locked_at' => $locked ? now()->subHour() : null,
            'published_at' => $locked ? now()->subHour() : null,
            'token' => $locked ? 'ABC123' : null,
        ]);
    }

    private function enrollStudent(string $name = 'Siswa Uji'): User
    {
        $student = User::factory()->create(['is_active' => true, 'name' => $name]);
        $role = Role::firstOrCreate(['name' => 'SISWA'], ['label' => 'Siswa']);
        $student->roles()->attach($role->id);
        $profile = StudentProfile::create([
            'user_id' => $student->id,
            'nis' => 'SIS-' . Str::upper(Str::random(6)),
            'nisn' => (string) random_int(1000000000, 9999999999),
            'full_name' => $name,
        ]);
        DB::table('rombel_student')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'rombel_id' => $this->rombel->id,
            'student_id' => $profile->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $student;
    }

    public function test_results_menu_renders_results_context_and_active_sidebar_item(): void
    {
        $exam = $this->makeExam('Ujian Hasil Selesai', 'CLOSED', now()->subDay(), now()->subHours(23), true);
        $student = $this->enrollStudent('Siswa Hasil Ujian');
        ExamParticipant::create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'ELIGIBLE',
        ]);

        $response = $this->get(route('teacher.results.index'));

        $response->assertOk()
            ->assertSee('Penilaian &amp; Hasil Ujian', false)
            ->assertSee('Pilih jadwal ujian untuk melihat rekap nilai siswa, koreksi esai, dan ketercapaian CP/TP.')
            ->assertSee('Ujian Hasil Selesai')
            ->assertSee('Lihat Hasil')
            ->assertSee('Detail Peserta')
            ->assertDontSee('+ Buat Jadwal Ujian')
            ->assertSee('href="' . route('teacher.results.index') . '" class="portal-nav-link active"', false)
            ->assertDontSee('href="' . route('teacher.exams.index') . '" class="portal-nav-link active"', false);
    }

    public function test_analytics_menu_renders_analytics_context_and_active_sidebar_item(): void
    {
        $exam = $this->makeExam('Ujian Analitik Selesai', 'CLOSED', now()->subDay(), now()->subHours(23), true);
        $student = $this->enrollStudent('Siswa Analitik Ujian');
        ExamParticipant::create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'ELIGIBLE',
        ]);

        $response = $this->get(route('teacher.analytics.index'));

        $response->assertOk()
            ->assertSee('Analisis Butir Soal &amp; Ekspor Laporan', false)
            ->assertSee('Pilih ujian untuk meninjau analisis tingkat kesukaran/daya pembeda soal serta mengunduh laporan PDF & Excel resmi.')
            ->assertSee('Ujian Analitik Selesai')
            ->assertSee('Analisis Soal')
            ->assertSee('Rekap Excel (.xlsx)')
            ->assertSee('Rekap PDF')
            ->assertSee('Ringkasan Ujian')
            ->assertDontSee('+ Buat Jadwal Ujian')
            ->assertSee('href="' . route('teacher.analytics.index') . '" class="portal-nav-link active"', false)
            ->assertDontSee('href="' . route('teacher.exams.index') . '" class="portal-nav-link active"', false);
    }

    public function test_livewire_status_tabs_and_search_filter_exam_title_and_subject(): void
    {
        $draft = $this->makeExam('Draft Matematika');
        $published = $this->makeExam('Ujian Terjadwal', 'PUBLISHED', now()->addDay(), now()->addDay()->addHour(), true);
        $ongoing = $this->makeExam('Ujian Berjalan', 'PUBLISHED', now()->subMinute(), now()->addHour(), true);
        $completed = $this->makeExam('Ujian Selesai', 'CLOSED', now()->subDay(), now()->subHours(23), true);
        $cancelled = $this->makeExam('Ujian Batal', 'CANCELLED', now()->addDay(), now()->addDay()->addHour(), true);

        $component = Livewire::test(ExamManagement::class)
            ->assertSee('Draft Matematika')
            ->assertSee('Ujian Terjadwal')
            ->assertSee('Ujian Berjalan')
            ->assertSee('Ujian Selesai')
            ->assertSee('Ujian Batal');

        $component->set('activeStatusTab', 'DRAFT')->assertSee('Draft Matematika')->assertDontSee('Ujian Terjadwal');
        $component->set('activeStatusTab', 'PUBLISHED')->assertSee('Ujian Terjadwal')->assertDontSee('Ujian Berjalan');
        $component->set('activeStatusTab', 'ONGOING')->assertSee('Ujian Berjalan')->assertDontSee('Ujian Selesai');
        $component->set('activeStatusTab', 'COMPLETED')->assertSee('Ujian Selesai')->assertDontSee('Ujian Batal');
        $component->set('activeStatusTab', 'CANCELLED')->assertSee('Ujian Batal')->assertDontSee('Draft Matematika');
        $component->set('activeStatusTab', 'ALL')->set('search', 'Ujian Terjadwal')
            ->assertSee('Ujian Terjadwal')->assertDontSee('Ujian Berjalan');
        $component->set('search', 'Matematika')->assertSee('Draft Matematika');

        $this->assertSame('DRAFT', $draft->fresh()->card_status);
        $this->assertSame('PUBLISHED', $published->fresh()->card_status);
        $this->assertSame('ONGOING', $ongoing->fresh()->card_status);
        $this->assertSame('COMPLETED', $completed->fresh()->card_status);
        $this->assertSame('CANCELLED', $cancelled->fresh()->card_status);
    }

    public function test_detail_and_participants_modals_open_and_roster_sync_is_idempotent_for_draft_and_published(): void
    {
        $student = $this->enrollStudent('Siswa Sinkron');
        foreach ([
            $this->makeExam('Draft Sinkron'),
            $this->makeExam('Published Sinkron', 'PUBLISHED', now()->addDay(), now()->addDay()->addHour(), true),
        ] as $exam) {
            Livewire::test(ExamManagement::class)
                ->call('openDetailModal', $exam->id)
                ->assertSet('detailExamId', $exam->id)
                ->assertSee('Detail Ujian')
                ->call('closeDetailModal')
                ->call('openParticipantsModal', $exam->id)
                ->assertSet('participantsExamId', $exam->id)
                ->assertSee('Peserta Ujian')
                ->call('syncParticipants', $exam->id)
                ->assertDispatched('notify')
                ->assertSee('Siswa Sinkron');

            $this->assertDatabaseHas('exam_participants', [
                'exam_id' => $exam->id,
                'user_id' => $student->id,
                'status' => 'ELIGIBLE',
            ]);
            Livewire::test(ExamManagement::class)->call('syncParticipants', $exam->id);
            $this->assertSame(1, $exam->participants()->count(), 'Roster sync must not duplicate an existing participant.');
        }
    }

    public function test_published_exam_can_be_rescheduled_and_persists_new_wib_schedule(): void
    {
        $exam = $this->makeExam('Ujian Jadwal Ulang', 'PUBLISHED', now()->addDay(), now()->addDay()->addHour(), true);
        $newStart = now()->addDays(2)->startOfHour()->addHours(2);
        $newEnd = $newStart->copy()->addHours(2);

        Livewire::test(ExamManagement::class)
            ->call('openRescheduleModal', $exam->id)
            ->assertSet('rescheduleExamId', $exam->id)
            ->set('rescheduleStartAt', $newStart->format('Y-m-d\TH:i'))
            ->set('rescheduleEndAt', $newEnd->format('Y-m-d\TH:i'))
            ->set('rescheduleDurationMinutes', 120)
            ->call('saveReschedule')
            ->assertHasNoErrors()
            ->assertSet('rescheduleExamId', null)
            ->assertDispatched('notify');

        $exam->refresh();
        $this->assertSame($newStart->format('Y-m-d H:i:s'), $exam->start_at->format('Y-m-d H:i:s'));
        $this->assertSame($newEnd->format('Y-m-d H:i:s'), $exam->end_at->format('Y-m-d H:i:s'));
        $this->assertSame(7200, $exam->duration_seconds);
    }

    public function test_stopping_ongoing_exam_force_submits_in_progress_attempt(): void
    {
        $exam = $this->makeExam('Ujian Dihentikan', 'PUBLISHED', now()->subHour(), now()->addHour(), true);
        $this->assertTrue($exam->isOngoing(), 'Fixture ujian harus berada dalam jadwal aktif sebelum dihentikan.');
        $student = $this->enrollStudent('Siswa Ujian Dihentikan');
        $participant = ExamParticipant::create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'IN_PROGRESS',
        ]);
        $attempt = ExamAttempt::create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'attempt_number' => 1,
            'status' => 'IN_PROGRESS',
            'started_at' => now()->subMinutes(20),
            'expires_at' => now()->addMinutes(40),
            'last_activity_at' => now(),
        ]);

        Livewire::test(ExamManagement::class)
            ->call('confirmStopExam', $exam->id)
            ->assertSet('pendingStopExamId', $exam->id)
            ->assertSet('stopMode', 'complete')
            ->call('stopExam', 'complete')
            ->assertHasNoErrors()
            ->assertSet('pendingStopExamId', null);

        $this->assertSame('CLOSED', $exam->fresh()->status);
        $this->assertSame('SUBMITTED', $attempt->fresh()->status);
        $this->assertNotNull($attempt->fresh()->submitted_at);
        $this->assertSame('COMPLETED', $participant->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->teacher->id,
            'action' => 'ATTEMPT_FORCE_SUBMIT',
            'entity_id' => $attempt->id,
        ]);
    }

    public function test_published_exam_without_attempts_can_be_cancelled(): void
    {
        $exam = $this->makeExam('Ujian Dibatalkan', 'PUBLISHED', now()->addDay(), now()->addDay()->addHour(), true);

        Livewire::test(ExamManagement::class)
            ->call('confirmStopExam', $exam->id)
            ->assertSet('pendingStopExamId', $exam->id)
            ->assertSet('stopMode', 'cancel')
            ->call('stopExam', 'cancel')
            ->assertSet('pendingStopExamId', null);

        $this->assertSame('CANCELLED', $exam->fresh()->status);
        $this->assertSame('CANCELLED', $exam->fresh()->card_status);
    }

    public function test_teacher_without_assignment_can_open_exam_management_onboarding(): void
    {
        $other = User::factory()->create(['is_active' => true]);
        $guru = Role::query()->where('name', 'GURU')->firstOrFail();
        $other->roles()->attach($guru->id);
        TeacherProfile::create([
            'user_id' => $other->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900099',
            'employee_identifier' => '3174010101900099',
            'full_name' => 'Guru Tanpa Penugasan',
        ]);

        $component = Livewire::actingAs($other)->test(ExamManagement::class);

        $component->assertOk();
    }

    public function test_model_card_statuses_cover_legacy_archived_and_cancelled_values(): void
    {
        $this->assertSame('DRAFT', $this->makeExam('Draft Model')->card_status);
        $this->assertSame('CANCELLED', $this->makeExam('Cancelled Model', 'CANCELLED')->card_status);
        $archived = $this->makeExam('Archived Model', 'ARCHIVED');
        $this->assertSame('ARCHIVED', $archived->card_status);
    }
}
