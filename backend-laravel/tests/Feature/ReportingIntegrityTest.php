<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptAnswer;
use App\Models\ExamAttemptScore;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamParticipant;
use App\Models\ExamQuestionScore;
use App\Models\ExamQuestionSnapshot;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\User;
use App\Services\Reporting\ExamResultReportService;
use App\Services\Reporting\ExamSummaryReportService;
use App\Services\Reporting\QuestionReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $tenantId = TenantContext::resolveDefaultTenantId();
        app(TenantContext::class)->setTenantId($tenantId);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_question_report_counts_unique_participants_and_ignores_reset_attempts(): void
    {
        $student = User::factory()->create();
        $exam = Exam::factory()->create();
        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
        ]);

        $question = Question::query()->create([
            'owner_type' => 'PERSONAL',
            'owner_user_id' => $student->id,
            'created_by' => $student->id,
        ]);
        $version = QuestionVersion::query()->create([
            'question_id' => $question->id,
            'question_type' => 'MC',
            'stem' => 'Pertanyaan uji',
            'created_by' => $student->id,
        ]);
        $snapshot = ExamQuestionSnapshot::query()->create([
            'exam_id' => $exam->id,
            'source_question_id' => $question->id,
            'source_question_version_id' => $version->id,
            'sequence' => 0,
            'points' => 1,
            'snapshot_stem' => 'Pertanyaan uji',
            'snapshot_options' => [],
            'metadata' => ['question_type' => 'MC'],
        ]);

        $resetAttempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'attempt_number' => 1,
            'status' => 'RESET',
            'created_at' => now()->subHour(),
        ]);
        $validAttempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'attempt_number' => 2,
            'status' => 'SUBMITTED',
            'created_at' => now(),
        ]);

        $resetScore = ExamAttemptScore::factory()->create([
            'exam_id' => $exam->id,
            'attempt_id' => $resetAttempt->id,
            'student_id' => $student->id,
            'raw_score' => 100,
            'scoring_version' => 1,
        ]);
        ExamAttemptScoreCurrent::query()->create([
            'attempt_id' => $resetAttempt->id,
            'current_score_id' => $resetScore->id,
            'scoring_version' => 1,
        ]);
        $validScore = ExamAttemptScore::factory()->create([
            'exam_id' => $exam->id,
            'attempt_id' => $validAttempt->id,
            'student_id' => $student->id,
            'raw_score' => 1,
            'scoring_version' => 1,
        ]);
        ExamAttemptScoreCurrent::query()->create([
            'attempt_id' => $validAttempt->id,
            'current_score_id' => $validScore->id,
            'scoring_version' => 1,
        ]);

        foreach ([$resetAttempt, $validAttempt] as $attempt) {
            ExamQuestionScore::query()->create([
                'exam_id' => $exam->id,
                'attempt_id' => $attempt->id,
                'snapshot_id' => $snapshot->id,
                'student_id' => $student->id,
                'question_type' => 'MC',
                'awarded_score' => $attempt->id === $validAttempt->id ? 1 : 100,
                'max_score' => 1,
                'scoring_version' => 1,
            ]);
        }
        ExamAttemptAnswer::query()->create([
            'exam_id' => $exam->id,
            'exam_attempt_id' => $validAttempt->id,
            'exam_question_snapshot_id' => $snapshot->id,
            'student_id' => $student->id,
            'answer_payload' => ['selected_option_id' => 'A'],
            'answer_state' => 'ANSWERED',
        ]);

        $report = app(QuestionReportService::class)->getQuestionReport($exam);

        $this->assertCount(1, $report);
        $this->assertSame(1, $report[0]['answered_count']);
        $this->assertSame(0, $report[0]['not_answered_count']);
        $this->assertSame(1, $report[0]['total_responses']);
        $this->assertSame(1, $report[0]['correct_count']);
        $this->assertSame(1.0, $report[0]['average_score']);
    }

    public function test_result_and_summary_reports_include_unattempted_makeup_students_and_exclude_reset_attempts(): void
    {
        $exam = Exam::factory()->create();

        $resetOnlyStudent = User::factory()->create();
        $resetOnlyParticipant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $resetOnlyStudent->id,
            'eligible_until' => now()->addDay(),
            'attendance_status' => ExamParticipant::ATTENDANCE_ABSENT,
        ]);
        $resetAttempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $resetOnlyParticipant->id,
            'status' => 'RESET',
        ]);
        $resetScore = ExamAttemptScore::factory()->create([
            'exam_id' => $exam->id,
            'attempt_id' => $resetAttempt->id,
            'student_id' => $resetOnlyStudent->id,
            'raw_score' => 99,
            'scoring_version' => 1,
        ]);
        ExamAttemptScoreCurrent::query()->create([
            'attempt_id' => $resetAttempt->id,
            'current_score_id' => $resetScore->id,
            'scoring_version' => 1,
        ]);

        $attemptedStudent = User::factory()->create();
        $attemptedParticipant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $attemptedStudent->id,
            'attendance_status' => ExamParticipant::ATTENDANCE_PRESENT,
        ]);
        $validAttempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $attemptedParticipant->id,
            'status' => 'SUBMITTED',
        ]);
        $validScore = ExamAttemptScore::factory()->create([
            'exam_id' => $exam->id,
            'attempt_id' => $validAttempt->id,
            'student_id' => $attemptedStudent->id,
            'raw_score' => 75,
            'max_score' => 100,
            'percentage' => 75,
            'scoring_version' => 1,
        ]);
        ExamAttemptScoreCurrent::query()->create([
            'attempt_id' => $validAttempt->id,
            'current_score_id' => $validScore->id,
            'scoring_version' => 1,
        ]);

        $unattemptedStudent = User::factory()->create();
        $unattemptedParticipant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $unattemptedStudent->id,
            'eligible_until' => now()->addDays(2),
            'attendance_status' => ExamParticipant::ATTENDANCE_EXCUSED,
        ]);

        $resultService = app(ExamResultReportService::class);
        $rows = $resultService->getAllResultsForExport($exam);
        $this->assertCount(3, $rows);
        $this->assertSame(
            ['NOT_ATTEMPTED', 'NOT_ATTEMPTED', 'SUBMITTED'],
            $rows->pluck('status')->sort()->values()->all()
        );

        $resetOnlyRow = $rows->firstWhere('participant_id', $resetOnlyParticipant->id);
        $unattemptedRow = $rows->firstWhere('participant_id', $unattemptedParticipant->id);
        $this->assertSame('NOT_ATTEMPTED', $resetOnlyRow->status);
        $this->assertTrue((bool) $resetOnlyRow->is_makeup);
        $this->assertSame(ExamParticipant::ATTENDANCE_ABSENT, $resetOnlyRow->attendance_status);
        $this->assertSame('NOT_ATTEMPTED', $unattemptedRow->status);
        $this->assertTrue((bool) $unattemptedRow->is_makeup);
        $this->assertSame(ExamParticipant::ATTENDANCE_EXCUSED, $unattemptedRow->attendance_status);

        $summary = app(ExamSummaryReportService::class)->getSummary($exam);
        $this->assertSame(3, $summary['participant_count']);
        $this->assertSame(1, $summary['attempt_count']);
        $this->assertSame(2, $summary['not_attempted_count']);
        $this->assertSame(1, $summary['total_scored']);
        $this->assertSame(75.0, $summary['average_score']);
        $this->assertSame(75.0, $summary['highest_score']);
        $this->assertSame(75.0, $summary['lowest_score']);
    }

    public function test_result_status_search_and_roster_filters_apply_to_participant_rows(): void
    {
        $exam = Exam::factory()->create();
        $student = User::factory()->create(['name' => 'Siswa Alpha']);
        ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'roster_snapshot' => ['rombel_id' => 'rombel-a', 'rombel_name' => 'Kelas A'],
        ]);

        $service = app(ExamResultReportService::class);

        $this->assertCount(1, $service->getAllResultsForExport($exam, [
            'status' => 'NOT_ATTEMPTED',
            'search' => 'Alpha',
            'rombel_id' => 'rombel-a',
        ]));
        $this->assertCount(0, $service->getAllResultsForExport($exam, [
            'status' => 'SUBMITTED',
        ]));
        $this->assertCount(0, $service->getAllResultsForExport($exam, [
            'rombel_id' => 'rombel-b',
        ]));
    }
}
