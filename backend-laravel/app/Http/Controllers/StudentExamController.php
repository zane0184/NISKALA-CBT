<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamParticipant;
use App\Models\ExamAttempt;
use App\Models\User;
use App\Services\ExamAttemptControlService;
use App\Services\AttemptAuthSessionBinding;
use App\Services\AttemptDeviceLeaseService;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StudentExamController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user && $user->hasExactRole('SISWA') && $user->tenant_id, 403);

        $now = now();
        $tab = $request->string('tab')->toString() === 'history' ? 'history' : 'active';
        $yearId = $request->input('academic_year');
        $semesterId = $request->input('semester');
        $search = trim((string) $request->input('q', ''));

        $participantQuery = ExamParticipant::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
            ->whereHas('exam', function ($query) use ($tab, $yearId, $semesterId, $search, $now, $user) {
                $query->whereIn('status', ['PUBLISHED', 'CLOSED'])
                    ->whereNotNull('locked_at')
                    ->when($yearId, fn ($q) => $q->whereHas('assessment', fn ($a) => $a->where('academic_year_id', $yearId)))
                    ->when($semesterId, fn ($q) => $q->whereHas('assessment', fn ($a) => $a->where('semester_id', $semesterId)))
                    ->when($search !== '', function ($q) use ($search) {
                        $q->where(function ($nested) use ($search) {
                            $nested->where('title', 'like', '%' . $search . '%')
                                ->orWhereHas('assessment.subject', fn ($subject) => $subject->where('name', 'like', '%' . $search . '%'));
                        });
                    });
                if ($tab === 'history') {
                    $query->where(function ($nested) use ($now, $user) {
                        $nested->where('status', 'CLOSED')
                            ->orWhere(function ($expired) use ($now, $user) {
                                $expired->where('end_at', '<=', $now)
                                    ->whereDoesntHave('participants', fn ($participant) => $participant
                                        ->where('user_id', $user->id)
                                        ->where('eligible_until', '>=', $now));
                            })
                            ->orWhereHas('participants', fn ($participant) => $participant
                                ->where('user_id', $user->id)
                                ->whereHas('attempts', fn ($attempt) => $attempt->whereIn('status', ['SUBMITTED', 'EXPIRED'])));
                    });
                } else {
                    $query->where('status', 'PUBLISHED')
                        ->where(function ($nested) use ($now, $user) {
                            $nested->whereNull('end_at')
                                ->orWhere('end_at', '>', $now)
                                ->orWhereHas('participants', fn ($participant) => $participant
                                    ->where('user_id', $user->id)
                                    ->where('eligible_until', '>=', $now));
                        })
                        ->whereDoesntHave('participants', fn ($participant) => $participant
                            ->where('user_id', $user->id)
                            ->whereHas('attempts', fn ($attempt) => $attempt->whereIn('status', ['SUBMITTED', 'EXPIRED'])));
                }
            })
            ->with(['exam.assessment.subject', 'attempts']);

        $yearOptions = \App\Models\AcademicYear::query()
            ->whereIn('id', function ($query) use ($user) {
                $query->select('assessments.academic_year_id')
                    ->from('assessments')
                    ->join('exams', 'exams.assessment_id', '=', 'assessments.id')
                    ->join('exam_participants', 'exam_participants.exam_id', '=', 'exams.id')
                    ->where('exam_participants.tenant_id', $user->tenant_id)
                    ->where('exam_participants.user_id', $user->id)
                    ->whereNotNull('assessments.academic_year_id')
                    ->distinct();
            })->orderByDesc('name')->get(['id', 'name']);
        $semesterOptions = \App\Models\Semester::query()
            ->whereIn('id', function ($query) use ($user) {
                $query->select('assessments.semester_id')
                    ->from('assessments')
                    ->join('exams', 'exams.assessment_id', '=', 'assessments.id')
                    ->join('exam_participants', 'exam_participants.exam_id', '=', 'exams.id')
                    ->where('exam_participants.tenant_id', $user->tenant_id)
                    ->where('exam_participants.user_id', $user->id)
                    ->whereNotNull('assessments.semester_id')
                    ->distinct();
            })->orderBy('term')->get(['id', 'term']);

        $participants = $participantQuery
            ->orderBy('exam_id')
            ->paginate(10)
            ->withQueryString();

        $participants->getCollection()->transform(function (ExamParticipant $participant) use ($user, $now) {
            $exam = $participant->exam;
            $attempts = $participant->attempts;
            $roster = app(\App\Services\TeacherPortal\ExamRosterService::class);
            if (!$roster->isCurrentMember($exam, $user)
                && !$roster->hasActiveAttempt($exam, $user)
                && $attempts->isEmpty()) {
                return null;
            }

            $countedAttempts = $attempts->where('status', '!=', 'RESET');
            $eligible = (!$participant->eligible_from || $now->gte($participant->eligible_from))
                && (!$participant->eligible_until || $now->lte($participant->eligible_until));
            $makeupWindow = $participant->eligible_until !== null
                && $exam->status === 'PUBLISHED' && $eligible && $now->lte($participant->eligible_until);
            $scheduleAllowsStart = $exam->status === 'PUBLISHED' && ($makeupWindow || $exam->canStartAttempt());
            $activeAttempt = $eligible ? $attempts->first(fn ($attempt) =>
                $attempt->status === 'IN_PROGRESS' && $attempt->expires_at && $attempt->expires_at->gt($now)) : null;
            $latestAttempt = $countedAttempts->sortByDesc('attempt_number')->first();
            $latestAttempt?->loadMissing('scoreCurrentPointer.currentScore');
            $currentScore = $latestAttempt?->resolvedCurrentScore();
            $resultAvailable = (bool) ($exam->show_result && $latestAttempt
                && in_array($latestAttempt->status, ['SUBMITTED', 'EXPIRED'], true)
                && $currentScore && in_array($currentScore->grading_status, ['AUTO_SCORED', 'FINALIZED'], true));
            $limit = $participant->attempt_limit_override ?? $exam->attempt_limit;
            $limitAvailable = $countedAttempts->count() < $limit;

            if ($activeAttempt) $statusLabel = 'Sedang dikerjakan';
            elseif ($latestAttempt && $latestAttempt->status === 'SUBMITTED') $statusLabel = 'Selesai';
            elseif ($exam->status === 'CLOSED') $statusLabel = 'Ditutup';
            elseif (!$exam->isLocked()) $statusLabel = 'Belum diterbitkan';
            elseif (!$eligible) $statusLabel = 'Di luar waktu akses';
            elseif ((!$exam->start_at || !$exam->end_at) && !$makeupWindow) $statusLabel = 'Jadwal belum lengkap';
            elseif (!$makeupWindow && $now->lt($exam->start_at)) $statusLabel = 'Terjadwal';
            elseif (!$makeupWindow && $now->gte($exam->end_at)) $statusLabel = 'Ditutup';
            elseif (!$limitAvailable) $statusLabel = 'Batas percobaan habis';
            else $statusLabel = 'Siap dikerjakan';

            return [
                'participant' => $participant, 'exam' => $exam, 'activeAttempt' => $activeAttempt,
                'latestAttempt' => $latestAttempt, 'attemptCount' => $countedAttempts->count(),
                'attemptLimit' => $limit, 'eligible' => $eligible,
                'eligibleFrom' => $participant->eligible_from?->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                'eligibleUntil' => $participant->eligible_until?->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                'statusLabel' => $statusLabel, 'resultAvailable' => $resultAvailable,
                'canOpen' => (bool) $activeAttempt || ($roster->isCurrentMember($exam, $user)
                    && $scheduleAllowsStart && $eligible && $limitAvailable),
            ];
        });
        $participants->setCollection($participants->getCollection()->filter()->values());
        $examRows = $participants;
        $content = view('student.exams.index', [
            'student' => $user,
            'examRows' => $examRows,
        ])->render();

        return view('layouts.student', ['slot' => new HtmlString($content), 'examRows' => $examRows]);
    }

    public function show(Request $request, Exam $exam)
    {
        $user = $request->user();
        abort_unless($user && $user->hasExactRole('SISWA') && $user->tenant_id, 403);
        abort_unless($exam->tenant_id === $user->tenant_id, 404);
        $this->authorize('view', $exam);

        $participant = ExamParticipant::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('exam_id', $exam->id)
            ->where('user_id', $user->id)
            ->whereIn('status', ['ELIGIBLE', 'ASSIGNED', 'STARTED', 'COMPLETED'])
            ->firstOrFail();

        $now = now();
        $eligible = (!$participant->eligible_from || $now->gte($participant->eligible_from))
            && (!$participant->eligible_until || $now->lte($participant->eligible_until));
        $activeAttempt = $eligible
            ? $participant->attempts()
                ->whereIn('status', ['LOCKED', 'IN_PROGRESS'])
                ->where('expires_at', '>', $now)
                ->latest('started_at')
                ->first()
            : null;
        $latestAttempt = $participant->attempts()->where('status', '!=', 'RESET')->latest('attempt_number')->first();
        $attemptStatus = $activeAttempt?->status
            ?? ($latestAttempt?->status === 'LOCKED' ? 'NOT_STARTED' : ($latestAttempt?->status ?? 'NOT_STARTED'));

        // Binding dibuat server-side dan disimpan pada session; refresh pada session yang sama
        // akan memakai identitas yang sama. Tidak pernah menerima binding dari input pengguna.
        $deviceBindingId = $request->session()->get('cbt.student.device_binding_id');
        if (!is_string($deviceBindingId) || !Str::isUuid($deviceBindingId)) {
            $deviceBindingId = (string) Str::uuid();
            $request->session()->put('cbt.student.device_binding_id', $deviceBindingId);
        }

        $eligibleFrom = $participant->eligible_from?->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i');
        $eligibleUntil = $participant->eligible_until?->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i');
        $makeupWindow = $participant->eligible_until !== null
            && $exam->status === 'PUBLISHED'
            && $eligible
            && $now->lte($participant->eligible_until);
        $scheduleAllowsStart = $exam->status === 'PUBLISHED'
            && ($makeupWindow || $exam->canStartAttempt());
        if (!$eligible) {
            $activeAttempt = null;
        }
        $attemptLimit = $participant->attempt_limit_override ?? $exam->attempt_limit;
        $attemptCount = $participant->attempts()->where('status', '!=', 'RESET')->count();
        $isCurrentMember = app(\App\Services\TeacherPortal\ExamRosterService::class)
            ->isCurrentMember($exam, $user);

        return view('student.exams.show', [
            'student' => $user,
            'exam' => $exam,
            'participant' => $participant,
            'activeAttempt' => $activeAttempt,
            'deliveryMode' => $participant->resolveEffectiveDeliveryMode($exam),
            'requireCamera' => (bool) $exam->require_camera,
            'attemptStatus' => $attemptStatus,
            'lockedReason' => ($activeAttempt?->status === 'LOCKED' ? $activeAttempt : $latestAttempt)?->locked_reason,
            'eligible' => $eligible,
            'eligibleFrom' => $eligibleFrom,
            'eligibleUntil' => $eligibleUntil,
            'attemptLimit' => $attemptLimit,
            'attemptCount' => $attemptCount,
            'canStart' => (bool) $activeAttempt || ($isCurrentMember && $scheduleAllowsStart && $eligible && $attemptCount < $attemptLimit),
            'deviceBindingId' => $deviceBindingId,
        ]);
    }

    /**
     * Lock only the authenticated student's own in-progress attempt after a trusted
     * client integrity signal. Repeated reports are idempotent for an already locked attempt.
     */
    public function reportViolationLock(Request $request, string $attempt)
    {
        $user = $request->user();
        abort_unless($user && $user->hasExactRole('SISWA') && $user->tenant_id, 404);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $reason = trim($validated['reason']);
        abort_unless(mb_strlen($reason) >= 10, 422);

        $attemptModel = ExamAttempt::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereKey($attempt)
            ->with(['exam', 'participant'])
            ->firstOrFail();

        abort_unless($attemptModel->exam
            && $attemptModel->exam->tenant_id === $user->tenant_id
            && $attemptModel->participant
            && $attemptModel->participant->tenant_id === $user->tenant_id
            && (string) $attemptModel->participant->user_id === (string) $user->id, 404);

        if ($attemptModel->status === ExamAttempt::STATUS_LOCKED) {
            return response()->json(['success' => true, 'data' => [
                'status' => ExamAttempt::STATUS_LOCKED,
                'locked_reason' => $attemptModel->locked_reason,
                'locked_at' => $attemptModel->locked_at?->toIso8601String(),
            ]]);
        }

        abort_unless($attemptModel->status === 'IN_PROGRESS', 409, 'Attempt tidak lagi aktif dan tidak dapat dikunci.');

        try {
            $locked = app(ExamAttemptControlService::class)->lockAttempt($attemptModel->exam, $attemptModel, $reason, null);
        } catch (HttpException $exception) {
            $attemptModel->refresh();
            if ($attemptModel->status !== ExamAttempt::STATUS_LOCKED) {
                throw $exception;
            }
            $locked = $attemptModel;
        }

        return response()->json(['success' => true, 'data' => [
            'status' => $locked->status,
            'locked_reason' => $locked->locked_reason,
            'locked_at' => $locked->locked_at?->toIso8601String(),
        ]]);
    }

    /**
     * Rebind the same authenticated student's browser session after a proctor unlock.
     * A fresh lease is issued only for an IN_PROGRESS attempt whose lock cleared
     * both session and device bindings; an already claimed attempt cannot be stolen.
     */
    public function resumeAfterProctorUnlock(Request $request, string $attempt)
    {
        $user = $request->user();
        abort_unless($user && $user->hasExactRole('SISWA') && $user->tenant_id, 404);

        $deviceId = trim((string) $request->header('X-Device-Binding-ID', ''));
        abort_unless($deviceId !== '' && mb_strlen($deviceId) <= 128, 422, 'Identitas perangkat tidak valid.');

        $attemptModel = ExamAttempt::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereKey($attempt)
            ->with('exam')
            ->firstOrFail();
        abort_unless($attemptModel->exam && $attemptModel->exam->tenant_id === $user->tenant_id, 404);

        return DB::transaction(function () use ($request, $user, $deviceId, $attemptModel) {
            $exam = Exam::query()->where('tenant_id', $user->tenant_id)
                ->whereKey($attemptModel->exam_id)->lockForUpdate()->firstOrFail();
            $participant = ExamParticipant::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('exam_id', $exam->id)
                ->whereKey($attemptModel->participant_id)
                ->lockForUpdate()->firstOrFail();
            abort_unless((string) $participant->user_id === (string) $user->id, 404);

            $lockedAttempt = ExamAttempt::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('exam_id', $exam->id)
                ->where('participant_id', $participant->id)
                ->whereKey($attemptModel->id)
                ->lockForUpdate()->firstOrFail();

            if ($lockedAttempt->status === ExamAttempt::STATUS_LOCKED) {
                return response()->json(['success' => true, 'data' => [
                    'status' => ExamAttempt::STATUS_LOCKED,
                    'locked_reason' => $lockedAttempt->locked_reason,
                ]]);
            }

            abort_unless($lockedAttempt->status === 'IN_PROGRESS'
                && $lockedAttempt->auth_session_hash === null
                && $lockedAttempt->device_fingerprint === null, 409,
                'Attempt sudah terikat ke sesi/perangkat lain atau belum dibuka oleh Proktor.');

            $binding = app(AttemptAuthSessionBinding::class);
            abort_unless($binding->bind($lockedAttempt, $request), 401, 'Sesi autentikasi tidak dapat diikat.');
            $lockedAttempt->forceFill(['device_fingerprint' => $deviceId])->save();

            abort_unless(app(AttemptDeviceLeaseService::class)->createForAttempt($lockedAttempt, $request), 409,
                'Lease perangkat tidak dapat dibuat. Hubungi Proktor.');

            return response()->json(['success' => true, 'data' => [
                'status' => $lockedAttempt->status,
                'fence_generation' => (int) $lockedAttempt->fence_generation,
                'lease_expires_at' => $lockedAttempt->fresh()->device_lease_expires_at?->toIso8601String(),
            ]]);
        }, 3);
    }

    /**
     * Display only the student's own published result when auto-scored or finalized.
     * The current-score pointer is authoritative; score history is never exposed here.
     */
    public function result(Request $request, string $attempt)
    {
        $user = $request->user();
        abort_unless($user && $user->hasExactRole('SISWA') && $user->tenant_id, 404);

        $examAttempt = \App\Models\ExamAttempt::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereKey($attempt)
            ->with([
                'exam.assessment.subject',
                'participant',
                'scoreCurrentPointer.currentScore',
            ])
            ->firstOrFail();

        // Conceal unpublished, unfinished, non-finalized, and non-owned results.
        abort_unless($examAttempt->participant
            && $examAttempt->participant->tenant_id === $user->tenant_id
            && $examAttempt->participant->user_id === $user->id, 404);
        abort_unless($examAttempt->exam
            && $examAttempt->exam->tenant_id === $user->tenant_id
            && $examAttempt->exam->show_result, 404);
        abort_unless(in_array($examAttempt->status, ['SUBMITTED', 'EXPIRED'], true), 404);

        $this->authorize('viewScore', $examAttempt);

        $score = $examAttempt->resolvedCurrentScore();
        // Auto-scored objective exams may be shown immediately when Guru enabled
        // result publication. Scores requiring manual review remain concealed
        // until Guru finalizes them.
        abort_unless($score && in_array($score->grading_status, ['AUTO_SCORED', 'FINALIZED'], true), 404);

        $content = view('student.results.show', [
            'student' => $user,
            'attempt' => $examAttempt,
            'exam' => $examAttempt->exam,
            'score' => $score,
        ])->render();

        return view('layouts.student', ['slot' => new HtmlString($content)]);
    }

    public function recoverSemiOnlineSession(Request $request, Exam $exam)
    {
        $attemptId = $request->input('attempt_id');
        abort_unless((is_string($attemptId) && (Str::isUuid($attemptId) || ctype_digit($attemptId))) || is_int($attemptId), 403, 'Identitas Attempt tidak valid.');
        $deviceId = trim((string) $request->header('X-Device-Binding-ID', ''));
        abort_unless(Str::isUuid($deviceId), 403, 'Identitas perangkat tidak valid.');

        return DB::transaction(function () use ($request, $exam, $deviceId, $attemptId) {
            $lockedExam = Exam::query()
                ->where('tenant_id', $exam->tenant_id)
                ->whereKey($exam->id)
                ->lockForUpdate()
                ->firstOrFail();

            $attempt = ExamAttempt::query()
                ->where('tenant_id', $lockedExam->tenant_id)
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attemptId)
                ->where('status', 'IN_PROGRESS')
                ->where('expires_at', '>', now())
                ->where('device_fingerprint', $deviceId)
                ->latest('started_at')
                ->lockForUpdate()
                ->first();

            abort_unless($attempt, 403, 'Attempt tidak cocok dengan perangkat ini.');

            $participant = ExamParticipant::query()
                ->where('tenant_id', $lockedExam->tenant_id)
                ->where('exam_id', $lockedExam->id)
                ->whereKey($attempt->participant_id)
                ->firstOrFail();

            $student = User::query()
                ->where('tenant_id', $lockedExam->tenant_id)
                ->whereKey($participant->user_id)
                ->firstOrFail();
            abort_unless($student->hasExactRole('SISWA'), 404);

            $currentUser = $request->user();
            if ($currentUser) {
                abort_unless((string) $currentUser->id === (string) $student->id, 403);
            }

            // Restore an expired web login only after the persistent device UUID
            // has matched an active Attempt belonging to this exact student.
            abort_unless(Auth::loginUsingId($student->id), 403, 'Sesi siswa tidak dapat dipulihkan.');
            $request->session()->regenerate();
            $request->session()->put('cbt.student.device_binding_id', $deviceId);

            $recovered = app(AttemptDeviceLeaseService::class)->recoverSameDeviceSession($attempt, $request);
            if (!$recovered) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                abort(409, 'Sesi Attempt tidak dapat dipulihkan pada perangkat ini.');
            }

            $request->session()->regenerateToken();
            $attempt->refresh();
            $leasePayload = app(AttemptDeviceLeaseService::class)->currentLeasePayload($attempt);
            if (!$leasePayload) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                abort(409, 'Lease perangkat tidak aktif setelah pemulihan sesi.');
            }

            return response()->json([
                'success' => true,
                'data' => array_merge($leasePayload, [
                    'csrf_token' => csrf_token(),
                    'attempt_id' => (string) $attempt->id,
                ]),
            ])->header('Cache-Control', 'no-store, private');
        }, 3);
    }

    public function semiOnlineOfflineWorker()
    {
        $source = <<<'JS'
const CACHE_NAME = 'niskala-cbt-exam-shell-v3';
const examPrefix = '/student/exams/';
const examPath = pathname => pathname.startsWith(examPrefix)
    && pathname.slice(examPrefix.length).length > 0
    && !pathname.slice(examPrefix.length).includes('/');
self.addEventListener('install', event => event.waitUntil(self.skipWaiting()));
self.addEventListener('activate', event => event.waitUntil((async () => {
    const cacheNames = await caches.keys();
    await Promise.all(cacheNames
        .filter(name => name.startsWith('niskala-cbt-exam-shell-') && name !== CACHE_NAME)
        .map(name => caches.delete(name)));
    await self.clients.claim();
})()));
self.addEventListener('message', event => {
    const data = event.data || {};
    if (data.type !== 'CACHE_EXAM_SHELL' || typeof data.url !== 'string') return;
    event.waitUntil((async () => {
        const url = new URL(data.url, self.location.origin);
        if (url.origin !== self.location.origin || !examPath(url.pathname)) return;
        const request = new Request(url.href, { method: 'GET', credentials: 'same-origin' });
        const response = await fetch(request);
        if (response.ok && response.headers.get('Content-Type')?.includes('text/html')) {
            const cache = await caches.open(CACHE_NAME);
            await cache.put(request, response.clone());
        }
    })());
});
self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin
        || request.mode !== 'navigate' || !examPath(url.pathname)) return;
    event.respondWith((async () => {
        const cache = await caches.open(CACHE_NAME);
        try {
            const response = await fetch(request);
            if (response.ok && response.headers.get('Content-Type')?.includes('text/html')) {
                await cache.put(request, response.clone());
            }
            return response;
        } catch (_) {
            return (await cache.match(request)) || Response.error();
        }
    })());
});
JS;
        return response($source, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Service-Worker-Allowed' => '/student/',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

}
