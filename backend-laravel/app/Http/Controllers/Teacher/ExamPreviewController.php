<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamQuestionSnapshot;
use App\Support\RichQuestionContent;
use App\Services\TeacherExamDocxExporter;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Contracts\View\View;

final class ExamPreviewController extends Controller
{
    public function export(Exam $exam, TeacherExamDocxExporter $exporter): Response
    {
        $user = request()->user();
        abort_unless($user && (string) $user->tenant_id === (string) $exam->tenant_id, 404);
        $this->authorize('preview', $exam);
        $exam->loadMissing([
            'assessment.subject',
            'assessment.academicYear',
            'assessment.semester',
            'assessment.teacherSubjectAssignment.rombel',
            'snapshots' => fn ($query) => $query->orderBy('sequence')->orderBy('id'),
        ]);
        $binary = $exporter->export($exam);
        $slug = Str::slug((string) $exam->title) ?: 'ujian';
        $filename = 'Arsip-Soal-'.substr($slug, 0, 40).'.docx';

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($binary),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function __invoke(Exam $exam, RichQuestionContent $richContent): View
    {
        $user = request()->user();

        abort_unless($user && (string) $user->tenant_id === (string) $exam->tenant_id, 404);
        $this->authorize('preview', $exam);

        $snapshots = ExamQuestionSnapshot::query()
            ->where('tenant_id', $exam->tenant_id)
            ->where('exam_id', $exam->id)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        return view('teacher.exams.preview', [
            'exam' => $exam,
            'snapshots' => $snapshots,
            'richContent' => $richContent,
        ]);
    }
}
