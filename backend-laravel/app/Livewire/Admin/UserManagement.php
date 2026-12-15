<?php

namespace App\Livewire\Admin;

use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\AccountIdentityUniqueViolationMapper;
use App\Services\AuditService;
use App\Services\UserAccountService;
use App\Services\UserAvatarService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Livewire\Component;
use Livewire\WithPagination;

class UserManagement extends Component
{
    use WithPagination;

    public $search = '';
    public $roleFilter = '';
    public $showCreateModal = false;
    public $name = '';
    public $username = '';
    public $email = '';
    public $password = '';
    public $selectedRole = '';
    public $employmentStatus = '';
    public $nip = '';
    public $nuptk = '';
    public $nik = '';
    public $nisn = '';
    public ?string $oneTimePassword = null;
    public ?string $oneTimePasswordFor = null;
    public bool $showOneTimePasswordModal = false;
    public array $importCredentials = [];
    public ?string $importCredentialsLabel = null;
    public ?string $importBatchId = null;
    public ?string $importCredentialsToken = null;
    public bool $showImportCredentials = false;

    public function mount(): void
    {
        $this->authorizeUserManagement();
        $token = session()->get('import_credentials_token');
        if (is_string($token) && preg_match('/^[A-Za-z0-9]{64}$/D', $token)) {
            $cacheKey = $this->importCredentialsCacheKey($token);
            $encrypted = Cache::get($cacheKey);
            if (is_string($encrypted)) {
                try {
                    $credentials = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
                } catch (\Throwable) {
                    $credentials = [];
                }
                if (is_array($credentials) && $credentials !== []) {
                    $this->importCredentials = $credentials;
                    $this->importCredentialsToken = $token;
                    $this->importCredentialsLabel = session()->get('import_credentials_label', 'Akun');
                    $this->importBatchId = session()->get('import_batch_id');
                    $this->roleFilter = $this->importCredentialsLabel === 'Guru' ? 'GURU' : 'SISWA';
                    $this->showImportCredentials = true;
                }
            }
        }
    }

    public function updatedEmploymentStatus($value): void
    {
        if (in_array($value, ['PNS', 'PPPK', 'ASN'], true)) {
            $this->nik = '';
        } elseif (in_array($value, ['HONORER', 'Non-ASN'], true)) {
            $this->nip = '';
        } else {
            $this->nip = '';
            $this->nik = '';
        }
    }

    /** Re-check authorization on every Livewire mutation; mount is not a mutation boundary. */
    private function authorizeUserManagement(): void
    {
        $user = auth()->user();
        if (!$user
            || $user->roles()->count() !== 1 || !$user->roles()->where('name', 'ADMIN_MADRASAH')->exists()
            || !$user->hasPermission('user.manage')) {
            abort(403, 'Akses ditolak. Diperlukan role Admin Madrasah dan permission user.manage.');
        }
    }

    protected function rules(): array
    {
        $manageableRoles = ['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH', 'GURU', 'SISWA'];
        $rules = [
            'name' => ['required','string','max:255'],
            'username' => ['nullable','string','min:3','max:80','regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users','username')],
            'email' => ['nullable','email','max:255', Rule::unique('users','email')],
            'password' => ['required','string','min:8'],
            'selectedRole' => ['required','string',Rule::in($manageableRoles)],
            'employmentStatus' => ['nullable', Rule::in(['PNS', 'PPPK', 'HONORER'])],
            'nip' => ['nullable', 'digits:18'],
            'nuptk' => ['nullable', 'digits:16'],
            'nik' => ['nullable', 'digits:16'],
            'nisn' => ['nullable', 'digits:10'],
        ];

        if ($this->selectedRole === 'PENGAWAS_MADRASAH') {
            $rules['employmentStatus'] = ['required', Rule::in(['ASN'])];
            $rules['nip'] = ['required', 'digits:18'];
            $rules['nik'] = ['prohibited'];
            $rules['nuptk'] = ['prohibited'];
            $rules['nisn'] = ['prohibited'];
        }

        if ($this->selectedRole === 'GURU') {
            $rules['employmentStatus'] = ['required', Rule::in(['PNS', 'PPPK', 'HONORER'])];
            $rules['nisn'] = ['prohibited'];

            if (in_array($this->employmentStatus, ['PNS', 'PPPK'], true)) {
                $rules['nip'] = [
                    'required',
                    'digits:18',
                    Rule::unique('teacher_profiles', 'nip'),
                ];
                $rules['nik'] = ['prohibited'];
            } elseif ($this->employmentStatus === 'HONORER') {
                $rules['nip'] = ['prohibited'];
                $rules['nik'] = [
                    'required',
                    'digits:16',
                    Rule::unique('teacher_profiles', 'nik'),
                ];
            }

            $rules['nuptk'] = ['nullable', 'digits:16'];
            if (trim((string) $this->nuptk) !== '') {
                $rules['nuptk'][] = Rule::unique('teacher_profiles', 'nuptk');
            }
        }

        if (in_array($this->selectedRole, ['KAMAD', 'PENGAWAS_MADRASAH'], true)) {
            if ($this->selectedRole === 'KAMAD') {
                $rules['employmentStatus'] = ['nullable', Rule::in(['ASN', 'Non-ASN'])];
                $rules['nip'] = ['nullable', 'digits:18'];
            }
            $rules['nik'] = ['prohibited'];
            $rules['nuptk'] = ['prohibited'];
            $rules['nisn'] = ['prohibited'];
        }

        if ($this->selectedRole === 'SISWA') {
            $rules['nip'] = ['prohibited'];
            $rules['nik'] = ['prohibited'];
            $rules['nuptk'] = ['prohibited'];
            $rules['employmentStatus'] = ['prohibited'];
            $rules['nisn'] = [
                'required',
                'digits:10',
                Rule::unique('student_profiles', 'nisn'),
            ];
        }

        return $rules;
    }

    public function openCreateModal(): void
    {
        $this->authorizeUserManagement();
        $this->reset(['name','username','email','password','selectedRole','employmentStatus','nip','nuptk','nik','nisn']);
        $this->resetValidation();
        $this->showCreateModal = true;
    }

    public function createUser(): void
    {
        $this->authorizeUserManagement();
        $this->normalizeAccountIdentityInputs();
        if ($this->selectedRole === 'PENGAWAS_MADRASAH') {
            $this->employmentStatus = 'ASN';
        }
        $this->validate();
        $tenantId = auth()->user()->tenant_id;

        try {
            DB::transaction(function () use ($tenantId): void {
                $user = User::create([
                    'tenant_id' => $tenantId,
                    'name' => trim($this->name),
                    'username' => trim($this->username) !== '' ? strtolower(trim($this->username)) : null,
                    'email' => trim($this->email) !== '' ? strtolower(trim($this->email)) : null,
                    'password' => Hash::make($this->password),
                ]);
                $role = Role::query()->whereIn('name', ['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH', 'GURU', 'SISWA'])->where('name', $this->selectedRole)->firstOrFail();
                $user->roles()->sync([$role->id]);

                if ($this->selectedRole === 'GURU') {
                    $nip = trim((string) $this->nip);
                    $nuptk = trim((string) $this->nuptk);
                    $nik = trim((string) $this->nik);
                    $employeeIdentifier = in_array($this->employmentStatus, ['PNS', 'PPPK'], true) ? $nip : $nik;
                    $profile = TeacherProfile::query()->create([
                        'user_id' => $user->id,
                        'full_name' => trim($this->name),
                        'employment_status' => trim((string) $this->employmentStatus) !== '' ? $this->employmentStatus : null,
                        'nip' => $nip !== '' ? $nip : null,
                        'nuptk' => $nuptk !== '' ? $nuptk : null,
                        'nik' => $nik !== '' ? $nik : null,
                        'employee_identifier' => $employeeIdentifier !== '' ? $employeeIdentifier : null,
                    ]);

                    app(AuditService::class)->log(
                        'TEACHER_PROFILE_CREATED',
                        'TeacherProfile',
                        $profile->id,
                        null,
                        [
                            'user_id' => $user->id,
                            'employment_status' => $profile->employment_status,
                            'has_nip' => $nip !== '',
                            'has_nik' => $nik !== '',
                            'has_nuptk' => $nuptk !== '',
                        ]
                    );
                } elseif (in_array($this->selectedRole, ['KAMAD', 'PENGAWAS_MADRASAH'], true)) {
                    $nip = trim((string) $this->nip);
                    $schoolProfile = SchoolProfile::query()->first();

                    // Executive identities belong in existing SchoolProfile metadata.
                    // teacher_profiles CHECK constraints only permit actual teacher identities.
                    if ($schoolProfile && $this->selectedRole === 'KAMAD'
                        && (blank($schoolProfile->principal_nip)
                            || trim((string) $schoolProfile->principal_name) === trim($this->name))) {
                        $schoolProfile->setPrincipalProfile(
                            $nip !== '' ? $nip : null,
                            $this->employmentStatus ?: null
                        );
                        $schoolProfile->save();
                    } elseif ($schoolProfile && $this->selectedRole === 'PENGAWAS_MADRASAH') {
                        $schoolProfile->setSupervisorProfile(
                            $user->id,
                            $nip,
                            'ASN'
                        );
                        $schoolProfile->save();
                    }
                } elseif ($this->selectedRole === 'SISWA') {
                    $profile = StudentProfile::query()->create([
                        'user_id' => $user->id,
                        'full_name' => trim($this->name),
                        'nisn' => trim($this->nisn),
                    ]);

                    app(AuditService::class)->log(
                        'STUDENT_PROFILE_CREATED',
                        'StudentProfile',
                        $profile->id,
                        null,
                        ['user_id' => $user->id, 'has_nisn' => trim((string) $this->nisn) !== '']
                    );
                }

                app(AuditService::class)->log(
                    'USER_CREATED',
                    'User',
                    $user->id,
                    null,
                    [
                        'role' => $role->name,
                        'profile_type' => isset($profile) ? (in_array($this->selectedRole, ['GURU', 'KAMAD', 'PENGAWAS_MADRASAH'], true) ? 'TeacherProfile' : 'StudentProfile') : null,
                        'profile_id' => $profile->id ?? null,
                    ]
                );
            }, 3);
        } catch (QueryException $exception) {
            $validationException = app(AccountIdentityUniqueViolationMapper::class)->toValidationException($exception);
            if ($validationException !== null) {
                throw $validationException;
            }

            throw $exception;
        }

        $createdName = $this->name;
        $this->showCreateModal = false;
        $this->reset(['name','username','email','password','selectedRole','employmentStatus','nip','nuptk','nik','nisn']);
        $this->dispatch('notify', ['type' => 'success', 'message' => "Pengguna {$createdName} berhasil ditambahkan."]);
        session()->flash('message', "Pengguna {$createdName} berhasil ditambahkan.");
    }

    private function normalizeAccountIdentityInputs(): void
    {
        $this->username = trim((string) $this->username) !== ''
            ? strtolower(trim((string) $this->username))
            : '';
        $this->email = trim((string) $this->email) !== ''
            ? strtolower(trim((string) $this->email))
            : '';
    }

    public function activateUser(string $userId): void
    {
        $this->authorizeUserManagement();
        app(UserAccountService::class)->activate($userId);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Akun berhasil diaktifkan.']);
    }

    public function deactivateUser(string $userId): void
    {
        $this->authorizeUserManagement();
        app(UserAccountService::class)->deactivate($userId);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Akun dinonaktifkan dan sesi aktif dicabut.']);
    }

    public function resetUserPassword(string $userId): void
    {
        $this->authorizeUserManagement();
        $user = User::query()->whereKey($userId)->firstOrFail();
        $this->oneTimePassword = app(UserAccountService::class)->resetPassword($userId);
        $this->oneTimePasswordFor = $user->name;
        $this->showOneTimePasswordModal = true;
    }

    public function closeOneTimePasswordModal(): void
    {
        $this->oneTimePassword = null;
        $this->oneTimePasswordFor = null;
        $this->showOneTimePasswordModal = false;
    }

    private function importCredentialsCacheKey(string $token): string
    {
        return 'student-import-credentials:'.auth()->user()->tenant_id.':'.auth()->id().':'.$token;
    }

    public function downloadImportCredentialsXlsx()
    {
        $this->authorizeUserManagement();
        abort_unless($this->showImportCredentials && $this->importCredentials !== [], 404);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Kredensial');
        $headers = ['nama', 'identitas_login', 'jenis_identitas', 'password_awal'];
        foreach ($headers as $index => $header) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($index + 1).'1', $header);
        }

        foreach ($this->importCredentials as $index => $credential) {
            $row = $index + 2;
            $values = [
                (string) ($credential['name'] ?? ''),
                (string) ($credential['login_identifier'] ?? ''),
                (string) ($credential['identifier_type'] ?? ''),
                (string) ($credential['password'] ?? ''),
            ];
            foreach ($values as $columnIndex => $value) {
                $cell = Coordinate::stringFromColumnIndex($columnIndex + 1).$row;
                $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
            }
        }

        $lastRow = count($this->importCredentials) + 1;
        $sheet->getStyle('A1:D1')->getFont()->setBold(true);
        $sheet->getStyle('A1:D'.$lastRow)->getNumberFormat()->setFormatCode('@');
        foreach (['A' => 30, 'B' => 24, 'C' => 20, 'D' => 28] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:D'.$lastRow);

        $label = strtolower((string) $this->importCredentialsLabel) === 'guru' ? 'guru' : 'siswa';
        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'kredensial-import-'.$label.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function clearImportCredentials(): void
    {
        $this->authorizeUserManagement();
        if ($this->importCredentialsToken) {
            Cache::forget($this->importCredentialsCacheKey($this->importCredentialsToken));
        }
        $this->importCredentials = [];
        $this->importCredentialsLabel = null;
        $this->importBatchId = null;
        $this->importCredentialsToken = null;
        $this->showImportCredentials = false;
    }

    public function setRoleFilter(string $role): void
    {
        $this->authorizeUserManagement();
        abort_unless(in_array($role, ['', 'ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH', 'GURU', 'SISWA'], true), 422);
        $this->roleFilter = $role;
        $this->resetPage();
    }

    public function updatingSearch(): void { $this->resetPage(); }
    public function updatingRoleFilter(): void { $this->resetPage(); }

    public function render()
    {
        $users = User::query()->with(['roles','teacherProfile','studentProfile'])
            ->when($this->search, function ($query): void {
                $query->where(function ($sub): void {
                    $sub->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('username', 'like', '%'.$this->search.'%')
                        ->orWhere('email', 'like', '%'.$this->search.'%')
                        ->orWhereHas('teacherProfile', fn ($profile) => $profile
                            ->where('nip', 'like', '%'.$this->search.'%')
                            ->orWhere('nik', 'like', '%'.$this->search.'%'))
                        ->orWhereHas('studentProfile', fn ($profile) => $profile
                            ->where('nisn', 'like', '%'.$this->search.'%'));
                });
            })
            ->when($this->roleFilter, fn ($query) => $query->whereHas('roles', fn ($roleQuery) => $roleQuery->where('name', $this->roleFilter)))
            ->latest()->paginate(15);

        // Reuse one resolver for the whole page so installation metadata is
        // resolved once, not once per row. Profiles currently have no avatar
        // column, but retain a safe fallback if one is introduced later.
        $avatarService = app(UserAvatarService::class);
        $avatarUrls = $users->getCollection()->mapWithKeys(function (User $user) use ($avatarService): array {
            $profilePath = data_get($user->teacherProfile, 'avatar_path')
                ?: data_get($user->studentProfile, 'avatar_path');
            $path = $user->avatar_path ?: $profilePath;

            return [$user->id => $avatarService->publicUrl($path)];
        });
        $roles = Role::query()->whereIn('name', ['ADMIN_MADRASAH','KAMAD','PENGAWAS_MADRASAH','GURU','SISWA'])->orderBy('label')->get();
        return view('livewire.admin.user-management', ['users' => $users, 'roles' => $roles, 'avatarUrls' => $avatarUrls])->layout('layouts.app');
    }
}
