<?php

namespace App\Services;

use App\Models\DeviceLease;
use App\Models\ExamAttempt;
use Illuminate\Http\Request;

class AttemptDeviceLeaseService
{
    private const LEASE_SECONDS = 300;

    public function createForAttempt(ExamAttempt $attempt, Request $request): bool
    {
        $identity = app(AttemptAuthSessionBinding::class)->identity($request);
        if (!$identity || !$attempt->auth_session_hash
            || !hash_equals($attempt->auth_session_hash, $identity['hash'])
            || $attempt->auth_session_type !== $identity['type']) {
            return false;
        }

        // The database migration defaults fence_generation to 1, but an Eloquent
        // model created before INSERT does not necessarily hydrate database defaults.
        // Persist the initial generation before creating the matching lease so the
        // Attempt and DeviceLease cannot start with different generations.
        if ((int) $attempt->fence_generation < 1) {
            $attempt->forceFill(['fence_generation' => 1])->save();
        }

        $now = now();
        $lease = DeviceLease::create([
            'tenant_id' => $attempt->tenant_id,
            'exam_attempt_id' => $attempt->id,
            'registered_device_id' => null,
            'auth_session_hash' => $identity['hash'],
            'fence_generation' => (int) $attempt->fence_generation,
            'status' => 'ACTIVE',
            'leased_at' => $now,
            'expires_at' => $this->leaseExpiry($attempt, $now),
        ]);
        $attempt->forceFill([
            'device_lease_expires_at' => $lease->expires_at,
            'last_lease_heartbeat_at' => $now,
        ])->save();

        return true;
    }

    /**
     * Caller must already hold Exam -> Participant -> Attempt row locks.
     * An expired lease can only be renewed by the exact bound auth session.
     * Renewal increments the monotonic fence generation and expires the old lease.
     */
    public function requestFenceMatches(ExamAttempt $attempt, Request $request): bool
    {
        $provided = $request->header('X-CBT-Fence-Generation');
        if (!is_string($provided) || preg_match('/\\A[1-9][0-9]*\\z/D', $provided) !== 1) {
            return false;
        }

        $providedGeneration = (int) $provided;
        $currentGeneration = (int) $attempt->fence_generation;
        if ($providedGeneration === $currentGeneration) {
            return true;
        }

        // A stale generation may be rebased only by the authenticated browser
        // holding the exact persistent device UUID. Future generations and
        // requests from another device remain fail-closed.
        if ($providedGeneration > $currentGeneration || $attempt->status !== 'IN_PROGRESS'
            || !$attempt->expires_at || $attempt->expires_at->lte(now())) {
            return false;
        }

        $deviceId = trim((string) $request->header('X-Device-Binding-ID', ''));
        $identity = app(AttemptAuthSessionBinding::class)->identity($request);
        if ($deviceId === '' || !$identity || !$attempt->device_fingerprint
            || !hash_equals((string) $attempt->device_fingerprint, $deviceId)
            || !$attempt->auth_session_hash || !$attempt->auth_session_type) {
            return false;
        }

        return DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', $currentGeneration)
            ->where('auth_session_hash', $attempt->auth_session_hash)
            ->whereIn('status', ['ACTIVE', 'EXPIRED'])
            ->exists();
    }

    public function assertAndRenew(ExamAttempt $attempt, Request $request): bool
    {
        $identity = app(AttemptAuthSessionBinding::class)->identity($request);
        $provided = $request->header('X-CBT-Fence-Generation');
        if (!$identity || !$attempt->auth_session_hash || !$attempt->auth_session_type
            || !is_string($provided) || preg_match('/\\A[1-9][0-9]*\\z/D', $provided) !== 1
            || !$this->requestFenceMatches($attempt, $request)) {
            return false;
        }

        $providedGeneration = (int) $provided;
        if ($providedGeneration > (int) $attempt->fence_generation) {
            return false;
        }

        $deviceId = trim((string) $request->header('X-Device-Binding-ID', ''));
        if ($providedGeneration < (int) $attempt->fence_generation
            && (!$attempt->device_fingerprint || $deviceId === ''
                || !hash_equals((string) $attempt->device_fingerprint, $deviceId))) {
            return false;
        }

        // If the web session changed while this same device was offline, rotate
        // the lease onto the authenticated session before accepting the batch.
        if (!hash_equals((string) $attempt->auth_session_hash, $identity['hash'])
            || $attempt->auth_session_type !== $identity['type']) {
            if (!$this->recoverSameDeviceSession($attempt, $request)) {
                return false;
            }
            $identity = app(AttemptAuthSessionBinding::class)->identity($request);
            if (!$identity) {
                return false;
            }
        }

        // The old generation is a recoverable client cache value, not authority:
        // only the same authenticated account + persistent device can rebase it.
        $request->headers->set('X-CBT-Fence-Generation', (string) $attempt->fence_generation);

        $lease = DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', $attempt->fence_generation)
            ->where('status', 'ACTIVE')
            ->lockForUpdate()
            ->first();

        $now = now();
        if (!$lease || !$lease->auth_session_hash
            || !hash_equals($lease->auth_session_hash, $identity['hash'])) {
            return false;
        }

        $providedLeaseToken = $request->header('X-CBT-Lease-Token');
        if ($providedGeneration === (int) $attempt->fence_generation
            && is_string($providedLeaseToken) && $providedLeaseToken !== ''
            && !hash_equals($this->leaseTokenFor($attempt, $lease), $providedLeaseToken)) {
            return false;
        }

        if (!$lease->expires_at || $lease->expires_at->lte($now)) {
            $lease->update(['status' => 'EXPIRED', 'released_at' => $now]);
            DeviceLease::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $attempt->tenant_id)
                ->where('exam_attempt_id', $attempt->id)
                ->where('status', 'ACTIVE')
                ->where('id', '<>', $lease->id)
                ->lockForUpdate()
                ->get()
                ->each(fn (DeviceLease $staleLease) => $staleLease->update([
                    'status' => 'REVOKED',
                    'released_at' => $now,
                    'release_reason' => 'SUPERSEDED_FENCE_GENERATION',
                ]));
            $attempt->forceFill(['fence_generation' => ((int) $attempt->fence_generation) + 1])->save();

            $newLease = DeviceLease::create([
                'tenant_id' => $attempt->tenant_id,
                'exam_attempt_id' => $attempt->id,
                'registered_device_id' => null,
                'auth_session_hash' => $identity['hash'],
                'fence_generation' => (int) $attempt->fence_generation,
                'status' => 'ACTIVE',
                'leased_at' => $now,
                'expires_at' => $this->leaseExpiry($attempt, $now),
            ]);
            $attempt->forceFill([
                'device_lease_expires_at' => $newLease->expires_at,
                'last_lease_heartbeat_at' => $now,
            ])->save();

            return true;
        }

        $expiresAt = $this->leaseExpiry($attempt, $now);
        $lease->update(['expires_at' => $expiresAt]);
        $attempt->forceFill([
            'device_lease_expires_at' => $expiresAt,
            'last_lease_heartbeat_at' => $now,
        ])->save();

        return true;
    }

    /**
     * Rotate an in-progress Attempt's lease onto the current web session only
     * when the persistent browser/device binding is an exact match.
     *
     * Caller must hold the lifecycle Exam -> Participant -> Attempt locks and
     * execute inside the surrounding database transaction.
     */
    public function recoverSameDeviceSession(ExamAttempt $attempt, Request $request): bool
    {
        $identity = app(AttemptAuthSessionBinding::class)->identity($request);
        $deviceId = trim((string) $request->header('X-Device-Binding-ID', ''));

        if (!$identity || $deviceId === '' || $attempt->status !== 'IN_PROGRESS'
            || !$attempt->expires_at || $attempt->expires_at->lte(now())
            || !$attempt->device_fingerprint
            || !hash_equals((string) $attempt->device_fingerprint, $deviceId)
            || !$attempt->auth_session_hash || !$attempt->auth_session_type) {
            return false;
        }

        if (hash_equals((string) $attempt->auth_session_hash, $identity['hash'])
            && $attempt->auth_session_type === $identity['type']) {
            $currentLease = DeviceLease::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $attempt->tenant_id)
                ->where('exam_attempt_id', $attempt->id)
                ->where('fence_generation', $attempt->fence_generation)
                ->where('auth_session_hash', $identity['hash'])
                ->whereIn('status', ['ACTIVE', 'EXPIRED'])
                ->lockForUpdate()
                ->first();

            if (!$currentLease) {
                return false;
            }
            if ($currentLease->status === 'ACTIVE' && $currentLease->expires_at?->gt(now())) {
                return true;
            }
        }

        $oldGeneration = (int) $attempt->fence_generation;
        $oldHash = (string) $attempt->auth_session_hash;
        $lease = DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', $oldGeneration)
            ->where('auth_session_hash', $oldHash)
            ->whereIn('status', ['ACTIVE', 'EXPIRED'])
            ->lockForUpdate()
            ->first();

        if (!$lease) {
            return false;
        }

        $now = now();
        $expiresAt = $this->leaseExpiry($attempt, $now);
        if ($expiresAt->lte($now)) {
            return false;
        }

        $newGeneration = $oldGeneration + 1;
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
    }

    /**
     * Return the current opaque lease identity for the authenticated session.
     * The HMAC is derived from the persisted lease row; no migration or raw
     * session identifier is needed.
     */
    public function currentLeasePayload(ExamAttempt $attempt): array
    {
        $lease = DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', $attempt->fence_generation)
            ->where('auth_session_hash', $attempt->auth_session_hash)
            ->where('status', 'ACTIVE')
            ->where('expires_at', '>', now())
            ->first();

        if (!$lease) {
            return [];
        }

        return [
            'device_lease_id' => (string) $lease->id,
            'lease_token' => $this->leaseTokenFor($attempt, $lease),
            'fencing_token' => (string) $attempt->fence_generation,
            'fence_generation' => (int) $attempt->fence_generation,
            'lease_expires_at' => $lease->expires_at?->toIso8601String(),
        ];
    }

    private function leaseTokenFor(ExamAttempt $attempt, DeviceLease $lease): string
    {
        $key = (string) config('app.key');
        return hash_hmac(
            'sha256',
            implode('|', [
                (string) $attempt->id,
                (string) $lease->id,
                (string) $lease->fence_generation,
                (string) $lease->auth_session_hash,
            ]),
            $key
        );
    }

    public function isCurrent(ExamAttempt $attempt, Request $request): bool
    {
        $identity = app(AttemptAuthSessionBinding::class)->identity($request);
        if (!$identity || !$attempt->auth_session_hash
            || !hash_equals($attempt->auth_session_hash, $identity['hash'])
            || $attempt->auth_session_type !== $identity['type']) {
            return false;
        }

        if (!$this->requestFenceMatches($attempt, $request)) {
            return false;
        }

        return DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', $attempt->fence_generation)
            ->where('auth_session_hash', $identity['hash'])
            ->where('status', 'ACTIVE')
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function release(ExamAttempt $attempt, string $reason): void
    {
        DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('status', 'ACTIVE')
            ->lockForUpdate()
            ->get()
            ->each(fn (DeviceLease $lease) => $lease->update([
                'status' => 'RELEASED',
                'released_at' => now(),
                'release_reason' => $reason,
            ]));

        $attempt->forceFill([
            'device_lease_expires_at' => null,
        ])->save();
    }

    /**
     * Revoke the current device and fence it out before allowing a different
     * device to claim the same in-progress attempt. The target device ID must
     * be supplied by the authorized operator; the old device cannot claim it
     * unless it is explicitly selected as the target.
     */
    public function releaseForTakeover(ExamAttempt $attempt, string $targetDeviceId, string $actorId): bool
    {
        $targetDeviceId = trim($targetDeviceId);
        if ($targetDeviceId === '' || mb_strlen($targetDeviceId) > 128
            || !$attempt->auth_session_hash
            || !$attempt->device_fingerprint
            || $attempt->status !== 'IN_PROGRESS') {
            return false;
        }

        $now = now();
        $leases = DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', (int) $attempt->fence_generation)
            ->whereIn('status', ['ACTIVE', 'EXPIRED'])
            ->lockForUpdate()
            ->get();

        if ($leases->isEmpty()) {
            return false;
        }

        foreach ($leases as $lease) {
            $lease->update([
                'status' => 'REVOKED',
                'released_at' => $now,
                'released_by' => $actorId,
                'release_reason' => 'AUTHORIZED_DEVICE_TAKEOVER',
            ]);
        }

        $attempt->forceFill([
            'auth_session_hash' => null,
            'auth_session_type' => null,
            'auth_session_bound_at' => null,
            'device_fingerprint' => $targetDeviceId,
            'device_lease_expires_at' => null,
            'last_lease_heartbeat_at' => $now,
            'last_activity_at' => $now,
            'fence_generation' => ((int) $attempt->fence_generation) + 1,
        ])->save();

        return true;
    }

    /**
     * Claim an attempt that was explicitly released for takeover. A matching
     * target device ID and the prior generation's takeover-revocation record
     * are both required; an ordinary second login cannot claim the attempt.
     */
    public function claimAfterAuthorizedTakeover(ExamAttempt $attempt, Request $request): bool
    {
        $identity = app(AttemptAuthSessionBinding::class)->identity($request);
        $deviceId = trim((string) $request->header('X-Device-Binding-ID', ''));

        if (!$identity || $deviceId === '' || $attempt->status !== 'IN_PROGRESS'
            || $attempt->auth_session_hash !== null
            || $attempt->auth_session_type !== null
            || !$attempt->device_fingerprint
            || !hash_equals((string) $attempt->device_fingerprint, $deviceId)
            || (int) $attempt->fence_generation < 2) {
            return false;
        }

        $previousGeneration = (int) $attempt->fence_generation - 1;
        $authorizedReleaseExists = DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('fence_generation', $previousGeneration)
            ->where('status', 'REVOKED')
            ->where('release_reason', 'AUTHORIZED_DEVICE_TAKEOVER')
            ->exists();

        $activeLeaseExists = DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('status', 'ACTIVE')
            ->exists();

        if (!$authorizedReleaseExists || $activeLeaseExists) {
            return false;
        }

        $attempt->forceFill([
            'auth_session_hash' => $identity['hash'],
            'auth_session_type' => $identity['type'],
            'auth_session_bound_at' => now(),
        ])->save();

        return $this->createForAttempt($attempt, $request);
    }

    /**
     * Terminal administrative actions revoke leases and increment the fence
     * so every in-flight request from the previous generation is rejected.
     */
    public function revokeForTerminalControl(ExamAttempt $attempt, string $reason, string $actorId): void
    {
        $now = now();
        DeviceLease::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('exam_attempt_id', $attempt->id)
            ->whereIn('status', ['ACTIVE', 'EXPIRED'])
            ->lockForUpdate()
            ->get()
            ->each(fn (DeviceLease $lease) => $lease->update([
                'status' => 'REVOKED',
                'released_at' => $now,
                'released_by' => $actorId,
                'release_reason' => $reason,
            ]));

        $attempt->forceFill([
            'auth_session_hash' => null,
            'auth_session_type' => null,
            'auth_session_bound_at' => null,
            'device_fingerprint' => null,
            'device_lease_expires_at' => null,
            'last_lease_heartbeat_at' => $now,
            'last_activity_at' => $now,
            'fence_generation' => ((int) $attempt->fence_generation) + 1,
        ])->save();
    }

    private function leaseExpiry(ExamAttempt $attempt, $now)
    {
        $expiry = $now->copy()->addSeconds(self::LEASE_SECONDS);

        return $attempt->expires_at && $attempt->expires_at->lt($expiry)
            ? $attempt->expires_at
            : $expiry;
    }
}
