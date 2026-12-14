<?php

namespace App\Services;

use App\Models\DeviceLease;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ActiveExamLoginGuard
{
    public function hasActiveAttempt(User $user): bool
    {
        if (!$user->hasExactRole('SISWA') || !$user->tenant_id) {
            return false;
        }

        return $this->activeAttemptQuery($user)->exists();
    }

    public function canResumeOnDevice(User $user, string $deviceId): bool
    {
        if (!Str::isUuid($deviceId) || !$user->hasExactRole('SISWA') || !$user->tenant_id) {
            return false;
        }

        $attempt = $this->activeAttemptQuery($user)->first();
        if (!$attempt || !is_string($attempt->device_fingerprint)
            || !hash_equals($attempt->device_fingerprint, $deviceId)
            || !$attempt->auth_session_hash || !$attempt->auth_session_type) {
            return false;
        }

        return DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $user->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', (int) $attempt->fence_generation)
            ->where('auth_session_hash', $attempt->auth_session_hash)
            ->where('status', 'ACTIVE')
            ->exists();
    }

    public function rebindSameDevice(User $user, string $deviceId, Request $request): bool
    {
        if (!Str::isUuid($deviceId) || !$user->hasExactRole('SISWA') || !$user->tenant_id) {
            return false;
        }

        $identity = app(AttemptAuthSessionBinding::class)->identity($request);
        if (!$identity || $identity['type'] !== 'WEB_SESSION') {
            return false;
        }

        return DB::transaction(function () use ($user, $deviceId, $identity): bool {
            $candidate = $this->activeAttemptQuery($user)->first();
            if (!$candidate) {
                return false;
            }

            $exam = Exam::query()->withoutGlobalScope('tenant')->where('tenant_id', $user->tenant_id)
                ->whereKey($candidate->exam_id)->lockForUpdate()->first();
            if (!$exam) {
                return false;
            }

            $participant = ExamParticipant::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->where('exam_id', $exam->id)
                ->whereKey($candidate->participant_id)
                ->where('user_id', $user->id)
                ->lockForUpdate()->first();
            if (!$participant) {
                return false;
            }

            $attempt = ExamAttempt::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->where('exam_id', $exam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($candidate->id)
                ->where('status', 'IN_PROGRESS')
                ->lockForUpdate()->first();
            if (!$attempt || !$attempt->device_fingerprint
                || !hash_equals((string) $attempt->device_fingerprint, $deviceId)
                || !$attempt->auth_session_hash || !$attempt->auth_session_type) {
                return false;
            }

            $oldHash = (string) $attempt->auth_session_hash;
            $oldGeneration = (int) $attempt->fence_generation;
            $lease = DeviceLease::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->where('exam_attempt_id', $attempt->id)
                ->where('fence_generation', $oldGeneration)
                ->where('auth_session_hash', $oldHash)
                ->where('status', 'ACTIVE')
                ->lockForUpdate()->first();
            if (!$lease) {
                return false;
            }

            $now = now();
            $newGeneration = $oldGeneration + 1;
            $expiresAt = $now->copy()->addSeconds(300);
            if ($attempt->expires_at && $attempt->expires_at->lt($expiresAt)) {
                $expiresAt = $attempt->expires_at;
            }
            if ($expiresAt->lte($now)) {
                return false;
            }

            $lease->update([
                'status' => 'REVOKED',
                'released_at' => $now,
                'release_reason' => 'SAME_DEVICE_SESSION_RECOVERY',
            ]);

            DeviceLease::create([
                'tenant_id' => $attempt->tenant_id,
                'exam_attempt_id' => $attempt->id,
                'registered_device_id' => null,
                'auth_session_hash' => $identity['hash'],
                'fence_generation' => $newGeneration,
                'status' => 'ACTIVE',
                'leased_at' => $now,
                'expires_at' => $expiresAt,
            ]);

            $attempt->forceFill([
                'auth_session_hash' => $identity['hash'],
                'auth_session_type' => $identity['type'],
                'auth_session_bound_at' => $now,
                'fence_generation' => $newGeneration,
                'device_lease_expires_at' => $expiresAt,
                'last_lease_heartbeat_at' => $now,
                'last_activity_at' => $now,
            ])->save();

            return true;
        }, 3);
    }

    private function activeAttemptQuery(User $user)
    {
        return ExamAttempt::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $user->tenant_id)
            ->where('status', 'IN_PROGRESS')
            ->where('expires_at', '>', now())
            ->whereHas('participant', function ($query) use ($user) {
                $query->withoutGlobalScope('tenant')
                    ->where('tenant_id', $user->tenant_id)
                    ->where('user_id', $user->id);
            });
    }
}
