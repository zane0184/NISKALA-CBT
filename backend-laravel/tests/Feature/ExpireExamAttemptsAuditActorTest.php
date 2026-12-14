<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\ExamQuestionSnapshot;
use App\Models\ExamAttemptAnswer;
use App\Models\ExamAttemptScore;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ExpireExamAttemptsAuditActorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_expiry_command_records_system_actor_and_does_not_fabricate_score_for_invalid_question_order(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $owner = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $exam = Exam::factory()->create([
            'created_by' => $owner->id,
            'status' => 'PUBLISHED',
            'locked_at' => now()->subHour(),
            'start_at' => now()->subHour(),
            'end_at' => now()->addHour(),
        ]);
        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'STARTED',
        ]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
            'expires_at' => now()->subMinute(),
            'question_order' => null,
        ]);

        $exitCode = Artisan::call('cbt:expire-attempts', ['--limit' => 10]);

        $this->assertSame(0, $exitCode);
        $this->assertSame('EXPIRED', $attempt->fresh()->status);
        $this->assertSame('COMPLETED', $participant->fresh()->status);

        $event = AuditLog::query()
            ->where('action', 'EXPIRE_ATTEMPT')
            ->where('entity_id', (string) $attempt->id)
            ->sole();

        $this->assertNull($event->user_id);
        $this->assertSame('SYSTEM', $event->actor_type);
        $this->assertSame('ExpireExamAttemptsCommand', $event->actor_name_snapshot);
        $this->assertSame('IN_PROGRESS', $event->old_values['status'] ?? null);
        $this->assertSame('EXPIRED', $event->new_values['status'] ?? null);
        $this->assertSame('MISSING_OR_INVALID_QUESTION_ORDER', $event->new_values['scoring_skipped_reason'] ?? null);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'SCORE_ATTEMPT',
            'entity_type' => \App\Models\ExamAttemptScore::class,
        ]);
    }

    public function test_expiry_command_passes_system_actor_to_valid_score_event(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $owner = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $exam = Exam::factory()->create([
            'created_by' => $owner->id,
            'status' => 'PUBLISHED',
            'locked_at' => now()->subHour(),
            'start_at' => now()->subHour(),
            'end_at' => now()->addHour(),
        ]);
        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'STARTED',
        ]);

        $question = Question::create([
            'created_by' => $owner->id,
            'status' => 'PUBLISHED',
        ]);
        $questionVersion = QuestionVersion::create([
            'question_id' => $question->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MULTIPLE_CHOICE',
            'stem' => 'Which option is correct?',
            'status' => 'PUBLISHED',
            'is_current' => true,
            'created_by' => $owner->id,
        ]);
        $snapshot = ExamQuestionSnapshot::create([
            'exam_id' => $exam->id,
            'source_question_id' => $question->id,
            'source_question_version_id' => $questionVersion->id,
            'sequence' => 1,
            'points' => 5,
            'snapshot_stem' => 'Which option is correct?',
            'snapshot_options' => [
                ['id' => 'option-correct', 'is_correct' => true],
                ['id' => 'option-wrong', 'is_correct' => false],
            ],
            'metadata' => ['question_type' => 'MC'],
        ]);

        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
            'expires_at' => now()->subMinute(),
            'question_order' => [$snapshot->id],
        ]);
        ExamAttemptAnswer::create([
            'exam_id' => $exam->id,
            'exam_attempt_id' => $attempt->id,
            'exam_question_snapshot_id' => $snapshot->id,
            'student_id' => $student->id,
            'answer_payload' => ['selected_option_id' => 'option-correct'],
            'answer_state' => 'ANSWERED',
        ]);

        $exitCode = Artisan::call('cbt:expire-attempts', ['--limit' => 10]);

        $this->assertSame(0, $exitCode);
        $this->assertSame('EXPIRED', $attempt->fresh()->status);

        $score = ExamAttemptScore::query()
            ->where('attempt_id', $attempt->id)
            ->sole();
        $this->assertSame(5.0, (float) $score->raw_score);
        $this->assertSame(5.0, (float) $score->max_score);
        $this->assertSame(100.0, (float) $score->percentage);

        $scoreEvent = AuditLog::query()
            ->where('action', 'SCORE_ATTEMPT')
            ->where('entity_type', ExamAttemptScore::class)
            ->where('entity_id', (string) $score->id)
            ->sole();

        $this->assertNull($scoreEvent->user_id);
        $this->assertSame('SYSTEM', $scoreEvent->actor_type);
        $this->assertSame('ExpireExamAttemptsCommand', $scoreEvent->actor_name_snapshot);
        $this->assertSame((string) $attempt->id, $scoreEvent->new_values['attempt_id'] ?? null);
        $this->assertSame('EXPIRE_ATTEMPT', AuditLog::query()
            ->where('entity_id', (string) $attempt->id)
            ->where('action', 'EXPIRE_ATTEMPT')
            ->sole()
            ->action);
    }

}
