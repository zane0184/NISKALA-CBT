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

class LocalAccountCutoverPreflightCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_installation_identity_and_missing_active_school_profile_fail_closed_without_writes(): void
    {
        $tenant = $this->provisionInstallation();
        DB::table('local_installation_identities')->where('tenant_id', $tenant->id)->update([
            'installation_id' => 'not-a-uuid',
            'product_code' => 'WRONG-PRODUCT',
        ]);
        DB::table('school_profiles')->update(['deleted_at' => now()]);

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Installation identity/product code/UUID tidak valid', $output);
        $this->assertStringContainsString('SchoolProfile aktif bukan tepat satu', $output);
        $this->assertStringNotContainsString('not-a-uuid', $output);
        $this->assertSame($before, $after, 'Preflight must not mutate invalid installation/profile fixtures.');
    }

    public function test_global_identity_unique_indexes_reject_duplicates_across_legacy_tenants_even_when_history_is_soft_deleted(): void
    {
        $tenantA = $this->provisionInstallation('MI-COVERAGE-A', '111111111111', '12345678');
        $tenantB = $this->createTenant('MI-COVERAGE-B', '222222222222', '87654321');

        $nip = '198801012010011234';
        $nik = '3201010101010001';
        $nuptk = '1234567890123456';
        $nisn = '0012345678';

        $teacherA = $this->createUserWithRole($tenantA, 'GURU', 'guru.a', 'guru.a@example.test');
        $teacherB = $this->createUserWithRole($tenantB, 'GURU', 'guru.b', 'guru.b@example.test');
        $this->createTeacherProfile($tenantA, $teacherA, 'PNS', $nip, null, null, now());
        $this->assertUniqueViolation(
            fn () => $this->createTeacherProfile($tenantB, $teacherB, 'PNS', $nip, null, null),
            'teacher_profiles_nip_global_unique'
        );

        $honorerA = $this->createUserWithRole($tenantA, 'GURU', 'honorer.a', 'honorer.a@example.test');
        $honorerB = $this->createUserWithRole($tenantB, 'GURU', 'honorer.b', 'honorer.b@example.test');
        $this->createTeacherProfile($tenantA, $honorerA, 'HONORER', null, $nik, null, now());
        $this->assertUniqueViolation(
            fn () => $this->createTeacherProfile($tenantB, $honorerB, 'HONORER', null, $nik, null),
            'teacher_profiles_nik_global_unique'
        );

        $nuptkTeacherA = $this->createUserWithRole($tenantA, 'GURU', 'nuptk.a', 'nuptk.a@example.test');
        $nuptkTeacherB = $this->createUserWithRole($tenantB, 'GURU', 'nuptk.b', 'nuptk.b@example.test');
        $this->createTeacherProfile($tenantA, $nuptkTeacherA, 'PNS', '198801012010011235', null, $nuptk, now());
        $this->assertUniqueViolation(
            fn () => $this->createTeacherProfile($tenantB, $nuptkTeacherB, 'PNS', '198801012010011236', null, $nuptk),
            'teacher_profiles_nuptk_global_unique'
        );

        $studentA = $this->createUserWithRole($tenantA, 'SISWA', 'siswa.a', 'siswa.a@example.test');
        $studentB = $this->createUserWithRole($tenantB, 'SISWA', 'siswa.b', 'siswa.b@example.test');
        $this->createStudentProfile($tenantA, $studentA, $nisn, now());
        $this->assertUniqueViolation(
            fn () => $this->createStudentProfile($tenantB, $studentB, $nisn),
            'student_profiles_nisn_global_unique'
        );
    }

    public function test_active_accounts_without_profiles_and_admin_profile_role_mismatch_are_reported(): void
    {
        $tenant = $this->provisionInstallation();

        $this->createUserWithRole($tenant, 'GURU', 'guru.no-profile', 'guru.no-profile@example.test');
        $this->createUserWithRole($tenant, 'SISWA', 'siswa.no-profile', 'siswa.no-profile@example.test');

        $adminId = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', 'admin.has-profile', 'admin.has-profile@example.test');
        $this->createTeacherProfile($tenant, $adminId, 'PNS', '198801012010011234', null, null);

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Akun Guru aktif tanpa profil aktif', $output);
        $this->assertStringContainsString('Akun Siswa aktif tanpa profil aktif', $output);
        $this->assertStringContainsString('Akun Admin memiliki profil Guru/Siswa aktif', $output);
        $this->assertStringContainsString('Profil Guru tidak tepat satu role GURU', $output);
        foreach (['guru.no-profile', 'siswa.no-profile', 'admin.has-profile', 'admin.has-profile@example.test'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $output);
        }
        $this->assertSame($before, $after, 'Relationship preflight must remain read-only.');
    }

    public function test_zero_role_and_multiple_allowed_roles_are_reported_without_pii(): void
    {
        $tenant = $this->provisionInstallation();

        $this->createUserWithoutRole($tenant, 'no.role.user', 'no.role@example.test');
        $multiRoleId = $this->createUserWithoutRole($tenant, 'multi.allowed', 'multi.allowed@example.test');
        $this->attachRole($multiRoleId, 'ADMIN_MADRASAH');
        $this->attachRole($multiRoleId, 'GURU');

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Akun memiliki jumlah role bukan satu', $output);
        $this->assertStringNotContainsString('no.role.user', $output);
        $this->assertStringNotContainsString('multi.allowed', $output);
        $this->assertStringNotContainsString('no.role@example.test', $output);
        $this->assertStringNotContainsString('multi.allowed@example.test', $output);
        $this->assertSame($before, $after, 'Role preflight must remain read-only.');
    }

    public function test_case_and_whitespace_normalized_global_username_and_email_collisions_are_reported(): void
    {
        $tenantA = $this->provisionInstallation('MI-CANONICAL-A', '333333333333', '33333333');
        $tenantB = $this->createTenant('MI-CANONICAL-B', '444444444444', '44444444');

        $this->createUserWithRole($tenantA, 'ADMIN_MADRASAH', ' Admin.Trim ', ' Shared.Email@example.test ');
        $this->createUserWithRole($tenantB, 'ADMIN_MADRASAH', 'admin.trim', 'shared.email@example.test');

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Kelompok username duplikat global', $output);
        $this->assertStringContainsString('Kelompok email duplikat global', $output);
        $this->assertStringContainsString('Username Admin tidak canonical', $output);
        $this->assertStringNotContainsString('Admin.Trim', $output);
        $this->assertStringNotContainsString('Shared.Email@example.test', $output);
        $this->assertSame($before, $after, 'Canonical collision preflight must remain read-only.');
    }

    public function test_soft_deleted_only_local_tenant_fails_anchor_preflight_without_writes(): void
    {
        $tenant = $this->provisionInstallation();
        DB::table('tenants')->where('id', $tenant->id)->update(['deleted_at' => now()]);

        $installationId = (string) DB::table('local_installation_identities')
            ->where('tenant_id', $tenant->id)
            ->value('installation_id');
        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Tenant legacy anchor bukan tepat satu atau tidak cocok', $output);
        $this->assertStringNotContainsString((string) $tenant->id, $output);
        $this->assertStringNotContainsString($installationId, $output);
        $this->assertSame($before, $after, 'Anchor preflight must remain read-only for a soft-deleted tenant.');
    }

    public function test_multiple_non_system_tenants_fail_anchor_preflight_without_writes(): void
    {
        $tenant = $this->provisionInstallation();
        $this->createTenant('MI-ANCHOR-SECOND', '666666666666', '66666666');

        $installationId = (string) DB::table('local_installation_identities')
            ->where('tenant_id', $tenant->id)
            ->value('installation_id');
        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Tenant legacy anchor bukan tepat satu atau tidak cocok', $output);
        $this->assertStringNotContainsString((string) $tenant->id, $output);
        $this->assertStringNotContainsString($installationId, $output);
        $this->assertSame($before, $after, 'Anchor preflight must remain read-only when multiple local tenants exist.');
    }

    public function test_inactive_only_local_tenant_fails_anchor_preflight_without_writes(): void
    {
        $tenant = $this->provisionInstallation();
        DB::table('tenants')->where('id', $tenant->id)->update(['status' => 'INACTIVE']);

        $installationId = (string) DB::table('local_installation_identities')
            ->where('tenant_id', $tenant->id)
            ->value('installation_id');
        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Tenant legacy anchor bukan tepat satu atau tidak cocok', $output);
        $this->assertStringNotContainsString((string) $tenant->id, $output);
        $this->assertStringNotContainsString($installationId, $output);
        $this->assertSame($before, $after, 'Anchor preflight must remain read-only for an inactive tenant.');
    }

    public function test_installation_identity_for_soft_deleted_tenant_does_not_match_the_only_live_tenant(): void
    {
        $identityTenant = $this->provisionInstallation('MI-ANCHOR-IDENTITY', '777777777777', '77777777');
        $liveTenant = $this->createTenant('MI-ANCHOR-LIVE', '888888888888', '88888888');
        DB::table('tenants')->where('id', $identityTenant->id)->update(['deleted_at' => now()]);

        $installationId = (string) DB::table('local_installation_identities')
            ->where('tenant_id', $identityTenant->id)
            ->value('installation_id');
        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Tenant legacy anchor bukan tepat satu atau tidak cocok', $output);
        $this->assertStringNotContainsString((string) $identityTenant->id, $output);
        $this->assertStringNotContainsString((string) $liveTenant->id, $output);
        $this->assertStringNotContainsString($installationId, $output);
        $this->assertSame($before, $after, 'Anchor preflight must remain read-only when identity points to a soft-deleted tenant.');
    }

    public function test_system_tenant_only_does_not_satisfy_local_tenant_anchor(): void
    {
        $systemTenant = \Database\Seeders\SystemTenantSeeder::seed();

        DB::table('local_installation_identities')->insert([
            'tenant_id' => $systemTenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'system-key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => str_repeat('c', 64),
            'registered_domain' => 'system.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        SchoolProfile::create([
            'name' => 'Profil Anchor System Only',
            'nsm' => '919191919191',
            'npsn' => '91919191',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Tenant legacy anchor bukan tepat satu atau tidak cocok', $output);
        $this->assertStringNotContainsString((string) $systemTenant->id, $output);
        $this->assertSame($before, $after, 'System-only anchor preflight must remain read-only.');
    }

    public function test_school_profile_global_nsm_and_npsn_unique_indexes_reject_duplicates_including_soft_deleted_rows(): void
    {
        $this->provisionInstallation('MI-UNIQUE-IDENTITY', '929292929292', '92929292');
        DB::table('school_profiles')
            ->where('nsm', '929292929292')
            ->update(['deleted_at' => now()]);

        $before = $this->tableCounts();

        try {
            SchoolProfile::create([
                'name' => 'Duplicate NSM',
                'nsm' => '929292929292',
                'npsn' => '92929293',
                'status' => 'ACTIVE',
                'migration_source_id' => (string) Str::uuid(),
            ]);
            $this->fail('Global unique NSM index should reject duplicate NSM even when the old profile is soft-deleted.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('school_profiles_nsm_unique', $exception->getMessage());
        }

        try {
            SchoolProfile::create([
                'name' => 'Duplicate NPSN',
                'nsm' => '929292929293',
                'npsn' => '92929292',
                'status' => 'ACTIVE',
                'migration_source_id' => (string) Str::uuid(),
            ]);
            $this->fail('Global unique NPSN index should reject duplicate NPSN even when the old profile is soft-deleted.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('school_profiles_npsn_unique', $exception->getMessage());
        }

        $this->assertSame($before, $this->tableCounts(), 'Rejected NSM/NPSN duplicates must not persist.');
    }

    public function test_admin_with_student_profile_is_reported_without_pii_or_writes(): void
    {
        $tenant = $this->provisionInstallation('MI-RELATION-OWNER', '121212121212', '12121212');

        $adminId = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', 'admin.student.profile', 'admin.student.profile@example.test');
        $this->createStudentProfile($tenant, $adminId, '0012345679');

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Profil Siswa tidak tepat satu role SISWA', $output);
        $this->assertStringContainsString('Akun Admin memiliki profil Guru/Siswa aktif', $output);
        foreach (['admin.student.profile', 'admin.student.profile@example.test'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $output);
        }
        $this->assertSame($before, $after, 'Profile relationship preflight must remain read-only.');
    }

    public function test_composite_user_tenant_foreign_keys_reject_cross_tenant_teacher_and_student_profiles(): void
    {
        $userTenant = $this->provisionInstallation('MI-RELATION-USER', '141414141414', '14141414');
        $otherTenant = $this->createTenant('MI-RELATION-OTHER', '151515151515', '15151515');

        $teacherId = $this->createUserWithRole($userTenant, 'GURU', 'guru.cross.tenant', 'guru.cross.tenant@example.test');
        $studentId = $this->createUserWithRole($userTenant, 'SISWA', 'siswa.cross.tenant', 'siswa.cross.tenant@example.test');

        $before = $this->tableCounts();

        try {
            $this->createTeacherProfile($otherTenant, $teacherId, 'PNS', '198801012010011237', null, null);
            $this->fail('Composite user/tenant FK should reject a cross-tenant TeacherProfile.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('teacher_profiles_user_tenant_fk', $exception->getMessage());
        }

        try {
            $this->createStudentProfile($otherTenant, $studentId, '0012345681');
            $this->fail('Composite user/tenant FK should reject a cross-tenant StudentProfile.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('student_profiles_user_tenant_fk', $exception->getMessage());
        }

        $this->assertSame($before, $this->tableCounts(), 'Rejected cross-tenant profile inserts must not persist.');
    }

    public function test_same_user_with_active_teacher_and_student_profiles_is_reported(): void
    {
        $tenant = $this->provisionInstallation('MI-DUAL-PROFILE', '141414141414', '14141414');
        $userId = $this->createUserWithRole($tenant, 'GURU', 'guru.dual.profile', 'guru.dual.profile@example.test');

        $this->createTeacherProfile($tenant, $userId, 'PNS', '198801012010011236', null, null);
        $this->createStudentProfile($tenant, $userId, '0012345680');

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('User memiliki profil Guru dan Siswa aktif sekaligus', $output);
        $this->assertStringContainsString('Profil Siswa tidak tepat satu role SISWA', $output);
        $this->assertStringNotContainsString('guru.dual.profile', $output);
        $this->assertStringNotContainsString('guru.dual.profile@example.test', $output);
        $this->assertSame($before, $after, 'Dual-profile preflight must remain read-only.');
    }

    public function test_multiple_active_and_historical_profiles_per_user_are_reported(): void
    {
        $tenant = $this->provisionInstallation('MI-MULTI-PROFILE', '151515151515', '15151515');
        $teacherId = $this->createUserWithRole($tenant, 'GURU', 'guru.multi.profile', 'guru.multi.profile@example.test');
        $studentId = $this->createUserWithRole($tenant, 'SISWA', 'siswa.multi.profile', 'siswa.multi.profile@example.test');

        $this->createTeacherProfile($tenant, $teacherId, 'PNS', '198801012010011237', null, null);
        $this->createTeacherProfile($tenant, $teacherId, 'PNS', '198801012010011238', null, null);
        $this->createTeacherProfile($tenant, $teacherId, 'PNS', '198801012010011239', null, null, now());

        $this->createStudentProfile($tenant, $studentId, '0012345681');
        $this->createStudentProfile($tenant, $studentId, '0012345682');
        $this->createStudentProfile($tenant, $studentId, '0012345683', now());

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('User memiliki profil Guru aktif lebih dari satu', $output);
        $this->assertStringContainsString('User memiliki profil Siswa aktif lebih dari satu', $output);
        $this->assertStringContainsString('User memiliki histori profil Guru lebih dari satu', $output);
        $this->assertStringContainsString('User memiliki histori profil Siswa lebih dari satu', $output);
        foreach (['guru.multi.profile', 'siswa.multi.profile', 'guru.multi.profile@example.test', 'siswa.multi.profile@example.test'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $output);
        }
        $this->assertSame($before, $after, 'Multiple-profile preflight must remain read-only.');
    }

    public function test_active_profile_linked_to_inactive_user_is_not_separately_classified_by_current_preflight(): void
    {
        $tenant = $this->provisionInstallation('MI-INACTIVE-USER-PROFILE', '161616161616', '16161616');
        $userId = $this->createUserWithRole($tenant, 'GURU', 'guru.inactive.account', 'guru.inactive.account@example.test');
        $this->createTeacherProfile($tenant, $userId, 'PNS', '198801012010011240', null, null);
        DB::table('users')->where('id', $userId)->update(['is_active' => false]);

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Preflight akun lokal lulus untuk pemeriksaan yang dicakup', $output);
        $this->assertStringNotContainsString('guru.inactive.account', $output);
        $this->assertStringNotContainsString('guru.inactive.account@example.test', $output);
        $this->assertSame($before, $after, 'Inactive-user profile semantics must be read-only.');
    }

    private function provisionInstallation(
        string $code = 'MI-COVERAGE',
        string $nsm = '555555555555',
        string $npsn = '55555555'
    ): Tenant {
        $tenant = $this->createTenant($code, $nsm, $npsn);

        DB::table('local_installation_identities')->insert([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => str_repeat('b', 64),
            'registered_domain' => 'coverage.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        SchoolProfile::create([
            'name' => 'Profil ' . $code,
            'nsm' => $nsm,
            'npsn' => $npsn,
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);

        return $tenant;
    }

    private function createTenant(string $code, string $nsm, string $npsn): Tenant
    {
        return Tenant::create([
            'name' => 'Madrasah ' . $code,
            'code' => $code,
            'nsm' => $nsm,
            'npsn' => $npsn,
            'status' => 'ACTIVE',
        ]);
    }

    private function createRole(string $name): string
    {
        $existingId = DB::table('roles')->where('name', $name)->value('id');

        if ($existingId !== null) {
            return (string) $existingId;
        }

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

    private function createUserWithRole(Tenant $tenant, string $role, string $username, string $email): string
    {
        $id = $this->createUserWithoutRole($tenant, $username, $email);
        $this->attachRole($id, $role);

        return $id;
    }

    private function assertUniqueViolation(callable $callback, string $indexName): void
    {
        try {
            $callback();
            $this->fail("Expected global unique index {$indexName} to reject the duplicate.");
        } catch (QueryException $exception) {
            $this->assertStringContainsString($indexName, $exception->getMessage());
        }
    }

    private function createUserWithoutRole(Tenant $tenant, string $username, string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'name' => 'Pengguna Coverage',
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

    private function createTeacherProfile(
        Tenant $tenant,
        string $userId,
        string $employmentStatus,
        ?string $nip,
        ?string $nik,
        ?string $nuptk,
        mixed $deletedAt = null
    ): void {
        $employeeIdentifier = $employmentStatus === 'HONORER' ? $nik : $nip;

        DB::table('teacher_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'tenant_id' => $tenant->id,
            'employee_identifier' => $employeeIdentifier,
            'nip' => $nip,
            'nik' => $nik,
            'nuptk' => $nuptk,
            'employment_status' => $employmentStatus,
            'full_name' => 'Guru Coverage',
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => $deletedAt,
        ]);
    }

    private function createStudentProfile(Tenant $tenant, string $userId, string $nisn, mixed $deletedAt = null): void
    {
        DB::table('student_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'tenant_id' => $tenant->id,
            'nis' => 'NIS-COVERAGE',
            'nisn' => $nisn,
            'full_name' => 'Siswa Coverage',
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => $deletedAt,
        ]);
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
