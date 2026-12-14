<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Http\Controllers\Api\V1\ExamAttemptController;
use App\Http\Controllers\Api\V1\MonitoringController;
use App\Http\Controllers\StudentExamController;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ActiveExamLoginGuard;
use App\Services\AttemptAuthSessionBinding;
use App\Services\AttemptDeviceLeaseService;
use App\Services\TeacherPortal\ExamRosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class MonitoringMakeupExamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // This suite exercises exam operations, not Publisher license enforcement.
        // Keep the real license middleware in the request pipeline but use its
        // explicit test-only bypass, matching the focused monitoring route suite.
        config([
            'license.testing_bypass' => true,
            'license.pre_activation_2026' => false,
        ]);

        $tenantId = TenantContext::resolveDefaultTenantId();
        app(TenantContext::class)->setTenantId($tenantId);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_reset_attempts_do_not_consume_student_quota_on_index_or_show(): void
    {
        $student = $this->makeUser('SISWA');
        $exam = $this->makeExpiredPublishedExam($student);
        $participant = $this->makeParticipant($exam, $student, [
            'eligible_from' => now()->subMinutes(5),
            'eligible_until' => now()->addHour(),
            'attempt_limit_override' => 1,
        ]);
        ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'attempt_number' => 1,
            'status' => 'RESET',
            'started_at' => now()->subMinutes(10),
        ]);

        $this->mockRosterAsCurrentMember();
        $this->actingAs($student);

        $indexRequest = Request::create('/student/exams', 'GET');
        $indexRequest->setUserResolver(fn () => $student);
        $indexView = app(StudentExamController::class)->index($indexRequest);
        $row = $indexView->getData()['examRows']->first();
        $this->assertSame(0, $row['attemptCount']);
        $this->assertTrue($row['canOpen']);

        $showRequest = Request::create('/student/exams/'.$exam->id, 'GET');
        $showRequest->setUserResolver(fn () => $student);
        $showRequest->setLaravelSession(app('session.store'));
        $showView = app(StudentExamController::class)->show($showRequest, $exam);
        $this->assertSame(0, $showView->getData()['attemptCount']);
        $this->assertTrue($showView->getData()['canStart']);
    }

    public function test_monitor_can_schedule_absent_and_excused_participants_and_audit_each_change(): void
    {
        $admin = $this->makeUser('ADMIN_MADRASAH', ['exam.monitor']);
        $exam = $this->makeExpiredPublishedExam($admin);
        $this->actingAs($admin);

        foreach ([ExamParticipant::ATTENDANCE_ABSENT, ExamParticipant::ATTENDANCE_EXCUSED] as $attendance) {
            $student = $this->makeUser('SISWA');
            $participant = $this->makeParticipant($exam, $student, [
                'status' => 'COMPLETED',
                'attendance_status' => $attendance,
            ]);
            $request = Request::create('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/makeup-exam', 'POST', [
                'eligible_from' => now()->addMinutes(5)->toDateTimeString(),
                'eligible_until' => now()->addHours(2)->toDateTimeString(),
                'attempt_limit_override' => 2,
                'reason' => 'Susulan karena siswa tidak hadir',
            ]);
            $request->setUserResolver(fn () => $admin);

            $response = app(MonitoringController::class)->scheduleMakeupExam($request, $exam, $participant);
            $this->assertSame(200, $response->getStatusCode());
            $participant->refresh();
            $this->assertSame('ELIGIBLE', $participant->status);
            $this->assertSame(ExamParticipant::ATTENDANCE_UNMARKED, $participant->attendance_status);
            $this->assertSame(2, $participant->attempt_limit_override);
            $this->assertNotNull($participant->eligible_until);

            $clearOverrideRequest = Request::create('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/makeup-exam', 'POST', [
                'eligible_until' => now()->addHours(3)->toDateTimeString(),
                'attempt_limit_override' => null,
                'reason' => 'Kembali ke batas global ujian',
            ]);
            $clearOverrideRequest->setUserResolver(fn () => $admin);
            $clearResponse = app(MonitoringController::class)->scheduleMakeupExam($clearOverrideRequest, $exam, $participant);
            $this->assertSame(200, $clearResponse->getStatusCode());
            $this->assertNull($participant->fresh()->attempt_limit_override);

            $this->assertTrue(AuditLog::query()
                ->where('action', 'PARTICIPANT_MAKEUP_EXAM_SCHEDULED')
                ->where('entity_type', 'ExamParticipant')
                ->where('entity_id', (string) $participant->id)
                ->exists());
        }
    }

    public function test_makeup_schedule_is_rejected_while_participant_has_in_progress_attempt(): void
    {
        $admin = $this->makeUser('ADMIN_MADRASAH', ['exam.monitor']);
        $student = $this->makeUser('SISWA');
        $exam = $this->makeExpiredPublishedExam($admin);
        $participant = $this->makeParticipant($exam, $student, [
            'attendance_status' => ExamParticipant::ATTENDANCE_EXCUSED,
        ]);
        ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
            'expires_at' => now()->addMinutes(30),
        ]);
        $this->actingAs($admin);

        $request = Request::create('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/makeup-exam', 'POST', [
            'eligible_until' => now()->addHours(2)->toDateTimeString(),
            'reason' => 'Remedial terjadwal',
        ]);
        $request->setUserResolver(fn () => $admin);
        $response = app(MonitoringController::class)->scheduleMakeupExam($request, $exam, $participant);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(ExamParticipant::ATTENDANCE_EXCUSED, $participant->fresh()->attendance_status);
    }

    public function test_makeup_schedule_is_rejected_when_participant_has_locked_attempt(): void
    {
        $admin = $this->makeUser('ADMIN_MADRASAH', ['exam.monitor']);
        $student = $this->makeUser('SISWA');
        $exam = $this->makeExpiredPublishedExam($admin);
        $participant = $this->makeParticipant($exam, $student, ['status' => 'STARTED']);
        ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'LOCKED',
            'expires_at' => now()->addMinutes(30),
            'locked_at' => now(),
            'locked_reason' => 'Pelanggaran integritas',
        ]);
        $this->actingAs($admin);

        $request = Request::create('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/makeup-exam', 'POST', [
            'eligible_until' => now()->addHours(2)->toDateTimeString(),
            'reason' => 'Remedial terjadwal',
        ]);
        $request->setUserResolver(fn () => $admin);
        $response = app(MonitoringController::class)->scheduleMakeupExam($request, $exam, $participant);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Peserta masih memiliki sesi ujian aktif atau terkunci (IN_PROGRESS/LOCKED). Selesaikan atau reset sesi tersebut terlebih dahulu sebelum menjadwalkan susulan.', $response->getData(true)['message']);
        $this->assertSame('STARTED', $participant->fresh()->status);
    }

    public function test_student_can_start_makeup_attempt_after_global_exam_end_without_changing_global_end(): void
    {
        $student = $this->makeUser('SISWA');
        $exam = $this->makeExpiredPublishedExam($student);
        $globalEndAt = $exam->end_at->copy();
        $participant = $this->makeParticipant($exam, $student, [
            'eligible_from' => now()->subMinute(),
            'eligible_until' => now()->addHour(),
            'attempt_limit_override' => 1,
        ]);
        ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'attempt_number' => 1,
            'status' => 'RESET',
            'started_at' => now()->subMinutes(10),
        ]);

        $this->mockRosterAsCurrentMember();
        $binding = Mockery::mock(AttemptAuthSessionBinding::class);
        $binding->shouldReceive('identity')->once()->andReturn([
            'hash' => hash('sha256', 'test-session'),
            'type' => 'WEB',
        ]);
        $this->app->instance(AttemptAuthSessionBinding::class, $binding);

        $loginGuard = Mockery::mock(ActiveExamLoginGuard::class);
        $loginGuard->shouldReceive('hasActiveAttempt')->once()->andReturn(false);
        $this->app->instance(ActiveExamLoginGuard::class, $loginGuard);

        $deviceLease = Mockery::mock(AttemptDeviceLeaseService::class);
        $deviceLease->shouldReceive('createForAttempt')->once()->andReturn(true);
        $this->app->instance(AttemptDeviceLeaseService::class, $deviceLease);

        $this->actingAs($student);
        $response = $this->postJson('/api/v1/exams/'.$exam->id.'/attempts', [], [
            'X-Device-Binding-ID' => 'makeup-test-device',
        ]);

        $response->assertCreated();
        $data = $response->json('data');
        $this->assertSame('IN_PROGRESS', $data['status']);
        $this->assertGreaterThan(now()->subSecond()->timestamp, strtotime($data['expires_at']));
        $this->assertLessThanOrEqual($participant->eligible_until->timestamp, strtotime($data['expires_at']));
        $this->assertEquals($globalEndAt->timestamp, $exam->fresh()->end_at->timestamp);
    }

    private function makeUser(string $roleName, array $permissions = []): User
    {
        $user = User::factory()->create();
        $role = Role::query()->firstOrCreate(['name' => $roleName], ['label' => $roleName]);
        $user->roles()->sync([$role->id]);
        foreach ($permissions as $permissionName) {
            $permission = Permission::query()->firstOrCreate(['name' => $permissionName], ['label' => $permissionName]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        return $user;
    }

    private function makeExpiredPublishedExam(User $creator): Exam
    {
        return Exam::factory()->create([
            'created_by' => $creator->id,
            'status' => 'PUBLISHED',
            'locked_at' => now()->subHours(3),
            'start_at' => now()->subHours(2),
            'end_at' => now()->subHour(),
            'duration_seconds' => 3600,
            'attempt_limit' => 1,
            'require_token' => false,
            'token' => null,
        ]);
    }

    private function makeParticipant(Exam $exam, User $student, array $attributes = []): ExamParticipant
    {
        return ExamParticipant::factory()->create(array_merge([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'ELIGIBLE',
        ], $attributes));
    }

    private function mockRosterAsCurrentMember(): void
    {
        $roster = Mockery::mock(ExamRosterService::class);
        $roster->shouldReceive('isCurrentMember')->andReturn(true);
        $roster->shouldReceive('hasActiveAttempt')->andReturn(false);
        $this->app->instance(ExamRosterService::class, $roster);
    }
}
