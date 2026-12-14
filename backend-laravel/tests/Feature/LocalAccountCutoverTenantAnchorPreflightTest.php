<?php

namespace Tests\Feature;

use App\Models\SchoolProfile;
use App\Models\Tenant;
use Database\Seeders\SystemTenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LocalAccountCutoverTenantAnchorPreflightTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_account_and_profile_history_must_belong_to_the_local_installation_anchor(): void
    {
        $systemTenant = SystemTenantSeeder::seed();
        $localTenant = Tenant::create([
            'name' => 'Madrasah Anchor Lokal',
            'code' => 'MI-ANCHOR-LOCAL',
            'nsm' => '212121212121',
            'npsn' => '21212121',
            'status' => 'ACTIVE',
        ]);

        $installationId = (string) Str::uuid();
        DB::table('local_installation_identities')->insert([
            'tenant_id' => $localTenant->id,
            'installation_id' => $installationId,
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => str_repeat('d', 64),
            'registered_domain' => 'anchor.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        SchoolProfile::create([
            'name' => 'Profil Madrasah Anchor',
            'nsm' => '212121212121',
            'npsn' => '21212121',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);

        $adminRole = $this->createRole('ADMIN_MADRASAH');
        $teacherRole = $this->createRole('GURU');
        $studentRole = $this->createRole('SISWA');

        // Active and soft-deleted users under the reserved System Tenant must not
        // be silently ignored by a local account cutover.
        $this->createUser($systemTenant, $adminRole, 'admin.system.anchor', 'admin.system.anchor@example.test', true);
        $this->createUser($systemTenant, $adminRole, 'admin.system.deleted', 'admin.system.deleted@example.test', false, now());

        $teacherId = $this->createUser($systemTenant, $teacherRole, 'guru.system.anchor', 'guru.system.anchor@example.test', false);
        DB::table('teacher_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $teacherId,
            'tenant_id' => $systemTenant->id,
            'employee_identifier' => '198801012010011241',
            'employment_status' => 'PNS',
            'nip' => '198801012010011241',
            'nik' => null,
            'nuptk' => null,
            'full_name' => 'Guru Sistem Historis',
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => now(),
        ]);

        $studentId = $this->createUser($systemTenant, $studentRole, 'siswa.system.anchor', 'siswa.system.anchor@example.test', false);
        DB::table('student_profiles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $studentId,
            'tenant_id' => $systemTenant->id,
            'nis' => 'NIS-SYSTEM-HISTORY',
            'nisn' => '0098765432',
            'full_name' => 'Siswa Sistem Historis',
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => now(),
        ]);

        $before = $this->tableCounts();
        $exitCode = Artisan::call('local-account:cutover-preflight');
        $output = Artisan::output();
        $after = $this->tableCounts();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('User tenant berbeda dari anchor instalasi lokal', $output);
        $this->assertStringContainsString('Profil Guru tenant berbeda dari anchor instalasi lokal', $output);
        $this->assertStringContainsString('Profil Siswa tenant berbeda dari anchor instalasi lokal', $output);

        foreach ([
            'admin.system.anchor',
            'admin.system.anchor@example.test',
            'admin.system.deleted',
            'admin.system.deleted@example.test',
            'guru.system.anchor',
            'guru.system.anchor@example.test',
            'siswa.system.anchor',
            'siswa.system.anchor@example.test',
            '198801012010011241',
            '0098765432',
            (string) $systemTenant->id,
            (string) $localTenant->id,
            $installationId,
        ] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $output);
        }

        $this->assertSame($before, $after, 'Anchor membership preflight must remain read-only, including soft-deleted history.');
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

    private function createUser(
        Tenant $tenant,
        string $roleId,
        string $username,
        string $email,
        bool $active,
        mixed $deletedAt = null
    ): string {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'name' => 'Pengguna Anchor Uji',
            'username' => $username,
            'email' => $email,
            'password' => 'not-used-in-preflight-test',
            'role' => 'STUDENT',
            'is_active' => $active,
            'deleted_at' => $deletedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('role_user')->insert([
            'role_id' => $roleId,
            'user_id' => $id,
        ]);

        return $id;
    }

    private function tableCounts(): array
    {
        $tables = [
            'tenants',
            'school_profiles',
            'local_installation_identities',
            'users',
            'roles',
            'role_user',
            'teacher_profiles',
            'student_profiles',
        ];

        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
