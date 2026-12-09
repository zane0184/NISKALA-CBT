<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Http\Middleware\EnsureLicenseActive;
use App\Models\Exam;
use App\Models\ExamParticipant;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentExamSessionWithoutOriginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Laravel intentionally skips CSRF verification in unit tests. Bind the
        // same web middleware with only that test shortcut disabled.
        $this->app->bind(ValidateCsrfToken::class, function ($app) {
            return new class($app, $app['encrypter']) extends ValidateCsrfToken {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
    }

    public function test_student_can_start_semi_online_attempt_with_session_cookie_and_csrf_but_no_origin_or_referer(): void
    {
        [$student, $exam] = $this->makeEligibleStudentAndExam();
        $csrf = Str::random(40);
        $session = [
            Auth::guard('web')->getName() => $student->getAuthIdentifier(),
            '_token' => $csrf,
        ];

        $this->assertTrue($student->fresh()->hasExactRole('SISWA'));

        $this->mock(AuditService::class, function ($mock): void {
            $mock->shouldReceive('log')->twice();
        });

        $response = $this->withSession($session)
            ->withHeader('X-CSRF-TOKEN', $csrf)
            ->withHeader('X-Device-Binding-ID', (string) Str::uuid())
            ->postJson('/api/v1/exams/'.$exam->id.'/attempts');

        $this->assertSame(201, $response->status(), $response->getContent());
        $response->assertJsonPath('success', true);
        $this->assertDatabaseHas('exam_attempts', [
            'exam_id' => $exam->id,
            'auth_session_type' => 'WEB_SESSION',
        ]);
    }

    public function test_student_attempt_start_rejects_a_missing_csrf_token_even_with_a_valid_web_session(): void
    {
        [$student, $exam] = $this->makeEligibleStudentAndExam();
        $csrf = Str::random(40);
        $session = [
            Auth::guard('web')->getName() => $student->getAuthIdentifier(),
            '_token' => $csrf,
        ];

        $response = $this->withSession($session)
            ->withHeader('X-Device-Binding-ID', (string) Str::uuid())
            ->postJson('/api/v1/exams/'.$exam->id.'/attempts');

        $response->assertStatus(419);
        $this->assertDatabaseCount('exam_attempts', 0);
    }

    public function test_student_attempt_start_rejects_a_request_without_an_authenticated_web_session(): void
    {
        [, $exam] = $this->makeEligibleStudentAndExam();
        $csrf = Str::random(40);

        // A CSRF-valid anonymous browser session must still fail authentication.
        $response = $this->withSession(['_token' => $csrf])
            ->withHeader('X-CSRF-TOKEN', $csrf)
            ->withHeader('X-Device-Binding-ID', (string) Str::uuid())
            ->postJson('/api/v1/exams/'.$exam->id.'/attempts');

        $response->assertUnauthorized();
        $this->assertDatabaseCount('exam_attempts', 0);
    }

    /**
     * @return array{0: User, 1: Exam}
     */
    private function makeEligibleStudentAndExam(): array
    {
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->setTenantId((string) $tenant->id);

        $studentRole = Role::query()->firstOrCreate(
            ['name' => 'SISWA'],
            ['label' => 'Siswa'],
        );

        $student = User::factory()->create();
        $student->forceFill(['is_active' => true])->save();
        $student->roles()->attach($studentRole->id);

        $exam = Exam::factory()->create([
            'status' => 'PUBLISHED',
            'delivery_mode' => 'SEMI_ONLINE',
            'locked_at' => now(),
            'start_at' => now()->subMinute(),
            'end_at' => now()->addHour(),
            'duration_seconds' => 1800,
            'attempt_limit' => 1,
            'require_token' => false,
        ]);

        ExamParticipant::factory()->create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'ASSIGNED',
        ]);

        Gate::before(fn ($user, string $ability) => $ability === 'startAttempt' ? true : null);
        $this->withoutMiddleware(EnsureLicenseActive::class);

        return [$student, $exam];
    }
}
