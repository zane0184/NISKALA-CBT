<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\DeviceLease;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\LocalInstallationIdentity;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TeacherPortal\ExamRosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class StudentDualLoginProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        // Ensure API feature tests reach the CBT controllers without weakening
        // license enforcement outside the explicit testing environment.
        config(['license.testing_bypass' => true]);

        $this->tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($this->tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $this->student = User::factory()->create([
            'is_active' => true,
            'password' => 'password',
        ]);

        $studentRole = Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        $this->student->roles()->attach($studentRole->id);

        StudentProfile::create([
            'user_id' => $this->student->id,
            'nisn' => '1234567890',
            'full_name' => $this->student->name,
        ]);

        LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) \Illuminate\Support\Str::uuid(),
            'key_id' => 'test-installation-key',
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => hash('sha256', 'test-public-key'),
            'registered_domain' => 'cbt.test',
            'product_code' => 'CBT-MADRASAH',
            'product_version' => 'test',
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_web_session_student_can_start_attempt_through_session_authenticated_endpoint(): void
    {
        $exam = Exam::factory()->create([
            'status' => 'PUBLISHED',
            'locked_at' => now(),
            'start_at' => now()->subMinutes(5),
            'end_at' => now()->addHour(),
            'duration_seconds' => 3600,
            'require_token' => false,
        ]);
        ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $this->student->id,
            'status' => 'ASSIGNED',
        ]);

        $roster = Mockery::mock(ExamRosterService::class);
        $roster->shouldReceive('isCurrentMember')->andReturn(true);
        $this->app->instance(ExamRosterService::class, $roster);

        $host = 'madrasah-'.\\Illuminate\\Support\\Str::uuid().'.test';
        $response = $this->withServerVariables([
            'HTTP_HOST' => $host,
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
            'HTTP_ORIGIN' => 'https://'.$host,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => $host,
            'HTTP_X_FORWARDED_PORT' => '443',
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withSession(['_token' => 'wave7-csrf-token'])
            ->actingAs($this->student, 'web')
            ->withHeaders([
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
                'X-CSRF-TOKEN' => 'wave7-csrf-token',
                'X-Device-Binding-ID' => 'wave7-web-session-device',
            ])
            ->postJson('/api/v1/exams/'.$exam->id.'/attempts');

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'IN_PROGRESS')
            ->assertJsonMissing(['message' => 'Unauthenticated.']);

        $this->assertSame(1, ExamAttempt::query()->where('exam_id', $exam->id)->count());
        $this->assertSame('WEB_SESSION', ExamAttempt::query()->where('exam_id', $exam->id)->value('auth_session_type'));
        $this->assertSame($host, request()->getHttpHost());
        $this->assertTrue(request()->isSecure());
    }

    public function test_api_login_is_rejected_while_student_has_an_active_attempt(): void
    {
        $this->createActiveAttempt();

        $tokensBefore = DB::table('personal_access_tokens')
            ->where('tokenable_id', $this->student->id)
            ->count();

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => '1234567890',
            'password' => 'password',
            'device_name' => 'second-device',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ACTIVE_EXAM_SESSION');

        $this->assertSame(
            $tokensBefore,
            DB::table('personal_access_tokens')->where('tokenable_id', $this->student->id)->count(),
            'Login kedua tidak boleh menerbitkan token baru saat Attempt aktif.'
        );
    }

    public function test_web_login_is_rejected_while_student_has_an_active_attempt(): void
    {
        $this->createActiveAttempt();

        $response = $this->from('/login')->post('/login', [
            'identifier' => '1234567890',
            'password' => 'password',
        ]);

        $response->assertRedirect('/login')
            ->assertSessionHasErrors('identifier');

        $this->assertGuest();
    }

    public function test_second_api_token_cannot_resume_an_attempt_bound_to_the_first_token(): void
    {
        [$exam, $attempt] = $this->createActiveAttempt();

        $firstToken = $this->student->createToken('first-device');
        $secondToken = $this->student->createToken('second-device');
        $firstTokenId = $firstToken->accessToken->getKey();
        $firstSessionHash = hash_hmac(
            'sha256',
            'sanctum-token:'.$firstTokenId,
            (string) config('app.key')
        );

        $attempt->forceFill([
            'auth_session_hash' => $firstSessionHash,
            'auth_session_type' => 'SANCTUM_TOKEN',
            'auth_session_bound_at' => now(),
            'device_fingerprint' => 'first-device-binding',
            'fence_generation' => 1,
        ])->save();

        DeviceLease::create([
            'tenant_id' => $this->tenant->id,
            'exam_attempt_id' => $attempt->id,
            'registered_device_id' => null,
            'auth_session_hash' => $firstSessionHash,
            'fence_generation' => 1,
            'status' => 'ACTIVE',
            'leased_at' => now(),
            'expires_at' => now()->addMinutes(5),
        ]);

        $response = $this->withToken($secondToken->plainTextToken)
            ->withHeaders([
                'X-Device-Binding-ID' => 'second-device-binding',
                'X-CBT-Fence-Generation' => '1',
            ])
            ->postJson('/api/v1/exams/'.$exam->id.'/attempts');

        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ATTEMPT_SESSION_MISMATCH');

        $this->assertSame('IN_PROGRESS', $attempt->fresh()->status);
        $this->assertSame($firstSessionHash, $attempt->fresh()->auth_session_hash);
        $this->assertSame(1, (int) $attempt->fresh()->fence_generation);
    }

    public function test_preissued_second_token_cannot_start_another_exam_while_first_attempt_is_active(): void
    {
        [, $firstAttempt] = $this->createActiveAttempt();

        $firstToken = $this->student->createToken('first-device');
        $secondToken = $this->student->createToken('second-device');
        $firstSessionHash = hash_hmac(
            'sha256',
            'sanctum-token:'.$firstToken->accessToken->getKey(),
            (string) config('app.key')
        );

        $firstAttempt->forceFill([
            'auth_session_hash' => $firstSessionHash,
            'auth_session_type' => 'SANCTUM_TOKEN',
            'auth_session_bound_at' => now(),
            'device_fingerprint' => 'first-device-binding',
            'fence_generation' => 1,
        ])->save();

        DeviceLease::create([
            'tenant_id' => $this->tenant->id,
            'exam_attempt_id' => $firstAttempt->id,
            'registered_device_id' => null,
            'auth_session_hash' => $firstSessionHash,
            'fence_generation' => 1,
            'status' => 'ACTIVE',
            'leased_at' => now(),
            'expires_at' => now()->addMinutes(5),
        ]);

        $secondExam = Exam::factory()->create([
            'status' => 'PUBLISHED',
            'locked_at' => now(),
            'start_at' => now()->subMinutes(5),
            'end_at' => now()->addHour(),
            'duration_seconds' => 3600,
            'require_token' => false,
        ]);
        $secondParticipant = ExamParticipant::factory()->create([
            'exam_id' => $secondExam->id,
            'user_id' => $this->student->id,
            'status' => 'ASSIGNED',
        ]);

        // The student is legitimately assigned to this second exam. The guard
        // must still reject a second active attempt on a different auth session.
        $roster = Mockery::mock(ExamRosterService::class);
        $roster->shouldReceive('isCurrentMember')->andReturn(true);
        $this->app->instance(ExamRosterService::class, $roster);

        $response = $this->withToken($secondToken->plainTextToken)
            ->withHeaders([
                'X-Device-Binding-ID' => 'second-device-binding',
                'X-CBT-Fence-Generation' => '1',
            ])
            ->postJson('/api/v1/exams/'.$secondExam->id.'/attempts');

        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ACTIVE_EXAM_SESSION');

        $this->assertSame(0, ExamAttempt::query()
            ->where('exam_id', $secondExam->id)
            ->where('participant_id', $secondParticipant->id)
            ->count());
        $this->assertSame('IN_PROGRESS', $firstAttempt->fresh()->status);
        $this->assertSame($firstSessionHash, $firstAttempt->fresh()->auth_session_hash);
    }

    public function test_same_api_token_cannot_resume_an_attempt_from_a_different_device_binding(): void
    {
        [$exam, $attempt] = $this->createActiveAttempt();

        $token = $this->student->createToken('first-device');
        $sessionHash = hash_hmac(
            'sha256',
            'sanctum-token:'.$token->accessToken->getKey(),
            (string) config('app.key')
        );

        $attempt->forceFill([
            'auth_session_hash' => $sessionHash,
            'auth_session_type' => 'SANCTUM_TOKEN',
            'auth_session_bound_at' => now(),
            'device_fingerprint' => 'first-device-binding',
            'fence_generation' => 1,
        ])->save();

        DeviceLease::create([
            'tenant_id' => $this->tenant->id,
            'exam_attempt_id' => $attempt->id,
            'registered_device_id' => null,
            'auth_session_hash' => $sessionHash,
            'fence_generation' => 1,
            'status' => 'ACTIVE',
            'leased_at' => now(),
            'expires_at' => now()->addMinutes(5),
        ]);

        $response = $this->withToken($token->plainTextToken)
            ->withHeaders([
                'X-Device-Binding-ID' => 'second-device-binding',
                'X-CBT-Fence-Generation' => '1',
            ])
            ->postJson('/api/v1/exams/'.$exam->id.'/attempts');

        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'CONCURRENT_DEVICE_DENIED');

        $this->assertSame('first-device-binding', $attempt->fresh()->device_fingerprint);
        $this->assertSame(1, (int) $attempt->fresh()->fence_generation);
    }

    public function test_attempt_detail_rejects_a_different_device_even_with_the_bound_api_token(): void
    {
        [$exam, $attempt] = $this->createActiveAttempt();

        $token = $this->student->createToken('bound-device');
        $sessionHash = hash_hmac(
            'sha256',
            'sanctum-token:'.$token->accessToken->getKey(),
            (string) config('app.key')
        );

        $attempt->forceFill([
            'auth_session_hash' => $sessionHash,
            'auth_session_type' => 'SANCTUM_TOKEN',
            'auth_session_bound_at' => now(),
            'device_fingerprint' => 'bound-device-fingerprint',
            'fence_generation' => 1,
        ])->save();

        DeviceLease::create([
            'tenant_id' => $this->tenant->id,
            'exam_attempt_id' => $attempt->id,
            'registered_device_id' => null,
            'auth_session_hash' => $sessionHash,
            'fence_generation' => 1,
            'status' => 'ACTIVE',
            'leased_at' => now(),
            'expires_at' => now()->addMinutes(5),
        ]);

        $response = $this->withToken($token->plainTextToken)
            ->withHeaders([
                'X-Device-Binding-ID' => 'unbound-device-fingerprint',
                'X-CBT-Fence-Generation' => '1',
            ])
            ->getJson('/api/v1/exams/'.$exam->id.'/attempts/'.$attempt->id);

        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'CONCURRENT_DEVICE_DENIED');

        $this->assertSame('IN_PROGRESS', $attempt->fresh()->status);
        $this->assertSame('bound-device-fingerprint', $attempt->fresh()->device_fingerprint);
    }

    private function createActiveAttempt(): array
    {
        $exam = Exam::factory()->create([
            'status' => 'PUBLISHED',
            'locked_at' => now(),
            'start_at' => now()->subMinutes(5),
            'end_at' => now()->addHour(),
            'duration_seconds' => 3600,
            'require_token' => false,
        ]);

        $participant = ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $this->student->id,
            'status' => 'STARTED',
        ]);

        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
            'expires_at' => now()->addMinutes(30),
        ]);

        return [$exam, $attempt];
    }
}
