<?php

namespace App\Services;

use App\Data\Audit\AuditActor;
use App\Models\DeviceLease;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamParticipant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use DomainException;

class ExamAttemptControlService
{
    public function __construct(
        private readonly AuditService $auditService,
        private readonly AttemptDeviceLeaseService $deviceLeaseService,
        private readonly ScoringService $scoringService,
    ) {}

    /**
     * Lock an in-progress attempt after a proctor action or trusted server-side
     * integrity signal. System-triggered calls must originate from trusted code.
     */
    public function lockAttempt(
        Exam $exam,
        ExamAttempt $attempt,
        string $reason,
        ?User $actor = null,
    ): ExamAttempt {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan penguncian wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        $attemptId = DB::transaction(function () use ($exam, $attempt, $reason, $actor) {
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($actor !== null) {
                Gate::forUser($actor)->authorize('controlAttempt', $lockedExam);
            }

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attempt->participant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAttempt = ExamAttempt::query()
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->status !== 'IN_PROGRESS') {
                abort(409, 'Hanya attempt IN_PROGRESS yang dapat dikunci.');
            }

            $old = [
                'status' => $lockedAttempt->status,
                'fence_generation' => (int) $lockedAttempt->fence_generation,
                'auth_session_type' => $lockedAttempt->auth_session_type,
            ];

            // Release active leases and advance the fence so requests from the
            // previously bound browser session cannot continue after this lock.
            $this->deviceLeaseService->release($lockedAttempt, 'ATTEMPT_LOCKED');
            $lockedAttempt->forceFill([
                'status' => ExamAttempt::STATUS_LOCKED,
                'locked_reason' => $reason,
                'locked_at' => now(),
                'locked_by' => $actor?->id,
                'auth_session_hash' => null,
                'auth_session_type' => null,
                'auth_session_bound_at' => null,
                'device_fingerprint' => null,
                'device_lease_expires_at' => null,
                'last_lease_heartbeat_at' => now(),
                'fence_generation' => ((int) $lockedAttempt->fence_generation) + 1,
            ])->save();

            $auditActor = $actor
                ? AuditActor::user($actor)
                : AuditActor::system('Trusted CBT attempt lock');

            $this->auditService->log(
                'ATTEMPT_LOCKED',
                ExamAttempt::class,
                (string) $lockedAttempt->id,
                $old,
                [
                    'status' => ExamAttempt::STATUS_LOCKED,
                    'locked_reason' => $reason,
                    'locked_at' => $lockedAttempt->locked_at?->toISOString(),
                    'locked_by' => $lockedAttempt->locked_by,
                    'fence_generation' => (int) $lockedAttempt->fence_generation,
                ],
                $auditActor,
            );

            return (string) $lockedAttempt->id;
        }, 3);

        return ExamAttempt::query()->whereKey($attemptId)->firstOrFail();
    }

    public function unlockAttempt(
        User $actor,
        Exam $exam,
        ExamAttempt $attempt,
        string $reason,
    ): ExamAttempt {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan pembukaan kunci wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        $attemptId = DB::transaction(function () use ($actor, $exam, $attempt, $reason) {
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($actor)->authorize('controlAttempt', $lockedExam);

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attempt->participant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAttempt = ExamAttempt::query()
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->status !== ExamAttempt::STATUS_LOCKED) {
                abort(409, 'Hanya attempt LOCKED yang dapat dibuka kembali.');
            }

            $old = [
                'status' => $lockedAttempt->status,
                'locked_reason' => $lockedAttempt->locked_reason,
                'locked_at' => $lockedAttempt->locked_at?->toISOString(),
                'locked_by' => $lockedAttempt->locked_by,
                'fence_generation' => (int) $lockedAttempt->fence_generation,
            ];

            $lockedAttempt->forceFill([
                'status' => 'IN_PROGRESS',
                'locked_reason' => null,
                'locked_at' => null,
                'locked_by' => null,
                'last_activity_at' => now(),
            ])->save();

            $this->auditService->log(
                'ATTEMPT_UNLOCKED',
                ExamAttempt::class,
                (string) $lockedAttempt->id,
                $old,
                [
                    'status' => 'IN_PROGRESS',
                    'last_activity_at' => $lockedAttempt->last_activity_at?->toISOString(),
                    'fence_generation' => (int) $lockedAttempt->fence_generation,
                    'reason' => $reason,
                ],
                AuditActor::user($actor),
            );

            return (string) $lockedAttempt->id;
        }, 3);

        return ExamAttempt::query()->whereKey($attemptId)->firstOrFail();
    }

    public function releaseDeviceForTakeover(
        User $actor,
        Exam $exam,
        ExamAttempt $attempt,
        string $targetDeviceId,
        string $reason,
    ): ExamAttempt {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan takeover wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        $attemptId = DB::transaction(function () use ($actor, $exam, $attempt, $targetDeviceId, $reason) {
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($actor)->authorize('controlAttempt', $lockedExam);

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attempt->participant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAttempt = ExamAttempt::query()
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            $old = [
                'status' => $lockedAttempt->status,
                'fence_generation' => (int) $lockedAttempt->fence_generation,
            ];

            if (!$this->deviceLeaseService->releaseForTakeover($lockedAttempt, $targetDeviceId, (string) $actor->id)) {
                abort(409, 'Perangkat tidak dapat dialihkan: attempt tidak aktif atau lease saat ini tidak ditemukan.');
            }

            $this->auditService->log(
                'ATTEMPT_DEVICE_TAKEOVER_RELEASE',
                ExamAttempt::class,
                (string) $lockedAttempt->id,
                $old,
                [
                    'status' => $lockedAttempt->status,
                    'fence_generation' => (int) $lockedAttempt->fence_generation,
                    'reason' => $reason,
                ],
                AuditActor::user($actor),
            );

            return (string) $lockedAttempt->id;
        });

        return ExamAttempt::query()->whereKey($attemptId)->firstOrFail();
    }

    public function forceSubmit(
        User $actor,
        Exam $exam,
        ExamAttempt $attempt,
        string $reason,
    ): array {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan force submit wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        $attemptId = DB::transaction(function () use ($actor, $exam, $attempt, $reason) {
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($actor)->authorize('controlAttempt', $lockedExam);

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attempt->participant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAttempt = ExamAttempt::query()
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->status === 'SUBMITTED') {
                return (string) $lockedAttempt->id;
            }

            if (!in_array($lockedAttempt->status, ['IN_PROGRESS', 'EXPIRED'], true)) {
                abort(409, 'Hanya attempt yang sedang berjalan atau kedaluwarsa yang dapat dipaksa submit.');
            }

            $old = [
                'status' => $lockedAttempt->status,
                'submitted_at' => $lockedAttempt->submitted_at,
                'participant_status' => $participant->status,
                'fence_generation' => (int) $lockedAttempt->fence_generation,
            ];

            $lockedAttempt->forceFill([
                'status' => 'SUBMITTED',
                'submitted_at' => now(),
                'last_activity_at' => now(),
            ])->save();

            $this->deviceLeaseService->revokeForTerminalControl(
                $lockedAttempt,
                'FORCE_SUBMIT',
                (string) $actor->id,
            );

            $participant->forceFill(['status' => 'COMPLETED'])->save();

            $this->auditService->log(
                'ATTEMPT_FORCE_SUBMIT',
                ExamAttempt::class,
                (string) $lockedAttempt->id,
                $old,
                [
                    'status' => 'SUBMITTED',
                    'submitted_at' => $lockedAttempt->submitted_at?->toISOString(),
                    'participant_status' => $participant->status,
                    'fence_generation' => (int) $lockedAttempt->fence_generation,
                    'reason' => $reason,
                ],
                AuditActor::user($actor),
            );

            return (string) $lockedAttempt->id;
        });

        $freshAttempt = ExamAttempt::query()->whereKey($attemptId)->firstOrFail();
        $score = null;
        $scoringBlocked = null;

        try {
            $score = $this->scoringService->scoreAttempt($freshAttempt);
        } catch (DomainException $exception) {
            $scoringBlocked = $exception->getMessage();
        }

        return [
            'attempt' => $freshAttempt->fresh(),
            'score' => $score,
            'scoring_blocked' => $scoringBlocked,
        ];
    }

    public function resetAttempt(
        User $actor,
        Exam $exam,
        ExamAttempt $attempt,
        string $reason,
    ): ExamAttempt {
        $reason = trim($reason);
        $reasonLength = mb_strlen($reason);

        if ($reasonLength < 10 || $reasonLength > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan reset wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        $attemptId = DB::transaction(function () use ($actor, $exam, $attempt, $reason) {
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($actor)->authorize('resetAttempt', $lockedExam);

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attempt->participant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAttempt = ExamAttempt::query()
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->status === 'RESET') {
                return (string) $lockedAttempt->id;
            }

            if (!in_array($lockedAttempt->status, ['IN_PROGRESS', 'SUBMITTED', 'EXPIRED', 'ABANDONED'], true)) {
                abort(409, 'Status attempt ini tidak dapat direset.');
            }

            $old = [
                'status' => $lockedAttempt->status,
                'fence_generation' => (int) $lockedAttempt->fence_generation,
                'participant_status' => $participant->status,
            ];

            $this->deviceLeaseService->revokeForTerminalControl(
                $lockedAttempt,
                'RESET_ATTEMPT',
                (string) $actor->id,
            );

            $lockedAttempt->forceFill(['status' => 'RESET'])->save();
            $participant->forceFill(['status' => 'ELIGIBLE'])->save();

            ExamAttemptScoreCurrent::query()
                ->where('attempt_id', $lockedAttempt->id)
                ->delete();

            $this->auditService->log(
                'ATTEMPT_RESET',
                ExamAttempt::class,
                (string) $lockedAttempt->id,
                $old,
                [
                    'status' => 'RESET',
                    'participant_status' => 'ELIGIBLE',
                    'fence_generation' => (int) $lockedAttempt->fence_generation,
                    'reason' => $reason,
                ],
                AuditActor::user($actor),
            );

            return (string) $lockedAttempt->id;
        });

        return ExamAttempt::query()->whereKey($attemptId)->firstOrFail();
    }

    public function extendTime(
        User $actor,
        Exam $exam,
        ExamAttempt $attempt,
        int $minutes,
        string $reason,
    ): ExamAttempt {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan perpanjangan waktu wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        if ($minutes < 1 || $minutes > 120) {
            throw ValidationException::withMessages([
                'minutes' => 'Perpanjangan waktu harus antara 1 sampai 120 menit.',
            ]);
        }

        $attemptId = DB::transaction(function () use ($actor, $exam, $attempt, $minutes, $reason) {
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($actor)->authorize('extendAttemptTime', $lockedExam);

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attempt->participant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAttempt = ExamAttempt::query()
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->status !== 'IN_PROGRESS' || !$lockedAttempt->expires_at) {
                abort(409, 'Waktu hanya dapat diperpanjang untuk attempt yang sedang berjalan.');
            }

            $oldExpiry = $lockedAttempt->expires_at->toISOString();
            $newExpiry = $lockedAttempt->expires_at->copy()->addMinutes($minutes);
            $maximumExpiry = $lockedExam->end_at?->copy()->addMinutes(120);

            if ($maximumExpiry && $newExpiry->gt($maximumExpiry)) {
                throw ValidationException::withMessages([
                    'minutes' => 'Perpanjangan melewati batas maksimum 120 menit setelah jadwal ujian berakhir.',
                ]);
            }

            $lockedAttempt->forceFill([
                'expires_at' => $newExpiry,
                'last_activity_at' => now(),
            ])->save();

            $this->auditService->log(
                'ATTEMPT_TIME_EXTENDED',
                ExamAttempt::class,
                (string) $lockedAttempt->id,
                ['expires_at' => $oldExpiry],
                [
                    'expires_at' => $newExpiry->toISOString(),
                    'minutes_added' => $minutes,
                    'reason' => $reason,
                ],
                AuditActor::user($actor),
            );

            return (string) $lockedAttempt->id;
        });

        return ExamAttempt::query()->whereKey($attemptId)->firstOrFail();
    }
}
