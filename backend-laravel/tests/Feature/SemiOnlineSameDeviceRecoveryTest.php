<?php

namespace Tests\Feature;

use Tests\TestCase;

class SemiOnlineSameDeviceRecoveryTest extends TestCase
{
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
        $this->assertStringContainsString("Route::get('/student/exams/{exam}/session-recovery'", $routes);
        $this->assertStringNotContainsString("Route::get('/exams/{exam}/session-recovery'", $routes);
        $this->assertStringContainsString('Auth::guard(\'web\')->login($student)', $controller);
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
