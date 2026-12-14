<?php

namespace App\Livewire\Teacher;

use App\Models\TeacherProfile;
use App\Services\SchoolProfileResolver;
use App\Services\AuditService;
use App\Services\UserAvatarService;
use App\Support\Security\TeacherPortalAccess;
use Illuminate\Support\Facades\DB;
use Livewire\WithFileUploads;

class TeacherProfilePage extends TeacherPortalComponent
{
    use WithFileUploads;

    public string $phone = '';

    public $photo = null;

    public string $bioStatus = '';

    public function mount(): void
    {
        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);

        $this->phone = (string) ($profile->phone ?? '');
        $this->bioStatus = (string) ($user->bio_status ?? '');
    }

    public function updateAvatar(UserAvatarService $avatarService): void
    {
        $this->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        try {
            $avatarService->storeAvatar(auth()->user(), $this->photo);
            auth()->user()->refresh();
            $this->dispatch('user-avatar-updated', url: auth()->user()->avatar_url);
            $this->reset('photo');
            session()->flash('message', 'Foto profil berhasil diperbarui.');
        } catch (\Throwable $exception) {
            report($exception);
            $this->addError('photo', 'Foto profil gagal diproses. Silakan pilih gambar JPEG, PNG, atau WebP yang valid.');
        }
    }

    public function removeAvatar(UserAvatarService $avatarService): void
    {
        try {
            $avatarService->deleteAvatar(auth()->user());
            auth()->user()->refresh();
            $this->dispatch('user-avatar-updated', url: auth()->user()->avatar_url);
            $this->reset('photo');
            session()->flash('message', 'Foto profil berhasil dihapus.');
        } catch (\Throwable $exception) {
            report($exception);
            session()->flash('message', 'Foto profil gagal dihapus. Silakan coba kembali.');
        }
    }

    public function saveBioStatus(): void
    {
        $validated = $this->validate([
            'bioStatus' => ['nullable', 'string', 'max:160'],
        ]);

        $bioStatus = (string) ($validated['bioStatus'] ?? '');
        $bioStatus = strip_tags($bioStatus);
        $bioStatus = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $bioStatus) ?? '';
        $bioStatus = trim(preg_replace('/\s+/u', ' ', $bioStatus) ?? $bioStatus);

        $user = auth()->user();
        $user->bio_status = $bioStatus === '' ? null : mb_substr($bioStatus, 0, 160);
        $user->save();

        $this->bioStatus = (string) ($user->bio_status ?? '');
        session()->flash('message', 'Status profil berhasil disimpan.');
    }

    public function savePhone(): void
    {
        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);

        $validated = $this->validate([
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        $phone = trim((string) ($validated['phone'] ?? ''));
        $phone = $phone === '' ? null : $phone;

        DB::transaction(function () use ($user, $profile, $phone): void {
            $lockedProfile = TeacherProfile::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('user_id', $user->id)
                ->whereKey($profile->id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldPhone = $lockedProfile->phone;
            if ($oldPhone === $phone) {
                return;
            }

            $lockedProfile->forceFill(['phone' => $phone])->save();

            app(AuditService::class)->log(
                'TEACHER_PROFILE_PHONE_UPDATED',
                'TeacherProfile',
                $lockedProfile->id,
                ['phone' => $oldPhone],
                ['phone' => $phone]
            );
        }, 3);

        $this->phone = $phone ?? '';
        session()->flash('message', 'Nomor kontak berhasil diperbarui.');
    }

    public function render()
    {
        $user = auth()->user();
        $profile = app(TeacherPortalAccess::class)->profile($user);
        $schoolProfile = app(SchoolProfileResolver::class)->resolve();

        return view('livewire.teacher.portal-profile', [
            'user' => $user,
            'profile' => $profile,
            'schoolProfile' => $schoolProfile,
        ])->layout('layouts.teacher');
    }
}
