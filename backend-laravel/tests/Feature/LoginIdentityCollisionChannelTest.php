<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\LocalInstallationIdentity;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ambiguous login identifiers and disallowed role cardinality must fail closed
 * on both web and API channels before a session or personal access token exists.
 */
class LoginIdentityCollisionChannelTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.testing_bypass' => true]);
        $this->tenant = Tenant::factory()->create();
        $this->setTenantContext($this->tenant);

        LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => hash('sha256', 'test-public-key'),
            'registered_domain' => 'login-collision.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
        ]);

        SchoolProfile::create([
            'name' => 'Madrasah Login Collision Test',
            'nsm' => '918273645120',
            'npsn' => '91827364',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_web_login_rejects_admin_username_that_collides_with_teacher_nip_without_authenticating_either_account(): void
    {
        $nip = '198801012010011299';
        $admin = $this->createUserWithRole('ADMIN_MADRASAH', $nip, 'admin.collision@example.test');
        $teacher = $this->createUserWithRole('GURU', 'guru.collision', 'guru.collision@example.test');
        $this->createTeacherProfile($teacher, 'PNS', $nip, null);

        $response = $this->from('/login')->post('/login', [
            'identifier' => $nip,
            'password' => 'valid-test-password',
        ]);

        $response->assertRedirect('/login')
            ->assertSessionHasErrors('identifier');
        $this->assertGuest();
        $this->assertNull($admin->fresh()->last_login_at);
        $this->assertNull($teacher->fresh()->last_login_at);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $teacher->id)->count());
    }

    public function test_api_login_rejects_admin_username_that_collides_with_teacher_nip_without_issuing_sanctum_token(): void
    {
        $nip = '198801012010011298';
        $admin = $this->createUserWithRole('ADMIN_MADRASAH', $nip, 'admin.api.collision@example.test');
        $teacher = $this->createUserWithRole('GURU', 'guru.api.collision', 'guru.api.collision@example.test');
        $this->createTeacherProfile($teacher, 'PNS', $nip, null);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => $nip,
            'password' => 'valid-test-password',
            'device_name' => 'login-collision-regression',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('identifier');
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $admin->id)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $teacher->id)->count());
        $this->assertNull($admin->fresh()->last_login_at);
        $this->assertNull($teacher->fresh()->last_login_at);
    }

    public function test_web_and_api_login_reject_an_account_with_multiple_allowed_roles(): void
    {
        $user = $this->createUserWithRole('ADMIN_MADRASAH', 'admin.multi.role', 'admin.multi.role@example.test');
        $guruRole = Role::query()->firstOrCreate(
            ['name' => 'GURU'],
            ['label' => 'Guru']
        );
        $user->roles()->attach($guruRole->id);

        $web = $this->from('/login')->post('/login', [
            'identifier' => 'admin.multi.role',
            'password' => 'valid-test-password',
        ]);
        $web->assertRedirect('/login')->assertSessionHasErrors('identifier');
        $this->assertGuest();

        $api = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'admin.multi.role',
            'password' => 'valid-test-password',
            'device_name' => 'multi-role-regression',
        ]);
        $api->assertUnprocessable()->assertJsonValidationErrors('identifier');

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->assertNull($user->fresh()->last_login_at);
    }

    private function setTenantContext(Tenant $tenant): void
    {
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);
    }

    private function createUserWithRole(string $roleName, string $username, string $email): User
    {
        $this->setTenantContext($this->tenant);
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['label' => $roleName]
        );

        $user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pengguna ' . $roleName,
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('valid-test-password'),
        ]);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function createTeacherProfile(User $teacher, string $status, ?string $nip, ?string $nik): void
    {
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'employment_status' => $status,
            'nip' => $nip,
            'nik' => $nik,
            'nuptk' => null,
            'employee_identifier' => $status === 'HONORER' ? $nik : $nip,
            'full_name' => $teacher->name,
        ]);
    }
}
