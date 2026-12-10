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
        $this->assertStringContainsString("'fence_generation' => $newGeneration", $guard);
        $this->assertStringContainsString("'auth_session_hash' => $identity['hash']", $guard);
        $this->assertStringContainsString("'status' => 'REVOKED'", $guard);
    }

    public function test_reconnect_sync_never_auto_submits_and_releases_beforeunload_for_confirmed_transitions(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('Internet tersambung kembali · Menyinkronkan jawaban...', $view);
        $this->assertStringContainsString('Sinkronisasi selesai · Silakan tekan Kirim Ujian', $view);
        $this->assertStringContainsString('if (!window.localStorage.getItem(persistentDeviceKey))', $view);
        $this->assertStringContainsString('state.allowNavigation = true;', $view);
        $this->assertStringContainsString('if (state.allowNavigation) return;', $view);
        $this->assertStringNotContainsString('await submitExam(true);', $view);
    }
}
