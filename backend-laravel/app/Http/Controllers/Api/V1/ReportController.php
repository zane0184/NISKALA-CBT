<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\User;
use App\Models\Rombel;
use App\Models\Subject;
use App\Support\Security\TeacherAccess;
use App\Policies\ReportPolicy;
use App\Services\Reporting\ExamResultReportService;
use App\Services\Reporting\StudentResultReportService;
use App\Services\Reporting\ExamSummaryReportService;
use App\Services\Reporting\QuestionReportService;
use App\Services\Reporting\ReportHeaderService;
use App\Services\TeacherPortal\ExamCurriculumAchievementService;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamQuestionScore;
use Illuminate\Support\Str;
use App\Services\SchoolProfileResolver;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\ExamResultsExport;
use Barryvdh\DomPDF\Facade\Pdf;

class ReportController extends Controller
{
    public function __construct(
        protected ExamResultReportService $examResultService,
        protected StudentResultReportService $studentResultService,
        protected ExamSummaryReportService $examSummaryService,
        protected QuestionReportService $questionReportService,
        protected AuditService $auditService,
        protected ReportHeaderService $headerService
    ) {}

    /**
     * Get results for a specific exam.
     */
    public function examResults(Request $request, Exam $exam)
    {
        $this->authorize('viewExamResults', $exam);

        $filters = $request->only(['search', 'status', 'grading_status', 'rombel_id', 'per_page']);
        if ($request->user()->hasExactRole('GURU') && !empty($filters['rombel_id'])) {
            $rombel = Rombel::query()->whereKey($filters['rombel_id'])->firstOrFail();
            abort_unless($exam->assessment && TeacherAccess::canAssignRombelForAssessment($request->user(), $rombel, $exam->assessment), 403);
        }
        $results = $this->examResultService->getResults($exam, $filters);

        $this->auditService->log('REPORT_VIEW', 'Exam', $exam->id, null, ['type' => 'results']);

        // Return a deliberately small report DTO. Serializing ExamAttempt models
        // directly would expose device fingerprints, auth-session hashes, fencing
        // state, server references, and randomized question/option order.
        $data = collect($results->items())->map(function (\App\Models\ExamAttempt $attempt): array {
            $participant = $attempt->participant;
            $student = $participant?->user;
            $exam = $attempt->exam;
            $assessment = $exam?->assessment;
            $score = $attempt->score;
            $roster = $participant?->roster_snapshot ?? [];

            return [
                'id' => $attempt->id,
                'attempt_number' => $attempt->attempt_number,
                'status' => $attempt->status === 'NOT_ATTEMPTED' ? 'NOT_ATTEMPTED' : $attempt->status,
                'attendance_status' => $participant?->attendance_status ?? 'UNMARKED',
                // ExamResultReportService derives this DTO flag from eligible_until on the attempt.
                'is_makeup' => (bool) ($attempt->is_makeup ?? ($participant?->eligible_until !== null)),
                'room_name' => $participant?->room_name,
                'started_at' => $attempt->started_at?->toIso8601String(),
                'expires_at' => $attempt->expires_at?->toIso8601String(),
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'last_activity_at' => $attempt->last_activity_at?->toIso8601String(),
                'participant' => $participant ? [
                    'id' => $participant->id,
                    'user' => $student ? ['id' => $student->id, 'name' => $student->name] : null,
                    'roster_snapshot' => [
                        'rombel_id' => data_get($roster, 'rombel_id'),
                        'rombel_name' => data_get($roster, 'rombel_name'),
                    ],
                ] : null,
                'exam' => $exam ? [
                    'id' => $exam->id,
                    'title' => $exam->title,
                    'assessment' => $assessment ? [
                        'subject' => $assessment->subject ? ['name' => $assessment->subject->name] : null,
                        'academic_year' => $assessment->academicYear ? ['name' => $assessment->academicYear->name] : null,
                        'semester' => $assessment->semester ? ['term' => $assessment->semester->term] : null,
                    ] : null,
                ] : null,
                'score' => $attempt->status === 'NOT_ATTEMPTED' ? null : ($score ? [
                    'raw_score' => (float) $score->raw_score,
                    'max_score' => (float) $score->max_score,
                    'percentage' => (float) $score->percentage,
                    'grading_status' => $score->grading_status,
                    'finalized_at' => $score->finalized_at?->toIso8601String(),
                ] : null),
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'current_page' => $results->currentPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
                'last_page' => $results->lastPage(),
            ]
        ]);
    }

    /**
     * Get summary for a specific exam.
     */
    public function examSummary(Request $request, Exam $exam)
    {
        $this->authorize('viewExamResults', $exam);

        $summary = $this->examSummaryService->getSummary($exam);

        $this->auditService->log('REPORT_VIEW', 'Exam', $exam->id, null, ['type' => 'summary']);

        return response()->json([
            'success' => true,
            'data' => $summary
        ]);
    }

    /**
     * Get results for a specific student.
     */
    public function studentResults(Request $request, User $student)
    {
        $this->authorize('viewStudentResults', $student);

        $filters = $request->only(['subject_id', 'academic_year_id', 'semester_id', 'per_page']);
        $assignedRombelIds = null;

        if ($request->user()->hasExactRole('GURU')) {
            $filters = $request->validate([
                'subject_id' => ['required', 'uuid'],
                'academic_year_id' => ['required', 'uuid'],
                'semester_id' => ['required', 'uuid'],
                'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            ]);
            abort_unless(TeacherAccess::canViewStudentInAssessmentScope(
                $request->user(), $student, $filters['subject_id'], $filters['academic_year_id'], $filters['semester_id']
            ), 403, 'Laporan siswa hanya tersedia pada penugasan aktif Guru.');
            $filters['allowed_exam_ids'] = TeacherAccess::allowedExamIdsForStudentScope(
                $request->user(), $filters['subject_id'], $filters['academic_year_id'], $filters['semester_id']
            );
            $assignedRombelIds = TeacherAccess::assignedRombelIdsForScope(
                $request->user(), $filters['subject_id'], $filters['academic_year_id'], $filters['semester_id']
            );
        }

        if ($request->user()->id === $student->id && $request->user()->hasExactRole('SISWA')) {
            $filters['finalized_only'] = true;
            $filters['visible_only'] = true;
        }

        $results = $this->studentResultService->getStudentResults($student, $filters);

        // Student and teacher report consumers receive the same minimal DTO.
        // Never serialize ExamAttempt models (which include device/session/fencing data).
        $data = collect($results->items())->map(function (\App\Models\ExamAttempt $attempt): array {
            $exam = $attempt->exam;
            $assessment = $exam?->assessment;
            $score = $attempt->score;

            return [
                'id' => $attempt->id,
                'status' => $attempt->status,
                'attempt_number' => $attempt->attempt_number,
                'started_at' => $attempt->started_at?->toIso8601String(),
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'exam' => $exam ? [
                    'id' => $exam->id,
                    'title' => $exam->title,
                    'assessment' => $assessment ? [
                        'title' => $assessment->title,
                        'subject' => $assessment->subject ? ['name' => $assessment->subject->name] : null,
                        'academic_year' => $assessment->academicYear ? ['name' => $assessment->academicYear->name] : null,
                        'semester' => $assessment->semester ? ['name' => $assessment->semester->name] : null,
                    ] : null,
                ] : null,
                'score' => $score ? [
                    'raw_score' => (float) $score->raw_score,
                    'max_score' => (float) $score->max_score,
                    'percentage' => (float) $score->percentage,
                    'grading_status' => $score->grading_status,
                    'finalized_at' => $score->finalized_at?->toIso8601String(),
                ] : null,
            ];
        })->values()->all();

        $this->auditService->log('REPORT_VIEW', 'User', $student->id, null, ['type' => 'student_results']);

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'current_page' => $results->currentPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
                'last_page' => $results->lastPage(),
            ]
        ]);
    }

    /**
     * Export exam results to Excel.
     */
    public function exportExcel(Request $request, Exam $exam)
    {
        $this->authorize('viewExamResults', $exam);

        $filters = $request->only(['status', 'grading_status', 'rombel_id']);
        if ($request->user()->hasExactRole('GURU') && !empty($filters['rombel_id'])) {
            $rombel = Rombel::query()->whereKey($filters['rombel_id'])->firstOrFail();
            abort_unless($exam->assessment && TeacherAccess::canAssignRombelForAssessment($request->user(), $rombel, $exam->assessment), 403);
        }
        $results = $this->examResultService->getAllResultsForExport($exam, $filters);

        $this->auditService->log('REPORT_EXPORT_EXCEL', 'Exam', $exam->id, null, ['filters' => $filters]);

        $subjectName = $exam->assessment?->subject?->name;
        $className = $exam->classrooms?->pluck('name')->filter()->unique()->first() ?: 'Semua_Kelas';

        $filename = $this->readableReportFilename('Rekap_Nilai', [
            $subjectName ?: Str::limit((string) $exam->title, 24, ''),
            $className,
        ], 'xlsx');

        return Excel::download(new ExamResultsExport($exam, $results), $filename);
    }

    /**
     * Export exam results to PDF.
     */
    public function exportPdf(Request $request, Exam $exam)
    {
        $this->authorize('viewExamResults', $exam);

        $filters = $request->only(['status', 'grading_status', 'rombel_id']);
        if ($request->user()->hasExactRole('GURU') && !empty($filters['rombel_id'])) {
            $rombel = Rombel::query()->whereKey($filters['rombel_id'])->firstOrFail();
            abort_unless($exam->assessment && TeacherAccess::canAssignRombelForAssessment($request->user(), $rombel, $exam->assessment), 403);
        }
        $results = $this->examResultService->getAllResultsForExport($exam, $filters);
        $tenant = app(SchoolProfileResolver::class)->resolve();
        $logoDataUri = $this->headerService->getLocalLogoDataUri($tenant);

        $this->auditService->log('REPORT_EXPORT_PDF', 'Exam', $exam->id, null, ['filters' => $filters]);

        $pdf = Pdf::loadView('reports.pdf.exam-results', [
            'exam' => $exam,
            'results' => $results,
            'tenant' => $tenant,
            'logoDataUri' => $logoDataUri,
        ]);

        $subjectName = $exam->assessment?->subject?->name;
        $className = $exam->classrooms?->pluck('name')->filter()->unique()->first() ?: 'Semua_Kelas';

        return $pdf->download($this->readableReportFilename('Rekap_Nilai', [
            $subjectName ?: Str::limit((string) $exam->title, 24, ''),
            $className,
        ], 'pdf'));
    }

    /**
     * Export student results to PDF.
     */
    public function exportStudentPdf(Request $request, User $student)
    {
        $this->authorize('viewStudentResults', $student);

        $filters = ['per_page' => 100];
        $assignedRombelIds = null;
        if ($request->user()->hasExactRole('GURU')) {
            $filters = $request->validate([
                'subject_id' => ['required', 'uuid'],
                'academic_year_id' => ['required', 'uuid'],
                'semester_id' => ['required', 'uuid'],
            ]);
            abort_unless(TeacherAccess::canViewStudentInAssessmentScope(
                $request->user(), $student, $filters['subject_id'], $filters['academic_year_id'], $filters['semester_id']
            ), 403, 'Laporan siswa hanya tersedia pada penugasan aktif Guru.');
            $filters['allowed_exam_ids'] = TeacherAccess::allowedExamIdsForStudentScope(
                $request->user(), $filters['subject_id'], $filters['academic_year_id'], $filters['semester_id']
            );
            $assignedRombelIds = TeacherAccess::assignedRombelIdsForScope(
                $request->user(), $filters['subject_id'], $filters['academic_year_id'], $filters['semester_id']
            );
            $filters['per_page'] = 100;
        }
        if ($request->user()->id === $student->id && $request->user()->hasExactRole('SISWA')) {
            $filters['finalized_only'] = true;
            $filters['visible_only'] = true;
        }

        $results = $this->studentResultService->getStudentResults($student, $filters);
        $tenant = app(SchoolProfileResolver::class)->resolve();
        $logoDataUri = $this->headerService->getLocalLogoDataUri($tenant);

        $this->auditService->log('REPORT_EXPORT_PDF', 'User', $student->id, null, ['type' => 'student_results']);

        $studentForPdf = User::query()->whereKey($student->id)->where('tenant_id', $student->tenant_id)
            ->with(['studentProfile.rombels' => function ($query) use ($assignedRombelIds) {
                if (is_array($assignedRombelIds)) {
                    $query->whereIn('rombels.id', $assignedRombelIds);
                }
            }])
            ->firstOrFail();

        // Build per-attempt report details without changing the student-wide
        // export contract: a scoped export can still contain multiple exams.
        $detailedResults = [];
        foreach ($results->getCollection() as $attempt) {
            $exam = $attempt->exam;
            if (!$exam || (string) $exam->tenant_id !== (string) $attempt->tenant_id) {
                continue;
            }

            $detailedResults[$attempt->id] = [
                'curriculum' => app(ExamCurriculumAchievementService::class)->forExam($exam, $attempt),
                'questions' => [],
            ];

            $pointer = ExamAttemptScoreCurrent::query()
                ->where('tenant_id', $attempt->tenant_id)
                ->where('attempt_id', $attempt->id)
                ->first();

            if (!$pointer) {
                continue;
            }

            $questionScores = ExamQuestionScore::query()
                ->where('tenant_id', $attempt->tenant_id)
                ->where('exam_id', $exam->id)
                ->where('attempt_id', $attempt->id)
                ->where('scoring_version', $pointer->scoring_version)
                ->with('snapshot')
                ->get()
                ->sortBy(fn (ExamQuestionScore $score) => $score->snapshot?->sequence ?? PHP_INT_MAX)
                ->values();

            foreach ($questionScores as $questionScore) {
                $snapshot = $questionScore->snapshot;
                if (!$snapshot) {
                    continue;
                }

                $payload = is_array($questionScore->evaluated_answer_snapshot)
                    ? $questionScore->evaluated_answer_snapshot
                    : [];
                $type = strtoupper((string) $questionScore->question_type);
                $optionRows = collect($snapshot->snapshot_options ?? [])->values();
                $selectedIds = $type === 'COMPLEX_MULTIPLE_CHOICE' || $type === 'MULTIPLE_RESPONSE'
                    ? (array) ($payload['selected_option_ids'] ?? [])
                    : array_values(array_filter([$payload['selected_option_id'] ?? null]));
                $choiceTypes = ['MC', 'MULTIPLE_CHOICE', 'COMPLEX_MULTIPLE_CHOICE', 'TRUE_FALSE', 'TF', 'MULTIPLE_RESPONSE'];
                $answers = [];

                if (in_array($type, $choiceTypes, true)) {
                    foreach ($selectedIds as $selectedId) {
                        $index = $optionRows->search(fn ($option) =>
                            (string) data_get($option, 'id', data_get($option, 'option_id', data_get($option, 'uuid', ''))) === (string) $selectedId
                        );
                        if ($index === false) {
                            continue;
                        }

                        $option = $optionRows[$index];
                        $answers[] = chr(65 + $index).'. '.(string) data_get(
                            $option,
                            'text',
                            data_get($option, 'label', data_get($option, 'content', data_get($option, 'value', '')))
                        );
                    }
                } else {
                    $answerText = trim((string) ($payload['text'] ?? ''));
                    if ($answerText !== '') {
                        $answers[] = $answerText;
                    }
                }

                $stem = html_entity_decode(strip_tags((string) $snapshot->snapshot_stem), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $stem = trim((string) preg_replace('/\\s+/u', ' ', $stem));
                $status = in_array($type, ['ESSAY', 'SHORT_ANSWER'], true)
                    ? 'Uraian'
                    : ($questionScore->scoring_status === 'GRADED'
                        ? 'Dinilai Guru'
                        : ((float) $questionScore->max_score > 0
                            && (float) $questionScore->awarded_score >= (float) $questionScore->max_score ? 'Benar' : 'Salah'));

                $detailedResults[$attempt->id]['questions'][] = [
                    'number' => (int) $snapshot->sequence + 1,
                    'question' => Str::limit($stem, 220, '…'),
                    'answer' => $answers === [] ? 'Tidak dijawab' : implode('; ', $answers),
                    'status' => $status,
                    'awarded' => (float) $questionScore->awarded_score,
                    'maximum' => (float) $questionScore->max_score,
                ];
            }
        }

        $pdf = Pdf::loadView('reports.pdf.student-results', [
            'student' => $studentForPdf,
            'results' => $results,
            'detailedResults' => $detailedResults,
            'tenant' => $tenant,
            'logoDataUri' => $logoDataUri,
        ]);

        $subjectName = Subject::query()->whereKey($filters['subject_id'] ?? null)->value('name')
            ?? $results->getCollection()->first()?->exam?->assessment?->subject?->name;
        $className = $studentForPdf->studentProfile?->rombels?->pluck('name')->filter()->unique()->first() ?: 'Semua_Kelas';

        return $pdf->download($this->readableReportFilename('Hasil_Ujian', [
            $student->name,
            $subjectName ?: 'Semua_Mapel',
            $className,
        ], 'pdf'));
    }

    /**
     * Export exam summary to PDF.
     */
    public function exportSummaryPdf(Request $request, Exam $exam)
    {
        $this->authorize('viewExamResults', $exam);

        $summary = $this->examSummaryService->getSummary($exam);
        $tenant = app(SchoolProfileResolver::class)->resolve();
        $logoDataUri = $this->headerService->getLocalLogoDataUri($tenant);

        $this->auditService->log('REPORT_EXPORT_PDF', 'Exam', $exam->id, null, ['type' => 'summary']);

        $pdf = Pdf::loadView('reports.pdf.exam-summary', [
            'summary' => $summary,
            'tenant' => $tenant,
            'logoDataUri' => $logoDataUri,
        ]);

        $subjectName = $exam->assessment?->subject?->name;
        $className = $exam->classrooms?->pluck('name')->filter()->unique()->first() ?: 'Semua_Kelas';

        return $pdf->download($this->readableReportFilename('Ringkasan_Ujian', [
            $subjectName ?: Str::limit((string) $exam->title, 24, ''),
            $className,
        ], 'pdf'));
    }

    /**
     * Get report for a specific rombel in an exam.
     */
    public function rombelReport(Request $request, Exam $exam, Rombel $rombel)
    {
        $this->authorize('viewExamResults', $exam);
        if ($rombel->tenant_id !== $exam->tenant_id) {
            abort(404);
        }
        if ($request->user()->hasExactRole('GURU')) {
            abort_unless($exam->assessment && TeacherAccess::canAssignRombelForAssessment($request->user(), $rombel, $exam->assessment), 403);
        }

        $summary = $this->examSummaryService->getRombelSummary($exam, $rombel->id);
        $results = $this->examResultService->getResults($exam, ['rombel_id' => $rombel->id, 'per_page' => 100]);

        $this->auditService->log('REPORT_VIEW', 'Exam', $exam->id, null, ['type' => 'rombel_report', 'rombel_id' => $rombel->id]);

        // Keep this endpoint aligned with examResults(): never serialize the
        // ExamAttempt model, which contains device/session/fencing internals.
        $resultData = collect($results->items())->map(function (\App\Models\ExamAttempt $attempt): array {
            $participant = $attempt->participant;
            $student = $participant?->user;
            $score = $attempt->score;
            $roster = $participant?->roster_snapshot ?? [];

            return [
                'id' => $attempt->id,
                'attempt_number' => $attempt->attempt_number,
                'status' => $attempt->status,
                'started_at' => $attempt->started_at?->toIso8601String(),
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'participant' => $participant ? [
                    'id' => $participant->id,
                    'user' => $student ? ['id' => $student->id, 'name' => $student->name] : null,
                    'roster_snapshot' => [
                        'rombel_id' => data_get($roster, 'rombel_id'),
                        'rombel_name' => data_get($roster, 'rombel_name'),
                    ],
                ] : null,
                'score' => $score ? [
                    'raw_score' => (float) $score->raw_score,
                    'max_score' => (float) $score->max_score,
                    'percentage' => (float) $score->percentage,
                    'grading_status' => $score->grading_status,
                    'finalized_at' => $score->finalized_at?->toIso8601String(),
                ] : null,
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => $summary,
                'results' => $resultData,
                'meta' => [
                    'current_page' => $results->currentPage(),
                    'per_page' => $results->perPage(),
                    'total' => $results->total(),
                    'last_page' => $results->lastPage(),
                ],
            ]
        ]);
    }

    /**
     * Get report for a specific subject across exams.
     */
    public function subjectReport(Request $request, Subject $subject)
    {
        $this->authorize('viewSubjectResults', $subject);

        $filters = $request->validate([
            'academic_year_id' => ['sometimes', 'required', 'uuid'],
            'semester_id' => ['sometimes', 'required', 'uuid'],
        ]);

        if ($request->user()->hasExactRole('GURU')) {
            $filters = $request->validate([
                'academic_year_id' => ['required', 'uuid'],
                'semester_id' => ['required', 'uuid'],
            ]);

            abort_unless(
                TeacherAccess::canCreateAssessment(
                    $request->user(),
                    $subject->id,
                    $filters['academic_year_id'],
                    $filters['semester_id']
                ),
                403,
                'Laporan hanya tersedia untuk penugasan mapel, tahun ajaran, dan semester aktif.'
            );
        }

        $summary = $this->examSummaryService->getSubjectSummary($subject->id, $filters);

        $this->auditService->log('REPORT_VIEW', 'Subject', $subject->id, null, ['type' => 'subject_report']);

        return response()->json([
            'success' => true,
            'data' => [
                'subject_name' => $subject->name,
                'exams' => $summary
            ]
        ]);
    }

    /**
     * Get basic question result report for an exam.
     */
    public function questionReport(Request $request, Exam $exam)
    {
        $this->authorize('viewExamResults', $exam);

        $report = $this->questionReportService->getQuestionReport($exam);

        $this->auditService->log('REPORT_VIEW', 'Exam', $exam->id, null, ['type' => 'question_report']);

        return response()->json([
            'success' => true,
            'data' => $report
        ]);
    }
    /** Build a compact, Windows-safe export filename without record identifiers. */
    private function readableReportFilename(string $prefix, array $parts, string $extension): string
    {
        $limits = $prefix === 'Hasil_Ujian' ? [20, 24, 18] : [24, 18];
        $segments = collect($parts)
            ->values()
            ->map(fn ($part, $index) => Str::slug(Str::limit(trim((string) $part) ?: 'tidak_diketahui', $limits[$index] ?? 18, ''), '_'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $filename = $prefix.'_'.implode('_', $segments).'.'.$extension;
        $trimOrder = $prefix === 'Hasil_Ujian' ? [1, 2, 0] : [0, 1];
        while (strlen($filename) > 65) {
            foreach ($trimOrder as $index) {
                if (isset($segments[$index]) && strlen($segments[$index]) > 1) {
                    $segments[$index] = substr($segments[$index], 0, -1);
                    break;
                }
            }
            $filename = $prefix.'_'.implode('_', $segments).'.'.$extension;
        }

        return $filename;
    }

}
