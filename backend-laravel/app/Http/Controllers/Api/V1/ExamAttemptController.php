<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamParticipant;
use App\Models\User;
use App\Services\AuditService;
use App\Services\AttemptAuthSessionBinding;
use App\Services\AttemptDeviceLeaseService;
use App\Services\ActiveExamLoginGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class ExamAttemptController extends Controller
{
    public function __construct(protected AuditService $auditService)
    {
    }

    public function store(Request $request, Exam $exam)
    {
        $user = $this->requireSingleStudent($request);
        $this->authorize('startAttempt', $exam);

        $authIdentity = app(AttemptAuthSessionBinding::class)->identity($request);
        if (!$authIdentity) {
            return response()->json(['success' => false, 'code' => 'AUTH_SESSION_REQUIRED', 'message' => 'Sesi autentikasi server tidak dapat diidentifikasi.'], 401);
        }

        $deviceId = $request->header('X-Device-Binding-ID');
        if (!$deviceId) {
            return response()->json([
                'success' => false,
                'message' => 'Device binding identifier missing.',
                'code' => 'MISSING_DEVICE_BINDING'
            ], 400);
        }

        return DB::transaction(function () use ($exam, $user, $request, $deviceId, $authIdentity) {
            // Global lifecycle lock order: Exam -> Participant -> Attempt.
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Re-authorize against the current, locked Exam state.
            $this->authorize('startAttempt', $lockedExam);

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->where('user_id', $user->id)
                ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
                ->lockForUpdate()
                ->first();

            if (!$participant) {
                return response()->json([
                    'success' => false,
                    'message' => 'User is not assigned to this exam.'
                ], 403);
            }

            // An expired/malformed IN_PROGRESS row must be closed by the server
            // expiry lifecycle before a new attempt can be created. Never create a
            // second IN_PROGRESS attempt while stale lifecycle state remains.
            $expiryPending = $participant->attempts()
                ->where('status', 'IN_PROGRESS')
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '<=', now());
                })
                ->lockForUpdate()
                ->exists();

            if ($expiryPending) {
                return response()->json([
                    'success' => false,
                    'message' => 'Attempt sebelumnya telah melewati batas waktu dan sedang menunggu penutupan server. Silakan coba kembali setelah proses penutupan.',
                    'code' => 'ATTEMPT_EXPIRY_PENDING'
                ], 409);
            }

            // Lock all valid active attempts after their parent rows. More than one
            // active attempt is legacy corruption; fail closed instead of choosing one.
            $activeAttempts = $participant->attempts()
                ->where('status', 'IN_PROGRESS')
                ->where('expires_at', '>', now())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($activeAttempts->count() > 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ditemukan lebih dari satu Attempt aktif untuk peserta ini. Pemeriksaan integritas diperlukan.',
                    'code' => 'ATTEMPT_INTEGRITY_CONFLICT'
                ], 409);
            }

            $existingAttempt = $activeAttempts->first();

            // STARTED is valid only while an active Attempt exists. A stale STARTED
            // participant must never silently receive a second Attempt.
            if ($participant->status === 'STARTED' && !$existingAttempt) {
                return response()->json([
                    'success' => false,
                    'message' => 'Status peserta STARTED tidak memiliki Attempt aktif. Pemeriksaan lifecycle diperlukan.',
                    'code' => 'PARTICIPANT_ATTEMPT_STATE_CONFLICT',
                ], 409);
            }

            if ($existingAttempt) {
                // A proctor/admin may release a device through the audited takeover
                // workflow. Only the exact target device ID may claim the cleared
                // session binding; ordinary second logins remain denied.
                if ($existingAttempt->auth_session_hash === null
                    && $existingAttempt->auth_session_type === null
                    && $existingAttempt->device_fingerprint !== null) {
                    if (!app(AttemptDeviceLeaseService::class)->claimAfterAuthorizedTakeover($existingAttempt, $request)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Perangkat ini bukan target takeover yang disetujui atau lease takeover sudah tidak berlaku.',
                            'code' => 'AUTHORIZED_TAKEOVER_CLAIM_DENIED',
                            'current_fence_generation' => (int) $existingAttempt->fence_generation,
                        ], 409);
                    }

                    $this->markParticipantPresentIfUnmarked($participant, $user->id);

                    return response()->json([
                        'success' => true,
                        'data' => $this->attemptResponseData($existingAttempt->fresh()),
                        'message' => 'Attempt berhasil diikat ke perangkat pengganti yang disetujui.',
                    ], 200);
                }

                // Verify the persistent device identity before considering any
                // session recovery. A different browser/device remains fail-closed.
                if (!$existingAttempt->device_fingerprint
                    || !hash_equals((string) $existingAttempt->device_fingerprint, (string) $deviceId)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Perangkat belum terikat atau berbeda. Pergantian perangkat memerlukan prosedur pelepasan yang berotorisasi.',
                        'code' => 'CONCURRENT_DEVICE_DENIED'
                    ], 409);
                }

                $leaseService = app(AttemptDeviceLeaseService::class);
                $sessionRecovered = false;
                if (!app(AttemptAuthSessionBinding::class)->matches($existingAttempt, $request)) {
                    if (!$leaseService->recoverSameDeviceSession($existingAttempt, $request)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Attempt terikat pada sesi autentikasi lain. Login kedua tidak dapat mengambil alih ujian.',
                            'code' => 'ATTEMPT_SESSION_MISMATCH'
                        ], 409);
                    }

                    $existingAttempt->refresh();
                    $sessionRecovered = true;
                }

                if (!$sessionRecovered && !$leaseService->assertAndRenew($existingAttempt, $request)) {
                    $fenceMatches = app(AttemptDeviceLeaseService::class)->requestFenceMatches($existingAttempt, $request);
                    return response()->json([
                        'success' => false,
                        'message' => $fenceMatches ? 'Lease Attempt tidak aktif atau tidak konsisten.' : 'Fencing generation tidak cocok atau belum dikirim.',
                        'code' => $fenceMatches ? 'ATTEMPT_LEASE_INVALID' : 'ATTEMPT_FENCE_MISMATCH',
                        'current_fence_generation' => (int) $existingAttempt->fence_generation,
                    ], 409);
                }

                $this->markParticipantPresentIfUnmarked($participant, $user->id);

                return response()->json([
                    'success' => true,
                    'data' => $this->attemptResponseData($existingAttempt),
                    'message' => 'Resuming existing attempt.'
                ], 200);
            }

            $eligibilityNow = now();
            if (($participant->eligible_from && $eligibilityNow->lt($participant->eligible_from))
                || ($participant->eligible_until && $eligibilityNow->gt($participant->eligible_until))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Peserta belum atau sudah tidak berada dalam rentang waktu yang diizinkan.',
                    'code' => 'PARTICIPANT_NOT_ELIGIBLE'
                ], 403);
            }

            // Token is mandatory only when the exam explicitly requires it.
            // A tokenless exam must not be rejected because require_token is false.
            if ($lockedExam->require_token) {
                if (!$lockedExam->token) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Token ujian belum dikonfigurasi. Hubungi Guru untuk pemeriksaan.',
                        'code' => 'EXAM_TOKEN_NOT_CONFIGURED',
                    ], 409);
                }

                $throttleKey = 'exam-token:' . $user->id . ':' . $lockedExam->id;
                if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
                    $seconds = RateLimiter::availableIn($throttleKey);
                    return response()->json([
                        'success' => false,
                        'message' => "Too many invalid token attempts. Try again in $seconds seconds."
                    ], 429);
                }

                $request->validate(['token' => 'required|string|size:6']);
                $providedToken = strtoupper(trim((string) $request->input('token')));
                if (!hash_equals((string) $lockedExam->token, $providedToken)) {
                    RateLimiter::hit($throttleKey, 60);
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid exam token.'
                    ], 422);
                }

                RateLimiter::clear($throttleKey);
            }

            $attemptsCount = $participant->attempts()
                ->where('status', '!=', 'RESET')
                ->count();
            $nextAttemptNumber = ((int) $participant->attempts()->max('attempt_number')) + 1;
            if ($attemptsCount >= ($participant->attempt_limit_override ?? $lockedExam->attempt_limit)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Attempt limit reached.'
                ], 422);
            }

            // Serialize Attempt creation with Web/API login checks on the User row.
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->first();
            if (!$lockedUser || !$lockedUser->hasExactRole('SISWA')) {
                return response()->json(['success' => false, 'message' => 'Identitas Siswa tidak lagi aktif atau valid.'], 403);
            }

            // A second token may have been issued before the first exam started.
            // Serialize on the same User row, then fail closed if another active
            // Attempt already exists anywhere for this student. The current exam's
            // existing Attempt was handled above and may only be resumed by its
            // exact bound session/device.
            if (app(ActiveExamLoginGuard::class)->hasActiveAttempt($lockedUser)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akun Siswa sudah memiliki ujian aktif pada sesi/perangkat lain. Selesaikan atau pulihkan ujian aktif sebelum memulai ujian lain.',
                    'code' => 'ACTIVE_EXAM_SESSION',
                ], 409);
            }

            $startedAt = now();
            $expiresAt = $startedAt->copy()->addSeconds($lockedExam->duration_seconds);
            // A participant-specific makeup deadline takes precedence over the
            // global exam end. The global exam schedule remains unchanged.
            $effectiveEndAt = $participant->eligible_until ?? $lockedExam->end_at;
            // eligible_until is an inclusive start-access boundary. If the student
            // starts exactly at that instant, preserve the full attempt duration
            // rather than clipping expires_at to started_at (a zero-length attempt).
            if ($effectiveEndAt && $expiresAt->gt($effectiveEndAt) && $effectiveEndAt->gt($startedAt)) {
                $expiresAt = $effectiveEndAt;
            }
            if ($expiresAt->lte($startedAt)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Waktu akses peserta sudah berakhir.',
                    'code' => 'PARTICIPANT_NOT_ELIGIBLE'
                ], 403);
            }

            $snapshots = $lockedExam->snapshots()
                ->select('id', 'snapshot_options', 'sequence')
                ->orderBy('sequence')
                ->orderBy('id')
                ->get();
            $questionIds = $snapshots->pluck('id')->toArray();
            if ($lockedExam->shuffle_questions) {
                shuffle($questionIds);
            }

            $optionsOrder = [];
            foreach ($snapshots as $snapshot) {
                $options = $snapshot->snapshot_options;
                if (is_array($options)) {
                    $optionIds = array_column($options, 'id');
                    if ($lockedExam->shuffle_options) {
                        shuffle($optionIds);
                    }
                    $optionsOrder[$snapshot->id] = $optionIds;
                }
            }

            $attempt = ExamAttempt::create([
                'tenant_id' => $lockedExam->tenant_id,
                'exam_id' => $lockedExam->id,
                'participant_id' => $participant->id,
                'attempt_number' => $nextAttemptNumber,
                'status' => 'IN_PROGRESS',
                'device_fingerprint' => $deviceId,
                'auth_session_hash' => $authIdentity['hash'],
                'auth_session_type' => $authIdentity['type'],
                'auth_session_bound_at' => $startedAt,
                'started_at' => $startedAt,
                'expires_at' => $expiresAt,
                'server_start_reference' => $startedAt->toIso8601String(),
                'question_order' => $questionIds,
                'options_order' => $optionsOrder,
                'last_activity_at' => $startedAt
            ]);

            if (!app(AttemptDeviceLeaseService::class)->createForAttempt($attempt, $request)) {
                throw new \RuntimeException('Attempt auth-session lease could not be created.');
            }

            $participant->update(['status' => 'STARTED']);
            $this->markParticipantPresentIfUnmarked($participant, $user->id);

            $this->auditService->log('START_ATTEMPT', 'ExamAttempt', $attempt->id, null, [
                'tenant_id' => $lockedExam->tenant_id,
                'exam_id' => $lockedExam->id,
                'participant_id' => $participant->id,
                'attempt_number' => $attempt->attempt_number,
                'status' => 'IN_PROGRESS',
                'started_at' => $startedAt->toIso8601String(),
                'expires_at' => $expiresAt->toIso8601String(),
            ]);
            $this->auditService->log('START_ATTEMPT', 'Exam', $lockedExam->id, null, [
                'attempt_id' => $attempt->id
            ]);

            return response()->json(['success' => true, 'data' => $this->attemptResponseData($attempt)], 201);
        });
    }


    public function execution(Request $request, Exam $exam)
    {
        $user = $this->requireSingleStudent($request);
        $authIdentity = app(AttemptAuthSessionBinding::class)->identity($request);
        if (!$authIdentity) {
            return response()->json(['success' => false, 'code' => 'AUTH_SESSION_REQUIRED', 'message' => 'Sesi autentikasi server tidak dapat diidentifikasi.'], 401);
        }

        $deviceId = $request->header('X-Device-Binding-ID');
        if (!$deviceId) {
            return response()->json([
                'success' => false,
                'message' => 'Device binding identifier missing.',
                'code' => 'MISSING_DEVICE_BINDING'
            ], 400);
        }

        $lockedState = DB::transaction(function () use ($exam, $user, $deviceId, $request) {
            // Execution heartbeat/binding mutation follows lifecycle parent-first locks.
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->where('user_id', $user->id)
                ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED'])
                ->lockForUpdate()
                ->first();

            if (!$participant) {
                return response()->json([
                    'success' => false,
                    'message' => 'Participant not found for this exam.'
                ], 404);
            }

            $this->authorize('view', $lockedExam);

            $activeAttempts = $participant->attempts()
                ->where('status', 'IN_PROGRESS')
                ->where('expires_at', '>', now())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($activeAttempts->count() > 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ditemukan lebih dari satu Attempt aktif untuk peserta ini. Pemeriksaan integritas diperlukan.',
                    'code' => 'ATTEMPT_INTEGRITY_CONFLICT'
                ], 409);
            }

            $lockedAttempt = $activeAttempts->first();

            if (!$lockedAttempt) {
                return response()->json([
                    'success' => false,
                    'message' => 'No active attempt found. Start an attempt first.'
                ], 404);
            }

            $offlineRecovery = $request->header('X-CBT-OFFLINE-RECOVERY') === '1'
                && $lockedAttempt->status === 'IN_PROGRESS'
                && $lockedAttempt->device_fingerprint
                && hash_equals((string) $lockedAttempt->device_fingerprint, (string) $deviceId)
                && app(AttemptDeviceLeaseService::class)->requestFenceMatches($lockedAttempt, $request);
            if (!app(AttemptAuthSessionBinding::class)->matches($lockedAttempt, $request) && !$offlineRecovery) {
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

            if (!app(AttemptDeviceLeaseService::class)->assertAndRenew($lockedAttempt, $request)) {
                $fenceMatches = app(AttemptDeviceLeaseService::class)->requestFenceMatches($lockedAttempt, $request);
                return response()->json([
                    'success' => false,
                    'code' => $fenceMatches ? 'ATTEMPT_LEASE_INVALID' : 'ATTEMPT_FENCE_MISMATCH',
                    'current_fence_generation' => (int) $lockedAttempt->fence_generation,
                    'message' => $fenceMatches ? 'Lease Attempt tidak aktif atau tidak konsisten.' : 'Fencing generation tidak cocok atau belum dikirim.',
                ], 409);
            }

            $lockedAttempt->last_activity_at = now();
            $lockedAttempt->save();

            return [$lockedExam, $lockedAttempt, $participant];
        });

        if ($lockedState instanceof \Illuminate\Http\JsonResponse) {
            return $lockedState;
        }

        [$lockedExam, $attempt, $participant] = $lockedState;

        // Map snapshots based on saved order
        $questionOrder = $attempt->question_order ?? [];
        $optionsOrderMap = $attempt->options_order ?? [];

        $snapshots = $lockedExam->snapshots()->whereIn('id', $questionOrder)->get()->keyBy('id');

        $orderedQuestions = collect($questionOrder)->map(function ($snapshotId) use ($snapshots, $optionsOrderMap, $user) {
            $q = $snapshots->get($snapshotId);
            if (!$q) return null;

            $options = $q->snapshot_options;
            $optionOrder = $optionsOrderMap[$snapshotId] ?? null;

            if ($optionOrder && is_array($options)) {
                $optionsById = collect($options)->keyBy('id');
                $options = collect($optionOrder)->map(fn($id) => $optionsById->get($id))->filter()->values()->toArray();
            }

            $metadata = $q->metadata ?? [];

            // Security: Sanitize options & metadata for students
            if ($user->hasExactRole('SISWA')) {
                // OOXML originals and teacher preview runs remain in the immutable
                // version metadata; the student runner receives only render hints.
                if (isset($metadata['rich_content']) && is_array($metadata['rich_content'])) {
                    $metadata['rich_content']['render_blocks'] = $this->sanitizeStudentAnswerKeyBlocks(
                        app(\App\Services\Questions\DocxInlineContentRenderer::class)
                            ->render($metadata['rich_content']['inline_content_blocks'] ?? [])
                    );
                    unset(
                        $metadata['rich_content']['paragraphs'],
                        $metadata['rich_content']['table_rows'],
                        $metadata['rich_content']['preview_runs'],
                        $metadata['rich_content']['math_omml'],
                        $metadata['rich_content']['requires_manual_review'],
                        $metadata['rich_content']['reviewed_at'],
                        $metadata['rich_content']['reviewed_by'],
                        $metadata['rich_content']['inline_content_blocks'],
                        $metadata['rich_content']['media_relationships']
                    );
                }
                unset($metadata['accepted_answers']);
                unset($metadata['rubric']);
                unset($metadata['answer_key']);
                unset($metadata['scoring_guide']);
                if (isset($metadata['statement_items']) && is_array($metadata['statement_items'])) {
                    $metadata['statement_items'] = array_map(function ($item) {
                        if (is_array($item)) {
                            unset($item['is_true']);
                        }
                        return $item;
                    }, $metadata['statement_items']);
                }

                $qType = $metadata['question_type'] ?? null;
                if (in_array($qType, ['SHORT_ANSWER', 'ESSAY'])) {
                    $options = [];
                } else {
                    $options = collect($options)->map(function ($opt) {
                        $optionMetadata = is_array($opt['metadata'] ?? null) ? $opt['metadata'] : [];
                        $optionMetadata['render_blocks'] = app(\App\Services\Questions\DocxInlineContentRenderer::class)
                            ->render($optionMetadata['inline_content_blocks'] ?? []);
                        unset($optionMetadata['source_fragments'], $optionMetadata['media_relationships'], $optionMetadata['inline_content_blocks']);
                        $opt['metadata'] = $optionMetadata;
                        unset($opt['is_correct']);
                        unset($opt['score_weight']);
                        if (isset($opt['option_key']) && $opt['option_key'] !== null && $opt['option_key'] !== '') {
                            $opt['option_key'] = 'LEFT';
                        }
                        if (isset($opt['matching_key']) && $opt['matching_key'] !== null && $opt['matching_key'] !== '') {
                            $opt['matching_key'] = 'RIGHT';
                        }
                        return $opt;
                    })->toArray();
                }
            }

            $snapshotMedia = $q->snapshot_media ?? [];
            if ($user->hasExactRole('SISWA')) {
                // Jangan kirim storage_path internal ke browser; file diakses lewat
                // endpoint media yang memverifikasi active attempt dan kepemilikan peserta.
                $snapshotMedia = collect($snapshotMedia)->map(function ($media) {
                    return [
                        'id' => $media['id'] ?? null,
                        'role' => $media['role'] ?? null,
                        'mime_type' => $media['mime_type'] ?? null,
                    ];
                })->filter(fn ($media) => !empty($media['id']))->values()->all();
            }

            return [
                'id' => $q->id,
                'sequence' => $q->sequence,
                'points' => $q->points,
                'snapshot_stem' => $this->sanitizeStudentAnswerKeyText($q->snapshot_stem),
                'snapshot_options' => $options,
                'snapshot_media' => $snapshotMedia,
                'metadata' => $metadata,
            ];
        })->filter();

        return response()->json([
            'success' => true,
            'data' => [
                'exam' => [
                    'id' => $exam->id,
                    'title' => $lockedExam->title,
                    'instructions' => $lockedExam->instructions,
                    'duration_seconds' => $lockedExam->duration_seconds,
                    'timezone' => $lockedExam->timezone,
                    'start_at' => $lockedExam->start_at,
                    'end_at' => $lockedExam->end_at,
                    'delivery_mode' => $participant->resolveEffectiveDeliveryMode($lockedExam),
                    'require_camera' => (bool) $lockedExam->require_camera,
                    'server_now' => now()->toIso8601String(),
                ],
                'attempt' => [
                    'id' => $attempt->id,
                    'status' => $attempt->status,
                    'attempt_number' => $attempt->attempt_number,
                    'started_at' => $attempt->started_at,
                    'expires_at' => $attempt->expires_at,
                    'fence_generation' => (int) $attempt->fence_generation,
                    'lease_expires_at' => $attempt->device_lease_expires_at?->toIso8601String(),
                ],
                'questions' => $orderedQuestions->values()
            ]
        ]);
    }



        public function submit(Request $request, Exam $exam, ExamAttempt $attempt)
    {
        $user = $this->requireSingleStudent($request);
        $authIdentity = app(AttemptAuthSessionBinding::class)->identity($request);
        if (!$authIdentity) {
            return response()->json(['success' => false, 'code' => 'AUTH_SESSION_REQUIRED', 'message' => 'Sesi autentikasi server tidak dapat diidentifikasi.'], 401);
        }

        $deviceId = $request->header('X-Device-Binding-ID');
        if (!$deviceId) {
            return response()->json([
                'success' => false,
                'message' => 'Device binding identifier missing.',
                'code' => 'MISSING_DEVICE_BINDING'
            ], 400);
        }

        return DB::transaction(function () use ($exam, $attempt, $user, $deviceId, $request) {
            // Match Start: Exam -> Participant -> Attempt.
            $lockedExam = Exam::query()
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize('view', $lockedExam);

            $participant = ExamParticipant::query()
                ->where('exam_id', $lockedExam->id)
                ->where('user_id', $user->id)
                ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
                ->lockForUpdate()
                ->first();

            if (!$participant || $participant->id !== $attempt->participant_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized submission.'
                ], 403);
            }

            $lockedAttempt = ExamAttempt::query()
                ->whereKey($attempt->id)
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedAttempt) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid attempt for this exam.'
                ], 404);
            }

            $offlineRecovery = $request->header('X-CBT-OFFLINE-RECOVERY') === '1'
                && $lockedAttempt->status === 'IN_PROGRESS'
                && $lockedAttempt->device_fingerprint
                && hash_equals((string) $lockedAttempt->device_fingerprint, (string) $deviceId)
                && app(AttemptDeviceLeaseService::class)->requestFenceMatches($lockedAttempt, $request);
            if (!app(AttemptAuthSessionBinding::class)->matches($lockedAttempt, $request) && !$offlineRecovery) {
                return response()->json(['success' => false, 'code' => 'ATTEMPT_SESSION_MISMATCH', 'message' => 'Attempt terikat pada sesi autentikasi lain.'], 409);
            }

            if (!app(AttemptDeviceLeaseService::class)->requestFenceMatches($lockedAttempt, $request)) {
                return response()->json([
                    'success' => false,
                    'code' => 'ATTEMPT_FENCE_MISMATCH',
                    'current_fence_generation' => (int) $lockedAttempt->fence_generation,
                    'message' => 'Fencing generation tidak cocok atau belum dikirim.',
                ], 409);
            }

            if (!$lockedAttempt->device_fingerprint
                || !hash_equals((string) $lockedAttempt->device_fingerprint, (string) $deviceId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Perangkat belum terikat atau berbeda. Pergantian perangkat memerlukan prosedur pelepasan yang berotorisasi.',
                    'code' => 'CONCURRENT_DEVICE_DENIED'
                ], 409);
            }

            // Scheduler may win the expiry race. An already-expired attempt from
            // the same authenticated participant/device is an idempotent success.
            if (in_array($lockedAttempt->status, ['SUBMITTED', 'EXPIRED'], true)) {
                return response()->json([
                    'success' => true,
                    'message' => 'Attempt already closed.',
                    'data' => array_merge([
                        'status' => $lockedAttempt->status,
                        'submitted_at' => $lockedAttempt->submitted_at?->toIso8601String(),
                        'fence_generation' => (int) $lockedAttempt->fence_generation,
                    ], $this->studentResultPayload($lockedAttempt, $lockedExam)),
                    'idempotent' => true,
                ]);
            }

            if (!app(AttemptDeviceLeaseService::class)->assertAndRenew($lockedAttempt, $request)
                && $lockedAttempt->status === 'IN_PROGRESS') {
                return response()->json(['success' => false, 'code' => 'ATTEMPT_LEASE_INVALID', 'message' => 'Lease Attempt tidak aktif atau tidak konsisten.'], 409);
            }

            if ($lockedAttempt->status !== 'IN_PROGRESS') {
                return response()->json([
                    'success' => false,
                    'message' => 'Attempt is not in progress.',
                    'code' => 'ATTEMPT_ALREADY_CLOSED'
                ], 422);
            }

            if (!$lockedAttempt->expires_at) {
                return response()->json([
                    'success' => false,
                    'message' => 'Attempt tidak memiliki batas waktu server yang valid.',
                    'code' => 'ATTEMPT_INTEGRITY_CONFLICT'
                ], 409);
            }

            // Count all IN_PROGRESS rows, including one whose deadline has just
            // elapsed; that row must be terminalized as EXPIRED by this submit.
            $activeAttemptCount = ExamAttempt::query()
                ->where('exam_id', $lockedExam->id)
                ->where('participant_id', $participant->id)
                ->where('status', 'IN_PROGRESS')
                ->count();

            if ($activeAttemptCount !== 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jumlah Attempt aktif peserta tidak konsisten; submit ditahan untuk pemeriksaan integritas.',
                    'code' => 'ATTEMPT_INTEGRITY_CONFLICT'
                ], 409);
            }

            $serverNow = now();
            $expiredByDeadline = $lockedAttempt->expires_at !== null
                && $lockedAttempt->expires_at->lte($serverNow);
            $terminalStatus = $expiredByDeadline ? 'EXPIRED' : 'SUBMITTED';

            $oldStatus = $lockedAttempt->status;
            $lockedAttempt->update([
                'status' => $terminalStatus,
                'submitted_at' => $serverNow,
                'last_activity_at' => $serverNow
            ]);

            app(AttemptDeviceLeaseService::class)->release($lockedAttempt, $expiredByDeadline ? 'SERVER_DEADLINE_REACHED' : 'STUDENT_SUBMITTED');

            $participant->update(['status' => 'COMPLETED']);

            $this->auditService->log(
                $expiredByDeadline ? 'EXPIRE_ATTEMPT' : 'SUBMIT_ATTEMPT',
                'ExamAttempt',
                $lockedAttempt->id,
                ['status' => $oldStatus],
                [
                    'status' => $terminalStatus,
                    'exam_id' => $lockedExam->id,
                    'participant_id' => $participant->id,
                    'device_fingerprint' => $deviceId,
                    'closed_at' => $serverNow->toIso8601String(),
                    'close_reason' => $expiredByDeadline ? 'SERVER_DEADLINE_REACHED' : 'STUDENT_SUBMITTED',
                ]
            );

            // A scoring blocker must not roll back the student's terminal submit.
            // The attempt remains closed and is explicitly flagged for Guru review.
            try {
                app(\App\Services\ScoringService::class)->scoreAttempt($lockedAttempt);
            } catch (\DomainException|\InvalidArgumentException $exception) {
                // A closed attempt still changes exam/rombel participation counts;
                // scoring failure must not leave cached analytics stale.
                DB::afterCommit(function () use ($lockedExam, $lockedAttempt): void {
                    $freshAttempt = ExamAttempt::query()
                        ->whereKey($lockedAttempt->id)
                        ->with('participant.user')
                        ->first();

                    if ($freshAttempt) {
                        app(\App\Services\Analytics\AnalyticsCacheService::class)
                            ->invalidateExamAnalytics($lockedExam, $freshAttempt);
                    }
                });

                $this->auditService->log('SCORING_BLOCKED', 'ExamAttempt', $lockedAttempt->id, null, [
                    'status' => $terminalStatus,
                    'reason_code' => $exception instanceof \DomainException ? 'DOMAIN_RULE' : 'INVALID_ARGUMENT',
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Attempt berhasil ditutup, tetapi penilaian ditahan untuk pemeriksaan Guru.',
                    'code' => 'SCORING_BLOCKED',
                    'data' => array_merge(
                        $this->studentResultPayload($lockedAttempt, $lockedExam),
                        ['status' => $terminalStatus, 'grading_status' => 'BLOCKED']
                    ),
                ], 202);
            }

            return response()->json([
                'success' => true,
                'message' => $expiredByDeadline ? 'Attempt expired and closed.' : 'Attempt submitted.',
                'data' => array_merge([
                    'status' => $terminalStatus,
                    'fence_generation' => (int) $lockedAttempt->fence_generation,
                    'lease_expires_at' => null,
                ], $this->studentResultPayload($lockedAttempt, $lockedExam)),
            ]);
        });
    }


    public function show(Request $request, Exam $exam, ExamAttempt $attempt)
    {
        if ($attempt->exam_id !== $exam->id) {
            abort(404);
        }

        $participant = $attempt->participant;
        if (!$participant || $participant->exam_id !== $exam->id) {
            abort(404);
        }

        if ($request->user()->hasExactRole('SISWA')) {
            abort_unless($participant->user_id === $request->user()->id, 404);
            $offlineRecovery = $request->header('X-CBT-OFFLINE-RECOVERY') === '1'
                && $attempt->status === 'IN_PROGRESS'
                && $attempt->device_fingerprint
                && hash_equals((string) $attempt->device_fingerprint, (string) $request->header('X-Device-Binding-ID'))
                && app(AttemptDeviceLeaseService::class)->requestFenceMatches($attempt, $request);
            if (!app(AttemptAuthSessionBinding::class)->matches($attempt, $request) && !$offlineRecovery) {
                return response()->json(['success' => false, 'code' => 'ATTEMPT_SESSION_MISMATCH'], 409);
            }

            $deviceId = $request->header('X-Device-Binding-ID');
            if (!is_string($deviceId) || $deviceId === ''
                || !$attempt->device_fingerprint
                || !hash_equals((string) $attempt->device_fingerprint, $deviceId)) {
                return response()->json([
                    'success' => false,
                    'code' => $deviceId ? 'CONCURRENT_DEVICE_DENIED' : 'MISSING_DEVICE_BINDING',
                    'message' => 'Detail Attempt hanya dapat diakses dari perangkat yang terikat pada ujian.',
                ], 409);
            }

            if (!app(AttemptDeviceLeaseService::class)->requestFenceMatches($attempt, $request)) {
                return response()->json([
                    'success' => false,
                    'code' => 'ATTEMPT_FENCE_MISMATCH',
                    'current_fence_generation' => (int) $attempt->fence_generation,
                ], 409);
            }
            if ($attempt->status === 'IN_PROGRESS'
                && !app(AttemptDeviceLeaseService::class)->isCurrent($attempt, $request)) {
                return response()->json(['success' => false, 'code' => 'ATTEMPT_LEASE_INVALID'], 409);
            }
            $this->authorize('view', $exam);
        } else {
            $this->authorize('monitor', $exam);
        }

        $responseData = $this->attemptResponseData($attempt);
        if ($request->user()->hasExactRole('SISWA')
            && in_array($attempt->status, ['SUBMITTED', 'EXPIRED'], true)) {
            $responseData = array_merge($responseData, $this->studentResultPayload($attempt, $exam));
        }

        return response()->json(['success' => true, 'data' => $responseData]);
    }

    /**
     * Expose only a route to the student's own result. Never return score values
     * from the execution API; the result page performs its own ownership,
     * publication, terminal-attempt, and grading-status authorization.
     */
    private function studentResultPayload(ExamAttempt $attempt, Exam $exam): array
    {
        $attempt->unsetRelation('scoreCurrentPointer');
        $attempt->load('scoreCurrentPointer.currentScore');
        $score = $attempt->resolvedCurrentScore();
        $gradingStatus = $score?->grading_status;
        $scoreReady = $score
            && in_array($gradingStatus, ['AUTO_SCORED', 'FINALIZED'], true);
        $published = (bool) $exam->show_result;
        $available = $published && $scoreReady;

        return [
            'result_available' => (bool) $available,
            'result_url' => $available
                ? route('student.results.show', ['attempt' => $attempt->id])
                : null,
            'grading_status' => $gradingStatus,
            'result_visibility' => !$published
                ? 'HIDDEN'
                : ($available ? 'AVAILABLE' : (in_array($gradingStatus, ['MANUAL_REVIEW', 'GRADED'], true) ? 'PENDING_GRADING' : 'PENDING_SCORING')),
        ];
    }

    /**
     * Remove answer-key lines from the student execution payload only. The immutable
     * exam snapshot and database answer key remain untouched for server-side scoring.
     */
    private function sanitizeStudentAnswerKeyText(?string $value): string
    {
        $text = (string) $value;
        $text = preg_replace(
            '/<(p|div|li|blockquote)\\b[^>]*>\\s*(?:<[^>]+>\\s*)*(?:KUNCI(?:\\s+JAWABAN)?\\s*:)[\\s\\S]*?<\\/\\1\\s*>/iu',
            '',
            $text
        ) ?? $text;
        return preg_replace(
            '/(?:^|(?:<br\\s*\\/?>|\\r?\\n))\\s*KUNCI(?:\\s+JAWABAN)?\\s*:[^\\r\\n<]*/iu',
            '',
            $text
        ) ?? $text;
    }

    private function sanitizeStudentAnswerKeyBlocks(array $blocks): array
    {
        $safe = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $runs = is_array($block['runs'] ?? null) ? $block['runs'] : [];
            $paragraphText = collect($runs)
                ->filter(fn ($run) => is_array($run) && ($run['type'] ?? null) === 'text')
                ->pluck('text')
                ->implode('');
            if (preg_match('/^\\s*KUNCI(?:\\s+JAWABAN)?\\s*:/iu', $paragraphText)) {
                continue;
            }
            foreach ($runs as &$run) {
                if (is_array($run) && ($run['type'] ?? null) === 'text') {
                    $run['text'] = $this->sanitizeStudentAnswerKeyText((string) ($run['text'] ?? ''));
                }
            }
            unset($run);
            $block['runs'] = $runs;
            $safe[] = $block;
        }
        return $safe;
    }

    private function markParticipantPresentIfUnmarked(ExamParticipant $participant, string $userId): void
    {
        if ($participant->attendance_status !== ExamParticipant::ATTENDANCE_UNMARKED) {
            return;
        }

        $participant->forceFill([
            'attendance_status' => ExamParticipant::ATTENDANCE_PRESENT,
            'attendance_marked_at' => now(),
            'attendance_marked_by' => $userId,
        ])->save();
    }

    private function requireSingleStudent(Request $request): User
    {
        $user = $request->user();
        abort_unless(
            $user && $user->hasExactRole('SISWA'),
            403,
            'Endpoint eksekusi ujian hanya tersedia untuk akun Siswa aktif dengan satu role.'
        );

        return $user;
    }

    /**
     * Public API representation for an attempt. Never serialize the Eloquent model:
     * it contains internal assignment order, raw device/session identity and
     * other fields that must remain server-side. Only the opaque fence generation
     * and lease expiry are exposed to the bound client.
     */
    private function attemptResponseData(ExamAttempt $attempt): array
    {
        $attempt->loadMissing(['participant', 'exam']);
        $participant = $attempt->participant;
        $exam = $attempt->exam;

        return [
            'id' => $attempt->id,
            'delivery_mode' => $participant?->resolveEffectiveDeliveryMode($exam) ?? 'SEMI_ONLINE',
            'status' => $attempt->status,
            'attempt_number' => $attempt->attempt_number,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'expires_at' => $attempt->expires_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'fence_generation' => (int) $attempt->fence_generation,
            'lease_expires_at' => $attempt->device_lease_expires_at?->toIso8601String(),
        ];
    }
}
