<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamQuestionSnapshot;
use App\Support\RichQuestionContent;
use Illuminate\Contracts\View\View;

final class ExamPreviewController extends Controller
{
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
