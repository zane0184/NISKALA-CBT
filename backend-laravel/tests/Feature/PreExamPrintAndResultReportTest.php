<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\ReportController;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Mockery;
use App\Models\Role;
use Tests\TestCase;

class PreExamPrintAndResultReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('monitor', fn () => true);
        Gate::define('viewExamResults', fn () => true);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $roleModel = Role::query()->firstOrCreate(['name' => $role], ['label' => $role]);
        $user->roles()->sync([$roleModel->id]);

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
        $exam = Exam::factory()->create();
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

        $this->actingAs($admin)
            ->get('/api/v1/exams/'.$exam->id.'/monitoring/berita-acara/pdf?room_name=Ruang%2001')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($admin)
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
        $exam = Exam::factory()->create();
        $participant = $this->participant($exam, $student);
        $capturedView = [];

        $pdf = Mockery::mock();
        $pdf->shouldReceive('setPaper')->once()->with('a4', 'portrait')->andReturnSelf();
        $pdf->shouldReceive('stream')->once()->andReturn(response('%PDF-test', 200, ['Content-Type' => 'application/pdf']));
        Pdf::shouldReceive('loadView')
            ->once()
            ->with('reports.pdf.login-cards', Mockery::capture($capturedView))
            ->andReturn($pdf);

        $this->actingAs($admin)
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
        $exam = Exam::factory()->create();

        foreach (['IN_PROGRESS', 'LOCKED'] as $status) {
            $student = $this->userWithRole('SISWA');
            $participant = $this->participant($exam, $student);
            ExamAttempt::factory()->create([
                'exam_id' => $exam->id,
                'participant_id' => $participant->id,
                'status' => $status,
            ]);

            $this->actingAs($admin)
                ->postJson('/api/v1/exams/'.$exam->id.'/monitoring/login-cards/pdf', [
                    'participant_ids' => [$participant->id],
                ])
                ->assertUnprocessable();
        }
    }

    public function test_exam_results_json_exposes_attendance_makeup_and_null_score_for_not_attempted(): void
    {
        $admin = $this->userWithRole('ADMIN_MADRASAH');
        $exam = Exam::factory()->make();
        $student = User::factory()->make(['name' => 'Siswa Susulan']);
        $participant = (new ExamParticipant())->forceFill([
            'attendance_status' => 'EXCUSED',
            'is_makeup' => true,
            'room_name' => 'Ruang 03',
            'roster_snapshot' => ['rombel_name' => 'Kelas 6A'],
        ]);
        $participant->setRelation('user', $student);
        $attempt = (new ExamAttempt())->forceFill([
            'status' => 'NOT_ATTEMPTED',
            'attempt_number' => 0,
        ]);
        $attempt->setRelation('participant', $participant);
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
        $request->setUserResolver(fn () => $admin);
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
