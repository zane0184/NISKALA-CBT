<?php

namespace App\Http\Controllers;

use App\Contexts\TenantContext;
use App\Models\LocalInstallationIdentity;
use App\Models\User;
use App\Services\LoginIdentityResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthWebController extends Controller
{
    private const PORTAL_ROLES = ['ADMIN_MADRASAH', 'GURU', 'SISWA', 'KAMAD', 'PENGAWAS_MADRASAH'];

    public function showLoginForm(Request $request)
    {
        if (Auth::check()) {
            $user = Auth::user();
            if ($user->hasExactlyOneOfRoles(self::PORTAL_ROLES)) {
                return $this->redirectForUser($user);
            }

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            TenantContext::getInstance()?->setTenantId(null);
            app(TenantContext::class)->setTenantId(null);
        }

        return view('auth.login');
    }

    public function login(Request $request, LoginIdentityResolver $resolver)
    {
        $request->session()->forget('_old_input');
        try {
            $request->validate(['identifier' => 'required|string|max:100', 'password' => 'required|string', 'device_binding_id' => 'nullable|uuid']);
        } catch (ValidationException) {
            $request->session()->forget('_old_input');
            return back()->withErrors(['identifier' => 'Identitas atau password tidak valid.']);
        }
        $identifier = trim((string) $request->input('identifier'));
        $throttleKey = 'login:web:'.hash('sha256', Str::lower($identifier).'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return back()->withErrors(['identifier' => "Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik."]);
        }

        $user = $resolver->resolve($identifier);
        if (!$user || !Hash::check((string) $request->input('password'), (string) $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            return back()->withErrors(['identifier' => 'Identitas atau password tidak valid.']);
        }

        if (!$user->hasExactlyOneOfRoles(self::PORTAL_ROLES)) {
            RateLimiter::hit($throttleKey, 60);
            return back()->withErrors(['identifier' => 'Role pengguna tidak memiliki akses ke portal CBT Madrasah.']);
        }

        $deviceBindingId = trim((string) $request->input('device_binding_id', ''));
        $loginResult = DB::transaction(function () use ($user, $deviceBindingId): array {
            $lockedUser = User::withoutGlobalScopes()
                ->where('tenant_id', $user->tenant_id)
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->whereKey($user->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedUser) {
                return ['status' => 'INVALID'];
            }

            $tenantContext = app(TenantContext::class);
            $previousTenantId = $tenantContext->getTenantId();
            $tenantContextInstance = TenantContext::getInstance();
            $previousInstanceTenantId = $tenantContextInstance?->getTenantId();
            $tenantContext->setTenantId((string) $lockedUser->tenant_id);
            $tenantContextInstance?->setTenantId((string) $lockedUser->tenant_id);

            try {
                $roleNames = $lockedUser->roles()->pluck('name');
                if ($roleNames->count() !== 1
                    || !in_array($roleNames->first(), self::PORTAL_ROLES, true)) {
                    return ['status' => 'INVALID'];
                }

                if ($roleNames->first() === 'SISWA') {
                    $activeExamGuard = app(\App\Services\ActiveExamLoginGuard::class);
                    if ($activeExamGuard->hasActiveAttempt($lockedUser)) {
                        if (!$activeExamGuard->canResumeOnDevice($lockedUser, $deviceBindingId)) {
                            return ['status' => 'ACTIVE_EXAM'];
                        }

                        $lockedUser->forceFill(['last_login_at' => now()])->save();
                        return ['status' => 'RECOVER_ACTIVE_EXAM', 'user' => $lockedUser];
                    }
                }

                $lockedUser->forceFill(['last_login_at' => now()])->save();

                return ['status' => 'OK', 'user' => $lockedUser];
            } finally {
                $tenantContext->setTenantId($previousTenantId);
                $tenantContextInstance?->setTenantId($previousInstanceTenantId);
            }
        });

        if ($loginResult['status'] === 'ACTIVE_EXAM') {
            return back()->withErrors([
                'identifier' => 'Ujian sedang aktif pada sesi/perangkat lain. Lanjutkan ujian dari sesi yang sama; hubungi Admin bila perangkat perlu dipulihkan.',
            ]);
        }

        if (!in_array($loginResult['status'], ['OK', 'RECOVER_ACTIVE_EXAM'], true)) {
            RateLimiter::hit($throttleKey, 60);
            return back()->withErrors(['identifier' => 'Identitas atau role pengguna tidak lagi valid.']);
        }

        $user = $loginResult['user'];
        RateLimiter::clear($throttleKey);
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        if ($loginResult['status'] === 'RECOVER_ACTIVE_EXAM') {
            $request->session()->put('cbt.student.device_binding_id', $deviceBindingId);
            if (!app(\App\Services\ActiveExamLoginGuard::class)->rebindSameDevice($user, $deviceBindingId, $request)) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return back()->withErrors([
                    'identifier' => 'Pemulihan sesi ujian tidak dapat diverifikasi. Attempt tetap terkunci pada perangkat sebelumnya; hubungi Guru/Admin.',
                ]);
            }
        } elseif ($user->hasExactRole('SISWA') && \Illuminate\Support\Str::isUuid($deviceBindingId)) {
            $request->session()->put('cbt.student.device_binding_id', $deviceBindingId);
        }

        $identity = LocalInstallationIdentity::query()->first();
        if ($identity && $user->tenant_id) {
            TenantContext::getInstance()?->setTenantId($identity->tenant_id);
            app(TenantContext::class)->setTenantId($identity->tenant_id);
        }

        return $this->redirectForUser($user);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        TenantContext::getInstance()?->setTenantId(null);
        app(TenantContext::class)->setTenantId(null);

        return redirect('/login')->with('status', 'Anda telah berhasil keluar dari CBT Madrasah.');
    }

    protected function redirectForUser(User $user)
    {
        if ($user->hasExactRole('ADMIN_MADRASAH')) {
            return redirect('/admin/dashboard');
        }
        if ($user->hasExactRole('GURU')) {
            return redirect('/guru/dashboard');
        }
        if ($user->hasExactRole('SISWA')) {
            return redirect('/student/exams');
        }
        if ($user->hasExactRole('PENGAWAS_MADRASAH')) {
            return redirect()->route('pengawas.dashboard');
        }
        if ($user->hasExactRole('KAMAD')) {
            return redirect()->route('kamad.dashboard');
        }

        return redirect('/login')->withErrors(['identifier' => 'Role pengguna tidak memiliki akses ke portal CBT Madrasah.']);
    }
}
