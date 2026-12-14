<?php

namespace App\Livewire\Shared;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class PublicUserProfilePage extends Component
{
    public array $profileData = [];

    public function mount(User $user): void
    {
        $viewer = auth()->user();

        abort_unless(
            $viewer instanceof User
            && $viewer->is_active === true
            && ($viewer->hasExactRole('GURU') || $viewer->hasExactRole('SISWA')),
            404
        );

        abort_unless(
            $user->is_active === true
            && ($user->hasExactRole('GURU') || $user->hasExactRole('SISWA')),
            404
        );

        $targetRole = $user->hasExactRole('GURU') ? 'GURU' : 'SISWA';
        $subjects = [];
        $rombels = [];

        if ($targetRole === 'GURU') {
            $teacherProfile = $user->teacherProfile()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->first();

            if ($teacherProfile) {
                $subjects = $teacherProfile->subjectAssignments()
                    ->withoutGlobalScopes()
                    ->activeForDate()
                    ->whereHas('semester', fn ($query) => $query
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->where('is_active', true))
                    ->whereHas('academicYear', fn ($query) => $query
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->where('is_active', true))
                    ->whereHas('subject', fn ($query) => $query
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at'))
                    ->with(['subject' => fn ($query) => $query
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->select(['id', 'name'])])
                    ->get()
                    ->map(fn ($assignment) => $assignment->subject?->name)
                    ->filter(fn ($name) => is_string($name) && trim($name) !== '')
                    ->map(fn ($name) => trim($name))
                    ->unique()
                    ->values()
                    ->all();
            }
        } else {
            $studentProfile = $user->studentProfile()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->first();

            if ($studentProfile) {
                $rombels = $studentProfile->rombels()
                    ->withoutGlobalScopes()
                    ->whereNull('rombels.deleted_at')
                    ->where('rombels.status', 'ACTIVE')
                    ->whereHas('academicYear', fn ($query) => $query
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->where('is_active', true))
                    ->orderBy('rombels.name')
                    ->pluck('rombels.name')
                    ->filter(fn ($name) => is_string($name) && trim($name) !== '')
                    ->map(fn ($name) => trim($name))
                    ->unique()
                    ->values()
                    ->all();
            }
        }

        $this->profileData = [
            'id' => $user->id,
            'name' => $user->name,
            'role_label' => $targetRole === 'GURU' ? 'Guru' : 'Siswa',
            'avatar_url' => $user->avatar_url,
            'bio_status' => $user->bio_status,
            'subjects' => $subjects,
            'rombels' => $rombels,
            'is_self' => (string) $viewer->id === (string) $user->id,
        ];
    }

    public function render(): View
    {
        $viewer = auth()->user();
        $layout = $viewer instanceof User && $viewer->hasExactRole('GURU')
            ? 'layouts.teacher'
            : 'layouts.student';

        return view('livewire.shared.public-user-profile')
            ->layout($layout);
    }
}
