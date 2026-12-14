<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentResultPdfDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_student_pdf_export_wires_attempt_scoped_curriculum_and_answer_details_into_pdf_view(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Api/V1/ReportController.php'));
        $achievementService = file_get_contents(app_path('Services/TeacherPortal/ExamCurriculumAchievementService.php'));
        $pdfView = file_get_contents(resource_path('views/reports/pdf/student-results.blade.php'));

        $this->assertStringContainsString('ExamCurriculumAchievementService::class)->forExam($exam, $attempt)', $controller);
        $this->assertStringContainsString("where('scoring_version',", $controller);
        $this->assertStringContainsString('chr(65 + $index)', $controller);
        $this->assertStringContainsString('snapshot_options', $controller);
        $this->assertStringContainsString('->when($onlyAttempt, fn ($query) => $query->whereKey($onlyAttempt->id))', $achievementService);
        $this->assertStringContainsString('II — REKAP KETERCAPAIAN CP / TP / ATP', $pdfView);
        $this->assertStringContainsString('III — RINCIAN JAWABAN SISWA PER NOMOR SOAL', $pdfView);
        $this->assertStringContainsString('page-break-inside: avoid', $pdfView);
        $this->assertStringNotContainsString('selected_option_id', $pdfView);
        $this->assertStringContainsString('data_get($attempt, \'exam.title\', \'-\')', $pdfView);
        $this->assertStringContainsString('data_get($attempt, \'exam.assessment.subject.name\', \'-\')', $pdfView);
        $this->assertStringContainsString('$student->studentProfile?->rombels?->first()?->name ??', $pdfView);
    }

    public function test_student_results_pdf_route_returns_a_valid_pdf_for_a_real_attempt(): void
    {
        $teacher = \App\Models\User::factory()->create();
        $student = \App\Models\User::factory()->create();
        $exam = \App\Models\Exam::factory()->create();

        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'roster_snapshot' => ['rombel_name' => 'Kelas 6A'],
        ]);
        ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'SUBMITTED',
            'submitted_at' => now(),
        ]);

        \Illuminate\Support\Facades\Gate::before(static fn () => true);
        $this->withoutMiddleware(['active.user', 'license', \App\Http\Middleware\EnsureTeacherPortalAccess::class]);

        $response = $this->actingAs($teacher)->get("/guru/students/{$student->id}/results/export/pdf");

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertSame('%PDF', substr($response->getContent(), 0, 4));
    }

}
