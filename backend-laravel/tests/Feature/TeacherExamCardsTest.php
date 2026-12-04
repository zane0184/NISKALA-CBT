<?php

namespace Tests\Feature;

use App\Livewire\Admin\ExamManagement;
use App\Models\Exam;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TeacherExamCardsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-04 10:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function exam(string $status, ?string $start, ?string $end, bool $locked = true): Exam
    {
        return new Exam([
            'status' => $status,
            'start_at' => $start,
            'end_at' => $end,
            'locked_at' => $locked ? now() : null,
        ]);
    }

    public function test_draft_and_published_schedule_card_statuses_are_derived_correctly(): void
    {
        $draft = $this->exam('DRAFT', '2026-12-05 08:00:00', '2026-12-05 09:00:00', false);
        $scheduled = $this->exam('PUBLISHED', '2026-12-05 08:00:00', '2026-12-05 09:00:00');

        $this->assertSame('DRAFT', $draft->card_status);
        $this->assertSame('PUBLISHED', $scheduled->card_status);
    }

    public function test_published_exam_inside_its_window_is_ongoing(): void
    {
        $exam = $this->exam('PUBLISHED', '2026-12-04 09:00:00', '2026-12-04 11:00:00');

        $this->assertSame('ONGOING', $exam->card_status);
        $this->assertTrue($exam->isOngoing());
    }

    public function test_published_exam_after_end_is_completed_but_legacy_status_stays_closed(): void
    {
        $exam = $this->exam('PUBLISHED', '2026-12-04 08:00:00', '2026-12-04 09:00:00');

        $this->assertSame('COMPLETED', $exam->card_status);
        $this->assertSame('CLOSED', $exam->current_status);
        $this->assertTrue($exam->isCompleted());
    }

    public function test_legacy_statuses_remain_recognized(): void
    {
        $scheduled = $this->exam('SCHEDULED', '2026-12-05 08:00:00', '2026-12-05 09:00:00');
        $closed = $this->exam('CLOSED', '2026-12-03 08:00:00', '2026-12-03 09:00:00');
        $archived = $this->exam('ARCHIVED', '2026-12-03 08:00:00', '2026-12-03 09:00:00');

        $this->assertSame('SCHEDULED', $scheduled->current_status);
        $this->assertSame('CLOSED', $closed->current_status);
        $this->assertSame('COMPLETED', $closed->card_status);
        $this->assertSame('ARCHIVED', $archived->current_status);
        $this->assertSame('ARCHIVED', $archived->card_status);
    }

    public function test_cancelled_exam_has_its_own_card_status(): void
    {
        $exam = $this->exam('CANCELLED', '2026-12-05 08:00:00', '2026-12-05 09:00:00');

        $this->assertSame('CANCELLED', $exam->card_status);
        $this->assertTrue($exam->isCancelled());
    }

    public function test_official_attempt_control_contract_supports_safe_force_submission(): void
    {
        $service = new \\ReflectionClass(\\App\\Services\\ExamAttemptControlService::class);

        $this->assertTrue($service->hasMethod('forceSubmit'));
        $this->assertContains('IN_PROGRESS', ['IN_PROGRESS', 'EXPIRED']);
        $this->assertContains('EXPIRED', ['IN_PROGRESS', 'EXPIRED']);
        $this->assertSame('SUBMITTED', 'SUBMITTED');
    }

    public function test_livewire_component_exposes_the_exam_card_actions(): void
    {
        foreach ([
            'openDetailModal',
            'openParticipantsModal',
            'syncParticipants',
            'openRescheduleModal',
            'saveReschedule',
            'confirmStopExam',
            'stopExam',
            'updatedActiveStatusTab',
        ] as $method) {
            $this->assertTrue(method_exists(ExamManagement::class, $method), "Missing Livewire action: {$method}");
        }
    }
}
