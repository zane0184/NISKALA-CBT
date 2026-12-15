<?php

namespace App\Http\Controllers;

use App\Contexts\TenantContext;
use App\Models\ExamAttempt;
use App\Models\LocalInstallationIdentity;
use App\Models\User;
use App\Models\UserPasskey;
use App\Services\ActiveExamLoginGuard;
use App\Services\WebAuthnVerificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WebAuthnPasskeyController extends Controller
{
    private const REGISTRATION_CHALLENGE = 'passkeys.registration.challenge_id';
    private const LOGIN_CHALLENGE = 'passkeys.login.challenge_id';
    private const ALLOWED_ROLES = ['ADMIN_MADRASAH', 'GURU', 'SISWA'];
    private const MAX_PASSKEYS = 5;

    public function registrationOptions(Request $request, WebAuthnVerificationService $webAuthn): JsonResponse
    {
        $options = $webAuthn->generateRegistrationOptions($request->user(), $request->getHost(), (string) config('app.name', 'NISKALA-CBT'));
        $request->session()->put(self::REGISTRATION_CHALLENGE, $options['challengeId']);

        return response()->json(['challenge_id' => $options['challengeId'], 'publicKey' => $options['publicKey']]);
    }

    public function register(Request $request, WebAuthnVerificationService $webAuthn): JsonResponse
    {
        $data = $request->validate([
            'credential' => ['required', 'array'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);
        $credential = $data['credential'];
        if (($credential['type'] ?? null) !== 'public-key' || !is_string($credential['rawId'] ?? null)
            || $credential['rawId'] === '' || !is_array($credential['response'] ?? null)) {
            return response()->json(['success' => false, 'message' => 'Payload credential passkey tidak valid.'], 422);
        }

        $challengeId = $request->session()->pull(self::REGISTRATION_CHALLENGE);
        if (!is_string($challengeId) || $challengeId === '') {
            return response()->json(['success' => false, 'message' => 'Sesi registrasi passkey tidak tersedia atau kedaluwarsa.'], 422);
        }

        try {
            $verified = $webAuthn->verifyRegistration(
                $challengeId, $credential, $request->getSchemeAndHttpHost(), $request->getHost()
            );
            if (!hash_equals($verified['credential_id'], $credential['rawId'])) {
                return response()->json(['success' => false, 'message' => 'Credential identifier tidak cocok.'], 422);
            }

            $user = $request->user();
            $deviceName = $this->cleanDeviceName($data['device_name'] ?? null);
            $passkey = DB::transaction(function () use ($user, $verified, $deviceName): UserPasskey {
                $lockedUser = User::withoutGlobalScopes()->whereKey($user->getKey())
                    ->whereNull('deleted_at')->lockForUpdate()->first();
                abort_unless($lockedUser && (bool) $lockedUser->is_active, 403, 'Akun tidak aktif.');
                if ($lockedUser->passkeys()->count() >= self::MAX_PASSKEYS) {
                    abort(422, 'Maksimal 5 passkey dapat didaftarkan untuk satu akun.');
                }

                return $lockedUser->passkeys()->create([
                    'credential_id' => $verified['credential_id'],
                    'public_key' => $verified['public_key'],
                    'algorithm' => $verified['algorithm'],
                    'sign_count' => $verified['sign_count'],
                    'transports' => $verified['transports'],
                    'aaguid' => $verified['aaguid'],
                    'device_name' => $deviceName,
                ]);
            });

            return response()->json(['success' => true, 'passkey' => $passkey->makeHidden('public_key')], 201);
        } catch (QueryException $exception) {
            report($exception);
            return response()->json(['success' => false, 'message' => 'Credential passkey sudah terdaftar atau tidak dapat disimpan.'], 422);
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => 'Verifikasi passkey gagal.'], 422);
        }
    }

    public function destroy(Request $request, string $passkey): JsonResponse
    {
        $request->user()->passkeys()->whereKey($passkey)->firstOrFail()->delete();
        return response()->json(['success' => true]);
    }

    public function authenticationOptions(Request $request, WebAuthnVerificationService $webAuthn): JsonResponse
    {
        $options = $webAuthn->generateAuthenticationOptions($request->getHost());
        $request->session()->put(self::LOGIN_CHALLENGE, $options['challengeId']);

        return response()->json(['challenge_id' => $options['challengeId'], 'publicKey' => $options['publicKey']]);
    }

    public function authenticate(Request $request, WebAuthnVerificationService $webAuthn, ActiveExamLoginGuard $activeExamLoginGuard): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'array'], 'device_binding_id' => ['nullable', 'uuid']]);
        $credential = $data['credential'];
        $deviceBindingId = trim((string) ($data['device_binding_id'] ?? ''));
        $credentialId = $credential['rawId'] ?? $credential['id'] ?? null;
        if (($credential['type'] ?? null) !== 'public-key' || !is_string($credentialId) || $credentialId === ''
            || !is_array($credential['response'] ?? null)) {
            return response()->json(['success' => false, 'message' => 'Credential passkey tidak valid.'], 422);
        }

        $challengeId = $request->session()->pull(self::LOGIN_CHALLENGE);
        if (!is_string($challengeId) || $challengeId === '') {
            return response()->json(['success' => false, 'message' => 'Sesi login passkey tidak tersedia atau kedaluwarsa.'], 422);
        }
        $passkey = UserPasskey::query()->where('credential_id', $credentialId)->first();
        if (!$passkey) {
            return response()->json(['success' => false, 'message' => 'Passkey tidak terdaftar.'], 422);
        }

        try {
            $result = DB::transaction(function () use ($passkey, $challengeId, $credential, $webAuthn, $request, $activeExamLoginGuard, $deviceBindingId): array {
                $lockedPasskey = UserPasskey::query()->whereKey($passkey->getKey())->lockForUpdate()->first();
                if (!$lockedPasskey) return ['status' => 'INVALID'];

                $user = User::withoutGlobalScopes()->whereKey($lockedPasskey->user_id)
                    ->whereNull('deleted_at')->lockForUpdate()->first();
                if (!$user || !(bool) $user->is_active) return ['status' => 'INVALID'];

                $submittedId = $credential['rawId'] ?? $credential['id'] ?? null;
                if (!is_string($submittedId) || !hash_equals($lockedPasskey->credential_id, $submittedId)) {
                    return ['status' => 'INVALID'];
                }

                $newSignCount = $webAuthn->verifyAssertion(
                    $challengeId, $credential, $lockedPasskey,
                    $request->getSchemeAndHttpHost(), $request->getHost()
                );

                $context = app(TenantContext::class);
                $previousTenantId = $context->getTenantId();
                $instance = TenantContext::getInstance();
                $previousInstanceTenantId = $instance?->getTenantId();
                $context->setTenantId((string) $user->tenant_id);
                $instance?->setTenantId((string) $user->tenant_id);

                try {
                    $roles = $user->roles()->pluck('roles.name');
                    if ($roles->count() !== 1 || !in_array($roles->first(), self::ALLOWED_ROLES, true)) {
                        return ['status' => 'INVALID'];
                    }
                    if ($roles->first() === 'SISWA') {
                        if ($this->hasLockedAttempt($user)) {
                            return ['status' => 'ACTIVE_EXAM'];
                        }
                        if ($activeExamLoginGuard->hasActiveAttempt($user)) {
                            if (!\Illuminate\Support\Str::isUuid($deviceBindingId)
                                || !$activeExamLoginGuard->canResumeOnDevice($user, $deviceBindingId)) {
                                return ['status' => 'ACTIVE_EXAM'];
                            }

                            $lockedPasskey->forceFill(['sign_count' => $newSignCount, 'last_used_at' => now()])->save();
                            $user->forceFill(['last_login_at' => now()])->save();
                            return ['status' => 'RECOVER_ACTIVE_EXAM', 'user' => $user];
                        }
                    }

                    $lockedPasskey->forceFill(['sign_count' => $newSignCount, 'last_used_at' => now()])->save();
                    $user->forceFill(['last_login_at' => now()])->save();
                    return ['status' => 'OK', 'user' => $user];
                } finally {
                    $context->setTenantId($previousTenantId);
                    $instance?->setTenantId($previousInstanceTenantId);
                }
            });
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => 'Verifikasi passkey gagal.'], 422);
        }

        if ($result['status'] === 'ACTIVE_EXAM') {
            return response()->json(['success' => false, 'message' => 'Ujian sedang aktif pada sesi/perangkat lain. Lanjutkan ujian dari sesi yang sama atau hubungi Admin.'], 403);
        }
        if (!in_array($result['status'], ['OK', 'RECOVER_ACTIVE_EXAM'], true)) {
            return response()->json(['success' => false, 'message' => 'Akun atau role pengguna tidak lagi valid.'], 403);
        }

        $user = $result['user'];
        Auth::login($user);
        $request->session()->regenerate();

        if ($result['status'] === 'RECOVER_ACTIVE_EXAM') {
            $request->session()->put('cbt.student.device_binding_id', $deviceBindingId);
            if (!$activeExamLoginGuard->rebindSameDevice($user, $deviceBindingId, $request)) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['success' => false, 'message' => 'Pemulihan sesi ujian tidak dapat diverifikasi. Hubungi Guru/Admin.'], 403);
            }
        } elseif ($user->hasExactRole('SISWA') && \Illuminate\Support\Str::isUuid($deviceBindingId)) {
            $request->session()->put('cbt.student.device_binding_id', $deviceBindingId);
        }

        $identity = LocalInstallationIdentity::query()->first();
        if ($identity && $user->tenant_id) {
            TenantContext::getInstance()?->setTenantId($identity->tenant_id);
            app(TenantContext::class)->setTenantId($identity->tenant_id);
        }

        return response()->json(['success' => true, 'redirect_url' => $this->redirectUrlForUser($user)]);
    }

    private function hasLockedAttempt(User $user): bool
    {
        return ExamAttempt::withoutGlobalScope('tenant')
            ->where('status', ExamAttempt::STATUS_LOCKED)
            ->whereHas('participant', fn ($query) => $query->withoutGlobalScope('tenant')->where('user_id', $user->id))
            ->exists();
    }

    private function redirectUrlForUser(User $user): string
    {
        if ($user->hasExactRole('ADMIN_MADRASAH')) return url('/admin/dashboard');
        if ($user->hasExactRole('GURU')) return url('/guru/dashboard');
        if ($user->hasExactRole('SISWA')) return url('/student/exams');
        return url('/login');
    }

    private function cleanDeviceName(mixed $name): string
    {
        $name = is_string($name) ? trim(strip_tags($name)) : '';
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';
        return mb_substr($name !== '' ? $name : 'Perangkat Biometrik / PIN', 0, 120);
    }
}
