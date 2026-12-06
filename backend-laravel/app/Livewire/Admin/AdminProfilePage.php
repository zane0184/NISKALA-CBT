<?php

namespace App\Livewire\Admin;

use App\Services\SchoolProfileResolver;
use App\Services\AccountPasswordService;
use Livewire\Component;

class AdminProfilePage extends Component
{
    public string $currentPassword = '';
    public string $newPassword = '';
    public string $newPassword_confirmation = '';

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->tenant_id && $user->hasExactRole('ADMIN_MADRASAH'),
            403,
            'Halaman ini hanya untuk Admin Madrasah.'
        );
    }

    public function changePassword(): void
    {
        $validated = $this->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'min:8', 'confirmed', 'different:currentPassword'],
        ], [
            'currentPassword.required' => 'Password saat ini wajib diisi.',
            'newPassword.required' => 'Password baru wajib diisi.',
            'newPassword.min' => 'Password baru minimal 8 karakter.',
            'newPassword.confirmed' => 'Konfirmasi password baru tidak sama.',
            'newPassword.different' => 'Password baru harus berbeda dari password saat ini.',
        ]);

        app(AccountPasswordService::class)->change(
            auth()->user(),
            $validated['currentPassword'],
            $validated['newPassword'],
            'ADMIN_MADRASAH'
        );

        $this->reset('currentPassword', 'newPassword', 'newPassword_confirmation');
        session()->flash('status', 'Password Admin Madrasah berhasil diperbarui.');
    }

    public function render()
    {
        $user = auth()->user();
        $schoolProfile = app(SchoolProfileResolver::class)->resolve();

        return view('livewire.admin.profile', [
            'user' => $user,
            'schoolProfile' => $schoolProfile,
        ])->layout('layouts.app');
    }
}
