<?php

namespace App\Livewire\Teacher;

use App\Models\Exam;
use App\Models\ExamQuestionSnapshot;
use Livewire\Component;

class ExamPreview extends Component
{
    public Exam $exam;

    public function mount(Exam $exam): void
    {
        $user = auth()->user();

        abort_unless($user !== null, 403);
        abort_unless((string) $exam->tenant_id === (string) $user->tenant_id, 404);

        $this->authorize('preview', $exam);
        $this->exam = $exam;
    }

    public function render()
    {
        $snapshots = ExamQuestionSnapshot::query()
            ->where('tenant_id', $this->exam->tenant_id)
            ->where('exam_id', $this->exam->id)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        return view('livewire.teacher.exam-preview', [
            'snapshots' => $snapshots,
        ])->layout('layouts.teacher');
    }
}
