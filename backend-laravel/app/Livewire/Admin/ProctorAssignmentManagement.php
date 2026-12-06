<?php
namespace App\Livewire\Admin;

use App\Models\Exam;
use App\Models\ExamProctorAssignment;
use App\Models\User;
use App\Services\ExamProctorAssignmentService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Component;

class ProctorAssignmentManagement extends Component
{
    public string $selectedExamId = '';
    public string $selectedProctorId = '';
    public string $startsAt = '';
    public string $expiresAt = '';
    public string $reason = '';
    public string $revokeReason = '';

    public function mount(): void
    {
        $this->assertCanManage();
        $this->startsAt = now()->addMinute()->startOfMinute()->format('Y-m-d\\TH:i');
    }

    public function updatedSelectedExamId(string $examId): void
    {
        $exam = Exam::query()->where('tenant_id', auth()->user()->tenant_id)->whereKey($examId)->first();
        if ($exam?->start_at) {
            $examStart = $exam->start_at->copy()->startOfMinute();
            $this->startsAt = ($examStart->isFuture() ? $examStart : now()->addMinute()->startOfMinute())->format('Y-m-d\\TH:i');
        }
        if ($exam?->end_at) {
            $this->expiresAt = $exam->end_at->format('Y-m-d\\TH:i');
        }
    }

    public function assign(ExamProctorAssignmentService $service): void
    {
        $this->assertCanManage();
        $data = $this->validate([
            'selectedExamId' => ['required', 'uuid', Rule::exists('exams', 'id')->where('tenant_id', auth()->user()->tenant_id)],
            'selectedProctorId' => ['required', 'uuid', Rule::exists('users', 'id')->where('tenant_id', auth()->user()->tenant_id)->where('is_active', true)->whereNull('deleted_at')],
            'startsAt' => ['required', 'date'],
            'expiresAt' => ['required', 'date', 'after:startsAt'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $tenantId = auth()->user()->tenant_id;
        $exam = Exam::query()->where('tenant_id', $tenantId)->findOrFail($data['selectedExamId']);
        $proctor = User::query()->where('tenant_id', $tenantId)->whereNull('deleted_at')
            ->whereHas('roles', fn ($query) => $query->where('name', 'GURU'))
            ->has('roles', '=', 1)
            ->whereHas('teacherProfile')
            ->findOrFail($data['selectedProctorId']);

        $service->assign(auth()->user(), $exam, $proctor->id, Carbon::parse($data['startsAt']), Carbon::parse($data['expiresAt']), $data['reason']);
        $this->reset('reason');
        session()->flash('proctorAssignmentMessage', 'Penugasan Guru Pengawas berhasil disimpan dan dicatat.');
    }

    public function revoke(string $assignmentId, ExamProctorAssignmentService $service): void
    {
        $this->assertCanManage();
        $data = $this->validate(['revokeReason' => ['required', 'string', 'min:10', 'max:1000']]);
        $tenantId = auth()->user()->tenant_id;
        $assignment = ExamProctorAssignment::query()->where('tenant_id', $tenantId)->findOrFail($assignmentId);
        $exam = Exam::query()->where('tenant_id', $tenantId)->findOrFail($assignment->exam_id);
        $service->revoke(auth()->user(), $exam, $assignment, $data['revokeReason']);
        $this->reset('revokeReason');
        session()->flash('proctorAssignmentMessage', 'Penugasan Proktor berhasil dicabut dan dicatat.');
    }

    private function assertCanManage(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->tenant_id && $user->roles()->count() === 1 && $user->roles()->where('name', 'ADMIN_MADRASAH')->exists() && $user->hasPermission('exam.proctor.assign'),
            403, 'Hanya Admin Madrasah berizin yang dapat mengelola penugasan Proktor.');
    }

    public function render()
    {
        $this->assertCanManage();
        $tenantId = auth()->user()->tenant_id;

        $exams = Exam::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'PUBLISHED')
            ->whereNotNull('locked_at')
            ->whereNotNull('end_at')
            ->where('end_at', '>', now())
            ->orderBy('start_at')
            ->get(['id', 'title', 'start_at', 'end_at']);

        $proctors = User::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereHas('roles', fn ($query) => $query->where('name', 'GURU'))
            ->has('roles', '=', 1)
            ->whereHas('teacherProfile')
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
        $assignments = ExamProctorAssignment::query()
            ->where('tenant_id', $tenantId)
            ->with(['exam:id,title,status,start_at,end_at', 'proctor:id,name,email', 'assigner:id,name', 'revoker:id,name'])
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get();

        $assignmentCreationBlocked = false;
        $assignmentBlockReason = '';

        return view('livewire.admin.proctor-assignment-management', compact(
            'exams',
            'proctors',
            'assignments',
            'assignmentCreationBlocked',
            'assignmentBlockReason'
        ))->layout('layouts.app');
    }
}
