<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class LocalAccountCutoverPreflightCommand extends Command
{
    protected $signature = 'local-account:cutover-preflight';

    protected $description = 'Audit read-only identitas akun lokal sebelum cutover tenant runtime.';

    private const REQUIRED_SCHEMA = [
        'local_installation_identities' => ['tenant_id', 'installation_id', 'product_code'],
        'tenants' => ['id', 'status', 'deleted_at'],
        'school_profiles' => ['id', 'status', 'nsm', 'npsn', 'deleted_at'],
        'users' => ['id', 'tenant_id', 'username', 'email', 'is_active', 'deleted_at'],
        'teacher_profiles' => [
            'id', 'user_id', 'tenant_id', 'employment_status', 'employee_identifier',
            'nip', 'nik', 'nuptk', 'deleted_at',
        ],
        'student_profiles' => ['id', 'user_id', 'tenant_id', 'nisn', 'deleted_at'],
        'role_user' => ['user_id', 'role_id'],
        'roles' => ['id', 'name'],
    ];

    public function handle(): int
    {
        if (!$this->validateRequiredSchema()) {
            return self::FAILURE;
        }

        $counts = [
            'LocalInstallationIdentity tidak tepat satu' => 0,
            'Installation identity/product code/UUID tidak valid' => 0,
            'Tenant legacy anchor bukan tepat satu atau tidak cocok' => 0,
            'User tenant berbeda dari anchor instalasi lokal' => 0,
            'Profil Guru tenant berbeda dari anchor instalasi lokal' => 0,
            'Profil Siswa tenant berbeda dari anchor instalasi lokal' => 0,
            'SchoolProfile aktif bukan tepat satu' => 0,
            'Kelompok NSM duplikat global' => 0,
            'Kelompok NPSN duplikat global' => 0,
            'Kelompok username duplikat global' => 0,
            'Kelompok email duplikat global' => 0,
            'Username kosong/whitespace' => 0,
            'Email kosong/whitespace' => 0,
            'Admin tanpa username valid' => 0,
            'Username Admin tidak canonical' => 0,
            'Kelompok NIP duplikat global' => 0,
            'Kelompok NIK duplikat global' => 0,
            'Kelompok NUPTK duplikat global' => 0,
            'Kelompok NISN duplikat global' => 0,
            'Status kepegawaian Guru kosong/tidak dikenal' => 0,
            'Guru PNS/PPPK tanpa NIP valid 18 digit' => 0,
            'Guru Honorer tanpa NIK valid 16 digit' => 0,
            'NIP terisi dengan format tidak valid' => 0,
            'NIK terisi dengan format tidak valid' => 0,
            'NUPTK terisi dengan format tidak valid' => 0,
            'Guru PNS/PPPK mengisi NIK' => 0,
            'Guru Honorer mengisi NIP' => 0,
            'employee_identifier tidak sesuai identitas login' => 0,
            'Field identitas Guru kosong' => 0,
            'Field identitas Guru memiliki spasi tepi' => 0,
            'Siswa tanpa NISN valid 10 digit' => 0,
            'NISN kosong' => 0,
            'NISN memiliki spasi tepi' => 0,
            'Collision kandidat login lintas role' => 0,
            'Profil Guru tanpa user' => 0,
            'Profil Siswa tanpa user' => 0,
            'Tenant legacy profil Guru tidak cocok dengan user' => 0,
            'Tenant legacy profil Siswa tidak cocok dengan user' => 0,
            'Profil Guru tidak tepat satu role GURU' => 0,
            'Profil Siswa tidak tepat satu role SISWA' => 0,
            'User memiliki profil Guru aktif lebih dari satu' => 0,
            'User memiliki profil Siswa aktif lebih dari satu' => 0,
            'User memiliki histori profil Guru lebih dari satu' => 0,
            'User memiliki histori profil Siswa lebih dari satu' => 0,
            'User memiliki profil Guru dan Siswa aktif sekaligus' => 0,
            'Akun memiliki jumlah role bukan satu' => 0,
            'Akun memiliki role di luar tiga role aktif' => 0,
            'Akun Guru aktif tanpa profil aktif' => 0,
            'Akun Siswa aktif tanpa profil aktif' => 0,
            'Akun Admin memiliki profil Guru/Siswa aktif' => 0,
        ];

        $localTenantId = $this->inspectInstallationAndSchoolProfile($counts);
        $this->inspectAccountTenantAnchor($counts, $localTenantId);
        $this->inspectGlobalUniqueCandidates($counts);
        $this->inspectTeacherIdentities($counts);
        $this->inspectStudentIdentities($counts);
        $this->inspectAccountRolesAndProfiles($counts);

        $counts['Collision kandidat login lintas role'] = $this->countLoginCandidateCollisions();

        $rows = [];
        foreach ($counts as $label => $count) {
            $rows[] = [$label, $count];
        }

        $this->table(['Pemeriksaan read-only', 'Jumlah'], $rows);

        if (array_sum($counts) > 0) {
            $this->error('Cutover akun lokal belum lolos. Tidak ada data yang diubah; rekonsiliasi harus dilakukan berdasarkan bukti resmi.');
            return self::FAILURE;
        }

        $this->info('Preflight akun lokal lulus untuk pemeriksaan yang dicakup. Tidak ada data yang diubah.');
        return self::SUCCESS;
    }

    private function validateRequiredSchema(): bool
    {
        foreach (self::REQUIRED_SCHEMA as $table => $requiredColumns) {
            if (!Schema::hasTable($table)) {
                $this->error("Preflight dihentikan: tabel {$table} belum tersedia.");
                return false;
            }

            $availableColumns = Schema::getColumnListing($table);
            $missingColumns = array_values(array_diff($requiredColumns, $availableColumns));

            if ($missingColumns !== []) {
                $this->error("Preflight dihentikan: kolom wajib pada tabel {$table} belum lengkap (" . implode(', ', $missingColumns) . ').');
                return false;
            }
        }

        return true;
    }

    private function inspectInstallationAndSchoolProfile(array &$counts): ?string
    {
        $identities = DB::table('local_installation_identities')
            ->orderBy('id')
            ->limit(2)
            ->get(['tenant_id', 'installation_id', 'product_code']);

        if ($identities->count() !== 1) {
            $counts['LocalInstallationIdentity tidak tepat satu'] = 1;
        }

        $legacyTenantId = null;
        if ($identities->count() === 1) {
            $identity = $identities->first();
            $legacyTenantId = (string) $identity->tenant_id;
            $expectedProductCode = (string) config('license.product_code', 'CBT-MI');

            if (!Str::isUuid((string) $identity->installation_id)
                || (string) $identity->product_code !== $expectedProductCode) {
                $counts['Installation identity/product code/UUID tidak valid'] = 1;
            }
        }

        $localTenants = DB::table('tenants')
            ->where('id', '<>', Tenant::SYSTEM_TENANT_ID)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->limit(2)
            ->get(['id', 'status']);

        if ($localTenants->count() !== 1
            || $legacyTenantId === null
            || (string) ($localTenants->first()->id ?? '') !== $legacyTenantId
            || strtoupper((string) ($localTenants->first()->status ?? '')) !== 'ACTIVE') {
            $counts['Tenant legacy anchor bukan tepat satu atau tidak cocok'] = 1;
        }

        $activeProfiles = DB::table('school_profiles')
            ->whereNull('deleted_at')
            ->where('status', 'ACTIVE')
            ->limit(2)
            ->get(['id']);

        if ($activeProfiles->count() !== 1) {
            $counts['SchoolProfile aktif bukan tepat satu'] = 1;
        }

        $counts['Kelompok NSM duplikat global'] = $this->countDuplicateGroups('school_profiles', 'nsm');
        $counts['Kelompok NPSN duplikat global'] = $this->countDuplicateGroups('school_profiles', 'npsn');

        return $legacyTenantId;
    }

    /**
     * A single installation anchor must own every operational account/profile row.
     * Include soft-deleted history: cutover must not silently orphan or merge it.
     */
    private function inspectAccountTenantAnchor(array &$counts, ?string $localTenantId): void
    {
        if ($localTenantId === null) {
            return; // The installation/tenant anchor failure is already reported above.
        }

        $counts['User tenant berbeda dari anchor instalasi lokal'] = DB::table('users')
            ->where(function ($query) use ($localTenantId): void {
                $query->whereNull('tenant_id')
                    ->orWhere('tenant_id', '<>', $localTenantId);
            })
            ->count();

        $counts['Profil Guru tenant berbeda dari anchor instalasi lokal'] = DB::table('teacher_profiles')
            ->where(function ($query) use ($localTenantId): void {
                $query->whereNull('tenant_id')
                    ->orWhere('tenant_id', '<>', $localTenantId);
            })
            ->count();

        $counts['Profil Siswa tenant berbeda dari anchor instalasi lokal'] = DB::table('student_profiles')
            ->where(function ($query) use ($localTenantId): void {
                $query->whereNull('tenant_id')
                    ->orWhere('tenant_id', '<>', $localTenantId);
            })
            ->count();
    }

    private function inspectGlobalUniqueCandidates(array &$counts): void
    {
        $counts['Kelompok username duplikat global'] = $this->countDuplicateGroups('users', 'username');
        $counts['Kelompok email duplikat global'] = $this->countDuplicateGroups('users', 'email');
        $counts['Username kosong/whitespace'] = $this->countBlankValues('users', 'username');
        $counts['Email kosong/whitespace'] = $this->countBlankValues('users', 'email');

        $adminUsers = DB::table('users as u')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'ADMIN_MADRASAH')
            ->whereNull('u.deleted_at')
            ->select(['u.username'])
            ->orderBy('u.id');

        $adminUsers->chunk(500, function ($rows) use (&$counts): void {
            foreach ($rows as $row) {
                $username = (string) ($row->username ?? '');
                if (preg_match('/^[A-Za-z0-9._-]{3,80}$/D', $username) !== 1) {
                    $counts['Admin tanpa username valid']++;
                }
                if ($username !== trim($username) || strtolower($username) !== $username) {
                    $counts['Username Admin tidak canonical']++;
                }
            }
        });
    }

    private function inspectTeacherIdentities(array &$counts): void
    {
        $counts['Kelompok NIP duplikat global'] = $this->countDuplicateGroups('teacher_profiles', 'nip');
        $counts['Kelompok NIK duplikat global'] = $this->countDuplicateGroups('teacher_profiles', 'nik');
        $counts['Kelompok NUPTK duplikat global'] = $this->countDuplicateGroups('teacher_profiles', 'nuptk');

        DB::table('teacher_profiles')
            ->select(['employment_status', 'employee_identifier', 'nip', 'nik', 'nuptk'])
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$counts): void {
                foreach ($rows as $row) {
                    $status = (string) ($row->employment_status ?? '');
                    $nipRaw = (string) ($row->nip ?? '');
                    $nikRaw = (string) ($row->nik ?? '');
                    $nuptkRaw = (string) ($row->nuptk ?? '');
                    $nip = trim($nipRaw);
                    $nik = trim($nikRaw);
                    $nuptk = trim($nuptkRaw);
                    $employeeIdentifier = (string) ($row->employee_identifier ?? '');

                    if (!in_array($status, ['PNS', 'PPPK', 'HONORER'], true)) {
                        $counts['Status kepegawaian Guru kosong/tidak dikenal']++;
                    }

                    foreach ([$nipRaw, $nikRaw, $nuptkRaw] as $raw) {
                        if ($raw !== '' && trim($raw) === '') {
                            $counts['Field identitas Guru kosong']++;
                        }
                        if ($raw !== '' && $raw !== trim($raw)) {
                            $counts['Field identitas Guru memiliki spasi tepi']++;
                        }
                    }

                    if ($nipRaw !== '' && preg_match('/^\d{18}$/D', $nipRaw) !== 1) {
                        $counts['NIP terisi dengan format tidak valid']++;
                    }
                    if ($nikRaw !== '' && preg_match('/^\d{16}$/D', $nikRaw) !== 1) {
                        $counts['NIK terisi dengan format tidak valid']++;
                    }
                    if ($nuptkRaw !== '' && preg_match('/^\d{16}$/D', $nuptkRaw) !== 1) {
                        $counts['NUPTK terisi dengan format tidak valid']++;
                    }

                    if (in_array($status, ['PNS', 'PPPK'], true)) {
                        if (preg_match('/^\d{18}$/D', $nipRaw) !== 1) {
                            $counts['Guru PNS/PPPK tanpa NIP valid 18 digit']++;
                        }
                        if ($nik !== '') {
                            $counts['Guru PNS/PPPK mengisi NIK']++;
                        }
                        if ($employeeIdentifier !== $nipRaw) {
                            $counts['employee_identifier tidak sesuai identitas login']++;
                        }
                    } elseif ($status === 'HONORER') {
                        if (preg_match('/^\d{16}$/D', $nikRaw) !== 1) {
                            $counts['Guru Honorer tanpa NIK valid 16 digit']++;
                        }
                        if ($nip !== '') {
                            $counts['Guru Honorer mengisi NIP']++;
                        }
                        if ($employeeIdentifier !== $nikRaw) {
                            $counts['employee_identifier tidak sesuai identitas login']++;
                        }
                    }
                }
            });
    }

    private function inspectStudentIdentities(array &$counts): void
    {
        $counts['Kelompok NISN duplikat global'] = $this->countDuplicateGroups('student_profiles', 'nisn');

        DB::table('student_profiles')
            ->select(['nisn'])
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$counts): void {
                foreach ($rows as $row) {
                    $nisnRaw = (string) ($row->nisn ?? '');
                    $nisn = trim($nisnRaw);

                    if ($row->nisn !== null && $nisn === '') {
                        $counts['NISN kosong']++;
                    }
                    if ($nisnRaw !== '' && $nisnRaw !== $nisn) {
                        $counts['NISN memiliki spasi tepi']++;
                    }
                    if (preg_match('/^\d{10}$/D', $nisnRaw) !== 1) {
                        $counts['Siswa tanpa NISN valid 10 digit']++;
                    }
                }
            });
    }

    private function inspectAccountRolesAndProfiles(array &$counts): void
    {
        $users = DB::table('users as u')
            ->leftJoin('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->leftJoin('roles as r', 'r.id', '=', 'ru.role_id')
            ->select(['u.id', 'u.is_active', 'u.deleted_at'])
            ->selectRaw('COUNT(ru.role_id) AS role_count')
            ->selectRaw("SUM(CASE WHEN r.name NOT IN ('ADMIN_MADRASAH', 'GURU', 'SISWA') THEN 1 ELSE 0 END) AS disallowed_role_count")
            ->groupBy('u.id', 'u.is_active', 'u.deleted_at')
            ->orderBy('u.id')
            ->cursor();

        foreach ($users as $user) {
            $roleCount = (int) $user->role_count;
            if ($roleCount !== 1) {
                $counts['Akun memiliki jumlah role bukan satu']++;
            }

            // Evaluate legacy/disallowed roles independently so a multi-role account
            // cannot hide an invalid role behind the exact-one-role branch.
            if ((int) $user->disallowed_role_count > 0) {
                $counts['Akun memiliki role di luar tiga role aktif']++;
            }
        }

        $counts['User memiliki profil Guru aktif lebih dari satu'] = $this->countDuplicateGroups('teacher_profiles', 'user_id', true);
        $counts['User memiliki profil Siswa aktif lebih dari satu'] = $this->countDuplicateGroups('student_profiles', 'user_id', true);
        $counts['User memiliki histori profil Guru lebih dari satu'] = $this->countDuplicateGroups('teacher_profiles', 'user_id');
        $counts['User memiliki histori profil Siswa lebih dari satu'] = $this->countDuplicateGroups('student_profiles', 'user_id');

        $counts['User memiliki profil Guru dan Siswa aktif sekaligus'] = DB::table('teacher_profiles as tp')
            ->join('student_profiles as sp', 'sp.user_id', '=', 'tp.user_id')
            ->whereNull('tp.deleted_at')
            ->whereNull('sp.deleted_at')
            ->distinct()
            ->count('tp.user_id');

        $teacherProfiles = DB::table('teacher_profiles as tp')
            ->leftJoin('users as u', 'u.id', '=', 'tp.user_id')
            ->leftJoin('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->leftJoin('roles as r', 'r.id', '=', 'ru.role_id')
            ->whereNull('tp.deleted_at')
            ->select([
                'tp.id',
                'tp.tenant_id as profile_tenant_id',
                'u.id as matched_user_id',
                'u.tenant_id as user_tenant_id',
            ])
            ->selectRaw('COUNT(ru.role_id) AS role_count')
            ->selectRaw("SUM(CASE WHEN r.name = 'GURU' THEN 1 ELSE 0 END) AS expected_role_count")
            ->groupBy('tp.id', 'tp.tenant_id', 'u.id', 'u.tenant_id')
            ->orderBy('tp.id')
            ->cursor();

        foreach ($teacherProfiles as $profile) {
            if ($profile->matched_user_id === null) {
                $counts['Profil Guru tanpa user']++;
                continue;
            }
            if ((string) $profile->profile_tenant_id !== (string) $profile->user_tenant_id) {
                $counts['Tenant legacy profil Guru tidak cocok dengan user']++;
            }
            if ((int) $profile->role_count !== 1 || (int) $profile->expected_role_count !== 1) {
                $counts['Profil Guru tidak tepat satu role GURU']++;
            }
        }

        $studentProfiles = DB::table('student_profiles as sp')
            ->leftJoin('users as u', 'u.id', '=', 'sp.user_id')
            ->leftJoin('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->leftJoin('roles as r', 'r.id', '=', 'ru.role_id')
            ->whereNull('sp.deleted_at')
            ->select([
                'sp.id',
                'sp.tenant_id as profile_tenant_id',
                'u.id as matched_user_id',
                'u.tenant_id as user_tenant_id',
            ])
            ->selectRaw('COUNT(ru.role_id) AS role_count')
            ->selectRaw("SUM(CASE WHEN r.name = 'SISWA' THEN 1 ELSE 0 END) AS expected_role_count")
            ->groupBy('sp.id', 'sp.tenant_id', 'u.id', 'u.tenant_id')
            ->orderBy('sp.id')
            ->cursor();

        foreach ($studentProfiles as $profile) {
            if ($profile->matched_user_id === null) {
                $counts['Profil Siswa tanpa user']++;
                continue;
            }
            if ((string) $profile->profile_tenant_id !== (string) $profile->user_tenant_id) {
                $counts['Tenant legacy profil Siswa tidak cocok dengan user']++;
            }
            if ((int) $profile->role_count !== 1 || (int) $profile->expected_role_count !== 1) {
                $counts['Profil Siswa tidak tepat satu role SISWA']++;
            }
        }

        $counts['Akun Guru aktif tanpa profil aktif'] = DB::table('users as u')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'GURU')
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('teacher_profiles as tp')
                    ->whereColumn('tp.user_id', 'u.id')
                    ->whereNull('tp.deleted_at');
            })
            ->count();

        $counts['Akun Siswa aktif tanpa profil aktif'] = DB::table('users as u')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'SISWA')
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('student_profiles as sp')
                    ->whereColumn('sp.user_id', 'u.id')
                    ->whereNull('sp.deleted_at');
            })
            ->count();

        $counts['Akun Admin memiliki profil Guru/Siswa aktif'] = DB::table('users as u')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'ADMIN_MADRASAH')
            ->whereNull('u.deleted_at')
            ->where(function ($query): void {
                $query->whereExists(function ($subquery): void {
                    $subquery->selectRaw('1')->from('teacher_profiles as tp')
                        ->whereColumn('tp.user_id', 'u.id')->whereNull('tp.deleted_at');
                })->orWhereExists(function ($subquery): void {
                    $subquery->selectRaw('1')->from('student_profiles as sp')
                        ->whereColumn('sp.user_id', 'u.id')->whereNull('sp.deleted_at');
                });
            })
            ->distinct()
            ->count('u.id');
    }

    private function countLoginCandidateCollisions(): int
    {
        $admin = DB::table('users as u')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'ADMIN_MADRASAH')
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereNotNull('u.username')
            ->whereRaw("TRIM(u.username) <> ''")
            ->selectRaw('LOWER(TRIM(u.username)) AS identifier, u.id AS user_id');

        $teacherAsn = DB::table('teacher_profiles as tp')
            ->join('users as u', 'u.id', '=', 'tp.user_id')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'GURU')
            ->whereIn('tp.employment_status', ['PNS', 'PPPK'])
            ->whereNotNull('tp.nip')
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereNull('tp.deleted_at')
            ->selectRaw('LOWER(TRIM(tp.nip)) AS identifier, u.id AS user_id');

        $teacherHonorer = DB::table('teacher_profiles as tp')
            ->join('users as u', 'u.id', '=', 'tp.user_id')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'GURU')
            ->where('tp.employment_status', 'HONORER')
            ->whereNotNull('tp.nik')
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereNull('tp.deleted_at')
            ->selectRaw('LOWER(TRIM(tp.nik)) AS identifier, u.id AS user_id');

        $student = DB::table('student_profiles as sp')
            ->join('users as u', 'u.id', '=', 'sp.user_id')
            ->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->where('r.name', 'SISWA')
            ->whereNotNull('sp.nisn')
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereNull('sp.deleted_at')
            ->selectRaw('LOWER(TRIM(sp.nisn)) AS identifier, u.id AS user_id');

        $candidates = $admin
            ->unionAll($teacherAsn)
            ->unionAll($teacherHonorer)
            ->unionAll($student);

        $collisions = DB::query()
            ->fromSub($candidates, 'login_candidates')
            ->select('identifier')
            ->groupBy('identifier')
            ->havingRaw('COUNT(DISTINCT user_id) > 1');

        return DB::query()->fromSub($collisions, 'login_collisions')->count();
    }

    private function countDuplicateGroups(string $table, string $column, bool $activeOnly = false): int
    {
        $query = DB::table($table)
            ->whereNotNull($column)
            ->whereRaw("TRIM({$column}) <> ''");

        if ($activeOnly) {
            $query->whereNull('deleted_at');
        }

        $duplicateGroups = $query
            ->selectRaw("LOWER(TRIM({$column})) AS normalized_value")
            ->groupByRaw("LOWER(TRIM({$column}))")
            ->havingRaw('COUNT(*) > 1');

        return DB::query()->fromSub($duplicateGroups, 'duplicate_groups')->count();
    }

    private function countBlankValues(string $table, string $column): int
    {
        return DB::table($table)
            ->whereNotNull($column)
            ->whereRaw("TRIM({$column}) = ''")
            ->count();
    }
}
