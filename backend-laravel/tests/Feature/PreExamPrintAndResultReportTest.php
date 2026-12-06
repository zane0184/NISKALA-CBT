<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Http\Controllers\Api\V1\ReportController;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\Permission;
use App\Models\Rombel;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ReportHeaderService;
use App\Services\SchoolProfileResolver;
use App\Services\Reporting\ExamResultReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class PreExamPrintAndResultReportTest extends TestCase
{
    use RefreshDatabase;



    protected function setUp(): void
    {
        parent::setUp();

        config([
            'license.testing_bypass' => true,
            'license.pre_activation_2026' => false,
        ]);

        $tenantId = TenantContext::resolveDefaultTenantId();
        app(TenantContext::class)->setTenantId($tenantId);

        // Capture PHPUnit/Laravel's baseline handlers so PDF libraries cannot
        // leak temporary handlers into the next test.
        $this->baselineErrorHandler = set_error_handler(static fn () => false);
        restore_error_handler();

        $this->baselineExceptionHandler = set_exception_handler(
            static function (\\Throwable $exception): void {}
        );
        restore_exception_handler();
    }

    private mixed $baselineErrorHandler = null;

    private mixed $baselineExceptionHandler = null;

    protected function tearDown(): void
    {
        // Bound cleanup: remove only handlers added after setUp, without an
        // unbounded restore loop that could stall the PHPUnit worker.
        for ($attempt = 0; $attempt < 32; $attempt++) {
            $current = set_error_handler(static fn () => false);
            restore_error_handler();

            if ($current === $this->baselineErrorHandler) {
                break;
            }

            restore_error_handler();
        }

        for ($attempt = 0; $attempt < 32; $attempt++) {
            $current = set_exception_handler(
                static function (\\Throwable $exception): void {}
            );
            restore_exception_handler();

            if ($current === $this->baselineExceptionHandler) {
                break;
            }

            restore_exception_handler();
        }

        TenantContext::resetInstance();
        parent::tearDown();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $roleModel = Role::query()->firstOrCreate(['name' => $role], ['label' => $role]);
        $user->roles()->sync([$roleModel->id]);

        if ($role === 'ADMIN_MADRASAH') {
            $permissionIds = [];

            foreach (['exam.monitor', 'user.manage'] as $permissionName) {
                $permission = Permission::query()->firstOrCreate(
                    ['name' => $permissionName],
                    ['label' => $permissionName]
                );
                $permissionIds[] = $permission->id;
            }

            $roleModel->permissions()->syncWithoutDetaching($permissionIds);
        }

        return $user;
    }

    private function participant(Exam $exam, User $student, ?string $room = 'Ruang 01'): ExamParticipant
    {
        return ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'room_name' => $room,
            'attendance_status' => 'PRESENT',
        ]);
    }

    public function test_berita_acara_pdf_filters_participants_by_room_and_unassigned_room(): void
    {
        $admin = $this->userWithRole('ADMIN_MADRASAH');
        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now()->subMinute(),
            'start_at' => now()->subHour(),
            'end_at' => now()->addHour(),
        ]);
        $one = $this->userWithRole('SISWA');
        $two = $this->userWithRole('SISWA');
        $three = $this->userWithRole('SISWA');
        $this->participant($exam, $one, 'Ruang 01');
        $this->participant($exam, $two, 'Ruang 02');
        $this->participant($exam, $three, null);

        $capturedViews = [];
        $pdf = Mockery::mock();
        $pdf->shouldReceive('setPaper')->twice()->andReturnSelf();
        $pdf->shouldReceive('stream')->twice()->andReturn(response('%PDF-test', 200, ['Content-Type' => 'application/pdf']));
        Pdf::shouldReceive('loadView')->twice()->andReturnUsing(function ($view, $data) use (&$capturedViews, $pdf) {
            $capturedViews[] = $data;
            return $pdf;
        });

        $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($admin, 'sanctum')
            ->get('/api/v1/exams/'.$exam->id.'/monitoring/berita-acara/pdf?room_name=Ruang%2001')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($admin, 'sanctum')
            ->get('/api/v1/exams/'.$exam->id.'/monitoring/berita-acara/pdf?room_name=__UNASSIGNED__')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertCount(1, $capturedViews[0]['participants']);
        $this->assertSame('Ruang 01', $capturedViews[0]['participants']->first()['room_name']);
        $this->assertCount(1, $capturedViews[1]['participants']);
        $this->assertNull($capturedViews[1]['participants']->first()['room_name']);
    }

    public function test_login_cards_reset_password_return_pdf_and_never_write_plaintext_to_audit_log(): void
    {
        $admin = $this->userWithRole('ADMIN_MADRASAH');
        $student = $this->userWithRole('SISWA');
        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now()->subMinute(),
            'start_at' => now()->subHour(),
            'end_at' => now()->addHour(),
        ]);
        $participant = $this->participant($exam, $student);
        $capturedView = [];

        $pdf = Mockery::mock();
        $pdf->shouldReceive('setPaper')->once()->with('a4', 'portrait')->andReturnSelf();
        $pdf->shouldReceive('stream')->once()->andReturn(response('%PDF-test', 200, ['Content-Type' => 'application/pdf']));
        Pdf::shouldReceive('loadView')
            ->once()
            ->with('reports.pdf.login-cards', Mockery::capture($capturedView))
            ->andReturn($pdf);

        $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/exams/'.$exam->id.'/monitoring/login-cards/pdf', [
                'participant_ids' => [$participant->id],
            ])
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $password = $capturedView['cards'][0]['plainPassword'] ?? null;
        $this->assertIsString($password);
        $this->assertSame(8, strlen($password));
        $student->refresh();
        $this->assertTrue(Hash::check($password, $student->password));

        Auth::logout();
        $this->assertTrue(Auth::attempt(['email' => $student->email, 'password' => $password]));

        $auditRows = DB::table('audit_logs')->get();
        $this->assertStringNotContainsString($password, json_encode($auditRows->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_login_cards_reject_in_progress_and_locked_attempts_with_http_422(): void
    {
        $admin = $this->userWithRole('ADMIN_MADRASAH');
        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now()->subMinute(),
            'start_at' => now()->subHour(),
            'end_at' => now()->addHour(),
        ]);

        foreach (['IN_PROGRESS', 'LOCKED'] as $status) {
            $student = $this->userWithRole('SISWA');
            $participant = $this->participant($exam, $student);
            ExamAttempt::factory()->create([
                'exam_id' => $exam->id,
                'participant_id' => $participant->id,
                'status' => $status,
            ]);

            $this->withHeaders(['Accept' => 'application/json'])
                ->actingAs($admin, 'sanctum')
                ->postJson('/api/v1/exams/'.$exam->id.'/monitoring/login-cards/pdf', [
                    'participant_ids' => [$participant->id],
                ])
                ->assertUnprocessable();
        }
    }

    public function test_exam_results_json_exposes_attendance_makeup_and_null_score_for_not_attempted(): void
    {
        $teacher = $this->userWithRole('GURU');
        $teacherRole = Role::query()->where('name', 'GURU')->firstOrFail();
        $reportPermission = Permission::query()->firstOrCreate(
            ['name' => 'report.view'],
            ['label' => 'Lihat laporan']
        );
        $teacherRole->permissions()->syncWithoutDetaching([$reportPermission->id]);

        $academicYear = AcademicYear::factory()->create();
        $semester = Semester::query()->create([
            'academic_year_id' => $academicYear->id,
            'term' => '1',
            'is_active' => true,
        ]);
        $subject = Subject::factory()->create();
        $rombel = Rombel::factory()->create(['academic_year_id' => $academicYear->id]);

        $teacherProfile = TeacherProfile::query()->create([
            'user_id' => $teacher->id,
            'employee_identifier' => '3276010101900001',
            'employment_status' => 'HONORER',
            'nip' => null,
            'nik' => '3276010101900001',
            'nuptk' => null,
            'full_name' => $teacher->name,
        ]);
        $assignment = TeacherSubjectAssignment::query()->create([
            'teacher_profile_id' => $teacherProfile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $academicYear->id,
            'semester_id' => $semester->id,
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addDay()->toDateString(),
            'status' => 'ACTIVE',
            'created_by' => $teacher->id,
        ]);
        $assessment = Assessment::factory()->create([
            'academic_year_id' => $academicYear->id,
            'semester_id' => $semester->id,
            'subject_id' => $subject->id,
            'teacher_subject_assignment_id' => $assignment->id,
            'created_by' => $teacher->id,
        ]);
        $exam = Exam::factory()->create([
            'assessment_id' => $assessment->id,
            'created_by' => $teacher->id,
        ]);

        $student = $this->userWithRole('SISWA');
        $studentProfile = StudentProfile::query()->create([
            'user_id' => $student->id,
            'nis' => 'NIS-'.$student->id,
            'full_name' => $student->name,
        ]);
        DB::table('rombel_student')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $student->tenant_id,
            'student_id' => $studentProfile->id,
            'rombel_id' => $rombel->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $participant = $this->participant($exam, $student, 'Ruang 03');
        $participant->forceFill([
            'attendance_status' => 'EXCUSED',
            'is_makeup' => true,
            'roster_snapshot' => ['rombel_name' => 'Kelas 6A'],
        ])->save();

        $attempt = (new ExamAttempt())->forceFill([
            'status' => 'NOT_ATTEMPTED',
            'attempt_number' => 0,
        ]);
        $attempt->setRelation('participant', $participant->setRelation('user', $student));
        $attempt->setRelation('exam', $exam);
        $attempt->setRelation('score', null);

        $paginator = new LengthAwarePaginator([$attempt], 1, 15, 1);
        $reportService = $this->mock(ExamResultReportService::class);
        $reportService->shouldReceive('getResults')->once()->andReturn($paginator);
        $reportService->shouldReceive('getAllResultsForExport')->once()->andReturn(collect([$attempt]));
        $this->mock(AuditService::class)->shouldReceive('log')->twice();
        $this->mock(SchoolProfileResolver::class)->shouldReceive('resolve')->once()->andReturn(null);
        $this->mock(ReportHeaderService::class)->shouldReceive('getLocalLogoDataUri')->once()->with(null)->andReturn(null);

        $request = Request::create('/api/v1/reports/exams/'.$exam->id.'/results', 'GET');
        $request->setUserResolver(fn () => $teacher);
        $response = app(ReportController::class)->examResults($request, $exam);
        $payload = $response->getData(true)['data'][0];

        $this->assertSame('NOT_ATTEMPTED', $payload['status']);
        $this->assertNull($payload['score']);
        $this->assertSame('EXCUSED', $payload['attendance_status']);
        $this->assertTrue($payload['is_makeup']);
        $this->assertSame('Ruang 03', $payload['room_name']);

        $pdfViewData = [];
        $pdf = Mockery::mock();
        $pdf->shouldReceive('download')->once()->andReturn(response('%PDF-test', 200, ['Content-Type' => 'application/pdf']));
        Pdf::shouldReceive('loadView')
            ->once()
            ->with('reports.pdf.exam-results', Mockery::capture($pdfViewData))
            ->andReturn($pdf);
        $pdfResponse = app(ReportController::class)->exportPdf($request, $exam);

        $this->assertSame('application/pdf', $pdfResponse->headers->get('content-type'));
        $this->assertSame('NOT_ATTEMPTED', $pdfViewData['results']->first()->status);
        $this->assertTrue($pdfViewData['results']->first()->participant->is_makeup);
    }
}
