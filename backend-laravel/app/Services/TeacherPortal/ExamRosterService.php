<?php

namespace App\Services\TeacherPortal;

use App\Models\Assessment;
use App\Models\Exam;
use App\Models\ExamParticipant;
use App\Models\StudentProfile;
use App\Models\Rombel;
use App\Models\TeacherSubjectAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Authoritative roster boundary for teacher-assignment scoped exams.
 * The assignment's rombel is the only source of student eligibility.
 */
class ExamRosterService
{
    public function assignmentForExam(Exam $exam, bool $lock = false): ?TeacherSubjectAssignment
    {
        $assessment = Assessment::query()
            ->where('tenant_id', $exam->tenant_id)
            ->whereKey($exam->assessment_id)
            ->first();
        $snapshot = $exam->assessment_context_snapshot ?? [];
        $assignmentSnapshot = $snapshot['assignment'] ?? null;

        if (!$assessment || !is_array($assignmentSnapshot)) {
            return null;
        }

        // The 95-migration schema stores the immutable assignment identity in the
        // published exam snapshot; older assessments may not have a dedicated
        // teacher_subject_assignment_id column. Prefer the model attribute when
        // present, then safely resolve from the snapshot and validate the row below.
        $assignmentId = $assessment->getAttribute('teacher_subject_assignment_id')
            ?: ($assignmentSnapshot['id'] ?? null);
        if (!$assignmentId
            || (string) ($assignmentSnapshot['id'] ?? '') !== (string) $assignmentId
            || (string) ($assignmentSnapshot['subject_id'] ?? '') !== (string) $assessment->subject_id
            || (string) ($assignmentSnapshot['academic_year_id'] ?? '') !== (string) $assessment->academic_year_id
            || (string) ($assignmentSnapshot['semester_id'] ?? '') !== (string) $assessment->semester_id
            || empty($assignmentSnapshot['rombel_id'])) {
            return null;
        }

        $query = TeacherSubjectAssignment::query()
            ->where('tenant_id', $exam->tenant_id)
            ->whereKey($assignmentId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $assignment = $query->first();
        if (!$assignment) {
            return null;
        }

        // The immutable exam snapshot, not a subsequently edited assignment row,
        // defines the published exam's original class and rombel.
        $rombel = Rombel::query()
            ->where('tenant_id', $exam->tenant_id)
            ->whereKey($assignmentSnapshot['rombel_id'])
            ->where('academic_year_id', $assignmentSnapshot['academic_year_id'])
            ->with('gradeLevel.phase')
            ->first();
        $gradeSnapshot = $assignmentSnapshot['grade'] ?? null;
        $phaseSnapshot = $assignmentSnapshot['phase'] ?? null;
        if (!$rombel || !$rombel->gradeLevel || !$rombel->gradeLevel->phase
            || !is_array($gradeSnapshot) || !is_array($phaseSnapshot)
            || !isset($gradeSnapshot['level'], $phaseSnapshot['code'])
            || (string) $rombel->gradeLevel->tenant_id !== (string) $exam->tenant_id
            || (string) $rombel->gradeLevel->phase->tenant_id !== (string) $exam->tenant_id
            || (int) $rombel->gradeLevel->level !== (int) $gradeSnapshot['level']
            || (string) $rombel->gradeLevel->phase->code !== (string) $phaseSnapshot['code']) {
            return null;
        }

        // Before publication, fail if the live assignment changed after the draft
        // snapshot was captured. After publication, retain the frozen snapshot.
        if (!$exam->locked_at && ((string) $assignment->rombel_id !== (string) $assignmentSnapshot['rombel_id']
            || (string) $assignment->subject_id !== (string) $assignmentSnapshot['subject_id']
            || (string) $assignment->academic_year_id !== (string) $assignmentSnapshot['academic_year_id']
            || (string) $assignment->semester_id !== (string) $assignmentSnapshot['semester_id'])) {
            return null;
        }

        return $assignment;
    }

    public function rombelIdForExam(Exam $exam): ?string
    {
        $snapshot = $exam->assessment_context_snapshot ?? [];
        $rombelId = $snapshot['assignment']['rombel_id'] ?? null;
        return is_string($rombelId) && $rombelId !== '' ? $rombelId : null;
    }

    public function isCurrentMember(Exam $exam, User $user): bool
    {
        if ((string) $user->tenant_id !== (string) $exam->tenant_id || !$user->hasExactRole('SISWA')) {
            return false;
        }

        $assignment = $this->assignmentForExam($exam);
        if (!$assignment) {
            return false;
        }

        $profile = StudentProfile::query()
            ->where('tenant_id', $exam->tenant_id)
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->first(['id']);

        if (!$profile) {
            return false;
        }

        $rombelId = $this->rombelIdForExam($exam);
        if (!$rombelId) {
            return false;
        }

        return DB::table('rombel_student')
            ->where('tenant_id', $exam->tenant_id)
            ->where('rombel_id', $rombelId)
            ->where('student_id', $profile->id)
            ->exists();
    }


    public function hasActiveAttempt(Exam $exam, User $user): bool
    {
        return $exam->participants()
            ->where('tenant_id', $exam->tenant_id)
            ->where('user_id', $user->id)
            ->whereHas('attempts', function ($query): void {
                $query->where('status', 'IN_PROGRESS')->where('expires_at', '>', now());
            })
            ->exists();
    }

    /**
     * Reconcile the participant snapshot at publication, not at draft creation.
     * Stale participants with attempts are never deleted; publication fails closed.
     */
    public function synchronizeForPublication(Exam $exam): int
    {
        $assignment = $this->assignmentForExam($exam, true);
        if (!$assignment || $assignment->status !== 'ACTIVE') {
            throw new ConflictHttpException('Penugasan Guru tidak aktif atau konteks rombel ujian tidak konsisten. Ujian tidak dapat diterbitkan.');
        }

        $today = now()->toDateString();
        if (($assignment->starts_at && $assignment->starts_at->toDateString() > $today)
            || ($assignment->ends_at && $assignment->ends_at->toDateString() < $today)
            || ($assignment->starts_at && $exam->start_at && $exam->start_at->toDateString() < $assignment->starts_at->toDateString())
            || ($assignment->ends_at && $exam->end_at && $exam->end_at->toDateString() > $assignment->ends_at->toDateString())) {
            throw new ConflictHttpException('Masa berlaku penugasan Guru tidak mencakup tanggal penerbitan atau jadwal ujian.');
        }

        // Lock the currently enrolled roster rows before deriving participant IDs.
        $rombelId = $this->rombelIdForExam($exam);
        if (!$rombelId || (string) $assignment->rombel_id !== $rombelId) {
            throw new ConflictHttpException('Konteks rombel berubah setelah draft disimpan. Simpan ulang draft sebelum menerbitkan ujian.');
        }

        DB::table('rombel_student')
            ->where('tenant_id', $exam->tenant_id)
            ->where('rombel_id', $rombelId)
            ->orderBy('student_id')
            ->lockForUpdate()
            ->get(['student_id']);

        $studentIds = DB::table('student_profiles as sp')
            ->join('users as u', function ($join) use ($exam): void {
                $join->on('u.id', '=', 'sp.user_id')->where('u.tenant_id', '=', $exam->tenant_id);
            })
            ->join('rombel_student as rs', function ($join) use ($exam, $rombelId): void {
                $join->on('rs.student_id', '=', 'sp.id')
                    ->where('rs.tenant_id', '=', $exam->tenant_id)
                    ->where('rs.rombel_id', '=', $rombelId);
            })
            ->where('sp.tenant_id', $exam->tenant_id)
            ->whereNull('sp.deleted_at')
            ->whereExists(function ($query) use ($exam): void {
                $query->selectRaw('1')->from('role_user as ru')
                    ->join('roles as r', 'r.id', '=', 'ru.role_id')
                    ->whereColumn('ru.user_id', 'u.id')
                    ->where('u.tenant_id', $exam->tenant_id)
                    ->where('r.name', 'SISWA');
            })
            ->whereNotExists(function ($query) use ($exam): void {
                $query->selectRaw('1')->from('role_user as ru')
                    ->join('roles as r', 'r.id', '=', 'ru.role_id')
                    ->whereColumn('ru.user_id', 'u.id')
                    ->where('u.tenant_id', $exam->tenant_id)
                    ->where('r.name', '!=', 'SISWA');
            })
            ->distinct()
            ->orderBy('u.id')
            ->pluck('u.id');

        if ($studentIds->isEmpty()) {
            throw new ConflictHttpException('Rombel penugasan belum memiliki siswa aktif yang memenuhi syarat. Ujian tidak dapat diterbitkan.');
        }

        $existing = ExamParticipant::query()
            ->where('tenant_id', $exam->tenant_id)
            ->where('exam_id', $exam->id)
            ->lockForUpdate()
            ->get();

        $staleIds = $existing->whereNotIn('user_id', $studentIds)->pluck('id');
        if ($staleIds->isNotEmpty()) {
            $hasAttempts = DB::table('exam_attempts')->whereIn('participant_id', $staleIds)->exists();
            if ($hasAttempts) {
                throw new ConflictHttpException('Daftar peserta draft berubah dan memiliki riwayat Attempt. Perlu pemeriksaan admin sebelum publikasi; data tidak dihapus.');
            }

            ExamParticipant::query()->whereIn('id', $staleIds)->delete();
        }

        $assignmentSnapshot = data_get($exam->assessment_context_snapshot, 'assignment', []);
        $rosterSnapshot = [
            'rombel_id' => (string) $rombelId,
            'rombel_name' => (string) ($assignmentSnapshot['rombel_name'] ?? '-'),
            'academic_year_id' => $assignmentSnapshot['academic_year_id'] ?? null,
            'academic_year_name' => $assignmentSnapshot['academic_year_name'] ?? null,
            'captured_at' => $exam->published_at?->toISOString()
                ?? data_get($exam->assessment_context_snapshot, 'captured_at')
                ?? now()->toISOString(),
            'source' => 'EXAM_ASSIGNMENT_SNAPSHOT',
        ];

        foreach ($studentIds as $studentId) {
            $participant = ExamParticipant::query()->firstOrNew([
                'tenant_id' => $exam->tenant_id,
                'exam_id' => $exam->id,
                'user_id' => $studentId,
            ]);

            if (!$participant->exists) {
                $participant->status = 'ELIGIBLE';
                $participant->roster_snapshot = $rosterSnapshot;
                $participant->save();
                continue;
            }

            $existingRoster = $participant->roster_snapshot ?? [];
            $existingRombelId = data_get($existingRoster, 'rombel_id');

            if ($existingRombelId && (string) $existingRombelId !== (string) $rombelId) {
                throw new ConflictHttpException(
                    'Snapshot rombel peserta tidak sesuai dengan snapshot penugasan ujian. Publikasi dibatalkan untuk menjaga riwayat peserta.'
                );
            }

            // Draft participants are created before publication. Backfill their
            // missing roster snapshot from the immutable assessment assignment.
            // Never overwrite a populated, matching historical snapshot.
            if (!$existingRombelId) {
                $participant->roster_snapshot = $rosterSnapshot;
                $participant->save();
            }
        }

        return $studentIds->count();
    }
}
