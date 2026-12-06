<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AccountPasswordService
{
    /**
     * Change the password for the authenticated account only.
     * No account identifier is accepted from the browser.
     */
    public function change(User $authenticatedUser, string $currentPassword, string $newPassword, string $requiredRole): void
    {
        $rateLimitKey = 'account-password-change:'.hash('sha256', (string) $authenticatedUser->tenant_id.'|'.(string) $authenticatedUser->getKey());
        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            throw ValidationException::withMessages([
                'currentPassword' => 'Terlalu banyak percobaan. Silakan coba kembali dalam satu menit.',
            ]);
        }

        DB::transaction(function () use ($authenticatedUser, $currentPassword, $newPassword, $requiredRole, $rateLimitKey): void {
            $user = User::query()
                ->whereKey($authenticatedUser->getKey())
                ->where('tenant_id', $authenticatedUser->tenant_id)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($user->hasExactRole($requiredRole), 403, 'Akses perubahan password tidak sesuai dengan role akun.');

            if (! Hash::check($currentPassword, (string) $user->password)) {
                RateLimiter::hit($rateLimitKey, 60);
                throw ValidationException::withMessages([
                    'currentPassword' => 'Password lama yang Anda masukkan tidak benar.',
                ]);
            }

            if (Hash::check($newPassword, (string) $user->password)) {
                throw ValidationException::withMessages([
                    'newPassword' => 'Password baru harus berbeda dari password lama.',
                ]);
            }

            $user->forceFill(['password' => Hash::make($newPassword)])->save();

            // Deliberately do not include password hashes or plaintext in the audit payload.
            app(AuditService::class)->log(
                'ACCOUNT_PASSWORD_CHANGED',
                'User',
                (string) $user->getKey(),
                null,
                ['credential_changed' => true, 'portal_role' => $requiredRole]
            );
        }, 3);

        RateLimiter::clear($rateLimitKey);
    }
}
