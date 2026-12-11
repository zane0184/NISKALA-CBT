<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\DeviceLease;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\ExamQuestionSnapshot;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AttemptDeviceLeaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SemiOnlineSameDeviceRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }
    public function test_login_form_persists_browser_binding_for_same_device_recovery(): void
    {
        $view = file_get_contents(resource_path('views/auth/login.blade.php'));
        $controller = file_get_contents(app_path('Http/Controllers/AuthWebController.php'));

        $this->assertIsString($view);
        $this->assertIsString($controller);
        $this->assertStringContainsString('niskala_cbt_student_device_binding_v1', $view);
        $this->assertStringContainsString('name="device_binding_id"', $view);
        $this->assertStringContainsString('rebindSameDevice($user, $deviceBindingId, $request)', $controller);
        $passkey = file_get_contents(app_path('Http/Controllers/WebAuthnPasskeyController.php'));
        $this->assertIsString($passkey);
        $this->assertStringContainsString('canResumeOnDevice($user, $deviceBindingId)', $passkey);
        $this->assertStringContainsString('device_binding_id: getPersistentDeviceBinding()', $view);
    }

    public function test_active_attempt_recovery_requires_matching_device_and_rotates_fencing_lease(): void
    {
        $guard = file_get_contents(app_path('Services/ActiveExamLoginGuard.php'));

        $this->assertIsString($guard);
        $this->assertStringContainsString('hash_equals($attempt->device_fingerprint, $deviceId)', $guard);
        $this->assertStringContainsString('!hash_equals((string) $attempt->device_fingerprint, $deviceId)', $guard);
        $this->assertStringContainsString("'SAME_DEVICE_SESSION_RECOVERY'", $guard);
        $this->assertStringContainsString("fence_generation' =>", $guard);
        $this->assertStringContainsString("auth_session_hash' =>", $guard);
        $this->assertStringContainsString("'status' => 'REVOKED'", $guard);
    }

    public function test_start_or_resume_rotates_lease_only_for_the_same_persistent_device(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Api/V1/ExamAttemptController.php'));
        $leaseService = file_get_contents(app_path('Services/AttemptDeviceLeaseService.php'));

        $this->assertIsString($controller);
        $this->assertIsString($leaseService);
        $this->assertStringContainsString('recoverSameDeviceSession($existingAttempt, $request)', $controller);
        $this->assertStringContainsString('!hash_equals((string) $existingAttempt->device_fingerprint, (string) $deviceId)', $controller);
        $this->assertStringContainsString("'code' => 'CONCURRENT_DEVICE_DENIED'", $controller);
        $this->assertStringContainsString("'release_reason' => 'SAME_DEVICE_SESSION_RECOVERY'", $leaseService);
        $this->assertStringContainsString("'fence_generation' => \$newGeneration", $leaseService);
        $this->assertStringContainsString("'auth_session_hash' => \$identity['hash']", $leaseService);
        $this->assertStringContainsString("'status' => 'REVOKED'", $leaseService);
        $this->assertStringContainsString("'status' => 'ACTIVE'", $leaseService);
    }

    public function test_reconnect_sync_keeps_semi_online_context_and_deduplicates_inline_media(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString("if (mutating && deliveryMode === 'SEMI_ONLINE')", $view);
        $this->assertStringContainsString('if (![401, 419].includes(response.status) && !fenceMismatch) break;', $view);
        $this->assertStringContainsString('for (let recoveryAttempt = 0; recoveryAttempt < 3', $view);
        $this->assertStringContainsString('const recovered = await refreshCsrfCookie()', $view);
        $this->assertStringContainsString('state.waitingForReconnect = true;', $view);
        $this->assertStringContainsString('collectInlineQuestionImageIds(stemText, snapshotMedia, structuredBlocks)', $view);
        $this->assertStringContainsString("if (inlineSet.has(String(media.id))", $view);
        $this->assertStringContainsString('mb-44', $view);
        $this->assertStringContainsString('tekan tombol Kumpulkan untuk mengirim ujian', $view);
    }

    public function test_reconnect_sync_never_auto_submits_and_releases_beforeunload_for_confirmed_transitions(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('Internet tersambung · Menyinkronkan jawaban akhir...', $view);
        $this->assertStringContainsString('Sinkronisasi selesai · Tekan Kirim Ujian Sekarang untuk mengumpulkan ujian.', $view);
        $this->assertStringContainsString('setTimeout(() => controller.abort(), 10000)', $view);
        $this->assertStringContainsString('await refreshSameDeviceSession()', $view);
        $this->assertStringContainsString('id="next-button"', $view);
        $this->assertStringContainsString('Kirim Ujian Sekarang', $view);
        $this->assertStringContainsString("classList.toggle('final-submit-action', state.isReadyToSubmitPhase)", $view);
        $this->assertStringContainsString('Nyalakan internet untuk memulihkan sesi dan menyinkronkan jawaban', $view);
        $this->assertStringContainsString('Sinkronkan Ulang', $view);
        $this->assertStringContainsString('state.allowNavigation = true;', $view);
        $this->assertStringContainsString('if (!window.localStorage.getItem(persistentDeviceKey)', $view);
        $this->assertStringContainsString('state.allowNavigation = true;', $view);
        $this->assertStringContainsString('if (state.allowNavigation) return;', $view);
        $this->assertStringNotContainsString('await submitExam(true);', $view);
    }

    public function test_same_device_recovery_endpoint_and_worker_are_registered_in_student_route_group(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/StudentExamController.php'));
        $routes = file_get_contents(base_path('routes/web.php'));
        $this->assertStringContainsString('recoverSemiOnlineSession', $controller);
        $this->assertStringContainsString('AttemptDeviceLeaseService::class)->recoverSameDeviceSession', $controller);
        $this->assertStringContainsString('where(\'device_fingerprint\', $deviceId)', $controller);
        $this->assertStringContainsString('Str::isUuid($deviceId)', $controller);
        $this->assertStringContainsString("Route::post('/student/exams/{exam}/session-recovery'", $routes);
        $this->assertStringContainsString('PreventRequestForgery::class', $routes);
        $this->assertStringContainsString('ValidateCsrfToken::class', $routes);
        $this->assertStringNotContainsString("Route::get('/exams/{exam}/session-recovery'", $routes);
        $this->assertStringContainsString('Auth::loginUsingId($student->id)', $controller);
        $this->assertStringContainsString('$request->session()->regenerate()', $controller);
        $this->assertStringContainsString('$request->session()->put(\'cbt.student.device_binding_id\', $deviceId)', $controller);
        $this->assertStringContainsString("Route::get('/exam-offline-worker.js'", $routes);
    }

    public function test_semi_online_recovery_updates_csrf_fence_and_flushes_before_submit_retry(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $this->assertStringContainsString('state.fenceGeneration = Number(payload.data.fence_generation)', $view);
        $this->assertStringContainsString('state.leaseToken = payload.data.lease_token', $view);
        $this->assertStringContainsString('state.deviceLeaseId = payload.data.device_lease_id', $view);
        $this->assertStringContainsString('fencing_token', file_get_contents(app_path('Services/AttemptDeviceLeaseService.php')));
        $this->assertStringContainsString('currentLeasePayload($attempt)', file_get_contents(app_path('Http/Controllers/StudentExamController.php')));
        $this->assertStringContainsString('for (let recoveryAttempt = 0; recoveryAttempt < 3', $view);
        $this->assertStringContainsString('await refreshCsrfCookie()', $view);
        $this->assertStringContainsString('await persistAttemptContext()', $view);
        $this->assertStringContainsString('await flushPendingSaves()', $view);
        $this->assertStringContainsString('await submitExam(true, true)', $view);
        $this->assertStringContainsString('data-session-recovery-url', $view);
        $this->assertStringContainsString("if (deliveryMode === 'SEMI_ONLINE') return refreshSameDeviceSession();", $view);
        $this->assertStringContainsString('for (let recoveryAttempt = 0; recoveryAttempt < 3', $view);
        $this->assertStringContainsString('if (![401, 419].includes(response.status) && !fenceMismatch) break;', $view);
        $this->assertStringContainsString('const recovered = await refreshSameDeviceSession();', $view);
        $this->assertStringContainsString('heartbeatAfterReconnect = true;', $view);
        $this->assertStringContainsString("'ATTEMPT_FENCE_MISMATCH', 'ATTEMPT_LEASE_INVALID', 'ATTEMPT_SESSION_MISMATCH'", $view);
        $this->assertStringContainsString("headers['X-CBT-Lease-Token'] = state.leaseToken", $view);
        $service = file_get_contents(app_path('Services/AttemptDeviceLeaseService.php'));
        $this->assertStringContainsString('$providedGeneration > $currentGeneration', $service);
        $this->assertStringContainsString('hash_equals((string) $attempt->device_fingerprint, $deviceId)', $service);
        $this->assertStringContainsString('X-CBT-Lease-Token', $service);
        $this->assertStringContainsString('if (heartbeatAfterReconnect && state.attemptId', $view);
        $this->assertStringContainsString("deliveryMode !== 'SEMI_ONLINE' || !state.isReadyToSubmitPhase || state.readyPhaseSynced", $view);
        $this->assertStringContainsString('document.querySelector(\'meta[name="csrf-token"]\')?.setAttribute(\'content\', csrf)', $view);
    }

    public function test_post_recovery_without_session_cookie_or_csrf_restores_auth_for_matching_device_only(): void
    {
        // This integration test isolates recovery/auth and answer persistence;
        // production license enforcement remains covered by its own middleware tests.
        config(['license.testing_bypass' => true]);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $student = User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $studentRole = Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        $student->roles()->attach($studentRole->id);

        $exam = Exam::factory()->create([
            'tenant_id' => $tenant->id,
            'created_by' => $student->id,
            'status' => 'PUBLISHED',
            'end_at' => now()->addHour(),
        ]);
        $participant = ExamParticipant::factory()->create([
            'tenant_id' => $tenant->id,
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'STARTED',
        ]);
        $deviceId = (string) Str::uuid();
        $oldSessionHash = hash_hmac('sha256', 'web-session:expired-offline-session', (string) config('app.key'));
        $attempt = ExamAttempt::factory()->create([
            'tenant_id' => $tenant->id,
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
            'device_fingerprint' => $deviceId,
            'expires_at' => now()->addHour(),
        ]);
        $attempt->forceFill([
            'fence_generation' => 1,
            'auth_session_hash' => $oldSessionHash,
            'auth_session_type' => 'WEB_SESSION',
            'auth_session_bound_at' => now()->subHours(3),
        ])->save();
        DeviceLease::create([
            'tenant_id' => $tenant->id,
            'exam_attempt_id' => $attempt->id,
            'registered_device_id' => null,
            'auth_session_hash' => $oldSessionHash,
            'fence_generation' => 1,
            'status' => 'EXPIRED',
            'leased_at' => now()->subHours(3),
            'expires_at' => now()->subHour(),
        ]);

        // No prior session cookie and no CSRF header/token are sent by this client.
        $response = $this->postJson(route('student.exams.session-recovery', $exam), [
            'attempt_id' => $attempt->id,
        ], ['X-Device-Binding-ID' => $deviceId]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.attempt_id', (string) $attempt->id)
            ->assertJsonStructure(['data' => ['csrf_token', 'lease_token', 'device_lease_id', 'fencing_token', 'fence_generation']]);
        $this->assertAuthenticatedAs($student);
        $this->assertSame(2, (int) $attempt->fresh()->fence_generation);

        $sourceQuestion = Question::create([
            'owner_type' => 'USER',
            'owner_user_id' => $student->id,
            'question_code' => 'RECOVERY-' . Str::upper(Str::random(12)),
            'status' => 'DRAFT',
            'visibility' => 'PRIVATE',
            'created_by' => $student->id,
            'updated_by' => $student->id,
        ]);
        $sourceVersion = QuestionVersion::create([
            'question_id' => $sourceQuestion->id,
            'major_version' => 1,
            'minor_version' => 0,
            'question_type' => 'MC',
            'stem' => 'Pertanyaan pemulihan sesi',
            'difficulty' => 'MEDIUM',
            'cognitive_level' => 'C1',
            'estimated_time' => 60,
            'default_points' => 1,
            'status' => 'DRAFT',
            'is_current' => true,
            'created_by' => $student->id,
        ]);
        $snapshot = ExamQuestionSnapshot::create([
            'exam_id' => $exam->id,
            'source_question_id' => $sourceQuestion->id,
            'source_question_version_id' => $sourceVersion->id,
            'sequence' => 1,
            'points' => 1,
            'snapshot_stem' => 'Pertanyaan pemulihan sesi',
            'snapshot_options' => [['id' => 'A', 'text' => 'Pilihan A']],
            'metadata' => ['question_type' => 'MC'],
        ]);
        $attempt->forceFill(['question_order' => [(string) $snapshot->id]])->save();
        $sessionCookie = $response->getCookie(config('session.cookie'), false);
        $this->assertNotNull($sessionCookie, 'Recovery without a prior cookie must issue a fresh session cookie.');
        $headers = [
            'X-Device-Binding-ID' => $deviceId,
            'X-CSRF-TOKEN' => $response->json('data.csrf_token'),
            'X-CBT-Fence-Generation' => (string) $response->json('data.fence_generation'),
            'X-CBT-Lease-Token' => $response->json('data.lease_token'),
            'X-CBT-OFFLINE-RECOVERY' => '1',
        ];
        $answer = $this->withCookie(config('session.cookie'), $sessionCookie->getValue())
            ->putJson("/api/v1/exams/{$exam->id}/attempts/{$attempt->id}/answers/{$snapshot->id}", [
                'client_request_id' => (string) Str::uuid(),
                'base_revision' => 0,
                'answer_payload' => ['selected_option_id' => 'A'],
                'answer_state' => 'ANSWERED',
            ], $headers);
        $answer->assertOk()->assertJsonPath('success', true);

        $submitted = $this->withCookie(config('session.cookie'), $sessionCookie->getValue())
            ->postJson("/api/v1/exams/{$exam->id}/attempts/{$attempt->id}/submit", [], $headers);
        $submitted->assertSuccessful()->assertJsonPath('success', true)->assertJsonPath('data.status', 'SUBMITTED');

        $denied = $this->postJson(route('student.exams.session-recovery', $exam), [
            'attempt_id' => $attempt->id,
        ], ['X-Device-Binding-ID' => (string) Str::uuid()]);
        $denied->assertForbidden();
    }

    public function test_stale_fence_rebases_for_same_device_after_session_rotation_and_denies_other_device(): void
    {
        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $student = User::factory()->create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $studentRole = Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        $student->roles()->attach($studentRole->id);

        $exam = Exam::factory()->create([
            'tenant_id' => $tenant->id,
            'created_by' => $student->id,
            'status' => 'PUBLISHED',
            'end_at' => now()->addHour(),
        ]);
        $participant = ExamParticipant::factory()->create([
            'tenant_id' => $tenant->id,
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'STARTED',
        ]);

        $deviceId = (string) Str::uuid();
        $oldSessionHash = hash_hmac(
            'sha256',
            'web-session:previous-session-id',
            (string) config('app.key')
        );
        $attempt = ExamAttempt::factory()->create([
            'tenant_id' => $tenant->id,
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
            'device_fingerprint' => $deviceId,
            'expires_at' => now()->addHour(),
        ]);
        $attempt->forceFill([
            'fence_generation' => 1,
            'auth_session_hash' => $oldSessionHash,
            'auth_session_type' => 'WEB_SESSION',
            'auth_session_bound_at' => now()->subMinutes(5),
        ])->save();

        $oldLease = DeviceLease::create([
            'tenant_id' => $tenant->id,
            'exam_attempt_id' => $attempt->id,
            'registered_device_id' => null,
            'auth_session_hash' => $oldSessionHash,
            'fence_generation' => 1,
            'status' => 'ACTIVE',
            'leased_at' => now()->subMinutes(5),
            'expires_at' => now()->subMinute(),
        ]);

        $session = new Store('semi-online-test', new ArraySessionHandler(120), 'fresh-session-id');
        $session->start();
        $makeRequest = function (string $bindingId, string $generation) use ($student, $session): Request {
            $request = Request::create('/_test/attempt-fence', 'POST', [], [], [], [
                'HTTP_X_DEVICE_BINDING_ID' => $bindingId,
                'HTTP_X_CBT_FENCE_GENERATION' => $generation,
            ]);
            $request->setUserResolver(fn () => $student);
            $request->setLaravelSession($session);

            return $request;
        };

        $service = app(AttemptDeviceLeaseService::class);
        $sameDeviceRequest = $makeRequest($deviceId, '1');
        $recovered = DB::transaction(function () use ($service, $attempt, $sameDeviceRequest): bool {
            $lockedAttempt = ExamAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            return $service->assertAndRenew($lockedAttempt, $sameDeviceRequest);
        });

        $attempt->refresh();
        $this->assertTrue($recovered, 'The authenticated same device must recover and renew its rotated lease.');
        $this->assertSame(2, (int) $attempt->fence_generation);
        $this->assertDatabaseHas('device_leases', [
            'id' => $oldLease->id,
            'status' => 'REVOKED',
            'release_reason' => 'SAME_DEVICE_SESSION_RECOVERY',
        ]);

        $currentLease = DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', 2)
            ->where('status', 'ACTIVE')
            ->firstOrFail();
        $payload = $service->currentLeasePayload($attempt->fresh());
        $this->assertSame((string) $currentLease->id, $payload['device_lease_id']);
        $this->assertSame('2', $payload['fencing_token']);
        $this->assertNotSame('', $payload['lease_token']);

        // The browser can replay its pre-reconnect generation only while its
        // authenticated session and persistent device UUID still match.
        $staleSameDeviceRequest = $makeRequest($deviceId, '1');
        $staleSameDeviceAccepted = DB::transaction(function () use ($service, $attempt, $staleSameDeviceRequest): bool {
            $lockedAttempt = ExamAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            return $service->assertAndRenew($lockedAttempt, $staleSameDeviceRequest);
        });
        $this->assertTrue($staleSameDeviceAccepted);

        $differentDeviceRequest = $makeRequest((string) Str::uuid(), '1');
        $differentDeviceAccepted = DB::transaction(function () use ($service, $attempt, $differentDeviceRequest): bool {
            $lockedAttempt = ExamAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            return $service->assertAndRenew($lockedAttempt, $differentDeviceRequest);
        });
        $this->assertFalse($differentDeviceAccepted, 'A different persistent device UUID must remain fenced out.');

        $answerController = file_get_contents(app_path('Http/Controllers/Api/V1/ExamAnswerController.php'));
        $submitController = file_get_contents(app_path('Http/Controllers/Api/V1/ExamAttemptController.php'));
        $this->assertStringContainsString('assertAndRenew($lockedAttempt, $request)', $answerController);
        $this->assertStringContainsString('assertAndRenew($lockedAttempt, $request)', $submitController);
    }

    public function test_offline_shell_and_pull_to_refresh_guards_are_scoped_to_exam_page(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $controller = file_get_contents(app_path('Http/Controllers/StudentExamController.php'));
        $this->assertStringContainsString('html.exam-offline-lock { overflow-y: auto !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }', $view);
        $this->assertStringContainsString('body.exam-offline-lock { overflow-y: visible !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }', $view);
        $this->assertStringContainsString('overscroll-behavior-y: none !important', $view);
        $this->assertStringContainsString("state.networkOffline = !reachable;\n            syncPullToRefreshGuard();", $view);
        $this->assertStringContainsString("state.networkOffline = true;\n        state.readyPhaseSynced = false;\n        syncPullToRefreshGuard();", $view);
        $this->assertStringNotContainsString('html, body { width: 100%; max-width: 100%; overflow-x: clip; overscroll-behavior-y: none', $view);
        $this->assertStringContainsString("request.mode !== 'navigate'", $controller);
        $this->assertStringContainsString("url.origin !== self.location.origin", $controller);
        $this->assertStringContainsString('CACHE_EXAM_SHELL', $controller);
        $this->assertStringContainsString('restoreOfflineBundle(context)', $view);
    }

    public function test_font_controls_scale_question_and_answer_options_and_persist_selection(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $this->assertStringContainsString("fontScaleValues = { small: '0.9', normal: '1', large: '1.15' }", $view);
        $this->assertStringContainsString('font-size:calc(16px * var(--exam-font-scale)) !important', $view);
        $this->assertStringContainsString('window.localStorage.setItem(fontScaleKey, selected)', $view);
    }

}
