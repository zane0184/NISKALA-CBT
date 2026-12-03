<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\DeviceLease;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AttemptDeviceLeaseService;
use App\Services\AuditService;
use App\Services\ExamAttemptControlService;
use App\Services\ScoringService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class AttemptRecoveryLeaseRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_local_admin_with_recovery_permission_can_reset_and_fence_the_old_session(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);

        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create([
            'name' => 'exam.attempt.recover',
            'label' => 'Pemulihan Attempt',
        ]);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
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
            'device_fingerprint' => 'old-device-binding',
        ]);
        $attempt->forceFill([
            'fence_generation' => 4,
            'auth_session_hash' => hash('sha256', 'old-session'),
            'auth_session_type' => 'web',
            'auth_session_bound_at' => now(),
        ])->save();

        $registeredDeviceId = (string) Str::uuid();
        $deviceToken = (string) Str::uuid();
        DB::table('registered_devices')->insert([
            'id' => $registeredDeviceId,
            'tenant_id' => $tenant->id,
            'user_id' => $student->id,
            'installation_uuid' => (string) Str::uuid(),
            'device_token' => $deviceToken,
            'device_token_hash' => hash('sha256', $deviceToken),
            'device_name' => 'Test device',
            'platform' => 'ANDROID',
            'status' => 'ACTIVE',
            'registered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $lease = DeviceLease::create([
            'tenant_id' => $tenant->id,
            'exam_attempt_id' => $attempt->id,
            'registered_device_id' => $registeredDeviceId,
            'auth_session_hash' => hash('sha256', 'old-session'),
            'fence_generation' => 4,
            'status' => 'ACTIVE',
            'leased_at' => now(),
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->actingAs($admin);

        $service = new ExamAttemptControlService(
            app(AuditService::class),
            app(AttemptDeviceLeaseService::class),
            Mockery::mock(ScoringService::class),
        );

        $reset = $service->resetAttempt(
            $admin,
            $exam,
            $attempt,
            'Perangkat siswa rusak dan sesi harus dimulai ulang',
        );

        $this->assertSame('RESET', $reset->fresh()->status);
        $this->assertSame(5, (int) $reset->fresh()->fence_generation);
        $this->assertNull($reset->fresh()->auth_session_hash);
        $this->assertNull($reset->fresh()->auth_session_type);
        $this->assertNull($reset->fresh()->device_fingerprint);
        $this->assertSame('ELIGIBLE', $participant->fresh()->status);

        $this->assertDatabaseHas('device_leases', [
            'id' => $lease->id,
            'status' => 'REVOKED',
            'released_by' => $admin->id,
            'release_reason' => 'RESET_ATTEMPT',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'action' => 'ATTEMPT_RESET',
            'entity_type' => ExamAttempt::class,
            'entity_id' => (string) $attempt->id,
        ]);
    }
    public function test_admin_without_recovery_permission_is_denied_at_service_boundary_without_mutation(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);

        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $legacyPermission = Permission::create([
            'name' => 'exam.manage',
            'label' => 'Kelola Ujian',
        ]);
        $role->permissions()->attach($legacyPermission->id);
        $admin->roles()->attach($role->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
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
        ]);

        $this->actingAs($admin);
        $service = new ExamAttemptControlService(
            app(AuditService::class),
            app(AttemptDeviceLeaseService::class),
            Mockery::mock(ScoringService::class),
        );

        try {
            $service->resetAttempt($admin, $exam, $attempt, 'Percobaan tanpa izin pemulihan');
            $this->fail('Reset harus ditolak tanpa exam.attempt.recover.');
        } catch (AuthorizationException) {
            $this->assertSame('IN_PROGRESS', $attempt->fresh()->status);
            $this->assertSame('STARTED', $participant->fresh()->status);
            $this->assertDatabaseMissing('audit_logs', [
                'action' => 'ATTEMPT_RESET',
                'entity_id' => (string) $attempt->id,
            ]);
        }
    }

    public function test_admin_cannot_reset_archived_exam_even_with_recovery_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.attempt.recover', 'label' => 'Pemulihan Attempt']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'ARCHIVED',
            'locked_at' => now(),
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
        ]);

        $this->actingAs($admin);
        $service = new ExamAttemptControlService(
            app(AuditService::class),
            app(AttemptDeviceLeaseService::class),
            Mockery::mock(ScoringService::class),
        );

        try {
            $service->resetAttempt($admin, $exam, $attempt, 'Alasan yang cukup panjang untuk audit');
            $this->fail('Reset pada ujian ARCHIVED harus ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame('IN_PROGRESS', $attempt->fresh()->status);
            $this->assertSame('STARTED', $participant->fresh()->status);
            $this->assertDatabaseMissing('audit_logs', [
                'action' => 'ATTEMPT_RESET',
                'entity_id' => (string) $attempt->id,
            ]);
        }
    }

    public function test_reset_rejects_short_audit_reason_before_mutating_attempt(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'exam.attempt.recover', 'label' => 'Pemulihan Attempt']);
        $role->permissions()->attach($permission->id);
        $admin->roles()->attach($role->id);

        $exam = Exam::factory()->create([
            'created_by' => $admin->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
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
        ]);

        $this->actingAs($admin);
        $service = new ExamAttemptControlService(
            app(AuditService::class),
            app(AttemptDeviceLeaseService::class),
            Mockery::mock(ScoringService::class),
        );

        try {
            $service->resetAttempt($admin, $exam, $attempt, 'pendek');
            $this->fail('Reason yang terlalu pendek harus ditolak.');
        } catch (ValidationException) {
            $this->assertSame('IN_PROGRESS', $attempt->fresh()->status);
            $this->assertSame('STARTED', $participant->fresh()->status);
            $this->assertDatabaseMissing('audit_logs', [
                'action' => 'ATTEMPT_RESET',
                'entity_id' => (string) $attempt->id,
            ]);
        }
    }

    public function test_user_without_admin_role_or_recovery_permission_receives_http_403(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $owner = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $unauthorizedUser = User::factory()->create(['is_active' => true]);

        $exam = Exam::factory()->create([
            'created_by' => $owner->id,
            'status' => 'PUBLISHED',
            'locked_at' => now(),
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
        ]);

        $service = new ExamAttemptControlService(
            app(AuditService::class),
            app(AttemptDeviceLeaseService::class),
            Mockery::mock(ScoringService::class),
        );

        Route::post(
            '/_test/attempt-recovery/{exam}/{attempt}',
            function (Exam $exam, ExamAttempt $attempt) use ($service, $unauthorizedUser) {
                $service->resetAttempt(
                    $unauthorizedUser,
                    $exam,
                    $attempt,
                    'Pengguna tanpa role dan permission Admin',
                );

                return response()->noContent();
            }
        );

        $this->actingAs($unauthorizedUser)
            ->post('/_test/attempt-recovery/'.$exam->id.'/'.$attempt->id)
            ->assertNotFound();

        $this->assertSame('IN_PROGRESS', $attempt->fresh()->status);
        $this->assertSame('STARTED', $participant->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'ATTEMPT_RESET',
            'entity_id' => (string) $attempt->id,
        ]);
    }

}
