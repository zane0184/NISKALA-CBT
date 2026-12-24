<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\ExamManagement;
use App\Livewire\Admin\StudentAttemptRecovery;
use App\Livewire\Teacher\ResultList;
use App\Models\AcademicYear;
use App\Models\AssessmentTaxonomyOption;
use App\Models\Curriculum;
use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiCurriculumStructure;
use App\Models\MultiLearningOutcome;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantLearningOutcome;
use App\Models\AssessmentCurriculumMapping;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\GradeLevel;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;
use App\Services\ExamSnapshotService;
use App\Services\Reporting\ExamResultReportService;
use Tests\TestCase;

class TeacherExamSchedulingLivewireIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_teacher_can_save_exam_schedule_when_imported_questions_are_still_draft_and_curriculum_is_unpinned(): void
    {
        $systemTenant = Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();

        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'exam.manage', 'label' => 'Kelola Ujian']);
        $reportPermission = Permission::create(['name' => 'report.view', 'label' => 'Lihat Laporan']);
        $monitorPermission = Permission::create(['name' => 'exam.monitor', 'label' => 'Monitoring Ujian']);
        $role->permissions()->attach([$permission->id, $reportPermission->id, $monitorPermission->id]);
        $user->roles()->attach($role->id);

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Uji Jadwal',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'name' => 'Kelas 5', 'level' => 5]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'Matematika']);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-A',
        ]);

        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => null,
            'multi_curriculum_version_id' => null,
            'curriculum_owner_id' => null,
        ]);

        $question = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => 'DOCX-DRAFT-TEST-01',
            'status' => 'DRAFT',
            'subject_id' => $subject->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        QuestionVersion::create([
            'question_id' => $question->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah 2 + 2?',
            'default_points' => 1,
            'metadata' => [
                'import_source' => 'DOCX',
                'curriculum_mapping' => [
                    'teacher_subject_assignment_id' => $assignment->id,
                ],
            ],
            'status' => 'DRAFT',
            'is_current' => true,
            'created_by' => $user->id,
        ]);

        $taxonomy = [];
        foreach ([
            ['FUNCTION', 'SUMATIF', 'Asesmen Sumatif'],
            ['SCOPE', 'LINGKUP_MATERI', 'Sumatif Lingkup Materi'],
            ['INSTRUMENT', 'TES_TERTULIS', 'Tes Tertulis'],
            ['DELIVERY_MODE', 'CBT', 'CBT'],
        ] as [$dimension, $code, $label]) {
            $taxonomy[$dimension] = AssessmentTaxonomyOption::create([
                'tenant_id' => $systemTenant->id,
                'dimension' => $dimension,
                'code' => $code,
                'label' => $label,
                'version_code' => 'TEST-1',
                'status' => 'ACTIVE',
                'is_selectable' => true,
                'is_official' => true,
                'is_editable' => false,
                'sort_order' => 1,
            ]);
        }

        $this->actingAs($user);

        $start = now('Asia/Jakarta')->addMinutes(5)->startOfMinute();
        $end = $start->copy()->addHours(2);
        $tryOutPurpose = 'Mengukur kesiapan akademik peserta didik kelas V dan VI Madrasah Ibtidaiyah melalui latihan soal dan kondisi pelaksanaan TKA, memetakan penguasaan literasi dan numerasi, serta menjadi dasar penguatan pembelajaran sebelum TKA.';

        foreach (['Kelas 1', 'Kelas 2', 'Kelas 3', 'Kelas 4'] as $ineligibleGrade) {
            $this->assertFalse(ExamManagement::isTkaEligibleGradeName($ineligibleGrade));
        }
        $this->assertTrue(ExamManagement::isTkaEligibleGradeName('Kelas 5'));
        $this->assertTrue(ExamManagement::isTkaEligibleGradeName('Kelas 6'));

        Livewire::test(ExamManagement::class)
            ->call('openCreateModal')
            ->set('selectedActivityPreset', 'Try Out TKA')
            ->assertSet('assessmentPurpose', $tryOutPurpose)
            ->set('selectedAssignmentId', $assignment->id)
            ->assertSet('selectedActivityPreset', 'Try Out TKA')
            ->assertSet('assessmentPurpose', $tryOutPurpose)
            ->set('selectedAssessmentFunctionOptionId', $taxonomy['FUNCTION']->id)
            ->assertSet('assessmentPurpose', $tryOutPurpose);

        Livewire::test(ExamManagement::class)
            ->call('openCreateModal')
            ->set('selectedAssignmentId', $assignment->id)
            ->assertSeeHtml('<option value="Try Out TKA">Try Out TKA</option>')
            ->set('selectedActivityPreset', 'Try Out TKA')
            ->assertSet('assessmentPurpose', $tryOutPurpose)
            ->set('title', 'Ujian Integrasi Tanpa CP TP ATP')
            ->set('selectedSemesterId', $semester->id)
            ->set('assessmentOrigin', 'INTERNAL')
            ->set('selectedAssessmentFunctionOptionId', $taxonomy['FUNCTION']->id)
            ->assertSet('assessmentPurpose', $tryOutPurpose)
            ->set('selectedAssessmentScopeOptionId', $taxonomy['SCOPE']->id)
            ->set('selectedInstrumentTypeOptionId', $taxonomy['INSTRUMENT']->id)
            ->set('selectedDeliveryModeOptionId', $taxonomy['DELIVERY_MODE']->id)
            ->set('selectedCpIds', [])
            ->set('selectedOutcomeIds', [])
            ->set('startAt', $start->format('Y-m-d\TH:i'))
            ->set('endAt', $end->format('Y-m-d\TH:i'))
            ->call('saveExam')
            ->assertHasNoErrors()
            ->assertSet('previewQuestionCount', 0)
            ->assertSet('canPreviewCurrentExam', false)
            ->assertDispatched('notify');

        $exam = Exam::query()->where('title', 'Ujian Integrasi Tanpa CP TP ATP')->firstOrFail();

        $this->assertSame('DRAFT', $exam->status);
        $this->assertSame($user->id, $exam->created_by);
        $this->assertSame('Asia/Jakarta', $exam->timezone);
        $this->assertNotNull($exam->start_at);
        $this->assertNotNull($exam->end_at);
        $this->assertSame('SUMATIF', $exam->assessment->assessment_type);
        $this->assertSame('Try Out TKA', $exam->assessment->activity_name);
        $this->assertSame($tryOutPurpose, $exam->assessment->description);
        $this->assertNull($exam->assessment->tenant_curriculum_registration_id);
        $this->assertNull($exam->assessment->curriculum_version_id);
        $this->assertSame(0, $exam->snapshots()->count());
        $this->assertSame('DRAFT', $question->fresh()->status);
        $this->assertSame('DRAFT', $question->currentVersion->status);

        // Simulate Guru reviewing and publishing the imported DOCX question.
        $question->update(['status' => 'PUBLISHED']);
        $version = $question->currentVersion()->firstOrFail();
        $version->update(['status' => 'PUBLISHED']);
        foreach ([
            ['A', 'Empat', true],
            ['B', 'Lima', false],
            ['C', 'Enam', false],
            ['D', 'Tujuh', false],
        ] as $index => [$key, $text, $correct]) {
            QuestionOption::create([
                'question_version_id' => $version->id,
                'option_key' => $key,
                'content' => $text,
                'sequence' => $index + 1,
                'is_correct' => $correct,
                'score_weight' => $correct ? 1 : 0,
            ]);
        }

        // A second eligible published question must also be included automatically.
        $secondQuestion = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => 'DOCX-DRAFT-TEST-02',
            'status' => 'PUBLISHED',
            'subject_id' => $subject->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $secondVersion = QuestionVersion::create([
            'question_id' => $secondQuestion->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Berapakah 3 + 3?',
            'default_points' => 1,
            'metadata' => [
                'curriculum_mapping' => [
                    'teacher_subject_assignment_id' => $assignment->id,
                ],
            ],
            'status' => 'PUBLISHED',
            'is_current' => true,
            'created_by' => $user->id,
        ]);
        foreach ([
            ['A', 'Enam', true],
            ['B', 'Tujuh', false],
            ['C', 'Delapan', false],
            ['D', 'Sembilan', false],
        ] as $index => [$key, $text, $correct]) {
            QuestionOption::create([
                'question_version_id' => $secondVersion->id,
                'option_key' => $key,
                'content' => $text,
                'sequence' => $index + 1,
                'is_correct' => $correct,
                'score_weight' => $correct ? 1 : 0,
            ]);
        }

        // Add a short-answer item to exercise objective auto-scoring after offline sync.
        $shortAnswerQuestion = Question::create([
            'owner_type' => 'SUBJECT',
            'question_code' => 'SHORT-ANSWER-E2E-03',
            'status' => 'DRAFT',
            'subject_id' => $subject->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $shortAnswerVersion = QuestionVersion::create([
            'question_id' => $shortAnswerQuestion->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'SHORT_ANSWER',
            'stem' => 'Tuliskan hasil 3 + 3.',
            'default_points' => 1,
            'metadata' => [
                'accepted_answers' => ['Enam'],
                'curriculum_mapping' => ['teacher_subject_assignment_id' => $assignment->id],
            ],
            'status' => 'DRAFT',
            'is_current' => true,
            'created_by' => $user->id,
        ]);

        Livewire::test(ExamManagement::class)
            ->call('openEditModal', $exam->id)
            ->assertSeeHtml('<option value="Try Out TKA">Try Out TKA</option>')
            ->call('saveExam')
            ->assertHasNoErrors()
            ->assertSet('previewQuestionCount', 2)
            ->assertSet('canPreviewCurrentExam', true)
            ->assertDispatched('notify');

        $exam->refresh();
        $this->assertSame(2, $exam->snapshots()->count());
        $snapshotVersionIds = $exam->snapshots()->pluck('source_question_version_id')->map(fn ($id) => (string) $id)->all();
        $this->assertEqualsCanonicalizing([(string) $version->id, (string) $secondVersion->id], $snapshotVersionIds);

        // Empty snapshots are permitted only for an editable draft with no eligible published questions.
        $question->update(['status' => 'DRAFT']);
        $version->update(['status' => 'DRAFT']);
        $secondQuestion->update(['status' => 'DRAFT']);
        $secondVersion->update(['status' => 'DRAFT']);
        Livewire::test(ExamManagement::class)
            ->call('openEditModal', $exam->id)
            ->call('saveExam')
            ->assertHasNoErrors()
            ->assertSet('previewQuestionCount', 0);
        $this->assertSame(0, $exam->snapshots()->count());

        // Publishing is blocked while no valid snapshot exists.
        Livewire::test(ExamManagement::class)->call('lockExam', $exam->id);
        $this->assertSame('DRAFT', $exam->fresh()->status);

        // Once the eligible questions are published again, saving the draft rebuilds both snapshots.
        $question->update(['status' => 'PUBLISHED']);
        $version->update(['status' => 'PUBLISHED']);
        $secondQuestion->update(['status' => 'PUBLISHED']);
        $secondVersion->update(['status' => 'PUBLISHED']);
        $shortAnswerQuestion->update(['status' => 'PUBLISHED']);
        $shortAnswerVersion->update(['status' => 'PUBLISHED']);
        Livewire::test(ExamManagement::class)
            ->call('openEditModal', $exam->id)
            ->call('saveExam')
            ->assertHasNoErrors()
            ->assertSet('previewQuestionCount', 3);
        $exam->refresh();
        $this->assertSame(3, $exam->snapshots()->count());

        // A published question version that is no longer current must be rejected
        // by the snapshot service itself, even when called outside the UI picker.
        // This checks question eligibility only; it does not assert cross-installation tenant isolation.
        $version->update(['is_current' => false]);
        try {
            app(ExamSnapshotService::class)->createSnapshots($exam, [(string) $version->id], false);
            $this->fail('Snapshot service accepted a non-current published question version.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            $this->assertSame(3, $exam->fresh()->snapshots()->count());
        } finally {
            $version->update(['is_current' => true]);
        }

        // Exercise the actual Guru preview endpoint and protected DOCX archive export.
        config(['license.testing_bypass' => true]);
        $previewResponse = $this->get(route('teacher.exams.preview', $exam->id));
        $previewResponse->assertOk()->assertSee('Export Word (.docx)');
        $docxResponse = $this->get(route('teacher.exams.export.docx', $exam->id));
        $docxResponse->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
            ->assertHeader('Content-Disposition', 'attachment; filename="Arsip-Soal-ujian-integrasi-tanpa-cp-tp-atp.docx"');
        $docxPath = tempnam(sys_get_temp_dir(), 'niskala-test-docx-');
        $this->assertNotFalse($docxPath);
        file_put_contents($docxPath, $docxResponse->getContent());
        $docxZip = new \ZipArchive();
        $this->assertTrue($docxZip->open($docxPath) === true);
        $documentXml = $docxZip->getFromName('word/document.xml');
        $docxZip->close();
        @unlink($docxPath);
        $this->assertIsString($documentXml);
        $this->assertStringContainsString('Berapakah 2 + 2?', $documentXml);
        $this->assertStringContainsString('Empat', $documentXml);
        $this->assertStringContainsString('[KUNCI JAWABAN', $documentXml);
        $this->assertStringContainsString('ARSIP GURU', $documentXml);
        $otherTeacher = User::factory()->create(['is_active' => true]);
        $otherTeacher->roles()->attach($role->id);
        TeacherProfile::create([
            'user_id' => $otherTeacher->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900099',
            'employee_identifier' => '3174010101900099',
            'full_name' => 'Guru Tidak Berwenang',
        ]);
        $this->actingAs($otherTeacher)
            ->get(route('teacher.exams.export.docx', $exam->id))
            ->assertForbidden();
        $this->actingAs($user);

        // Enroll one real student in the assigned rombel, then publish through the Guru action.
        $student = User::factory()->create([
            'is_active' => true,
            'name' => 'Siswa Integrasi CBT',
        ]);
        $studentRole = Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        $student->roles()->attach($studentRole->id);
        $studentProfile = StudentProfile::create([
            'user_id' => $student->id,
            'nis' => 'E2E-0001',
            'nisn' => '0012345678',
            'full_name' => 'Siswa Integrasi CBT',
        ]);
        DB::table('rombel_student')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'rombel_id' => $rombel->id,
            'student_id' => $studentProfile->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($student)
            ->get(route('teacher.exams.export.docx', $exam->id))
            ->assertForbidden();
        $this->actingAs($user);

        $exam->assessment->update(['activity_name' => 'Ujian Harian']);
        $exam->update(['delivery_mode' => Exam::DELIVERY_MODE_SEMI_ONLINE]);
        $this->assertSame(Exam::DELIVERY_MODE_SEMI_ONLINE, $exam->fresh()->delivery_mode);

        $publishComponent = Livewire::test(ExamManagement::class)
            ->call('lockExam', $exam->id);

        $exam->refresh();
        $this->assertSame(
            'PUBLISHED',
            $exam->status,
            'Guru publish action did not publish the exam. Flash error: '.(string) session('error').' Message: '.(string) session('message')
        );
        $this->assertNotNull($exam->locked_at);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', (string) $exam->token);
        $this->assertSame(1, $exam->participants()->count());

        // Move the test clock into the scheduled exam window.
        Carbon::setTestNow($start->copy()->addMinute());

        // Exercise the real browser-session path used by the student portal.
        // The array session driver creates a fresh in-memory session for each
        // independent HTTP test request, so it cannot model a browser cookie jar.
        // Use a disposable file-backed session store to preserve the same session
        // ID across the start and execution requests, as a real browser does.
        $sessionDirectory = storage_path('framework/testing/sessions');
        if (! is_dir($sessionDirectory)) {
            mkdir($sessionDirectory, 0777, true);
        }
        config(['session.driver' => 'file', 'session.files' => $sessionDirectory]);
        $this->app['session']->forgetDrivers();
        $this->actingAs($student, 'web');
        $origin = rtrim((string) config('app.url'), '/');
        $detailResponse = $this->get(route('student.exams.show', $exam->id));
        $detailResponse->assertOk();
        $this->assertMatchesRegularExpression('/data-device-binding="([^"]+)"/', $detailResponse->getContent());
        preg_match('/data-device-binding="([^"]+)"/', $detailResponse->getContent(), $deviceMatch);
        preg_match('/<meta name="csrf-token" content="([^"]+)"/', $detailResponse->getContent(), $csrfMatch);
        $deviceId = html_entity_decode($deviceMatch[1] ?? '', ENT_QUOTES);
        $csrfToken = html_entity_decode($csrfMatch[1] ?? '', ENT_QUOTES);
        $this->assertNotSame('', $deviceId);
        $this->assertNotSame('', $csrfToken);

        $authHeaders = [
            'X-Device-Binding-ID' => $deviceId,
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            'Origin' => $origin,
            'Referer' => route('student.exams.show', $exam->id),
            'X-CSRF-TOKEN' => $csrfToken,
        ];

        // Keep the authenticated browser headers for all subsequent attempt requests.
        $answerHeaders = $authHeaders;

        $startResponse = $this->withHeaders($authHeaders)
            ->postJson('/api/v1/exams/'.$exam->id.'/attempts', ['token' => $exam->token]);
        $this->assertSame(201, $startResponse->status(), 'Browser-session student start attempt failed: '.$startResponse->getContent());
        $startResponse->assertJsonPath('success', true);

        $attemptId = (string) $startResponse->json('data.id');
        $fenceGeneration = (string) $startResponse->json('data.fence_generation');
        $this->assertNotSame('', $attemptId);
        $this->assertSame('1', $fenceGeneration);
        // The runner sends the active fencing generation on every attempt-scoped
        // request, including execution, answer reads/writes, and final submission.
        $answerHeaders['X-CBT-Fence-Generation'] = $fenceGeneration;
        $attempt = ExamAttempt::query()->findOrFail($attemptId);
        $sessionId = $this->app['session']->driver()->getId();
        $this->assertSame('WEB_SESSION', $attempt->auth_session_type);
        $this->assertSame(
            hash_hmac('sha256', 'web-session:'.$sessionId, (string) config('app.key')),
            $attempt->auth_session_hash,
            'Attempt must be bound to the browser web-session ID, not a bearer token.'
        );

        // Inspect the persisted lease without Eloquent tenant scopes so a failing
        // execution assertion distinguishes a missing/mismatched lease from a
        // tenant-context visibility problem.
        $persistedLease = DB::table('device_leases')
            ->where('exam_attempt_id', $attemptId)
            ->where('fence_generation', 1)
            ->first();
        $this->assertNotNull($persistedLease, 'POST /attempts must persist the generation-1 DeviceLease.');
        $this->assertSame((string) $attempt->tenant_id, (string) $persistedLease->tenant_id, 'DeviceLease tenant must match its Attempt.');
        $this->assertSame('ACTIVE', $persistedLease->status, 'New DeviceLease must be ACTIVE.');
        $this->assertSame($attempt->auth_session_hash, $persistedLease->auth_session_hash, 'DeviceLease must persist the exact browser-session hash.');
        $this->assertNotNull($persistedLease->expires_at, 'New DeviceLease must have an expiry.');
        $this->assertGreaterThan(now()->timestamp, strtotime((string) $persistedLease->expires_at), 'New DeviceLease must not be expired at creation.');

        // JSON test requests omit cookies unless withCredentials() is enabled.
        // Re-send the same raw browser session ID; the test client applies Laravel's
        // cookie prefix/encryption before EncryptCookies validates it.
        $executionResponse = $this->withCredentials()
            ->withCookie(config('session.cookie'), $sessionId)
            ->withHeaders($answerHeaders)
            ->getJson('/api/v1/exams/'.$exam->id.'/execution');

        $this->assertSame(200, $executionResponse->status(), 'Browser-session execution failed: '.$executionResponse->getContent());
        $executionResponse->assertJsonPath('success', true);
        $this->assertCount($exam->snapshots()->count(), $executionResponse->json('data.questions'));
        $answersReadResponse = $this->withCredentials()->withHeaders($answerHeaders)->getJson('/api/v1/exams/'.$exam->id.'/attempts/'.$attemptId.'/answers');
        $answersReadResponse->assertOk()->assertJsonPath('success', true);
        $mediaIds = $exam->snapshots()->get()->flatMap(fn ($snapshot) => collect($snapshot->snapshot_media ?? [])->pluck('id'))->filter()->unique();
        foreach ($mediaIds as $mediaId) {
            $this->withHeaders($answerHeaders)->get('/api/v1/media/'.$mediaId)->assertOk();
        }
        foreach ($exam->snapshots()->orderBy('sequence')->get() as $snapshot) {
            $type = $snapshot->metadata['question_type'] ?? 'MULTIPLE_CHOICE';
            if ($type === 'SHORT_ANSWER') {
                $answerPayload = ['text' => 'Enam'];
            } else {
                $correctOption = collect($snapshot->snapshot_options)
                    ->first(fn (array $option): bool => ($option['is_correct'] ?? false) === true);
                $this->assertIsArray($correctOption);
                $answerPayload = ['selected_option_id' => $correctOption['id']];
            }

            $answerResponse = $this->withCredentials()->withHeaders($answerHeaders)->putJson(
                '/api/v1/exams/'.$exam->id.'/attempts/'.$attemptId.'/answers/'.$snapshot->id,
                [
                    'client_request_id' => (string) Str::uuid(),
                    'base_revision' => 0,
                    'answer_payload' => $answerPayload,
                    'answer_state' => 'ANSWERED',
                ]
            );
            $answerResponse->assertOk()->assertJsonPath('success', true);
        }

        $submitResponse = $this->withCredentials()->withHeaders($answerHeaders)->postJson(
            '/api/v1/exams/'.$exam->id.'/attempts/'.$attemptId.'/submit'
        );
        $submitResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.result_available', true)
            ->assertJsonPath('data.result_visibility', 'AVAILABLE')
            ->assertJsonPath('data.result_url', route('student.results.show', ['attempt' => $attemptId]));

        $attempt = ExamAttempt::query()->whereKey($attemptId)->firstOrFail();
        $this->assertSame('SUBMITTED', $attempt->status);
        $score = $attempt->resolvedCurrentScore();
        $this->assertNotNull($score);
        $this->assertSame(100.0, (float) $score->percentage);
        $this->assertSame('AUTO_SCORED', $score->grading_status);

        $report = app(ExamResultReportService::class)->getResults($exam->fresh(), [
            'status' => 'SUBMITTED',
            'grading_status' => 'AUTO_SCORED',
            'per_page' => 20,
        ]);
        $this->assertCount(1, $report);
        $this->assertSame(100.0, (float) $report->first()->score->percentage);

        $this->actingAs($user);
        Livewire::test(ResultList::class, ['exam' => $exam->fresh()])
            ->assertSee('Siswa Integrasi CBT')
            ->assertSee('SUBMITTED')
            ->assertSee('100')
            ->assertSee('AUTO_SCORED');

        $this->get(route('teacher.exams.results', $exam->id))
            ->assertOk()
            ->assertSee('Siswa Integrasi CBT')
            ->assertSee('SUBMITTED');
        $this->get(route('teacher.exams.analytics.items', $exam->id))->assertOk();
        $this->get(route('teacher.exams.export.pdf', $exam->id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->get('/api/v1/exams/'.$exam->id.'/monitoring/berita-acara/pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        // Exercise the actual Admin Livewire reset action after the full CBT lifecycle.
        $admin = User::factory()->create(['is_active' => true]);
        $adminRole = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $recoveryPermission = Permission::create([
            'name' => 'exam.attempt.recover',
            'label' => 'Pemulihan Attempt',
        ]);
        $adminRole->permissions()->attach($recoveryPermission->id);
        $admin->roles()->attach($adminRole->id);

        $this->actingAs($admin);
        Livewire::test(StudentAttemptRecovery::class)
            ->set('gradeLevelId', $grade->id)
            ->set('rombelId', $rombel->id)
            ->set('studentProfileId', $studentProfile->id)
            ->set('examId', $exam->id)
            ->set('attemptId', $attempt->id)
            ->set('reason', 'Perangkat siswa bermasalah dan perlu memulai ulang ujian')
            ->call('resetSelectedAttempt')
            ->assertHasNoErrors()
            ->assertSee('Attempt berhasil direset.');

        $attempt->refresh();
        $participant = $exam->participants()->where('user_id', $student->id)->firstOrFail();
        $this->assertSame('RESET', $attempt->status);
        $this->assertSame(2, (int) $attempt->fence_generation);
        $this->assertNull($attempt->auth_session_hash);
        $this->assertNull($attempt->device_fingerprint);
        $this->assertSame('ELIGIBLE', $participant->status);
        $this->assertFalse($attempt->scoreCurrentPointer()->exists());
        $this->assertTrue($attempt->scores()->exists(), 'Historical score rows must be preserved.');
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'action' => 'ATTEMPT_RESET',
            'entity_id' => (string) $attempt->id,
        ]);
        // A lease already released by the student's successful submit remains historical RELEASED;
        // reset invalidates the attempt session by advancing the fence and clearing its binding.
        $this->assertDatabaseHas('device_leases', [
            'exam_attempt_id' => $attempt->id,
            'status' => 'RELEASED',
            'release_reason' => 'STUDENT_SUBMITTED',
        ]);
    }

    public function test_teacher_can_auto_populate_and_optionally_sync_cp_tp_and_atp_without_curriculum_manage_permission(): void
    {
        $systemTenant = Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();

        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $permission = Permission::create(['name' => 'exam.manage', 'label' => 'Kelola Ujian']);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        $this->assertTrue($user->fresh()->hasPermission('exam.manage'));
        $this->assertFalse($user->fresh()->hasPermission('curriculum.manage'));

        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900002',
            'employee_identifier' => '3174010101900002',
            'full_name' => 'Guru Uji CP TP ATP',
        ]);

        $curriculum = Curriculum::factory()->create();
        $phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'name' => 'Kelas 5', 'level' => 5]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'Matematika', 'code' => 'MATEMATIKA']);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-B',
        ]);

        // Exercise the exact php artisan db:seed chain, then rerun the CP seeder
        // to prove that the local standalone registry is idempotent.
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->seed(\Database\Seeders\MadrasahIbtidaiyahMasterCpSeeder::class);

        $kbcMasterOutcomes = TenantLearningOutcome::query()
            ->where('metadata->is_kbc_master', true)
            ->get();
        $this->assertCount(
            0,
            $kbcMasterOutcomes,
            'The KBC registration seeder must not synthesize TP/ATP or KBC learning metadata.'
        );
        $this->seed(\Database\Seeders\MadrasahIbtidaiyahKbcMasterSeeder::class);
        $this->assertSame(
            0,
            TenantLearningOutcome::query()->where('metadata->is_kbc_master', true)->count(),
            'Rerunning KBC registration must remain idempotent without fabricated templates.'
        );

        $registryVersion = MultiCurriculumVersion::query()
            ->where('version_code', 'KMA-1503-2025')
            ->firstOrFail();

        $expectedSubjects = [
            'A' => ['ALQURAN_HADIS', 'AKIDAH_AKHLAK', 'FIKIH', 'BAHASA_ARAB', 'PENDIDIKAN_PANCASILA', 'BAHASA_INDONESIA', 'MATEMATIKA', 'PJOK', 'SENI_BUDAYA', 'MUATAN_LOKAL'],
            'B' => ['ALQURAN_HADIS', 'AKIDAH_AKHLAK', 'FIKIH', 'SEJARAH_KEBUDAYAAN_ISLAM', 'BAHASA_ARAB', 'PENDIDIKAN_PANCASILA', 'BAHASA_INDONESIA', 'MATEMATIKA', 'IPAS', 'PJOK', 'SENI_BUDAYA', 'BAHASA_INGGRIS', 'MUATAN_LOKAL'],
            'C' => ['ALQURAN_HADIS', 'AKIDAH_AKHLAK', 'FIKIH', 'SEJARAH_KEBUDAYAAN_ISLAM', 'BAHASA_ARAB', 'PENDIDIKAN_PANCASILA', 'BAHASA_INDONESIA', 'MATEMATIKA', 'IPAS', 'PJOK', 'SENI_BUDAYA', 'BAHASA_INGGRIS', 'KODING_AI', 'MUATAN_LOKAL'],
        ];

        foreach ($expectedSubjects as $phaseKey => $subjectCodes) {
            $registeredPhase = MultiCurriculumStructure::query()
                ->where('multi_curriculum_version_id', $registryVersion->id)
                ->where('node_type', 'PHASE')
                ->where('code', 'FASE_'.$phaseKey)
                ->firstOrFail();
            $registeredSubjects = MultiCurriculumStructure::query()
                ->where('multi_curriculum_version_id', $registryVersion->id)
                ->where('parent_id', $registeredPhase->id)
                ->where('node_type', 'SUBJECT')
                ->get();

            $this->assertEqualsCanonicalizing(
                $subjectCodes,
                $registeredSubjects->map(fn (MultiCurriculumStructure $node) => data_get($node->metadata, 'subject_code'))->all()
            );

            foreach ($registeredSubjects as $registeredSubject) {
                $candidates = MultiLearningOutcome::query()
                    ->where('multi_curriculum_structure_id', $registeredSubject->id)
                    ->where('outcome_type', 'CP')
                    ->get();
                $this->assertGreaterThanOrEqual(2, $candidates->count());
                $this->assertTrue($candidates->every(fn (MultiLearningOutcome $candidate): bool =>
                    $candidate->status === 'DRAFT'
                    && !$candidate->is_official
                    && $candidate->is_editable
                    && $candidate->source_id === null
                    && $candidate->source_checksum === null
                    && data_get($candidate->metadata, 'requires_teacher_review') === true
                ), 'Generated MI CP entries must remain DRAFT teacher-review candidates, never official CPs.');
            }
        }

        $expectedCpCount = 103;
        $registryCandidates = MultiLearningOutcome::query()
            ->where('multi_curriculum_version_id', $registryVersion->id)
            ->where('outcome_type', 'CP')
            ->get();
        $this->assertSame($expectedCpCount, $registryCandidates->count());
        $this->assertFalse((bool) data_get($registryVersion->fresh()->metadata, 'cp_content_imported'));
        $this->assertTrue($registryCandidates->every(fn (MultiLearningOutcome $candidate): bool =>
            $candidate->status === 'DRAFT' && !$candidate->is_official && $candidate->is_editable
        ), 'The generated CP rows must remain candidates until an authenticated artifact is imported.');

        $this->seed(\Database\Seeders\MadrasahIbtidaiyahMasterCpSeeder::class);
        $this->assertSame(
            $expectedCpCount,
            MultiLearningOutcome::query()
                ->where('multi_curriculum_version_id', $registryVersion->id)
                ->where('outcome_type', 'CP')
                ->count(),
            'Running the master CP seeder twice must not create duplicates.'
        );

        // Use a separate checksum-verified test-only source for official CP
        // fixture rows. Generated DRAFT candidates above are never promoted.
        $verifiedFixture = $this->createVerifiedSchedulingCurriculumFixture($systemTenant, $tenant, $subject);
        $phase->forceFill(['code' => 'FASE_C'])->save();
        $version = $verifiedFixture['version'];
        $registration = $verifiedFixture['registration'];
        $phaseCode = 'C';
        $phaseNode = $verifiedFixture['phaseNode'];
        $subjectNode = $verifiedFixture['subjectNode'];

        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $systemTenant->id,
            'curriculum_context_snapshot' => [
                'phase' => ['code' => $phaseCode],
                'grade' => ['level' => 5],
                'subject' => ['official_structure_id' => $subjectNode->id],
            ],
        ]);

        $cp = $verifiedFixture['cps'][0];

        $tp = TenantLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $systemTenant->id,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'parent_cp_id' => $cp->id,
            'outcome_type' => 'TP',
            'code' => 'TP-MAT-5-01',
            'title' => 'Menjelaskan nilai tempat bilangan',
            'description' => 'Tujuan pembelajaran test.',
            'sequence_number' => 1,
            'version_code' => 'V1',
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $user->id,
        ]);
        $atp = TenantLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $systemTenant->id,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'parent_cp_id' => $cp->id,
            'parent_tp_id' => $tp->id,
            'outcome_type' => 'ATP',
            'code' => 'ATP-MAT-5-01',
            'title' => 'Mengurutkan kegiatan pembelajaran bilangan',
            'description' => 'Alur tujuan pembelajaran test.',
            'sequence_number' => 1,
            'version_code' => 'V1',
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $user->id,
        ]);

        foreach ([$tp, $atp] as $outcome) {
            foreach ($verifiedFixture['frameworkNodes'] as $roleName => $node) {
                \App\Models\LearningOutcomeStructureMapping::create([
                    'tenant_id' => $tenant->id,
                    'tenant_learning_outcome_id' => $outcome->id,
                    'teacher_subject_assignment_id' => $assignment->id,
                    'tenant_curriculum_registration_id' => $registration->id,
                    'multi_curriculum_version_id' => $version->id,
                    'curriculum_owner_id' => $systemTenant->id,
                    'multi_curriculum_structure_id' => $node->id,
                    'mapping_role' => $roleName,
                    'weight' => 1,
                    'created_by' => $user->id,
                    'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
                ]);
            }
        }

        $taxonomy = [];
        foreach ([
            ['FUNCTION', 'SUMATIF', 'Asesmen Sumatif'],
            ['SCOPE', 'LINGKUP_MATERI', 'Sumatif Lingkup Materi'],
            ['INSTRUMENT', 'TES_TERTULIS', 'Tes Tertulis'],
            ['DELIVERY_MODE', 'CBT', 'CBT'],
        ] as [$dimension, $code, $label]) {
            $taxonomy[$dimension] = AssessmentTaxonomyOption::create([
                'tenant_id' => $systemTenant->id,
                'dimension' => $dimension,
                'code' => $code,
                'label' => $label,
                'version_code' => 'TEST-CP-TP',
                'status' => 'ACTIVE',
                'is_selectable' => true,
                'is_official' => true,
                'is_editable' => false,
                'sort_order' => 1,
            ]);
        }

        $this->actingAs($user);
        $start = now('Asia/Jakarta')->addMinutes(5)->startOfMinute();
        $end = $start->copy()->addHours(2);

        $expectedCpIds = MultiLearningOutcome::query()
            ->where('multi_curriculum_structure_id', $subjectNode->id)
            ->where('outcome_type', 'CP')
            ->orderBy('code')
            ->pluck('id')
            ->all();
        $this->assertCount(4, $expectedCpIds);

        $expectedOutcomeIds = TenantLearningOutcome::query()
            ->where('multi_curriculum_structure_id', $subjectNode->id)
            ->where(function ($query) use ($assignment): void {
                $query->where('teacher_subject_assignment_id', $assignment->id)
                    ->orWhere(function ($masterQuery) use ($assignment): void {
                        $masterQuery->whereNull('teacher_subject_assignment_id')
                            ->where('metadata->is_kbc_master', true)
                            ->where('metadata->grade_level', 'MI_5')
                            ->where('subject_id', $assignment->subject_id);
                    });
            })
            ->whereIn('outcome_type', ['TP', 'ATP'])
            ->orderBy('outcome_type')
            ->orderBy('sequence_number')
            ->orderBy('code')
            ->pluck('id')
            ->all();
        $this->assertCount(2, $expectedOutcomeIds, 'Only the explicitly authored assignment TP and ATP are selectable without verified master templates.');

        $component = Livewire::test(ExamManagement::class)
            ->call('openCreateModal')
            ->set('selectedAssignmentId', $assignment->id)
            ->assertSet('selectedCpIds', [])
            // No verified CP is auto-selected for this fixture; explicitly choose
            // the four same-subject CP records before testing mapping persistence.
            ->set('selectedCpIds', $expectedCpIds)
            ->assertSet('selectedOutcomeIds', $expectedOutcomeIds)
            ->set('title', 'Ujian Mapping CP TP ATP')
            ->set('selectedSemesterId', $semester->id)
            ->set('assessmentOrigin', 'INTERNAL')
            ->set('selectedAssessmentFunctionOptionId', $taxonomy['FUNCTION']->id)
            ->set('selectedAssessmentScopeOptionId', $taxonomy['SCOPE']->id)
            ->set('selectedInstrumentTypeOptionId', $taxonomy['INSTRUMENT']->id)
            ->set('selectedDeliveryModeOptionId', $taxonomy['DELIVERY_MODE']->id)
            ->set('startAt', $start->format('Y-m-d\\TH:i'))
            ->set('endAt', $end->format('Y-m-d\\TH:i'));

        // Persist explicitly selected same-subject CPs together with the assignment TP + ATP.
        $component->call('saveExam')->assertHasNoErrors();
        $exam = Exam::query()->where('title', 'Ujian Mapping CP TP ATP')->firstOrFail();
        $assessmentId = $exam->assessment_id;
        $this->assertDatabaseCount('assessment_curriculum_mappings', 6);
        $this->assertDatabaseHas('assessment_curriculum_mappings', [
            'assessment_id' => $assessmentId,
            'multi_learning_outcome_id' => $cp->id,
            'tenant_learning_outcome_id' => null,
            'mapping_role' => 'CP',
        ]);
        $this->assertDatabaseHas('assessment_curriculum_mappings', [
            'assessment_id' => $assessmentId,
            'tenant_learning_outcome_id' => $tp->id,
            'mapping_role' => 'TP',
        ]);
        $this->assertDatabaseHas('assessment_curriculum_mappings', [
            'assessment_id' => $assessmentId,
            'tenant_learning_outcome_id' => $atp->id,
            'mapping_role' => 'ATP',
        ]);

        // Guru can retain CP only.
        $component->set('selectedOutcomeIds', [])->call('saveExam')->assertHasNoErrors();
        $cpOnly = AssessmentCurriculumMapping::query()->where('assessment_id', $assessmentId)->get();
        $this->assertCount(4, $cpOnly);
        $this->assertSame(['CP'], $cpOnly->pluck('mapping_role')->unique()->values()->all());
        $this->assertEqualsCanonicalizing($expectedCpIds, $cpOnly->pluck('multi_learning_outcome_id')->all());

        // Guru can retain TP/ATP only, without selecting the parent CP checkbox.
        $component->set('selectedCpIds', [])->set('selectedOutcomeIds', $expectedOutcomeIds)
            ->call('saveExam')->assertHasNoErrors();
        $outcomesOnly = AssessmentCurriculumMapping::query()->where('assessment_id', $assessmentId)->get();
        $this->assertCount(2, $outcomesOnly);
        $this->assertEqualsCanonicalizing($expectedOutcomeIds, $outcomesOnly->pluck('tenant_learning_outcome_id')->all());
        $this->assertEqualsCanonicalizing(['TP', 'ATP'], $outcomesOnly->pluck('mapping_role')->unique()->values()->all());

        // Empty selections clear existing mapping rows but keep the CBT schedule.
        $component->set('selectedCpIds', [])->set('selectedOutcomeIds', [])
            ->call('saveExam')->assertHasNoErrors();
        $this->assertDatabaseMissing('assessment_curriculum_mappings', [
            'assessment_id' => $assessmentId,
        ]);
        $this->assertSame('DRAFT', $exam->fresh()->status);

        // Matching version and owner are insufficient without the exact
        // registration provenance on each selected TP/ATP row.
        $tp->update(['tenant_curriculum_registration_id' => null]);
        try {
            app(\App\Services\TeacherPortal\AssessmentCurriculumMappingService::class)->sync(
                $exam->assessment,
                $assignment,
                [],
                $expectedOutcomeIds
            );
            $this->fail('TP/ATP without exact registration provenance must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('selectedOutcomeIds', $exception->errors());
        }
        $this->assertDatabaseMissing('assessment_curriculum_mappings', [
            'assessment_id' => $assessmentId,
        ]);

        // A stale selection must also fail once its registration is inactive.
        $tp->update(['tenant_curriculum_registration_id' => $registration->id]);
        $registration->update(['status' => 'INACTIVE']);
        try {
            app(\App\Services\TeacherPortal\AssessmentCurriculumMappingService::class)->sync(
                $exam->assessment,
                $assignment,
                [],
                $expectedOutcomeIds
            );
            $this->fail('TP/ATP with an inactive registration must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('selectedOutcomeIds', $exception->errors());
        }
        $this->assertDatabaseMissing('assessment_curriculum_mappings', [
            'assessment_id' => $assessmentId,
        ]);
    }



    public function test_reprovisioning_preserves_tp_atp_and_structure_mapping_sentinels(): void
    {
        $systemTenant = Tenant::create([
            'id' => Tenant::SYSTEM_TENANT_ID,
            'name' => 'System Global',
            'code' => Tenant::SYSTEM_TENANT_CODE,
        ]);
        $tenant = Tenant::query()->whereKey(TenantContext::resolveDefaultTenantId())->firstOrFail();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->seed(\Database\Seeders\MadrasahIbtidaiyahMasterCpSeeder::class);
        $this->seed(\Database\Seeders\MadrasahIbtidaiyahKbcMasterSeeder::class);

        $version = MultiCurriculumVersion::query()
            ->where('version_code', 'KMA-1503-2025')
            ->firstOrFail();
        // The current local registry contains DRAFT candidates only, so the
        // KBC seeder correctly does not create an official registration for it.
        // This sentinel test creates its own explicit registration fixture rather
        // than promoting generated candidates or changing production seeder rules.
        $registration = TenantCurriculumRegistration::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $version->tenant_id ?: $systemTenant->id,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        $phaseNode = MultiCurriculumStructure::query()
            ->where('multi_curriculum_version_id', $version->id)
            ->where('node_type', 'PHASE')
            ->where('code', 'FASE_C')
            ->firstOrFail();
        $subjectNode = MultiCurriculumStructure::query()
            ->where('multi_curriculum_version_id', $version->id)
            ->where('node_type', 'SUBJECT')
            ->where('code', 'FASE_C_MATEMATIKA')
            ->firstOrFail();
        $sentinelKey = strtoupper(substr(hash('sha256', (string) $tenant->id . ':' . (string) Str::uuid()), 0, 16));
        $sentinelPayload = json_encode([
            'fixture_only' => true,
            'not_government_artifact' => true,
            'purpose' => 'TP/ATP sentinel preservation integration test',
        ], JSON_THROW_ON_ERROR);
        $sentinelChecksum = hash('sha256', $sentinelPayload);
        $sentinelSource = \App\Models\CurriculumReferenceSource::create([
            'tenant_id' => $systemTenant->id,
            'issuer' => 'NISKALA-CBT TEST FIXTURE',
            'document_number' => 'TP-ATP-SENTINEL-' . $sentinelKey,
            'title' => 'Synthetic checksum-verified TP/ATP sentinel fixture',
            'document_version' => 'test-1',
            'source_uri' => 'urn:niskala-cbt:test:tp-atp-sentinel:' . $sentinelKey,
            'checksum_sha256' => $sentinelChecksum,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
            'verified_at' => now(),
            'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
        ]);
        $sentinelCp = MultiLearningOutcome::create([
            'tenant_id' => $systemTenant->id,
            'multi_curriculum_version_id' => $version->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'code' => 'CP-SENTINEL-' . $sentinelKey,
            'outcome_type' => 'CP',
            'description' => 'Synthetic verified CP fixture for sentinel preservation',
            'status' => 'ACTIVE',
            'source_id' => $sentinelSource->id,
            'source_checksum' => $sentinelChecksum,
            'is_official' => true,
            'is_editable' => false,
            'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
        ]);

        $user = User::factory()->create(['is_active' => true]);
        $profile = TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'HONORER',
            'nik' => (string) random_int(1000000000000000, 9999999999999999),
            'employee_identifier' => (string) random_int(1000000000000000, 9999999999999999),
            'full_name' => 'Guru Sentinel TP ATP',
        ]);
        $phase = Phase::factory()->create(['curriculum_id' => Curriculum::factory()->create()->id]);
        $phase->forceFill(['code' => 'FASE_C'])->save();
        $grade = GradeLevel::factory()->create(['phase_id' => $phase->id, 'name' => 'Kelas 5', 'level' => 5]);
        $year = AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create(['name' => 'Matematika', 'code' => 'MATEMATIKA']);
        $rombel = Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-SENTINEL-TP-ATP',
        ]);
        $assignment = TeacherSubjectAssignment::create([
            'teacher_profile_id' => $profile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $user->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $systemTenant->id,
            'curriculum_context_snapshot' => [
                'status' => 'ACTIVE',
                'phase' => ['code' => 'C'],
                'grade' => ['level' => 5],
                'curriculum_version_id' => $version->id,
                'curriculum_owner_id' => $systemTenant->id,
                'subject' => ['official_structure_id' => $subjectNode->id],
            ],
        ]);

        $frameworkNodes = [];
        foreach (['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'] as $roleName) {
            $frameworkNodes[$roleName] = MultiCurriculumStructure::create([
                'tenant_id' => $systemTenant->id,
                'multi_curriculum_version_id' => $version->id,
                'parent_id' => $phaseNode->id,
                'node_type' => $roleName,
                'code' => $roleName . '_SENTINEL_' . strtoupper(substr((string) $assignment->id, 0, 8)),
                'title' => $roleName . ' sentinel structure',
                'status' => 'ACTIVE',
                'source_id' => $version->source_id,
                'is_official' => true,
                'is_editable' => false,
                'metadata' => ['fixture_only' => true, 'sentinel' => true],
            ]);
        }

        $tp = TenantLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $systemTenant->id,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'parent_cp_id' => $sentinelCp->id,
            'outcome_type' => 'TP',
            'code' => 'TP-SENTINEL-' . strtoupper(substr((string) $assignment->id, 0, 8)),
            'title' => 'Sentinel tujuan pembelajaran',
            'description' => 'Must survive idempotent provisioning.',
            'sequence_number' => 901,
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $user->id,
            'metadata' => ['sentinel' => true, 'fixture_only' => true],
        ]);
        $atp = TenantLearningOutcome::create([
            'tenant_id' => $tenant->id,
            'tenant_curriculum_registration_id' => $registration->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $systemTenant->id,
            'subject_id' => $subject->id,
            'multi_curriculum_structure_id' => $subjectNode->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'parent_cp_id' => $sentinelCp->id,
            'parent_tp_id' => $tp->id,
            'outcome_type' => 'ATP',
            'code' => 'ATP-SENTINEL-' . strtoupper(substr((string) $assignment->id, 0, 8)),
            'title' => 'Sentinel alur tujuan pembelajaran',
            'description' => 'Must survive idempotent provisioning.',
            'sequence_number' => 902,
            'is_current' => true,
            'status' => 'PUBLISHED',
            'author_user_id' => $user->id,
            'metadata' => ['sentinel' => true, 'fixture_only' => true],
        ]);

        $sentinelMappingIds = [];
        foreach ([$tp, $atp] as $outcome) {
            foreach ($frameworkNodes as $roleName => $node) {
                $mapping = \App\Models\LearningOutcomeStructureMapping::create([
                    'tenant_id' => $tenant->id,
                    'tenant_learning_outcome_id' => $outcome->id,
                    'teacher_subject_assignment_id' => $assignment->id,
                    'tenant_curriculum_registration_id' => $registration->id,
                    'multi_curriculum_version_id' => $version->id,
                    'curriculum_owner_id' => $systemTenant->id,
                    'multi_curriculum_structure_id' => $node->id,
                    'mapping_role' => $roleName,
                    'weight' => 1,
                    'created_by' => $user->id,
                    'metadata' => ['sentinel' => true, 'fixture_only' => true],
                ]);
                $sentinelMappingIds[] = (string) $mapping->id;
            }
        }

        $sentinelOutcomeIds = [(string) $tp->id, (string) $atp->id];
        $outcomeCountBefore = TenantLearningOutcome::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->count();
        $mappingCountBefore = DB::table('tenant_learning_outcome_structure_mappings')
            ->where('tenant_id', $tenant->id)
            ->count();

        // Re-run the complete local provisioning chain and both curriculum
        // seeders. Existing teacher-authored TP/ATP projections are not disposable.
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->seed(\Database\Seeders\MadrasahIbtidaiyahMasterCpSeeder::class);
        $this->seed(\Database\Seeders\MadrasahIbtidaiyahKbcMasterSeeder::class);

        $this->assertSame(
            $outcomeCountBefore,
            TenantLearningOutcome::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count()
        );
        $this->assertSame(
            $mappingCountBefore,
            DB::table('tenant_learning_outcome_structure_mappings')->where('tenant_id', $tenant->id)->count()
        );
        foreach ([$tp, $atp] as $sentinel) {
            $this->assertDatabaseHas('tenant_learning_outcomes', [
                'id' => $sentinel->id,
                'tenant_id' => $tenant->id,
                'parent_cp_id' => $sentinelCp->id,
                'parent_tp_id' => $sentinel->outcome_type === 'ATP' ? $tp->id : null,
                'status' => 'PUBLISHED',
            ]);
        }
        $this->assertDatabaseHas('multi_learning_outcomes', [
            'id' => $sentinelCp->id,
            'source_id' => $sentinelSource->id,
            'source_checksum' => $sentinelChecksum,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $this->assertEqualsCanonicalizing(
            $sentinelMappingIds,
            DB::table('tenant_learning_outcome_structure_mappings')
                ->whereIn('tenant_learning_outcome_id', $sentinelOutcomeIds)
                ->orderBy('id')
                ->pluck('id')
                ->map('strval')
                ->all()
        );
        $this->assertSame(
            6,
            DB::table('tenant_learning_outcome_structure_mappings')
                ->whereIn('tenant_learning_outcome_id', $sentinelOutcomeIds)
                ->count()
        );
    }

    /**
     * Create an isolated, checksum-verified synthetic source for this test only.
     * The fixture is not a government artifact and never mutates generated DRAFT candidates.
     */
    private function createVerifiedSchedulingCurriculumFixture(Tenant $ownerTenant, Tenant $tenant, Subject $subject): array
    {
        $fixtureKey = strtoupper(substr(hash('sha256', (string) $subject->id . ':' . (string) $tenant->id), 0, 16));
        $payload = json_encode([
            'fixture_only' => true,
            'not_government_artifact' => true,
            'purpose' => 'Teacher exam scheduling integration test',
            'subject_id' => (string) $subject->id,
        ], JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $payload);
        $source = \App\Models\CurriculumReferenceSource::create([
            'tenant_id' => $ownerTenant->id,
            'issuer' => 'NISKALA-CBT TEST FIXTURE',
            'document_number' => 'EXAM-VERIFIED-' . $fixtureKey,
            'title' => 'Synthetic checksum-verified exam scheduling fixture',
            'document_version' => 'test-1',
            'source_uri' => 'urn:niskala-cbt:test:exam-verified:' . $fixtureKey,
            'checksum_sha256' => $checksum,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
            'verified_at' => now(),
            'metadata' => ['fixture_only' => true, 'not_government_artifact' => true],
        ]);
        $curriculum = MultiCurriculum::firstOrCreate(
            ['tenant_id' => $ownerTenant->id, 'code' => 'KURIKULUM_MERDEKA'],
            ['name' => 'Kurikulum Merdeka (test fixture)', 'status' => 'ACTIVE']
        );
        $version = MultiCurriculumVersion::create([
            'tenant_id' => $ownerTenant->id,
            'multi_curriculum_id' => $curriculum->id,
            'version_code' => 'EXAM-VERIFIED-' . $fixtureKey,
            'title' => 'Synthetic verified exam scheduling fixture',
            'effective_year' => 2026,
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $phaseNode = MultiCurriculumStructure::create([
            'tenant_id' => $ownerTenant->id,
            'multi_curriculum_version_id' => $version->id,
            'node_type' => 'PHASE',
            'code' => 'FASE_C',
            'title' => 'Fase C (synthetic test fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $subjectNode = MultiCurriculumStructure::create([
            'tenant_id' => $ownerTenant->id,
            'multi_curriculum_version_id' => $version->id,
            'parent_id' => $phaseNode->id,
            'node_type' => 'SUBJECT',
            'code' => 'FASE_C_MATEMATIKA',
            'title' => 'Matematika (synthetic test fixture)',
            'status' => 'ACTIVE',
            'source_id' => $source->id,
            'is_official' => true,
            'is_editable' => false,
        ]);
        $frameworkNodes = [];
        foreach (['PANCA_CINTA', 'PM_PRINCIPLE', 'DIMENSI_PROFIL_LULUSAN'] as $role) {
            $frameworkNodes[$role] = MultiCurriculumStructure::create([
                'tenant_id' => $ownerTenant->id,
                'multi_curriculum_version_id' => $version->id,
                'parent_id' => $phaseNode->id,
                'node_type' => $role,
                'code' => $role . '_EXAM_FIXTURE',
                'title' => $role . ' (synthetic test fixture)',
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'is_official' => true,
                'is_editable' => false,
            ]);
        }
        $registration = TenantCurriculumRegistration::create([
            'tenant_id' => $tenant->id,
            'multi_curriculum_version_id' => $version->id,
            'curriculum_owner_id' => $ownerTenant->id,
            'status' => 'ACTIVE',
            'registered_at' => now(),
        ]);
        $cps = [];
        for ($index = 1; $index <= 4; $index++) {
            $cps[] = MultiLearningOutcome::create([
                'tenant_id' => $ownerTenant->id,
                'multi_curriculum_version_id' => $version->id,
                'multi_curriculum_structure_id' => $subjectNode->id,
                'code' => 'CP-EXAM-' . $fixtureKey . '-' . $index,
                'outcome_type' => 'CP',
                'description' => 'Synthetic verified CP fixture ' . $index,
                'status' => 'ACTIVE',
                'source_id' => $source->id,
                'source_checksum' => $checksum,
                'is_official' => true,
                'is_editable' => false,
            ]);
        }

        return compact('source', 'version', 'registration', 'phaseNode', 'subjectNode', 'frameworkNodes', 'cps');
    }

    public function test_gender_formatter_localizes_legacy_codes_and_both_profile_views_use_it(): void
    {
        foreach ([
            'M' => ['L', 'Laki-laki'],
            'L' => ['L', 'Laki-laki'],
            'male' => ['L', 'Laki-laki'],
            'laki-laki' => ['L', 'Laki-laki'],
            'F' => ['P', 'Perempuan'],
            'P' => ['P', 'Perempuan'],
            'female' => ['P', 'Perempuan'],
            'perempuan' => ['P', 'Perempuan'],
        ] as $storedValue => [$shortLabel, $fullLabel]) {
            $this->assertSame($shortLabel, \App\Support\GenderLabel::shortLabel($storedValue));
            $this->assertSame($fullLabel, \App\Support\GenderLabel::fullLabel($storedValue));
        }

        $this->assertNull(\App\Support\GenderLabel::fullLabel(null));
        $this->assertNull(\App\Support\GenderLabel::fullLabel('UNKNOWN'));

        $teacherView = file_get_contents(resource_path('views/livewire/teacher/portal-profile.blade.php'));
        $studentView = file_get_contents(resource_path('views/livewire/student/profile.blade.php'));

        $this->assertStringContainsString('GenderLabel::fullLabel($profile->gender)', $teacherView);
        $this->assertStringContainsString('GenderLabel::fullLabel($profile->gender)', $studentView);
        $this->assertStringNotContainsString('{{ $profile->gender ?: ', $teacherView);
        $this->assertStringNotContainsString('{{ $profile->gender === \'M\'', $studentView);
    }

}
