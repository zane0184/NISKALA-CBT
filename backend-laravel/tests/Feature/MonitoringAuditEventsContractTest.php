<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Http\Controllers\Api\V1\MonitoringController;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamProctorAssignment;
use App\Models\ExamParticipant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class MonitoringAuditEventsContractTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_monitoring_events_are_limited_to_the_selected_exam_and_hide_raw_audit_payloads(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.monitor', 'label' => 'Monitoring Ujian']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);
        $this->actingAs($admin);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
            'end_at' => now()->addHour(),
        ]);
        $otherExam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
            'end_at' => now()->addHour(),
        ]);

        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'status' => 'STARTED',
        ]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
        ]);
        $otherParticipant = ExamParticipant::factory()->create([
            'exam_id' => $otherExam->id,
            'status' => 'STARTED',
        ]);
        $otherAttempt = ExamAttempt::factory()->create([
            'exam_id' => $otherExam->id,
            'participant_id' => $otherParticipant->id,
            'status' => 'IN_PROGRESS',
        ]);

        $proctor = User::factory()->create(['tenant_id' => $tenant->id]);
        $otherProctor = User::factory()->create(['tenant_id' => $tenant->id]);
        $proctorAssignment = ExamProctorAssignment::create([
            'tenant_id' => $tenant->id,
            'exam_id' => $exam->id,
            'proctor_user_id' => $proctor->id,
            'assigned_by' => $admin->id,
            'starts_at' => now()->subMinute(),
            'expires_at' => now()->addMinutes(20),
            'status' => 'ACTIVE',
            'assignment_reason' => 'Penugasan sementara pengawas ujian kelas lima',
        ]);
        $otherProctorAssignment = ExamProctorAssignment::create([
            'tenant_id' => $tenant->id,
            'exam_id' => $otherExam->id,
            'proctor_user_id' => $otherProctor->id,
            'assigned_by' => $admin->id,
            'starts_at' => now()->subMinute(),
            'expires_at' => now()->addMinutes(20),
            'status' => 'ACTIVE',
            'assignment_reason' => 'Penugasan pengawas untuk ujian kelas enam',
        ]);

        $audit = app(AuditService::class);
        $audit->log('TARGET_EXAM_EVENT', 'Exam', (string) $exam->id, null, [
            'private_payload' => 'must-not-be-returned',
            'token' => 'secret-token',
        ]);
        $audit->log('TARGET_ATTEMPT_EVENT', 'ExamAttempt', (string) $attempt->id, [
            'answer' => 'private-answer',
        ], [
            'device_secret' => 'private-device-secret',
        ]);
        // Attempt-control services preserve ExamAttempt::class as the entity
        // type. The monitoring projection must include this FQCN event while
        // keeping its raw payload hidden from the response.
        $audit->log('ATTEMPT_RESET', ExamAttempt::class, (string) $attempt->id, [
            'status' => 'IN_PROGRESS',
            'fence_generation' => 2,
            'device_fingerprint' => 'private-device-fingerprint',
        ], [
            'status' => 'RESET',
            'participant_status' => 'ELIGIBLE',
            'fence_generation' => 3,
            'reason' => 'Disetujui 081234567890 oleh admin@example.com',
        ]);
        $audit->log('OTHER_EXAM_EVENT', 'Exam', (string) $otherExam->id);
        $audit->log('OTHER_ATTEMPT_EVENT', 'ExamAttempt', (string) $otherAttempt->id);
        $audit->log('ATTEMPT_RESET', ExamAttempt::class, (string) $otherAttempt->id, null, [
            'status' => 'RESET',
            'participant_status' => 'ELIGIBLE',
            'fence_generation' => 3,
            'reason' => 'must not be visible for another exam',
        ]);
        $audit->log('EXAM_PROCTOR_ASSIGNMENT_CREATE', 'ExamProctorAssignment', (string) $proctorAssignment->id, null, [
            'id' => $proctorAssignment->id,
            'exam_id' => $exam->id,
            'proctor_user_id' => $proctor->id,
            'status' => 'ACTIVE',
            'starts_at' => $proctorAssignment->starts_at->toISOString(),
            'expires_at' => $proctorAssignment->expires_at->toISOString(),
            'revoked_at' => null,
            'assignment_reason' => 'Penugasan sementara pengawas ujian kelas lima',
            'tenant_id' => $tenant->id,
            'assigned_by' => $admin->id,
        ]);
        $audit->log('EXAM_PROCTOR_ASSIGNMENT_CREATE', 'ExamProctorAssignment', (string) $otherProctorAssignment->id, null, [
            'id' => $otherProctorAssignment->id,
            'exam_id' => $otherExam->id,
            'proctor_user_id' => $otherProctor->id,
            'status' => 'ACTIVE',
            'starts_at' => $otherProctorAssignment->starts_at->toISOString(),
            'expires_at' => $otherProctorAssignment->expires_at->toISOString(),
            'revoked_at' => null,
            'assignment_reason' => 'Penugasan pengawas untuk ujian kelas enam',
        ]);

        $response = app(MonitoringController::class)->events(
            Request::create('/api/v1/exams/'.$exam->id.'/monitoring/events', 'GET'),
            $exam
        );

        $payload = $response->getData(true);
        $events = $payload['data']['data'];

        $this->assertSame(
            ['ATTEMPT_RESET', 'EXAM_PROCTOR_ASSIGNMENT_CREATE', 'TARGET_ATTEMPT_EVENT', 'TARGET_EXAM_EVENT'],
            collect($events)->pluck('action')->sort()->values()->all()
        );

        $controlEvent = AuditLog::query()
            ->where('action', 'ATTEMPT_RESET')
            ->where('entity_type', ExamAttempt::class)
            ->where('entity_id', $attempt->id)
            ->sole();
        $this->assertSame([
            'fence_generation' => 2,
            'status' => 'IN_PROGRESS',
        ], $this->normalizeAuditPayload($controlEvent->old_values));
        $this->assertSame([
            'fence_generation' => 3,
            'participant_status' => 'ELIGIBLE',
            'reason' => 'Disetujui [REDACTED] oleh [REDACTED]',
            'status' => 'RESET',
        ], $this->normalizeAuditPayload($controlEvent->new_values));
        $this->assertArrayNotHasKey('device_fingerprint', $controlEvent->old_values);

        $assignmentEvent = collect($events)->firstWhere('action', 'EXAM_PROCTOR_ASSIGNMENT_CREATE');
        $this->assertNotNull($assignmentEvent);
        $this->assertSame('ExamProctorAssignment', $assignmentEvent['entity_type']);
        $this->assertSame((string) $proctorAssignment->id, $assignmentEvent['entity_id']);
        $storedAssignmentEvent = AuditLog::query()
            ->where('action', 'EXAM_PROCTOR_ASSIGNMENT_CREATE')
            ->where('entity_id', $proctorAssignment->id)
            ->sole();
        $this->assertSame('Penugasan sementara pengawas ujian kelas lima', $storedAssignmentEvent->new_values['assignment_reason']);
        $this->assertArrayNotHasKey('tenant_id', $storedAssignmentEvent->new_values);
        $this->assertArrayNotHasKey('assigned_by', $storedAssignmentEvent->new_values);

        foreach ($events as $event) {
            $this->assertArrayHasKey('actor_type', $event);
            $this->assertArrayHasKey('actor_name_snapshot', $event);
            $this->assertArrayNotHasKey('old_values', $event);
            $this->assertArrayNotHasKey('new_values', $event);
            $this->assertArrayNotHasKey('ip_address', $event);
            $this->assertArrayNotHasKey('user_agent', $event);
            $this->assertSame('USER', $event['actor_type']);
            $this->assertSame($admin->name, $event['actor_name_snapshot']);
        }

        $this->assertDatabaseHas('audit_logs', [
            'id' => AuditLog::query()->where('action', 'TARGET_EXAM_EVENT')->value('id'),
            'new_values->token' => '[REDACTED]',
        ]);
    }

    private function normalizeAuditPayload(?array $payload): array
    {
        $payload ??= [];
        ksort($payload);

        return $payload;
    }

    public function test_monitoring_events_require_the_exam_monitor_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $admin->roles()->attach($role->id);
        $this->actingAs($admin);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
            'end_at' => now()->addHour(),
        ]);

        $this->expectException(AuthorizationException::class);

        app(MonitoringController::class)->events(
            Request::create('/api/v1/exams/'.$exam->id.'/monitoring/events', 'GET'),
            $exam
        );
    }
}
