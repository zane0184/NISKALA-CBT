<?php

namespace App\Livewire\Admin;

use App\Models\StudentProfile;
use App\Services\StudentLifecycleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class StudentLifecycleManager extends Component
{
    use WithPagination;

    public string $tab = 'move';
    public string $search = '';
    public string $sourceRombelId = '';
    public string $targetRombelId = '';
    public string $statusFilter = 'ACTIVE';
    public string $targetStatus = 'GRADUATED';
    public string $reason = '';
    public array $selectedStudentProfileIds = [];

    public function mount(): void
    {
        $this->authorizeAcademicManagement();
    }

    private function authorizeAcademicManagement(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->hasExactRole('ADMIN_MADRASAH') && $user->hasPermission('academic.manage'),
            403,
            'Akses ditolak. Diperlukan Admin Madrasah dengan permission academic.manage.'
        );
    }

    public function setTab(string $tab): void
    {
        $this->authorizeAcademicManagement();
        abort_unless(in_array($tab, ['move', 'promote', 'lifecycle'], true), 404);
        $this->tab = $tab;
        $this->reset(['selectedStudentProfileIds', 'sourceRombelId', 'targetRombelId', 'reason']);
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
        $this->selectedStudentProfileIds = [];
    }

    public function updatedSourceRombelId(): void
    {
        $this->selectedStudentProfileIds = [];
        $this->targetRombelId = '';
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->selectedStudentProfileIds = [];
        $this->resetPage();
    }

    public function selectAllVisible(): void
    {
        $this->authorizeAcademicManagement();
        $this->selectedStudentProfileIds = $this->studentsQuery()
            ->limit(500)
            ->pluck('student_profiles.id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    public function clearSelection(): void
    {
        $this->selectedStudentProfileIds = [];
    }

    public function moveSelected(): void
    {
        $this->authorizeAcademicManagement();
        $this->validate([
            'sourceRombelId' => ['required', 'uuid'],
            'targetRombelId' => ['required', 'uuid', 'different:sourceRombelId'],
            'selectedStudentProfileIds' => ['required', 'array', 'min:1', 'max:500'],
            'selectedStudentProfileIds.*' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $this->assertSelectionInScope(true);
        $count = app(StudentLifecycleService::class)->moveStudentsToRombel(
            $this->selectedStudentProfileIds,
            $this->targetRombelId,
            $this->reason ?: null,
            auth()->user()
        );
        $this->completed("{$count} siswa berhasil dipindahkan ke rombel tujuan.");
    }

    public function promoteSelected(): void
    {
        $this->authorizeAcademicManagement();
        $this->validate([
            'sourceRombelId' => ['required', 'uuid'],
            'targetRombelId' => ['required', 'uuid'],
            'selectedStudentProfileIds' => ['required', 'array', 'min:1', 'max:500'],
            'selectedStudentProfileIds.*' => ['required', 'uuid'],
        ]);
        $this->assertSelectionInScope(true);
        $count = app(StudentLifecycleService::class)->promoteStudents(
            $this->selectedStudentProfileIds,
            $this->targetRombelId,
            auth()->user()
        );
        $this->completed("{$count} siswa berhasil diproses naik kelas.");
    }

    public function updateLifecycleStatus(): void
    {
        $this->authorizeAcademicManagement();
        $this->validate([
            'selectedStudentProfileIds' => ['required', 'array', 'min:1', 'max:500'],
            'selectedStudentProfileIds.*' => ['required', 'uuid'],
            'targetStatus' => ['required', 'in:ACTIVE,GRADUATED,TRANSFERRED,INACTIVE'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $this->assertSelectionInScope(false);
        $count = app(StudentLifecycleService::class)->updateStudentLifecycleStatus(
            $this->selectedStudentProfileIds,
            $this->targetStatus,
            $this->reason ?: null,
            auth()->user()
        );
        $labels = [
            'ACTIVE' => 'aktif',
            'GRADUATED' => 'lulus',
            'TRANSFERRED' => 'mutasi',
            'INACTIVE' => 'nonaktif',
        ];
        $this->completed("Status {$count} siswa berhasil diperbarui menjadi {$labels[$this->targetStatus]}.");
    }

    private function assertSelectionInScope(bool $mustBeActive): void
    {
        $ids = array_values(array_unique($this->selectedStudentProfileIds));
        $query = StudentProfile::query()
            ->whereIn('student_profiles.id', $ids)
            ->whereHas('user.roles', fn ($roles) => $roles->where('name', 'SISWA'))
            ->whereDoesntHave('user.roles', fn ($roles) => $roles->where('name', '!=', 'SISWA'));

        if ($mustBeActive) {
            $query->where('student_profiles.status', StudentProfile::STATUS_ACTIVE);
        }
        if ($this->sourceRombelId !== '') {
            $query->whereHas('rombels', function ($rombels): void {
                $rombels->where('rombels.id', $this->sourceRombelId)
                    ->where('rombel_student.membership_status', 'ACTIVE');
            });
        }

        if ($query->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'selectedStudentProfileIds' => 'Pilihan siswa tidak sesuai dengan rombel atau filter aktif. Muat ulang daftar lalu pilih kembali.',
            ]);
        }
    }

    private function studentsQuery()
    {
        $query = StudentProfile::query()
            ->with(['user', 'rombels.academicYear'])
            ->whereHas('user.roles', fn ($roles) => $roles->where('name', 'SISWA'))
            ->whereDoesntHave('user.roles', fn ($roles) => $roles->where('name', '!=', 'SISWA'));

        if ($this->tab === 'lifecycle') {
            $query->where('student_profiles.status', $this->statusFilter);
        } else {
            $query->where('student_profiles.status', StudentProfile::STATUS_ACTIVE);
        }

        if ($this->sourceRombelId !== '') {
            $query->whereHas('rombels', function ($rombels): void {
                $rombels->where('rombels.id', $this->sourceRombelId)
                    ->where('rombel_student.membership_status', 'ACTIVE');
            });
        }

        if ($this->search !== '') {
            $term = '%' . addcslashes($this->search, '%_\\') . '%';
            $query->where(function ($students) use ($term): void {
                $students->where('student_profiles.full_name', 'like', $term)
                    ->orWhere('student_profiles.nisn', 'like', $term)
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $term));
            });
        }

        return $query->orderBy('student_profiles.full_name');
    }

    public function render()
    {
        $this->authorizeAcademicManagement();
        $rombels = DB::table('rombels as r')
            ->leftJoin('academic_years as ay', 'ay.id', '=', 'r.academic_year_id')
            ->where('r.status', 'ACTIVE')
            ->whereNull('r.deleted_at')
            ->orderBy('ay.name')
            ->orderBy('r.name')
            ->get(['r.id', 'r.name', 'r.academic_year_id', 'ay.name as academic_year_name']);

        return view('livewire.admin.student-lifecycle-manager', [
            'students' => $this->studentsQuery()->paginate(25),
            'rombels' => $rombels,
        ])->layout('layouts.app');
    }

    private function completed(string $message): void
    {
        $this->reset(['selectedStudentProfileIds', 'reason']);
        $this->dispatch('notify', ['type' => 'success', 'message' => $message]);
    }
}
