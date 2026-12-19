<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptAnswer;
use App\Models\ExamParticipant;
use App\Models\ExamProctorAssignment;
use App\Models\SchoolProfile;
use App\Models\User;
use App\Services\AuditService;
use App\Services\SchoolProfileResolver;
use App\Services\Reporting\ReportHeaderService;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Services\ExamAttemptControlService;
use DomainException;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MonitoringController extends Controller
{
    public function __construct(private readonly ExamAttemptControlService $controlService)
    {
    }

    public function summary(Exam $exam)
    {
        $this->authorize('monitor', $exam);

        $serverNow = now();
        $tenantId = $exam->tenant_id;

        $totalParticipants = ExamParticipant::query()
            ->where('tenant_id', $tenantId)
            ->where('exam_id', $exam->id)
            ->count();

        $latestAttempts = DB::table('exam_attempts')
            ->selectRaw('id, participant_id, status, expires_at, last_activity_at, ROW_NUMBER() OVER (PARTITION BY participant_id ORDER BY created_at DESC, id DESC) AS row_num')
            ->where('tenant_id', $tenantId)
            ->where('exam_id', $exam->id);

        $latestAttemptQuery = DB::query()
            ->fromSub($latestAttempts, 'latest_attempts')
            ->where('row_num', 1);

        $stats = (clone $latestAttemptQuery)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        // Count participants with no attempt, not totalParticipants - attempts;
        // retries must never make the not-started count negative.
        $lockedAttempts = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->where('status', 'LOCKED')
            ->orderByDesc('locked_at')
            ->get(['id', 'locked_reason', 'locked_at'])
            ->map(fn (ExamAttempt $attempt) => [
                'attempt_id' => $attempt->id,
                'locked_reason' => $attempt->locked_reason,
                'locked_at' => $attempt->locked_at?->toIso8601String(),
            ])
            ->values();

        $notStarted = ExamParticipant::query()
            ->where('tenant_id', $tenantId)
            ->where('exam_id', $exam->id)
            ->whereDoesntHave('attempts', fn ($attemptQuery) => $attemptQuery->where('tenant_id', $tenantId)->where('exam_id', $exam->id))
            ->count();

        $inProgressReal = (clone $latestAttemptQuery)
            ->where('status', 'IN_PROGRESS')
            ->where('expires_at', '>=', $serverNow)
            ->count();

        $expiredLogical = (clone $latestAttemptQuery)
            ->where(function ($query) use ($serverNow) {
                $query->where('status', 'EXPIRED')
                    ->orWhere(function ($subQuery) use ($serverNow) {
                        $subQuery->where('status', 'IN_PROGRESS')
                            ->where('expires_at', '<', $serverNow);
                    });
            })
            ->count();

        $requiresAttention = (clone $latestAttemptQuery)
            ->where('status', 'IN_PROGRESS')
            ->where(function ($query) use ($serverNow) {
                $query->where('expires_at', '<', $serverNow)
                    ->orWhere('last_activity_at', '<', $serverNow->copy()->subMinutes(5));
            })
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'exam_id' => $exam->id,
                'title' => $exam->title,
                'status' => $exam->status,
                'delivery_mode' => $exam->delivery_mode,
                'require_camera' => (bool) $exam->require_camera,
                'locked_attempts' => $lockedAttempts,
                'server_now' => $serverNow->toIso8601String(),
                'summary' => [
                    'total_participants' => $totalParticipants,
                    'not_started' => $notStarted,
                    'in_progress' => $inProgressReal,
                    'submitted' => (int) $stats->get('SUBMITTED', 0),
                    'expired' => $expiredLogical,
                    'requires_attention' => $requiresAttention,
                ],
            ],
        ]);
    }

    public function participants(Request $request, Exam $exam)
    {
        $this->authorize('monitor', $exam);

        $filters = $request->validate([
            'status' => ['nullable', 'string', 'in:NOT_STARTED,IN_PROGRESS,SUBMITTED,EXPIRED,LOCKED,RESET'],
            'search' => ['nullable', 'string', 'max:100'],
            'attendance_status' => ['nullable', 'string', 'in:UNMARKED,PRESENT,ABSENT,EXCUSED'],
            'room_name' => ['nullable', 'string', 'max:64'],
            'requires_attention' => ['nullable', 'boolean'],
            'sort_by' => ['nullable', 'string', 'in:student_name,status,started_at,expires_at,submitted_at,last_activity_at'],
            'sort_order' => ['nullable', 'string', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $serverNow = now();
        $tenantId = $exam->tenant_id;

        // MySQL 8 window function selects exactly one latest attempt per participant,
        // including a deterministic ID tie-breaker for equal created_at timestamps.
        $latestAttemptSubquery = DB::table('exam_attempts')
            ->selectRaw('id, participant_id, ROW_NUMBER() OVER (PARTITION BY participant_id ORDER BY created_at DESC, id DESC) AS row_num')
            ->where('tenant_id', $tenantId)
            ->where('exam_id', $exam->id);

        $query = ExamParticipant::query()
            ->where('exam_participants.tenant_id', $tenantId)
            ->where('exam_participants.exam_id', $exam->id)
            ->whereHas('user', fn ($userQuery) => $userQuery->where('tenant_id', $tenantId))
            ->leftJoinSub($latestAttemptSubquery, 'latest_attempts', function ($join) {
                $join->on('latest_attempts.participant_id', '=', 'exam_participants.id')
                    ->where('latest_attempts.row_num', '=', 1);
            })
            ->leftJoin('exam_attempts', function ($join) use ($exam) {
                $join->on('exam_attempts.id', '=', 'latest_attempts.id')
                    ->where('exam_attempts.tenant_id', '=', $exam->tenant_id)
                    ->where('exam_attempts.exam_id', '=', $exam->id);
            })
            ->leftJoin('users', function ($join) use ($tenantId) {
                $join->on('users.id', '=', 'exam_participants.user_id')
                    ->where('users.tenant_id', '=', $tenantId);
            })
            ->with(['user'])
            ->select([
                'exam_participants.id as participant_id',
                'exam_participants.user_id',
                'exam_participants.delivery_mode_override',
                'exam_participants.eligible_from',
                'exam_participants.eligible_until',
                'exam_participants.attempt_limit_override',
                'exam_participants.attendance_status',
                'exam_participants.room_name',
                'exam_participants.attendance_marked_at',
                'exam_attempts.id as attempt_id',
                'exam_attempts.status as attempt_status',
                'exam_attempts.started_at',
                'exam_attempts.expires_at',
                'exam_attempts.submitted_at',
                'exam_attempts.last_activity_at',
                'exam_attempts.locked_reason',
                'exam_attempts.locked_at',
            ]);

        if (($filters['status'] ?? null) === 'NOT_STARTED') {
            $query->whereNull('exam_attempts.id');
        } elseif (($filters['status'] ?? null) === 'EXPIRED') {
            $query->where(function ($subQuery) use ($serverNow) {
                $subQuery->where('exam_attempts.status', 'EXPIRED')
                    ->orWhere(function ($innerQuery) use ($serverNow) {
                        $innerQuery->where('exam_attempts.status', 'IN_PROGRESS')
                            ->where('exam_attempts.expires_at', '<', $serverNow);
                    });
            });
        } elseif (($filters['status'] ?? null) === 'IN_PROGRESS') {
            $query->where('exam_attempts.status', 'IN_PROGRESS')
                ->where('exam_attempts.expires_at', '>=', $serverNow);
        } elseif (!empty($filters['status'])) {
            $query->where('exam_attempts.status', $filters['status']);
        }

        if (!empty($filters['attendance_status'])) {
            if ($filters['attendance_status'] === ExamParticipant::ATTENDANCE_UNMARKED) {
                $query->where(function ($attendanceQuery) {
                    $attendanceQuery->whereNull('exam_participants.attendance_status')
                        ->orWhere('exam_participants.attendance_status', ExamParticipant::ATTENDANCE_UNMARKED);
                });
            } else {
                $query->where('exam_participants.attendance_status', $filters['attendance_status']);
            }
        }

        if (!empty($filters['room_name'])) {
            if ($filters['room_name'] === '__UNASSIGNED__') {
                $query->whereNull('exam_participants.room_name');
            } else {
                $query->where('exam_participants.room_name', $filters['room_name']);
            }
        }

        if (!empty($filters['search'])) {
            $searchTerm = '%' . $filters['search'] . '%';
            $query->where('users.name', 'like', $searchTerm);
        }

        if (!empty($filters['requires_attention'])) {
            $query->where('exam_attempts.status', 'IN_PROGRESS')
                ->where(function ($subQuery) use ($serverNow) {
                    $subQuery->where('exam_attempts.expires_at', '<', $serverNow)
                        ->orWhereRaw('COALESCE(exam_attempts.last_activity_at, exam_attempts.started_at) < ?', [$serverNow->copy()->subMinutes(5)]);
                });
        }

        $sortColumns = [
            'student_name' => 'users.name',
            'status' => 'exam_attempts.status',
            'started_at' => 'exam_attempts.started_at',
            'expires_at' => 'exam_attempts.expires_at',
            'submitted_at' => 'exam_attempts.submitted_at',
            'last_activity_at' => 'exam_attempts.last_activity_at',
        ];
        $sortField = $filters['sort_by'] ?? 'student_name';
        $sortOrder = $filters['sort_order'] ?? 'asc';
        $query->orderBy($sortColumns[$sortField] ?? 'users.name', $sortOrder);

        $participants = $query->paginate((int) ($filters['per_page'] ?? 50))->withQueryString();

        $attemptIds = collect($participants->items())->pluck('attempt_id')->filter()->values()->all();
        $answerStats = $attemptIds === []
            ? collect()
            : ExamAttemptAnswer::query()
                ->where('tenant_id', $tenantId)
                ->where('exam_id', $exam->id)
                ->whereIn('exam_attempt_id', $attemptIds)
                ->select(
                    'exam_attempt_id',
                    DB::raw("count(*) as total"),
                    DB::raw("sum(case when answer_state = 'ANSWERED' then 1 else 0 end) as answered")
                )
                ->groupBy('exam_attempt_id')
                ->get()
                ->keyBy('exam_attempt_id');

        $totalQuestions = $exam->snapshots()
            ->where('tenant_id', $tenantId)
            ->count();

        $data = collect($participants->items())->map(function ($participant) use ($serverNow, $answerStats, $totalQuestions, $exam) {
            $remainingSeconds = 0;
            $requiresAttention = false;
            $syncHealth = 'HEALTHY';

            if ($participant->attempt_id) {
                $expiresAt = $participant->expires_at ? \Illuminate\Support\Carbon::parse($participant->expires_at) : null;
                $lastActivity = $participant->last_activity_at
                    ? \Illuminate\Support\Carbon::parse($participant->last_activity_at)
                    : ($participant->started_at ? \Illuminate\Support\Carbon::parse($participant->started_at) : null);

                if ($participant->attempt_status === 'IN_PROGRESS') {
                    if ($expiresAt) {
                        $remainingSeconds = max(0, (int) $serverNow->diffInSeconds($expiresAt, false));
                        $requiresAttention = $expiresAt->isPast();
                    }

                    if ($lastActivity && $lastActivity->lt($serverNow->copy()->subMinutes(5))) {
                        $syncHealth = 'SYNC_WARNING';
                        $requiresAttention = true;
                    }
                }
            }

            $attemptStatus = $participant->attempt_status;
            if ($attemptStatus === 'IN_PROGRESS' && $participant->expires_at && \Illuminate\Support\Carbon::parse($participant->expires_at)->isPast()) {
                $attemptStatus = 'EXPIRED';
            }

            $stats = $participant->attempt_id ? $answerStats->get($participant->attempt_id) : null;
            $answeredCount = $stats ? (int) $stats->answered : 0;

            return [
                'participant_id' => $participant->participant_id,
                'student_name' => $participant->user?->name ?? 'Siswa tidak tersedia',
                'delivery_mode_override' => $participant->delivery_mode_override,
                'effective_delivery_mode' => $participant->resolveEffectiveDeliveryMode($exam),
                'eligible_from' => $participant->eligible_from?->toIso8601String(),
                'eligible_until' => $participant->eligible_until?->toIso8601String(),
                'attempt_limit_override' => $participant->attempt_limit_override,
                'attendance_status' => $participant->attendance_status ?? ExamParticipant::ATTENDANCE_UNMARKED,
                'room_name' => $participant->room_name,
                'attendance_marked_at' => $participant->attendance_marked_at?->toIso8601String(),
                'attempt' => $participant->attempt_id ? [
                    'id' => $participant->attempt_id,
                    'status' => $attemptStatus,
                    'started_at' => $participant->started_at,
                    'expires_at' => $participant->expires_at,
                    'submitted_at' => $participant->submitted_at,
                    'last_activity_at' => $participant->last_activity_at,
                    'locked_reason' => $participant->attempt_status === 'LOCKED' ? $participant->locked_reason : null,
                    'locked_at' => $participant->attempt_status === 'LOCKED' ? ($participant->locked_at ? \Illuminate\Support\Carbon::parse($participant->locked_at)->toIso8601String() : null) : null,
                    'remaining_seconds' => $remainingSeconds,
                    'answered_count' => $answeredCount,
                    'unanswered_count' => max(0, $totalQuestions - $answeredCount),
                    'sync_health' => $syncHealth,
                ] : null,
                'requires_attention' => $requiresAttention,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'delivery_mode' => $exam->delivery_mode,
                'require_camera' => (bool) $exam->require_camera,
                'current_page' => $participants->currentPage(),
                'last_page' => $participants->lastPage(),
                'total' => $participants->total(),
                'room_names' => ExamParticipant::query()
                    ->where('exam_id', $exam->id)
                    ->whereNotNull('room_name')
                    ->distinct()
                    ->orderBy('room_name')
                    ->pluck('room_name')
                    ->values(),
            ],
        ]);
    }

    public function assignRoom(Request $request, Exam $exam)
    {
        $this->authorize('monitor', $exam);

        $validated = $request->validate([
            'participant_ids' => ['required', 'array', 'min:1'],
            'participant_ids.*' => ['required', 'uuid', 'distinct', 'exists:exam_participants,id'],
            'room_name' => ['nullable', 'string', 'max:64'],
        ]);

        $roomName = isset($validated['room_name']) ? trim($validated['room_name']) : '';
        $roomName = $roomName !== '' ? $roomName : null;
        $participantIds = array_values(array_unique($validated['participant_ids']));

        return DB::transaction(function () use ($exam, $roomName, $participantIds) {
            $participants = ExamParticipant::query()
                ->where('exam_id', $exam->id)
                ->whereIn('id', $participantIds)
                ->lockForUpdate()
                ->get();

            if ($participants->count() !== count($participantIds)) {
                throw ValidationException::withMessages([
                    'participant_ids' => 'Satu atau lebih peserta tidak terdaftar pada ujian ini.',
                ]);
            }

            $oldRooms = $participants->mapWithKeys(fn (ExamParticipant $participant) => [
                $participant->id => $participant->room_name,
            ])->all();

            foreach ($participants as $participant) {
                if ($participant->room_name !== $roomName) {
                    $participant->forceFill(['room_name' => $roomName])->save();
                }
            }

            app(AuditService::class)->log(
                'EXAM_PARTICIPANT_ROOMS_ASSIGNED',
                'Exam',
                (string) $exam->id,
                ['participant_rooms' => $oldRooms],
                [
                    'room_name' => $roomName,
                    'participant_ids' => $participantIds,
                    'updated_count' => $participants->count(),
                ],
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'room_name' => $roomName,
                    'updated_count' => $participants->count(),
                ],
            ]);
        }, 3);
    }

    public function scheduleMakeupExam(Request $request, Exam $exam, ExamParticipant $participant)
    {
        $this->authorize('monitor', $exam);
        abort_unless((string) $participant->exam_id === (string) $exam->id
            && (string) $participant->tenant_id === (string) $exam->tenant_id, 404);

        $rules = [
            'eligible_from' => ['nullable', 'date'],
            'eligible_until' => [
                'required',
                'date',
                'after:now',
                ...($request->filled('eligible_from') ? ['after_or_equal:eligible_from'] : []),
            ],
            'attempt_limit_override' => ['nullable', 'integer', 'min:1', 'max:10'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
        $validated = $request->validate($rules);
        $reason = trim($validated['reason']);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            return response()->json([
                'success' => false,
                'message' => 'Alasan penjadwalan wajib berisi 5 sampai 255 karakter.',
            ], 422);
        }

        return DB::transaction(function () use ($validated, $reason, $exam, $participant) {
            $lockedParticipant = ExamParticipant::query()
                ->whereKey($participant->id)
                ->where('exam_id', $exam->id)
                ->where('tenant_id', $exam->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $activeAttempt = $lockedParticipant->attempts()
                ->whereIn('status', ['IN_PROGRESS', 'LOCKED'])
                ->lockForUpdate()
                ->first();
            if ($activeAttempt) {
                return response()->json([
                    'success' => false,
                    'message' => 'Peserta masih memiliki sesi ujian aktif atau terkunci (IN_PROGRESS/LOCKED). Selesaikan atau reset sesi tersebut terlebih dahulu sebelum menjadwalkan susulan.',
                    'code' => 'PARTICIPANT_ATTEMPT_ACTIVE_OR_LOCKED',
                ], 422);
            }

            $oldValues = [
                'eligible_from' => $lockedParticipant->eligible_from?->toIso8601String(),
                'eligible_until' => $lockedParticipant->eligible_until?->toIso8601String(),
                'attempt_limit_override' => $lockedParticipant->attempt_limit_override,
                'attendance_status' => $lockedParticipant->attendance_status,
                'status' => $lockedParticipant->status,
            ];

            $updates = [
                'eligible_from' => $validated['eligible_from'] ?? null,
                'eligible_until' => $validated['eligible_until'],
            ];
            if (array_key_exists('attempt_limit_override', $validated)) {
                $updates['attempt_limit_override'] = $validated['attempt_limit_override'] ?? null;
            }

            if (in_array($lockedParticipant->attendance_status, [
                ExamParticipant::ATTENDANCE_ABSENT,
                ExamParticipant::ATTENDANCE_EXCUSED,
            ], true)) {
                $updates['attendance_status'] = ExamParticipant::ATTENDANCE_UNMARKED;
            }
            if ($lockedParticipant->status !== 'ELIGIBLE') {
                $updates['status'] = 'ELIGIBLE';
            }

            $lockedParticipant->forceFill($updates)->save();
            $lockedParticipant->refresh();

            $newValues = [
                'eligible_from' => $lockedParticipant->eligible_from?->toIso8601String(),
                'eligible_until' => $lockedParticipant->eligible_until?->toIso8601String(),
                'attempt_limit_override' => $lockedParticipant->attempt_limit_override,
                'attendance_status' => $lockedParticipant->attendance_status,
                'status' => $lockedParticipant->status,
                'reason' => $reason,
            ];

            app(AuditService::class)->log(
                'PARTICIPANT_MAKEUP_EXAM_SCHEDULED',
                'ExamParticipant',
                (string) $lockedParticipant->id,
                $oldValues,
                $newValues,
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'participant_id' => $lockedParticipant->id,
                    'eligible_from' => $lockedParticipant->eligible_from?->toIso8601String(),
                    'eligible_until' => $lockedParticipant->eligible_until?->toIso8601String(),
                    'attempt_limit_override' => $lockedParticipant->attempt_limit_override,
                    'attendance_status' => $lockedParticipant->attendance_status,
                    'status' => $lockedParticipant->status,
                ],
            ]);
        }, 3);
    }

    public function updateParticipantMode(Request $request, Exam $exam, ExamParticipant $participant)
    {
        $this->authorize('monitor', $exam);
        abort_unless((string) $participant->exam_id === (string) $exam->id
            && (string) $participant->tenant_id === (string) $exam->tenant_id, 404);

        $validated = $request->validate([
            'delivery_mode_override' => ['nullable', 'in:ONLINE,SEMI_ONLINE'],
        ]);

        return DB::transaction(function () use ($validated, $exam, $participant) {
            $lockedParticipant = ExamParticipant::query()
                ->whereKey($participant->id)
                ->where('exam_id', $exam->id)
                ->where('tenant_id', $exam->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $activeAttemptExists = $lockedParticipant->attempts()
                ->where('status', 'IN_PROGRESS')
                ->lockForUpdate()
                ->exists();

            if ($activeAttemptExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Mode ujian tidak dapat diubah saat peserta sedang mengerjakan (IN_PROGRESS).',
                ], 422);
            }

            $oldMode = $lockedParticipant->delivery_mode_override;
            $newMode = $validated['delivery_mode_override'] ?? null;
            if ($oldMode !== $newMode) {
                $lockedParticipant->delivery_mode_override = $newMode;
                $lockedParticipant->save();
                app(AuditService::class)->log(
                    'PARTICIPANT_DELIVERY_MODE_OVERRIDE_UPDATED', 'ExamParticipant',
                    (string) $lockedParticipant->id,
                    ['delivery_mode_override' => $oldMode],
                    ['delivery_mode_override' => $newMode],
                );
            }

            $lockedParticipant->refresh();
            return response()->json([
                'success' => true,
                'data' => [
                    'participant_id' => $lockedParticipant->id,
                    'delivery_mode_override' => $lockedParticipant->delivery_mode_override,
                    'effective_delivery_mode' => $lockedParticipant->resolveEffectiveDeliveryMode($exam),
                ],
            ]);
        });
    }

    public function updateParticipantAttendance(Request $request, Exam $exam, ExamParticipant $participant)
    {
        $this->authorize('monitor', $exam);
        abort_unless((string) $participant->exam_id === (string) $exam->id
            && (string) $participant->tenant_id === (string) $exam->tenant_id, 404);

        $validated = $request->validate([
            'attendance_status' => ['required', 'in:UNMARKED,PRESENT,ABSENT,EXCUSED'],
        ]);

        return DB::transaction(function () use ($validated, $exam, $participant, $request) {
            $lockedParticipant = ExamParticipant::query()
                ->whereKey($participant->id)
                ->where('exam_id', $exam->id)
                ->where('tenant_id', $exam->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldAttendance = $lockedParticipant->attendance_status ?? ExamParticipant::ATTENDANCE_UNMARKED;
            $newAttendance = $validated['attendance_status'];
            $lockedParticipant->forceFill([
                'attendance_status' => $newAttendance,
                'attendance_marked_at' => now(),
                'attendance_marked_by' => $request->user()->id,
            ])->save();

            if ($oldAttendance !== $newAttendance) {
                app(AuditService::class)->log(
                    'PARTICIPANT_ATTENDANCE_STATUS_UPDATED', 'ExamParticipant',
                    (string) $lockedParticipant->id,
                    ['attendance_status' => $oldAttendance],
                    ['attendance_status' => $newAttendance],
                );
            }

            $lockedParticipant->refresh();
            return response()->json([
                'success' => true,
                'data' => [
                    'participant_id' => $lockedParticipant->id,
                    'attendance_status' => $lockedParticipant->attendance_status,
                    'attendance_marked_at' => $lockedParticipant->attendance_marked_at?->toIso8601String(),
                    'attendance_marked_by' => $lockedParticipant->attendance_marked_by,
                ],
            ]);
        });
    }

    public function attempt(Exam $exam, ExamAttempt $attempt)
    {
        $this->authorize('monitor', $exam);

        if ($attempt->exam_id !== $exam->id || $attempt->tenant_id !== $exam->tenant_id) abort(404);

        $totalQuestions = $exam->snapshots()
            ->where('tenant_id', $exam->tenant_id)
            ->count();

        $answeredCount = ExamAttemptAnswer::query()
            ->where('tenant_id', $exam->tenant_id)
            ->where('exam_id', $exam->id)
            ->where('exam_attempt_id', $attempt->id)
            ->where('answer_state', 'ANSWERED')
            ->count();

        $attempt->loadMissing('participant.user');
        $participant = $attempt->participant;
        $participantUser = $participant?->user;

        if (!$participant
            || $participant->tenant_id !== $exam->tenant_id
            || $participant->exam_id !== $exam->id
            || !$participantUser
            || $participantUser->tenant_id !== $exam->tenant_id) {
            abort(404);
        }

        // Monitoring receives operational fields only. Device fingerprints,
        // lease/fencing state, server references and answer ordering stay private.
        $attemptData = [
            'id' => $attempt->id,
            'attempt_number' => $attempt->attempt_number,
            'status' => $attempt->status,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'expires_at' => $attempt->expires_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'last_activity_at' => $attempt->last_activity_at?->toIso8601String(),
            'participant' => $participant ? [
                'id' => $participant->id,
                'status' => $participant->status,
                'user' => $participantUser ? [
                    'id' => $participantUser->id,
                    'name' => $participantUser->name,
                ] : null,
            ] : null,
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'attempt' => $attemptData,
                'server_now' => now()->toIso8601String(),
                'stats' => [
                    'total_questions' => $totalQuestions,
                    'answered_count' => $answeredCount,
                    'unanswered_count' => max(0, $totalQuestions - $answeredCount),
                ],
            ],
        ]);
    }

    public function events(Request $request, Exam $exam)
    {
        $this->authorize('monitor', $exam);

        $events = AuditLog::query()
            ->where('tenant_id', $exam->tenant_id)
            ->where(function ($query) use ($exam) {
                $query->where(function ($examEvents) use ($exam) {
                    $examEvents->where('entity_type', 'Exam')
                        ->where('entity_id', $exam->id);
                })->orWhere(function ($attemptEvents) use ($exam) {
                    // Legacy API writers use the short alias; attempt-control
                    // service writers preserve the model FQCN. Both represent
                    // the same local attempt entity and must remain visible.
                    $attemptEvents->whereIn('entity_type', ['ExamAttempt', ExamAttempt::class])
                        ->whereIn('entity_id', function ($attemptIds) use ($exam) {
                            $attemptIds->select('id')
                                ->from('exam_attempts')
                                ->where('tenant_id', $exam->tenant_id)
                                ->where('exam_id', $exam->id);
                        });
                })->orWhere(function ($proctorAssignmentEvents) use ($exam) {
                    // Temporary proctor assignment lifecycle events are part
                    // of this exam's monitoring history, never a tenant-wide feed.
                    $proctorAssignmentEvents->where('entity_type', 'ExamProctorAssignment')
                        ->whereIn('entity_id', function ($assignmentIds) use ($exam) {
                            $assignmentIds->select('id')
                                ->from('exam_proctor_assignments')
                                ->where('tenant_id', $exam->tenant_id)
                                ->where('exam_id', $exam->id);
                        });
                });
            })
            // Proctor monitoring must not expose raw audit payloads, IP addresses,
            // user agents, tokens, or old/new JSON values.
            ->select(['id', 'user_id', 'actor_type', 'actor_name_snapshot', 'actor_role_snapshot', 'action', 'entity_type', 'entity_id', 'created_at'])
            ->with(['user' => fn ($userQuery) => $userQuery->where('tenant_id', $exam->tenant_id)->select(['id', 'name'])])
            ->latest('created_at')
            ->paginate(50);

        return response()->json([
            'success' => true,
            'data' => $events
        ]);
    }

    public function unlockAttempt(Request $request, Exam $exam, string $attempt)
    {
        $this->authorize('controlAttempt', $exam);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $attemptModel = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->whereKey($attempt)
            ->firstOrFail();

        try {
            $unlockedAttempt = $this->controlService->unlockAttempt(
                $request->user(),
                $exam,
                $attemptModel,
                trim($validated['reason']),
            );
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'attempt_id' => $unlockedAttempt->id,
                'status' => 'IN_PROGRESS',
                'message' => 'Attempt berhasil dibuka kembali oleh Proktor.',
            ],
        ]);
    }

    public function releaseDevice(Request $request, Exam $exam, string $attempt)
    {
        $this->authorize('controlAttempt', $exam);

        $validated = $request->validate([
            'target_device_id' => ['required', 'string', 'max:128'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $targetDeviceId = trim($validated['target_device_id']);
        $reason = trim($validated['reason']);

        if ($targetDeviceId === '') {
            throw ValidationException::withMessages([
                'target_device_id' => 'ID perangkat tujuan wajib diisi.',
            ]);
        }

        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan tindakan wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        $attemptModel = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->whereKey($attempt)
            ->firstOrFail();

        try {
            $releasedAttempt = $this->controlService->releaseDeviceForTakeover(
                $request->user(),
                $exam,
                $attemptModel,
                $targetDeviceId,
                $reason,
            );
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'attempt_id' => $releasedAttempt->id,
                'status' => $releasedAttempt->status,
                'message' => 'Perangkat lama berhasil dilepas. Perangkat tujuan dapat melanjutkan proses claim.',
            ],
        ]);
    }

    public function forceSubmit(Request $request, Exam $exam, string $attempt)
    {
        $this->authorize('controlAttempt', $exam);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $reason = trim($validated['reason']);

        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan tindakan wajib berisi 10 sampai 500 karakter.',
            ]);
        }

        $attemptModel = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->whereKey($attempt)
            ->firstOrFail();

        try {
            $result = $this->controlService->forceSubmit(
                $request->user(),
                $exam,
                $attemptModel,
                $reason,
            );
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        $freshAttempt = $result['attempt'];

        return response()->json([
            'success' => true,
            'data' => [
                'attempt_id' => $freshAttempt->id,
                'status' => $freshAttempt->status,
                'score' => $result['score'],
                'scoring_blocked' => $result['scoring_blocked'],
            ],
        ]);
    }

    public function heartbeat(Request $request, Exam $exam, ExamAttempt $attempt)
    {
        $user = $request->user();
        if (!$user || !$user->hasExactRole('SISWA')) {
            return response()->json(['success' => false, 'message' => 'Only an active Student account can send an exam heartbeat.'], 403);
        }

        if (!app(\App\Services\AttemptAuthSessionBinding::class)->identity($request)) {
            return response()->json(['success' => false, 'code' => 'AUTH_SESSION_REQUIRED'], 401);
        }

        $deviceId = $request->header('X-Device-Binding-ID');
        if (!$deviceId) {
            return response()->json([
                'success' => false,
                'message' => 'Device binding identifier missing.',
                'code' => 'MISSING_DEVICE_BINDING'
            ], 400);
        }

        return DB::transaction(function () use ($user, $exam, $attempt, $deviceId, $request) {
            // Heartbeat follows the same lock order as execution, answer save and submit.
            $lockedExam = Exam::query()
                ->where('tenant_id', $user->tenant_id)
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            $participant = ExamParticipant::query()
                ->where('tenant_id', $lockedExam->tenant_id)
                ->where('exam_id', $lockedExam->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (!$participant || (string) $participant->id !== (string) $attempt->participant_id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized participant.'], 403);
            }

            $lockedAttempt = ExamAttempt::query()
                ->where('tenant_id', $lockedExam->tenant_id)
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedAttempt) {
                return response()->json(['success' => false, 'message' => 'Attempt not found.'], 404);
            }

            if (!app(\App\Services\AttemptAuthSessionBinding::class)->matches($lockedAttempt, $request)) {
                return response()->json(['success' => false, 'code' => 'ATTEMPT_SESSION_MISMATCH', 'message' => 'Attempt terikat pada sesi autentikasi lain.'], 409);
            }

            if (!$lockedAttempt->device_fingerprint
                || !hash_equals((string) $lockedAttempt->device_fingerprint, (string) $deviceId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Perangkat belum terikat atau berbeda. Pergantian perangkat memerlukan prosedur pelepasan yang berotorisasi.',
                    'code' => 'CONCURRENT_DEVICE_DENIED'
                ], 409);
            }

            if (!app(\App\Services\AttemptDeviceLeaseService::class)->requestFenceMatches($lockedAttempt, $request)) {
                return response()->json([
                    'success' => false,
                    'code' => 'ATTEMPT_FENCE_MISMATCH',
                    'current_fence_generation' => (int) $lockedAttempt->fence_generation,
                ], 409);
            }

            if ($lockedAttempt->status !== 'IN_PROGRESS'
                || !$lockedAttempt->expires_at
                || $lockedAttempt->expires_at->lte(now())) {
                return response()->json([
                    'success' => false,
                    'message' => 'Attempt is no longer active.',
                    'code' => 'ATTEMPT_NOT_ACTIVE'
                ], 409);
            }

            if (!app(\App\Services\AttemptDeviceLeaseService::class)->assertAndRenew($lockedAttempt, $request)) {
                return response()->json([
                    'success' => false,
                    'code' => 'ATTEMPT_LEASE_INVALID',
                    'current_fence_generation' => (int) $lockedAttempt->fence_generation,
                    'message' => 'Lease Attempt tidak aktif atau tidak konsisten.',
                ], 409);
            }

            $serverNow = now();
            $lockedAttempt->update(['last_activity_at' => $serverNow]);

            return response()->json([
                'success' => true,
                'server_now' => $serverNow->toIso8601String(),
                'expires_at' => $lockedAttempt->expires_at->toIso8601String(),
                'status' => $lockedAttempt->status,
                'fence_generation' => (int) $lockedAttempt->fence_generation,
                'lease_expires_at' => $lockedAttempt->device_lease_expires_at?->toIso8601String(),
            ]);
        });
    }


    public function exportBeritaAcaraPdf(Request $request, Exam $exam)
    {
        $this->authorize('monitor', $exam);
        $exam->loadMissing(['assessment.subject']);

        $validated = $request->validate(['room_name' => ['nullable', 'string', 'max:64']]);
        $roomFilter = trim((string) ($validated['room_name'] ?? ''));
        $schoolProfile = SchoolProfile::query()->first();
        $tenant = app(SchoolProfileResolver::class)->resolve();
        $logoDataUri = app(ReportHeaderService::class)->getLocalLogoDataUri($tenant);
        $creator = User::query()->whereKey($exam->created_by)->first();

        $participantQuery = ExamParticipant::query()
            ->where('exam_id', $exam->id);
        if ($roomFilter === '__UNASSIGNED__') {
            $participantQuery->whereNull('room_name');
        } elseif ($roomFilter !== '') {
            $participantQuery->where('room_name', $roomFilter);
        }

        $participants = $participantQuery
            ->with(['user', 'attempts' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id')])
            ->orderBy('id')->get()
            ->map(function (ExamParticipant $participant) use ($exam) {
                $attempt = $participant->attempts->first();
                $snapshot = $participant->roster_snapshot ?? [];
                $attemptStatus = $attempt?->status ?? 'NOT_STARTED';
                $attendance = $participant->attendance_status ?: ExamParticipant::ATTENDANCE_UNMARKED;
                if ($attendance === ExamParticipant::ATTENDANCE_UNMARKED
                    && in_array($attemptStatus, ['IN_PROGRESS', 'SUBMITTED', 'EXPIRED', 'LOCKED'], true)) {
                    $attendance = ExamParticipant::ATTENDANCE_PRESENT;
                }

                return [
                    'student_name' => $participant->user?->name ?? data_get($snapshot, 'student_name', 'Siswa tidak tersedia'),
                    'rombel_name' => data_get($snapshot, 'rombel_name', '-'),
                    'room_name' => $participant->room_name,
                    'eligible_until' => $participant->eligible_until?->toIso8601String(),
                    'roster_number' => data_get($snapshot, 'number', data_get($snapshot, 'student_number', '')),
                    'delivery_mode' => $participant->resolveEffectiveDeliveryMode($exam),
                    'attendance_status' => $attendance,
                    'attempt_status' => $attemptStatus,
                    'notes' => data_get($snapshot, 'notes', ''),
                ];
            })
            ->sort(function (array $a, array $b) {
                $room = strnatcasecmp((string) $a['rombel_name'], (string) $b['rombel_name']);
                if ($room !== 0) return $room;
                $number = strnatcasecmp((string) $a['roster_number'], (string) $b['roster_number']);
                return $number !== 0 ? $number : strnatcasecmp((string) $a['student_name'], (string) $b['student_name']);
            })->values();

        $attendanceStats = [
            'registered' => $participants->count(),
            'present' => $participants->where('attendance_status', 'PRESENT')->count(),
            'absent' => $participants->where('attendance_status', 'ABSENT')->count(),
            'excused' => $participants->where('attendance_status', 'EXCUSED')->count(),
            'unmarked' => $participants->where('attendance_status', 'UNMARKED')->count(),
        ];

        $proctorSigners = ExamProctorAssignment::query()
            ->where('exam_id', $exam->id)->activeNow()->with('proctor.teacherProfile')->get()
            ->map(fn (ExamProctorAssignment $assignment) => $assignment->proctor)
            ->filter()->unique('id')->values();
        $proctorSigner = $proctorSigners->first();
        $proctorName = $proctorSigners->pluck('name')->filter()->unique()->implode(', ');
        if ($proctorName === '') {
            $proctorSigner = $creator ?? $request->user();
            $proctorName = $proctorSigner?->name ?? '-';
        }

        $rombelNames = $participants->pluck('rombel_name')->filter(fn ($name) => $name !== '-')->unique()->sort()->values();
        $roomName = $roomFilter === '__UNASSIGNED__' ? 'Belum Diatur Ruang' : ($roomFilter !== '' ? $roomFilter : 'Semua Ruang');
        $notes = mb_substr(trim(strip_tags((string) $request->query('notes', ''))), 0, 2000);
        $timezone = $schoolProfile?->timezone ?: 'Asia/Jakarta';
        if (! in_array($timezone, SchoolProfile::ALLOWED_TIMEZONES, true)) {
            $timezone = 'Asia/Jakarta';
        }
        $issuedAt = now($timezone);
        $issuedAtText = $issuedAt->locale('id')->translatedFormat('d F Y H:i:s').' '.SchoolProfile::timezoneShortLabel($timezone);
        $issuedDateText = $issuedAt->locale('id')->translatedFormat('d F Y');
        $signatureClassName = $roomName !== 'Semua Ruang'
            ? $roomName
            : ($rombelNames->isNotEmpty() ? $rombelNames->implode(', ') : '-');
        $signatureBase = [
            'school_name' => $schoolProfile?->name ?? data_get($tenant, 'name', '-'),
            'document_type' => 'Berita Acara Pelaksanaan Ujian',
            'exam_title' => $exam->title,
            'subject_name' => $exam->assessment?->subject?->name ?? '-',
            'class_name' => $signatureClassName,
            'issued_at' => $issuedAtText,
            'timezone' => $timezone,
            'timezone_label' => SchoolProfile::timezoneShortLabel($timezone),
        ];
        $principalQrDataUri = \App\Support\DocumentVerificationQr::dataUri(
            \App\Support\DocumentVerificationQr::signUrl($signatureBase + [
                'role' => 'Kepala Madrasah',
                'signer_name' => $schoolProfile?->principal_name ?? '-',
                'signer_nip' => $schoolProfile?->principal_nip ?? '-',
            ]),
            95,
            95
        );
        $proctorQrDataUri = \App\Support\DocumentVerificationQr::dataUri(
            \App\Support\DocumentVerificationQr::signUrl($signatureBase + [
                'role' => 'Pengawas / Proktor',
                'signer_name' => $proctorName,
                'signer_nip' => data_get($proctorSigner?->teacherProfile, 'nip', '-'),
            ]),
            95,
            95
        );

        return Pdf::loadView('reports.pdf.berita-acara', [
            'exam' => $exam,
            'tenant' => $tenant,
            'logoDataUri' => $logoDataUri,
            'schoolProfile' => $schoolProfile,
            'subjectName' => $exam->assessment?->subject?->name ?? '-',
            'participants' => $participants,
            'attendanceStats' => $attendanceStats,
            'proctorName' => $proctorName,
            'rombelNames' => $rombelNames,
            'roomName' => $roomName,
            'roomFilter' => $roomFilter,
            'notes' => $notes,
            'printedAt' => $issuedAt,
            'issuedAtText' => $issuedDateText,
            'principalQrDataUri' => $principalQrDataUri,
            'proctorQrDataUri' => $proctorQrDataUri,
            'proctorNip' => data_get($proctorSigner?->teacherProfile, 'nip'),
        ])->setPaper('a4', 'portrait')
            ->stream('berita-acara-' . \Illuminate\Support\Str::slug($exam->title) . '.pdf');
    }

    public function exportLoginCardsPdf(Request $request, Exam $exam)
    {
        $this->authorize('monitor', $exam);

        $actor = $request->user();
        abort_unless(
            $actor && (
                $actor->hasExactRole('ADMIN_MADRASAH')
                || $actor->hasExactRole('OPERATOR_MADRASAH')
                || $actor->hasPermission('user.manage')
            ),
            403
        );

        $validated = $request->validate([
            'room_name' => ['nullable', 'string', 'max:64'],
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['required', 'uuid', 'distinct'],
        ]);
        $roomName = trim((string) ($validated['room_name'] ?? ''));
        $participantIds = array_values($validated['participant_ids'] ?? []);

        $query = ExamParticipant::query()
            ->where('exam_id', $exam->id)
            ->with(['user.studentProfile.rombels']);
        if ($participantIds !== []) {
            $query->whereIn('id', $participantIds);
        }
        if ($roomName === '__UNASSIGNED__') {
            $query->whereNull('room_name');
        } elseif ($roomName !== '') {
            $query->where('room_name', $roomName);
        }

        $targets = $query->orderBy('id')->get();
        if ($targets->isEmpty()) {
            throw ValidationException::withMessages(['participants' => 'Tidak ada peserta yang cocok dengan pilihan cetak.']);
        }

        $cards = DB::transaction(function () use ($targets, $exam, $roomName) {
            $participantIds = $targets->pluck('id')->all();
            $lockedParticipants = ExamParticipant::query()
                ->where('exam_id', $exam->id)
                ->whereIn('id', $participantIds)
                ->lockForUpdate()
                ->get();

            if ($lockedParticipants->count() !== count($participantIds)) {
                throw ValidationException::withMessages(['participants' => 'Daftar peserta berubah. Muat ulang monitoring lalu coba kembali.']);
            }

            $activeAttempt = $lockedParticipants->contains(
                fn (ExamParticipant $participant) => $participant->attempts()
                    ->whereIn('status', ['IN_PROGRESS', 'LOCKED'])
                    ->exists()
            );
            if ($activeAttempt) {
                throw ValidationException::withMessages(['participants' => 'Kartu login tidak dapat diterbitkan selama peserta memiliki attempt IN_PROGRESS atau LOCKED.']);
            }

            $userIds = $lockedParticipants->pluck('user_id')->unique()->values()->all();
            $users = User::query()->whereIn('id', $userIds)->lockForUpdate()->get()->keyBy('id');
            if ($users->count() !== count($userIds)) {
                throw ValidationException::withMessages(['participants' => 'Akun salah satu peserta tidak tersedia.']);
            }

            $cards = [];
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            foreach ($lockedParticipants as $participant) {
                $user = $users->get($participant->user_id);
                if (!$user || !$user->hasExactRole('SISWA')) {
                    throw ValidationException::withMessages(['participants' => 'Kartu login hanya dapat diterbitkan untuk akun peserta didik.']);
                }

                $plainPassword = '';
                for ($i = 0; $i < 8; $i++) {
                    $plainPassword .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                }
                $user->forceFill([
                    'password' => Hash::make($plainPassword),
                    'remember_token' => null,
                ])->save();
                $user->tokens()->delete();

                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }

                $profile = $user->studentProfile;
                $snapshot = $participant->roster_snapshot ?? [];
                $rombelName = data_get($snapshot, 'rombel_name')
                    ?: $profile?->rombels?->pluck('name')->first()
                    ?: '-';

                $cards[] = [
                    'full_name' => $profile?->full_name ?: $user->name,
                    'nis' => $profile?->nis ?: '-',
                    'nisn' => $profile?->nisn ?: '-',
                    'username' => $user->username,
                    'rombel_name' => $rombelName,
                    'room_name' => $participant->room_name ?: 'Belum Diatur',
                    'plainPassword' => $plainPassword,
                ];
            }

            app(AuditService::class)->log(
                'EXAM_LOGIN_CARDS_ISSUED',
                'Exam',
                (string) $exam->id,
                [],
                [
                    'exam_id' => $exam->id,
                    'issued_count' => count($cards),
                    'room_name' => $roomName !== '' ? $roomName : null,
                    'user_ids' => $userIds,
                ],
            );

            return $cards;
        }, 3);

        $schoolProfile = SchoolProfile::query()->first();
        $tenant = app(SchoolProfileResolver::class)->resolve();

        return Pdf::loadView('reports.pdf.login-cards', [
            'exam' => $exam,
            'schoolProfile' => $schoolProfile,
            'tenant' => $tenant,
            'cards' => $cards,
        ])->setPaper('a4', 'portrait')
            ->stream('kartu-login-' . Str::slug($exam->title) . '.pdf');
    }

}
