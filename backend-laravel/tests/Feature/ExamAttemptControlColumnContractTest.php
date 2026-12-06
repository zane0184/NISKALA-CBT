<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptScore;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamParticipant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AttemptDeviceLeaseService;
use App\Services\AuditService;
use App\Services\ExamAttemptControlService;
use App\Services\ScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ExamAttemptControlColumnContractTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_reset_attempt_uses_real_participant_and_current_score_pointer_columns(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);

        $adminRole = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $attemptRecover = Permission::create(['name' => 'exam.attempt.recover', 'label' => 'Pemulihan Attempt']);
        $adminRole->permissions()->attach($attemptRecover->id);
        $admin->roles()->attach($adminRole->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
            'end_at' => now()->addHour(),
        ]);

        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'COMPLETED',
        ]);

        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'SUBMITTED',
        ]);

        $score = ExamAttemptScore::factory()->create([
            'exam_id' => $exam->id,
            'attempt_id' => $attempt->id,
            'student_id' => $student->id,
            'grading_status' => 'FINALIZED',
        ]);

        ExamAttemptScoreCurrent::query()->create([
            'tenant_id' => $tenant->id,
            'attempt_id' => $attempt->id,
            'current_score_id' => $score->id,
            'scoring_version' => 1,
        ]);

        // Deliberately authenticate a different user: the explicit service actor
        // must remain authoritative in the persisted AuditLog snapshot.
        $this->actingAs($student);

        $audit = app(AuditService::class);

        $leases = Mockery::mock(AttemptDeviceLeaseService::class);
        $leases->shouldReceive('revokeForTerminalControl')
            ->once()
            ->with(Mockery::type(ExamAttempt::class), 'RESET_ATTEMPT', (string) $admin->id);

        $service = new ExamAttemptControlService(
            $audit,
            $leases,
            Mockery::mock(ScoringService::class),
        );

        $reset = $service->resetAttempt($admin, $exam, $attempt, 'Pemulihan attempt atas permintaan madrasah');

        $this->assertSame('RESET', $reset->status);
        $this->assertSame('ELIGIBLE', $participant->fresh()->status);
        $this->assertDatabaseMissing('exam_attempt_score_current', [
            'attempt_id' => $attempt->id,
        ]);
        $this->assertDatabaseHas('exam_attempt_scores', [
            'id' => $score->id,
            'attempt_id' => $attempt->id,
        ]);

        $event = AuditLog::query()->where('action', 'ATTEMPT_RESET')->sole();
        $this->assertSame('USER', $event->actor_type);
        $this->assertSame($admin->id, $event->user_id);
        $this->assertSame($admin->name, $event->actor_name_snapshot);
        $this->assertSame('ADMIN_MADRASAH', $event->actor_role_snapshot);
        $this->assertSame(['fence_generation', 'participant_status', 'status'], $this->sortedKeys($event->old_values));
        $this->assertSame(['fence_generation', 'participant_status', 'reason', 'status'], $this->sortedKeys($event->new_values));
        $this->assertSame('SUBMITTED', $event->old_values['status']);
        $this->assertSame('COMPLETED', $event->old_values['participant_status']);
        $this->assertSame('RESET', $event->new_values['status']);
        $this->assertSame('ELIGIBLE', $event->new_values['participant_status']);
        $this->assertSame('Pemulihan attempt atas permintaan madrasah', $event->new_values['reason']);
        $this->assertArrayNotHasKey('tenant_id', $event->new_values);
    }

    public function test_role_bootstrapper_grants_recovery_only_to_admin_without_expanding_teacher_permissions(): void
    {
        Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        Role::create(['name' => 'GURU', 'label' => 'Guru']);
        Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        Role::query()->firstOrCreate(['name' => 'KAMAD'], ['label' => 'Kepala Madrasah']);

        app(\App\Services\RolePermissionBootstrapper::class)->bootstrap();

        $admin = Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail();
        $teacher = Role::query()->where('name', 'GURU')->firstOrFail();
        $student = Role::query()->where('name', 'SISWA')->firstOrFail();

        $this->assertTrue($admin->permissions()->where('name', 'exam.attempt.recover')->exists());
        $this->assertFalse($admin->permissions()->where('name', 'exam.manage')->exists());
        $this->assertTrue($teacher->permissions()->where('name', 'exam.manage')->exists());
        $this->assertFalse($teacher->permissions()->where('name', 'exam.attempt.recover')->exists());
        $this->assertFalse($student->permissions()->where('name', 'exam.attempt.recover')->exists());
    }

    public function test_takeover_release_resolves_attempt_using_participant_id(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.monitor', 'label' => 'Monitoring Ujian']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id, 'status' => 'PUBLISHED',
            'locked_at' => now(), 'end_at' => now()->addHour(),
        ]);
        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id, 'user_id' => $student->id, 'status' => 'STARTED',
        ]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id, 'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS', 'device_fingerprint' => 'old-device',
        ]);

        $this->actingAs($admin);
        $audit = app(AuditService::class);
        // Compare against the persisted row, not a potentially stale in-memory default.
        $initialGeneration = (int) $attempt->fresh()->fence_generation;
        $leases = Mockery::mock(AttemptDeviceLeaseService::class);
        $leases->shouldReceive('releaseForTakeover')->once()->with(
            Mockery::type(ExamAttempt::class), 'replacement-device-001', (string) $admin->id
        )->andReturnUsing(function (ExamAttempt $lockedAttempt, string $targetDeviceId, string $actorId): bool {
            $lockedAttempt->forceFill([
                'device_fingerprint' => null,
                'fence_generation' => 2,
            ])->save();

            return true;
        });

        $service = new ExamAttemptControlService($audit, $leases, Mockery::mock(ScoringService::class));
        $result = $service->releaseDeviceForTakeover($admin, $exam, $attempt, 'replacement-device-001', 'Perangkat lama rusak');

        $this->assertSame($attempt->id, $result->id);
        $this->assertSame('IN_PROGRESS', $result->status);

        $event = AuditLog::query()->where('action', 'ATTEMPT_DEVICE_TAKEOVER_RELEASE')->sole();
        $this->assertSame($admin->id, $event->user_id);
        $this->assertSame('USER', $event->actor_type);
        $this->assertSame(['fence_generation', 'status'], $this->sortedKeys($event->old_values));
        $this->assertSame(['fence_generation', 'reason', 'status'], $this->sortedKeys($event->new_values));
        $this->assertSame($initialGeneration, (int) $event->old_values['fence_generation']);
        $this->assertSame(2, (int) $event->new_values['fence_generation']);
        $this->assertArrayNotHasKey('device_fingerprint', $event->old_values);
        $this->assertArrayNotHasKey('target_device_hash', $event->new_values);
        $this->assertSame('Perangkat lama rusak', $event->new_values['reason']);
    }

    public function test_force_submit_resolves_attempt_and_marks_participant_completed(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.monitor', 'label' => 'Monitoring Ujian']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id, 'status' => 'PUBLISHED',
            'locked_at' => now(), 'end_at' => now()->addHour(),
        ]);
        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id, 'user_id' => $student->id, 'status' => 'STARTED',
        ]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id, 'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS', 'expires_at' => now()->addMinutes(20),
        ]);
        $score = ExamAttemptScore::factory()->create([
            'exam_id' => $exam->id, 'attempt_id' => $attempt->id, 'student_id' => $student->id,
        ]);

        $this->actingAs($admin);
        $audit = app(AuditService::class);
        $leases = Mockery::mock(AttemptDeviceLeaseService::class);
        $leases->shouldReceive('revokeForTerminalControl')->once()->with(
            Mockery::type(ExamAttempt::class), 'FORCE_SUBMIT', (string) $admin->id
        );
        $scoring = Mockery::mock(ScoringService::class);
        $scoring->shouldReceive('scoreAttempt')->once()->with(Mockery::type(ExamAttempt::class))->andReturn($score);

        $service = new ExamAttemptControlService($audit, $leases, $scoring);
        $result = $service->forceSubmit($admin, $exam, $attempt, 'Siswa tidak dapat mengirim');

        $this->assertSame('SUBMITTED', $result['attempt']->status);
        $this->assertSame('COMPLETED', $participant->fresh()->status);
        $this->assertSame($score->id, $result['score']->id);
        $this->assertNull($result['scoring_blocked']);

        $event = AuditLog::query()->where('action', 'ATTEMPT_FORCE_SUBMIT')->sole();
        $this->assertSame($admin->id, $event->user_id);
        $this->assertSame('IN_PROGRESS', $event->old_values['status']);
        $this->assertSame('STARTED', $event->old_values['participant_status']);
        $this->assertSame('SUBMITTED', $event->new_values['status']);
        $this->assertSame('COMPLETED', $event->new_values['participant_status']);
        $this->assertSame('Siswa tidak dapat mengirim', $event->new_values['reason']);
        $this->assertArrayNotHasKey('device_fingerprint', $event->new_values);
    }

    public function test_extend_time_resolves_attempt_using_participant_id(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.manage', 'label' => 'Kelola Ujian']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id, 'status' => 'PUBLISHED',
            'locked_at' => now(), 'end_at' => now()->addHour(),
        ]);
        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id, 'user_id' => $student->id, 'status' => 'STARTED',
        ]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id, 'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS', 'expires_at' => now()->addMinutes(20),
        ]);
        // Compare from the persisted timestamp because MySQL stores this column
        // at second precision while the original now() value may carry microseconds.
        $originalExpiry = $attempt->fresh()->expires_at;

        $this->actingAs($admin);
        $audit = app(AuditService::class);

        $service = new ExamAttemptControlService(
            $audit,
            Mockery::mock(AttemptDeviceLeaseService::class),
            Mockery::mock(ScoringService::class),
        );
        $result = $service->extendTime($admin, $exam, $attempt, 15, 'Gangguan jaringan terverifikasi');

        $this->assertSame($attempt->id, $result->id);
        $this->assertEquals(900, $originalExpiry->diffInSeconds($result->expires_at));
        $this->assertSame('IN_PROGRESS', $result->status);

        $event = AuditLog::query()->where('action', 'ATTEMPT_TIME_EXTENDED')->sole();
        $this->assertSame($admin->id, $event->user_id);
        $this->assertSame($originalExpiry->toISOString(), $event->old_values['expires_at']);
        $this->assertSame($result->expires_at->toISOString(), $event->new_values['expires_at']);
        $this->assertSame(15, (int) $event->new_values['minutes_added']);
        $this->assertSame('Gangguan jaringan terverifikasi', $event->new_values['reason']);
    }

    private function sortedKeys(?array $values): array
    {
        $keys = array_keys($values ?? []);
        sort($keys);

        return $keys;
    }

}
