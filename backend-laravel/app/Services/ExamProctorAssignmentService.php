<?php
namespace App\Services;

use App\Data\Audit\AuditActor;
use App\Models\Exam;
use App\Models\ExamProctorAssignment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ExamProctorAssignmentService
{
    public function __construct(private readonly AuditService $auditService) {}

    public function assign(User $actor, Exam $exam, string $proctorUserId, CarbonInterface $startsAt, CarbonInterface $expiresAt, string $reason): ExamProctorAssignment
    {
        return DB::transaction(function () use ($actor, $exam, $proctorUserId, $startsAt, $expiresAt, $reason) {
            $tenantId = (string) $actor->tenant_id;
            $lockedExam = Exam::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($actor)->authorize('assignProctor', $lockedExam);

            $now = now();
            $normalizedStartsAt = Carbon::instance($startsAt);
            // datetime-local inputs have minute precision. Accept up to one minute
            // of form-rounding delay, but never persist a retroactive start time.
            if ($normalizedStartsAt->lt($now->copy()->subMinute())) {
                throw ValidationException::withMessages(['startsAt' => 'Waktu mulai penugasan sudah terlalu lampau; pilih waktu sekarang atau sesudahnya.']);
            }
            if ($normalizedStartsAt->lt($now)) {
                $normalizedStartsAt = $now->copy();
            }
            $startsAt = $normalizedStartsAt;

            if (!$lockedExam->start_at || !$lockedExam->end_at
                || $expiresAt->lte($startsAt)
                || $startsAt->lt($lockedExam->start_at)
                || $expiresAt->gt($lockedExam->end_at)
                || $expiresAt->lte($now)) {
                throw ValidationException::withMessages([
                    'expiresAt' => 'Rentang penugasan harus berada di dalam jadwal ujian, berakhir setelah waktu mulai, dan tidak boleh melewati akhir ujian.',
                ]);
            }

            $reason = trim($reason);
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                throw ValidationException::withMessages(['reason' => 'Alasan penugasan wajib berisi 10–1.000 karakter.']);
            }

            $proctor = User::query()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->whereKey($proctorUserId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$proctor->hasExactRole('GURU') || !$proctor->hasPermission('exam.monitor') || !$proctor->teacherProfile()->where('tenant_id', $tenantId)->exists()) {
                throw ValidationException::withMessages(['selectedProctorId' => 'Pengawas harus merupakan akun Guru aktif dengan satu role Guru dan profil Guru pada madrasah ini.']);
            }

            $hasOverlappingAssignment = ExamProctorAssignment::query()
                ->where('tenant_id', $tenantId)
                ->where('proctor_user_id', $proctor->id)
                ->where('exam_id', '!=', $lockedExam->id)
                ->where('status', 'ACTIVE')
                ->whereNull('revoked_at')
                ->where('starts_at', '<', $expiresAt)
                ->where('expires_at', '>', $startsAt)
                ->exists();

            if ($hasOverlappingAssignment) {
                throw ValidationException::withMessages([
                    'selectedProctorId' => 'Pengawas ini sudah ditugaskan pada ujian lain dalam rentang waktu yang bertumpang tindih. Pilih pengawas lain atau ubah jadwal penugasan.',
                ]);
            }

            // The schema keeps one current assignment row per exam/Guru pair.
            // Re-activation is allowed only after the previous window ended or was revoked;
            // the immutable audit log preserves each old/new assignment state.
            $existing = ExamProctorAssignment::query()
                ->where('tenant_id', $tenantId)
                ->where('exam_id', $lockedExam->id)
                ->where('proctor_user_id', $proctor->id)
                ->lockForUpdate()
                ->first();

            $newValues = [
                'tenant_id' => $tenantId,
                'exam_id' => $lockedExam->id,
                'proctor_user_id' => $proctor->id,
                'assigned_by' => $actor->id,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
                'status' => 'ACTIVE',
                'assignment_reason' => $reason,
                'revoked_at' => null,
                'revoked_by' => null,
                'revoke_reason' => null,
            ];

            if ($existing && $existing->status === 'ACTIVE' && $existing->revoked_at === null && $existing->expires_at?->isFuture()) {
                throw ValidationException::withMessages(['selectedProctorId' => 'Guru ini sudah memiliki penugasan yang masih berlaku untuk ujian tersebut.']);
            }

            if ($existing) {
                $oldValues = $this->auditSnapshot($existing);
                $existing->update($newValues);
                $assignment = $existing->fresh();
                $this->auditService->log(
                    'EXAM_PROCTOR_ASSIGNMENT_RENEW',
                    'ExamProctorAssignment',
                    (string) $assignment->id,
                    $oldValues,
                    $this->auditSnapshot($assignment),
                    AuditActor::user($actor),
                );
            } else {
                $assignment = ExamProctorAssignment::create($newValues);
                $this->auditService->log(
                    'EXAM_PROCTOR_ASSIGNMENT_CREATE',
                    'ExamProctorAssignment',
                    (string) $assignment->id,
                    null,
                    $this->auditSnapshot($assignment),
                    AuditActor::user($actor),
                );
            }

            return $assignment->fresh()->load(['exam', 'proctor', 'assigner', 'revoker']);
        });
    }

    public function revoke(User $actor, Exam $exam, ExamProctorAssignment $assignment, string $reason): ExamProctorAssignment
    {
        return DB::transaction(function () use ($actor, $exam, $assignment, $reason) {
            $tenantId = (string) $actor->tenant_id;
            $lockedExam = Exam::query()->where('tenant_id', $tenantId)->whereKey($exam->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('revokeProctor', $lockedExam);

            $lockedAssignment = ExamProctorAssignment::query()->where('tenant_id', $tenantId)
                ->where('exam_id', $lockedExam->id)->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            if ($lockedAssignment->status === 'REVOKED' || $lockedAssignment->revoked_at !== null) {
                return $lockedAssignment->fresh()->load(['exam', 'proctor', 'assigner', 'revoker']);
            }

            $reason = trim($reason);
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                throw ValidationException::withMessages(['revokeReason' => 'Alasan pencabutan wajib berisi 10–1.000 karakter.']);
            }

            $oldValues = $this->auditSnapshot($lockedAssignment);
            $lockedAssignment->update(['status' => 'REVOKED', 'revoked_at' => now(), 'revoked_by' => $actor->id, 'revoke_reason' => $reason]);
            $revokedAssignment = $lockedAssignment->fresh();
            $this->auditService->log(
                'EXAM_PROCTOR_ASSIGNMENT_REVOKE',
                'ExamProctorAssignment',
                (string) $revokedAssignment->id,
                $oldValues,
                $this->auditSnapshot($revokedAssignment),
                AuditActor::user($actor),
            );
            return $revokedAssignment->load(['exam', 'proctor', 'assigner', 'revoker']);
        });
    }

    /**
     * Return only stable assignment state needed to reconstruct the lifecycle.
     * Actor identity is stored in AuditLog actor snapshots. Reasons are already
     * length-validated by this service and are passed through the sanitizer;
     * tenant metadata and duplicate actor IDs are deliberately excluded.
     */
    private function auditSnapshot(ExamProctorAssignment $assignment): array
    {
        return [
            'id' => (string) $assignment->id,
            'exam_id' => (string) $assignment->exam_id,
            'proctor_user_id' => (string) $assignment->proctor_user_id,
            'status' => (string) $assignment->status,
            'starts_at' => $assignment->starts_at?->toISOString(),
            'expires_at' => $assignment->expires_at?->toISOString(),
            'revoked_at' => $assignment->revoked_at?->toISOString(),
            'assignment_reason' => $assignment->assignment_reason,
            'revoke_reason' => $assignment->revoke_reason,
        ];
    }
}
