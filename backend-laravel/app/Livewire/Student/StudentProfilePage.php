<?php

namespace App\Livewire\Student;

use App\Contexts\TenantContext;
use App\Models\StudentProfile;
use App\Services\SchoolProfileResolver;
use App\Models\User;
use App\Services\AccountPasswordService;
use App\Services\UserAvatarService;
use Livewire\Component;
use Livewire\WithFileUploads;

class StudentProfilePage extends Component
{
    use WithFileUploads;

    public string $currentPassword = '';
    public string $newPassword = '';
    public string $newPassword_confirmation = '';

    public $photo = null;

    public string $bioStatus = '';

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->tenant_id && $user->hasExactRole('SISWA'), 403, 'Halaman ini hanya untuk akun Siswa.');

        $tenantId = (string) $user->tenant_id;
        $context = app(TenantContext::class);
        $contextTenantId = $context->getTenantId();
        abort_if($contextTenantId && (string) $contextTenantId !== $tenantId, 403, 'Konteks madrasah tidak sesuai dengan akun.');
        $context->setTenantId($tenantId);
        TenantContext::getInstance()?->setTenantId($tenantId);

        abort_unless(
            User::query()->whereKey($user->id)->where('tenant_id', $tenantId)->whereNull('deleted_at')->exists(),
            403,
            'Akun Siswa tidak aktif pada madrasah ini.'
        );

        $profiles = StudentProfile::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->limit(2)
            ->get();

        abort_unless($profiles->count() === 1, 403, 'Profil Siswa tidak ditemukan atau tidak unik. Hubungi Admin Madrasah.');
    }

    public function mount(): void
    {
        $this->bioStatus = (string) (auth()->user()->bio_status ?? '');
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
            session()->flash('status', 'Foto profil berhasil diperbarui.');
        } catch (\Throwable $exception) {
            report($exception);
            $this->addError('photo', 'Foto profil gagal diproses. Pilih gambar JPEG, PNG, atau WebP yang valid.');
        }
    }

    public function removeAvatar(UserAvatarService $avatarService): void
    {
        try {
            $avatarService->deleteAvatar(auth()->user());
            auth()->user()->refresh();
            $this->dispatch('user-avatar-updated', url: auth()->user()->avatar_url);
            $this->reset('photo');
            session()->flash('status', 'Foto profil berhasil dihapus.');
        } catch (\Throwable $exception) {
            report($exception);
            session()->flash('status', 'Foto profil gagal dihapus. Silakan coba kembali.');
        }
    }

    public function saveBioStatus(): void
    {
        $validated = $this->validate([
            'bioStatus' => ['nullable', 'string', 'max:160'],
        ]);

        $bioStatus = strip_tags((string) ($validated['bioStatus'] ?? ''));
        $bioStatus = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $bioStatus) ?? '';
        $bioStatus = trim(preg_replace('/\s+/u', ' ', $bioStatus) ?? $bioStatus);

        $user = auth()->user();
        $user->bio_status = $bioStatus === '' ? null : mb_substr($bioStatus, 0, 160);
        $user->save();

        $this->bioStatus = (string) ($user->bio_status ?? '');
        session()->flash('status', 'Status profil berhasil disimpan.');
    }

    public function changePassword(): void
    {
        $validated = $this->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'min:8', 'confirmed', 'different:currentPassword'],
        ], [
            'currentPassword.required' => 'Password lama wajib diisi.',
            'newPassword.required' => 'Password baru wajib diisi.',
            'newPassword.min' => 'Password baru minimal 8 karakter.',
            'newPassword.confirmed' => 'Konfirmasi password baru tidak sama.',
            'newPassword.different' => 'Password baru harus berbeda dari password lama.',
        ]);

        app(AccountPasswordService::class)->change(
            auth()->user(),
            $validated['currentPassword'],
            $validated['newPassword'],
            'SISWA'
        );

        $this->reset('currentPassword', 'newPassword', 'newPassword_confirmation');
        session()->flash('status', 'Password akun Siswa berhasil diperbarui.');
    }

    public function render()
    {
        $user = auth()->user();
        $profile = StudentProfile::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->firstOrFail();

        $rombels = $profile->rombels()
            ->where('rombels.tenant_id', $user->tenant_id)
            ->orderBy('rombels.name')
            ->get(['rombels.id', 'rombels.name']);

        $schoolProfile = app(SchoolProfileResolver::class)->resolve();

        return view('livewire.student.profile', [
            'user' => $user,
            'profile' => $profile,
            'rombels' => $rombels,
            'schoolProfile' => $schoolProfile,
        ])->layout('layouts.student', ['schoolProfile' => $schoolProfile]);
    }
}
