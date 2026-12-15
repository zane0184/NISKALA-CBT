<?php

namespace Tests\Feature;

use App\Models\SchoolProfile;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LocalAccountCutoverPreflightHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_multi_role_account_reports_disallowed_role_without_hiding_multi_role_finding(): void
    {
        $tenant = $this->provisionLocalInstallation();
        $userId = $this->createUser($tenant, 'admin.multi', 'multi@example.test');
        $this->attachRole($userId, 'ADMIN_MADRASAH');
        $this->attachRole($userId, 'PROKTOR_LEGACY');

        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Akun memiliki jumlah role bukan satu', $output);
        $this->assertStringContainsString('Akun memiliki role di luar tiga role aktif', $output);
        $this->assertStringNotContainsString('admin.multi', $output);
        $this->assertStringNotContainsString('multi@example.test', $output);
    }

    public function test_login_collision_normalizes_admin_username_with_teacher_nik_and_student_nisn(): void
    {
        $tenant = $this->provisionLocalInstallation();

        $adminRole = $this->createRole('ADMIN_MADRASAH');
        $teacherRole = $this->createRole('GURU');
        $studentRole = $this->createRole('SISWA');

        $nik = '3201010101010001';
        $nisn = '0012345678';

        $adminNikId = $this->createUserWithRole($tenant, $adminRole, $nik, 'admin.nik@example.test');
        $teacherId = $this->createUserWithRole($tenant, $teacherRole, 'guru.nik', 'guru.nik@example.test');
        DB::table('teacher_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $teacherId,
            'tenant_id' => $tenant->id,
            'employee_identifier' => $nik,
            'nip' => null,
            'nik' => $nik,
            'nuptk' => null,
            'employment_status' => 'HONORER',
            'full_name' => 'Guru Uji',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createUserWithRole($tenant, $adminRole, $nisn, 'admin.nisn@example.test');
        $studentId = $this->createUserWithRole($tenant, $studentRole, 'siswa.nisn', 'siswa.nisn@example.test');
        DB::table('student_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $studentId,
            'tenant_id' => $tenant->id,
            'nis' => 'NIS-TEST-01',
            'nisn' => $nisn,
            'full_name' => 'Siswa Uji',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Collision kandidat login lintas role', $output);
        $this->assertStringNotContainsString($nik, $output);
        $this->assertStringNotContainsString($nisn, $output);
        $this->assertStringNotContainsString('admin.nik@example.test', $output);
        $this->assertStringNotContainsString('admin.nisn@example.test', $output);
        $this->assertSame($before, $after, 'Preflight must remain read-only for every tested collision.');
    }

    public function test_database_rejects_employee_identifier_that_does_not_match_teacher_login_identity(): void
    {
        $tenant = $this->provisionLocalInstallation();
        $teacherRole = $this->createRole('GURU');
        $teacherId = $this->createUserWithRole($tenant, $teacherRole, 'guru.invalid', 'guru.invalid@example.test');

        // MySQL 8.0 enforces this invariant at the database layer. Do not try
        // to disable CHECK enforcement: MySQL has no check_constraint_checks
        // session variable, and production constraints must remain intact.
        $this->expectException(QueryException::class);

        DB::table('teacher_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $teacherId,
            'tenant_id' => $tenant->id,
            'employee_identifier' => 'WRONG-3201010101010002',
            'nip' => null,
            'nik' => '3201010101010002',
            'nuptk' => null,
            'employment_status' => 'HONORER',
            'full_name' => 'Guru Identitas Tidak Sesuai',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function provisionLocalInstallation(): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Uji',
            'code' => 'MI-HARDENING',
            'nsm' => '111111111111',
            'npsn' => '12345678',
            'status' => 'ACTIVE',
        ]);

        DB::table('local_installation_identities')->insert([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => str_repeat('a', 64),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        SchoolProfile::create([
            'name' => 'Profil Madrasah Uji',
            'nsm' => '111111111111',
            'npsn' => '12345678',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);

        return $tenant;
    }

    private function createRole(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('roles')->insert([
            'id' => $id,
            'name' => $name,
            'label' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function attachRole(string $userId, string $name): void
    {
        DB::table('role_user')->insert([
            'user_id' => $userId,
            'role_id' => $this->createRole($name),
        ]);
    }

    private function createUser(Tenant $tenant, string $username, string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'name' => 'Pengguna Uji',
            'username' => $username,
            'email' => $email,
            'password' => 'not-used-in-preflight-test',
            'role' => 'STUDENT',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function createUserWithRole(Tenant $tenant, string $roleId, string $username, string $email): string
    {
        $id = $this->createUser($tenant, $username, $email);
        DB::table('role_user')->insert(['role_id' => $roleId, 'user_id' => $id]);

        return $id;
    }

    private function tableCounts(): array
    {
        $tables = [
            'tenants', 'school_profiles', 'local_installation_identities',
            'users', 'roles', 'role_user', 'teacher_profiles', 'student_profiles',
        ];

        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
