<?php

namespace App\Livewire\Admin;

use App\Models\SchoolProfile;
use App\Services\AuditService;
use App\Services\LocalInstallationLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;
use RuntimeException;

class TenantProfileManagement extends Component
{
    public string $name = '';
    public string $shortName = '';
    public string $nsm = '';
    public string $npsn = '';
    public string $level = '';
    public string $ownershipStatus = '';
    public string $address = '';
    public string $village = '';
    public string $district = '';
    public string $city = '';
    public string $province = '';
    public string $postalCode = '';
    public string $phone = '';
    public string $email = '';
    public string $website = '';
    public string $principalName = '';
    public string $principalNip = '';
    public string $additionalInfo = '';
    public string $timezone = SchoolProfile::TIMEZONE_WIB;
    public bool $showLetterhead = true;
    public string $letterheadInstitution = '';
    public string $letterheadUnit = '';
    public string $letterheadFoundation = '';
    public string $letterheadSubtitle = '';
    public string $letterheadExtra = '';
    public string $letterheadTitleColor = '#15803d';
    public bool $letterheadColorRule = true;

    public function mount(): void
    {
        $this->authorizeProfileManagement();
        $profile = $this->currentLocalProfile();

        $this->name = $profile->name;
        $this->shortName = $profile->short_name ?? '';
        $this->nsm = $profile->nsm ?? '';
        $this->npsn = $profile->npsn ?? '';
        $this->level = $profile->level ?? '';
        $this->ownershipStatus = $profile->ownership_status ?? '';
        $this->address = $profile->address ?? '';
        $this->village = $profile->village ?? '';
        $this->district = $profile->district ?? '';
        $this->city = $profile->city ?? '';
        $this->province = $profile->province ?? '';
        $this->postalCode = $profile->postal_code ?? '';
        $this->phone = $profile->phone ?? '';
        $this->email = $profile->email ?? '';
        $this->website = $profile->website ?? '';
        $this->principalName = $profile->principal_name ?? '';
        $this->principalNip = $profile->principal_nip ?? '';
        $this->additionalInfo = $profile->additional_info ?? '';
        $this->timezone = $profile->timezone ?: SchoolProfile::TIMEZONE_WIB;
        $letterhead = $profile->letterhead_settings;
        $this->showLetterhead = (bool) ($letterhead['show_letterhead'] ?? true);
        $this->letterheadInstitution = (string) ($letterhead['institution'] ?? '');
        $this->letterheadUnit = (string) ($letterhead['unit'] ?? '');
        $this->letterheadFoundation = (string) ($letterhead['foundation'] ?? '');
        $this->letterheadSubtitle = (string) ($letterhead['subtitle'] ?? '');
        $this->letterheadExtra = (string) ($letterhead['extra'] ?? '');
        $this->letterheadTitleColor = (string) ($letterhead['title_color'] ?? '#15803d');
        $this->letterheadColorRule = (bool) ($letterhead['color_rule'] ?? true);
    }

    public function save(): void
    {
        $this->authorizeProfileManagement();

        // Validate the Livewire payload before opening the write transaction. This keeps
        // validation failures field-scoped and prevents a rejected payload from acquiring
        // the installation/profile locks.
        $profileForRules = $this->currentLocalProfile();
        $data = $this->validate([
            'name' => 'required|string|max:255',
            'shortName' => 'nullable|string|max:120',
            'nsm' => ['nullable', 'digits:12', Rule::unique('school_profiles', 'nsm')->ignore($profileForRules->id)],
            'npsn' => ['nullable', 'digits:8', Rule::unique('school_profiles', 'npsn')->ignore($profileForRules->id)],
            'level' => ['required', Rule::in(['MI', 'MTs', 'MA', 'RA'])],
            'ownershipStatus' => ['required', Rule::in(['NEGERI', 'SWASTA'])],
            'address' => 'required|string|max:2000',
            'village' => 'nullable|string|max:120',
            'district' => 'nullable|string|max:120',
            'city' => 'nullable|string|max:120',
            'province' => 'nullable|string|max:120',
            'postalCode' => 'nullable|digits:5',
            'phone' => 'nullable|string|max:25',
            'email' => 'nullable|email:rfc|max:255',
            'website' => 'nullable|url|max:255',
            'principalName' => 'nullable|string|max:180',
            'principalNip' => 'nullable|string|max:30',
            'additionalInfo' => 'nullable|string|max:5000',
            'timezone' => ['required', 'string', Rule::in(SchoolProfile::ALLOWED_TIMEZONES)],
            'showLetterhead' => ['required', 'boolean'],
            'letterheadInstitution' => ['nullable', 'string', 'max:255'],
            'letterheadUnit' => ['nullable', 'string', 'max:255'],
            'letterheadFoundation' => ['nullable', 'string', 'max:255'],
            'letterheadSubtitle' => ['nullable', 'string', 'max:255'],
            'letterheadExtra' => ['nullable', 'string', 'max:1000'],
            'letterheadTitleColor' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'letterheadColorRule' => ['required', 'boolean'],
        ], [
            'nsm.digits' => 'NSM harus tepat 12 digit.',
            'npsn.digits' => 'NPSN harus tepat 8 digit.',
            'postalCode.digits' => 'Kode pos harus tepat 5 digit.',
            'level.in' => 'Pilih jenjang madrasah yang tersedia.',
            'ownershipStatus.in' => 'Pilih status negeri atau swasta.',
        ]);

        $attributes = [
            'name' => $data['name'],
            'short_name' => $data['shortName'] ?: null,
            'nsm' => $data['nsm'] ?: null,
            'npsn' => $data['npsn'] ?: null,
            'level' => $data['level'],
            'ownership_status' => $data['ownershipStatus'],
            'address' => $data['address'],
            'village' => $data['village'] ?: null,
            'district' => $data['district'] ?: null,
            'city' => $data['city'] ?: null,
            'province' => $data['province'] ?: null,
            'postal_code' => $data['postalCode'] ?: null,
            'phone' => $data['phone'] ?: null,
            'email' => $data['email'] ?: null,
            'website' => $data['website'] ?: null,
            'principal_name' => $data['principalName'] ?: null,
            'additional_info' => $data['additionalInfo'] ?: null,
            'principal_nip' => $data['principalNip'] ?: null,
            'timezone' => $data['timezone'],
            'letterhead_settings' => [
                'show_letterhead' => (bool) $data['showLetterhead'],
                'institution' => trim((string) ($data['letterheadInstitution'] ?? '')),
                'unit' => trim((string) ($data['letterheadUnit'] ?? '')),
                'foundation' => trim((string) ($data['letterheadFoundation'] ?? '')),
                'subtitle' => trim((string) ($data['letterheadSubtitle'] ?? '')),
                'extra' => trim((string) ($data['letterheadExtra'] ?? '')),
                'title_color' => $data['letterheadTitleColor'],
                'color_rule' => (bool) $data['letterheadColorRule'],
            ],
        ];

        DB::transaction(function () use ($attributes): void {
            // The single local installation identity is locked before the local profile.
            app(LocalInstallationLock::class)->lockIdentity();
            $profile = $this->lockLocalProfile();

            $changedFields = [];
            foreach ($attributes as $column => $value) {
                if ($profile->getAttribute($column) !== $value) {
                    $changedFields[] = $column;
                }
            }

            $profile->forceFill($attributes);
            if ($profile->isDirty()) {
                $profile->saveOrFail();
            }
            $profile->refresh();

            if ($changedFields !== []) {
                app(AuditService::class)->log(
                    'SCHOOL_PROFILE_UPDATED',
                    'SchoolProfile',
                    $profile->id,
                    null,
                    ['changed_fields' => $changedFields]
                );
            }
        }, 3);

        config(['app.timezone' => $this->timezone]);
        date_default_timezone_set($this->timezone);

        try {
            if (DB::connection()->getDriverName() === 'mysql') {
                $offset = match ($this->timezone) {
                    SchoolProfile::TIMEZONE_WITA => '+08:00',
                    SchoolProfile::TIMEZONE_WIT => '+09:00',
                    default => '+07:00',
                };
                DB::statement('SET time_zone = ?', [$offset]);
            }
        } catch (\Throwable) {
            // Runtime PHP timezone is authoritative if the MySQL session cannot be synchronized.
        }

        // Re-read through the model accessor so the textarea always receives plain text,
        // never the internal JSON envelope used to persist profile metadata.
        $this->additionalInfo = (string) ($this->currentLocalProfile()->additional_info ?? '');

        session()->flash('message', 'Profil madrasah berhasil diperbarui.');
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Profil madrasah berhasil diperbarui.']);
    }

    private function authorizeProfileManagement(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && $user->hasExactRole('ADMIN_MADRASAH') && $user->hasPermission('tenant.manage'),
            403,
            'Hanya Admin Madrasah dengan permission tenant.manage yang dapat mengubah profil madrasah.'
        );
    }

    private function currentLocalProfile(): SchoolProfile
    {
        $profiles = SchoolProfile::query()->limit(2)->get();

        if ($profiles->count() !== 1) {
            if ($profiles->isEmpty() && SchoolProfile::withTrashed()->exists()) {
                throw new RuntimeException('Local SchoolProfile hanya tersedia dalam status soft-deleted; rekonsiliasi eksplisit diperlukan.');
            }

            throw new RuntimeException(sprintf(
                'Diperlukan tepat satu SchoolProfile lokal aktif; ditemukan %d. Jalankan backfill sebelum mengubah profil.',
                $profiles->count()
            ));
        }

        $profile = $profiles->first();
        if (strtoupper((string) $profile->status) !== 'ACTIVE') {
            throw new RuntimeException('Local SchoolProfile tidak aktif; perubahan profil dihentikan.');
        }

        return $profile;
    }

    private function lockLocalProfile(): SchoolProfile
    {
        $profiles = SchoolProfile::withTrashed()->lockForUpdate()->limit(2)->get();

        if ($profiles->count() !== 1) {
            throw new RuntimeException(sprintf(
                'Diperlukan tepat satu SchoolProfile lokal untuk diperbarui; ditemukan %d.',
                $profiles->count()
            ));
        }

        $profile = $profiles->first();
        if ($profile->trashed()) {
            throw new RuntimeException('Local SchoolProfile telah dihapus sementara; perubahan dihentikan untuk rekonsiliasi eksplisit.');
        }
        if (strtoupper((string) $profile->status) !== 'ACTIVE') {
            throw new RuntimeException('Local SchoolProfile tidak aktif; perubahan profil dihentikan.');
        }

        return $profile;
    }

    public function render()
    {
        return view('livewire.admin.tenant-profile-management')->layout('layouts.app');
    }
}
