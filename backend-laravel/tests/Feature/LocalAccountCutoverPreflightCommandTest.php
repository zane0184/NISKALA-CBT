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

class LocalAccountCutoverPreflightCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_read_only_preflight_passes_for_one_valid_local_installation(): void
    {
        $tenant = $this->createTenant('MI-LOCAL-A', '111111111111', '12345678');
        $this->createInstallationIdentity($tenant);
        $this->createSchoolProfile($tenant);
        $adminRoleId = $this->createRole('ADMIN_MADRASAH');
        $username = 'admin.local.test';
        $email = 'admin.local@example.test';
        $this->createUser($tenant, $adminRoleId, $username, $email);

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Preflight akun lokal lulus', $output);
        $this->assertStringNotContainsString($username, $output);
        $this->assertStringNotContainsString($email, $output);
        $this->assertSame($before, $after, 'Read-only preflight must not mutate database rows.');
    }

    public function test_global_username_and_email_unique_indexes_reject_duplicates_across_legacy_tenants(): void
    {
        $tenantA = $this->createTenant('MI-LOCAL-A', '111111111111', '12345678');
        $tenantB = $this->createTenant('MI-LOCAL-B', '222222222222', '87654321');
        $adminRoleId = $this->createRole('ADMIN_MADRASAH');

        $this->createUser($tenantA, $adminRoleId, 'admin.same', 'first@example.test');
        $this->assertUniqueViolation(
            fn () => $this->createUser($tenantB, $adminRoleId, 'admin.same', 'second@example.test'),
            'users_username_global_unique'
        );

        $this->createUser($tenantA, $adminRoleId, 'admin.email.a', 'same@example.test');
        $this->assertUniqueViolation(
            fn () => $this->createUser($tenantB, $adminRoleId, 'admin.email.b', 'same@example.test'),
            'users_email_global_unique'
        );
    }

    public function test_login_candidate_collision_between_admin_username_and_teacher_nip_is_reported(): void
    {
        $tenant = $this->createTenant('MI-LOCAL-A', '111111111111', '12345678');
        $this->createInstallationIdentity($tenant);
        $this->createSchoolProfile($tenant);

        $adminRoleId = $this->createRole('ADMIN_MADRASAH');
        $teacherRoleId = $this->createRole('GURU');
        $nip = '198801012010011234';

        $this->createUser($tenant, $adminRoleId, $nip, 'admin.collision@example.test');
        $teacherUserId = $this->createUser($tenant, $teacherRoleId, 'guru.collision', 'guru.collision@example.test');

        DB::table('teacher_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $teacherUserId,
            'tenant_id' => $tenant->id,
            'employee_identifier' => $nip,
            'nip' => $nip,
            'nik' => null,
            'nuptk' => null,
            'employment_status' => 'PNS',
            'full_name' => 'Guru Pengujian',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Collision kandidat login lintas role', $output);
        $this->assertStringNotContainsString($nip, $output);
        $this->assertStringNotContainsString('admin.collision@example.test', $output);
        $this->assertStringNotContainsString('guru.collision@example.test', $output);
    }

    public function test_multiple_installation_identities_and_active_school_profiles_fail_closed(): void
    {
        $tenant = $this->createTenant('MI-LOCAL-A', '111111111111', '12345678');
        $this->createInstallationIdentity($tenant, 'CBT-MI');
        $this->createInstallationIdentity($tenant, 'CBT-OTHER');
        $this->createSchoolProfile($tenant, 'Profil Lokal A', '111111111111', '12345678');
        $this->createSchoolProfile($tenant, 'Profil Lokal B', '222222222222', '87654321');

        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('LocalInstallationIdentity tidak tepat satu', $output);
        $this->assertStringContainsString('SchoolProfile aktif bukan tepat satu', $output);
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

    private function createInstallationIdentity(Tenant $tenant, ?string $productCode = null): void
    {
        $now = now();
        DB::table('local_installation_identities')->insert([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => str_repeat('a', 64),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => $productCode ?? (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createSchoolProfile(
        Tenant $tenant,
        string $name = 'Profil Madrasah Lokal',
        ?string $nsm = null,
        ?string $npsn = null
    ): void {
        SchoolProfile::create([
            'name' => $name,
            'nsm' => $nsm ?? $tenant->nsm,
            'npsn' => $npsn ?? $tenant->npsn,
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);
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

    private function createUser(Tenant $tenant, string $roleId, string $username, string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'name' => 'Pengguna Pengujian',
            'username' => $username,
            'email' => $email,
            'password' => 'not-used-in-preflight-test',
            'role' => 'STUDENT',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('role_user')->insert([
            'role_id' => $roleId,
            'user_id' => $id,
        ]);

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

    private function tableCounts(): array
    {
        return [
            'tenants' => DB::table('tenants')->count(),
            'school_profiles' => DB::table('school_profiles')->count(),
            'local_installation_identities' => DB::table('local_installation_identities')->count(),
            'users' => DB::table('users')->count(),
            'roles' => DB::table('roles')->count(),
            'role_user' => DB::table('role_user')->count(),
            'teacher_profiles' => DB::table('teacher_profiles')->count(),
            'student_profiles' => DB::table('student_profiles')->count(),
        ];
    }
}
