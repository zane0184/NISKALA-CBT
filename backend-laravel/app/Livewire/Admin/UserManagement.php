<?php

namespace App\Livewire\Admin;

use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\AccountIdentityUniqueViolationMapper;
use App\Services\AuditService;
use App\Services\UserAccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;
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
    public ?string $importCredentialCacheToken = null;
    public bool $showImportCredentials = false;

    public function mount(): void
    {
        $this->authorizeUserManagement();
        $token = (string) request()->query('credential_batch', '');
        if ($token !== '') {
            $this->importCredentialCacheToken = $token;
            $this->restoreImportCredentialsFromCache();
        }
    }

    private function restoreImportCredentialsFromCache(): void
    {
        if (!Str::isUuid((string) $this->importCredentialCacheToken)) {
            return;
        }

        $encrypted = Cache::get('student-import-credentials:' . $this->importCredentialCacheToken);
        if (!is_string($encrypted) || $encrypted === '') {
            return;
        }

        try {
            $payload = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            report($exception);
            return;
        }

        if (!is_array($payload)
            || (string) ($payload['actor_id'] ?? '') !== (string) auth()->id()
            || (string) ($payload['tenant_id'] ?? '') !== (string) auth()->user()->tenant_id
            || !is_array($payload['credentials'] ?? null)
            || $payload['credentials'] === []) {
            return;
        }

        $this->importCredentials = $payload['credentials'];
        $this->importCredentialsLabel = (string) ($payload['label'] ?? 'Siswa');
        $this->importBatchId = isset($payload['batch_id']) ? (string) $payload['batch_id'] : null;
        $this->roleFilter = $this->importCredentialsLabel === 'Guru' ? 'GURU' : 'SISWA';
        $this->showImportCredentials = true;
    }

    public function updatedEmploymentStatus($value): void
    {
        if (in_array($value, ['PNS', 'PPPK'], true)) {
            $this->nik = '';
        } elseif ($value === 'HONORER') {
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
                        'profile_type' => isset($profile) ? ($this->selectedRole === 'GURU' ? 'TeacherProfile' : 'StudentProfile') : null,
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

    public function downloadImportCredentialsXlsx()
    {
        $this->authorizeUserManagement();
        $this->restoreImportCredentialsFromCache();
        abort_unless($this->showImportCredentials && $this->importCredentials !== [], 404);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Kredensial');
        $headers = ['No', 'Nama Lengkap', 'NISN', 'Kelas/Rombel', 'Username', 'Password Awal'];
        foreach ($headers as $index => $header) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($index + 1).'1', $header);
        }

        foreach ($this->importCredentials as $index => $credential) {
            $row = $index + 2;
            $values = [
                (string) ($credential['number'] ?? ($index + 1)),
                (string) ($credential['name'] ?? ''),
                (string) ($credential['nisn'] ?? $credential['login_identifier'] ?? ''),
                (string) ($credential['rombel'] ?? ''),
                (string) ($credential['username'] ?? $credential['login_identifier'] ?? ''),
                (string) ($credential['password'] ?? ''),
            ];
            foreach ($values as $columnIndex => $value) {
                $cell = Coordinate::stringFromColumnIndex($columnIndex + 1).$row;
                $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
            }
        }

        $lastRow = count($this->importCredentials) + 1;
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);
        $sheet->getStyle('A1:F'.$lastRow)->getNumberFormat()->setFormatCode('@');
        foreach (['A' => 8, 'B' => 30, 'C' => 18, 'D' => 22, 'E' => 20, 'F' => 24] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:F'.$lastRow);

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'kredensial-import-siswa.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function clearImportCredentials(): void
    {
        $this->authorizeUserManagement();
        if (Str::isUuid((string) $this->importCredentialCacheToken)) {
            Cache::forget('student-import-credentials:' . $this->importCredentialCacheToken);
        }
        $this->importCredentials = [];
        $this->importCredentialsLabel = null;
        $this->importBatchId = null;
        $this->importCredentialCacheToken = null;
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
        $roles = Role::query()->whereIn('name', ['ADMIN_MADRASAH','KAMAD','PENGAWAS_MADRASAH','GURU','SISWA'])->orderBy('label')->get();
        return view('livewire.admin.user-management', ['users' => $users, 'roles' => $roles])->layout('layouts.app');
    }
}
