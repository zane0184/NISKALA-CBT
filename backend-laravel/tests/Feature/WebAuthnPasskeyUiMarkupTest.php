<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WebAuthnPasskeyUiMarkupTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.testing_bypass' => true]);
        $this->tenantId = TenantContext::resolveDefaultTenantId();
        app(TenantContext::class)->setTenantId($this->tenantId);
        TenantContext::getInstance()?->setTenantId($this->tenantId);
    }

    public function test_login_page_renders_optional_passkey_login_without_replacing_password_form(): void
    {
        $response = $this->get('/login');

        $response->assertOk()
            ->assertSee('name="identifier"', false)
            ->assertSee('name="password"', false)
            ->assertSee('Masuk dengan Sidik Jari / PIN Perangkat')
            ->assertSee('publicKey', false);

        $this->assertContainsPasskeyEndpoint($response, '/passkeys/login/options');
        $this->assertContainsPasskeyEndpoint($response, '/passkeys/login');
    }

    public function test_teacher_profile_renders_passkey_registration_and_device_management(): void
    {
        $user = $this->createUserWithRole('GURU');
        TeacherProfile::query()->create([
            'user_id' => $user->id,
            'employee_identifier' => '198801012010011201',
            'nip' => '198801012010011201',
            'full_name' => $user->name,
        ]);

        $response = $this->actingAs($user)->get('/guru/profil');

        $response->assertOk()
            ->assertSee('Keamanan &amp; Login Cepat', false)
            ->assertSee('Daftarkan Perangkat Ini')
            ->assertSee('data-passkey-delete', false);

        $this->assertContainsPasskeyEndpoint($response, '/passkeys/register/options');
        $this->assertContainsPasskeyEndpoint($response, '/passkeys/register');
    }

    public function test_student_profile_renders_passkey_registration_and_device_management(): void
    {
        $user = $this->createUserWithRole('SISWA');
        StudentProfile::query()->create([
            'user_id' => $user->id,
            'nisn' => '0012345678',
            'full_name' => $user->name,
        ]);

        $response = $this->actingAs($user)->get('/student/profile');

        $response->assertOk()
            ->assertSee('Login Cepat Perangkat')
            ->assertSee('Daftarkan Sidik Jari / PIN HP Ini')
            ->assertSee('data-student-passkey-delete', false);

        $this->assertContainsPasskeyEndpoint($response, '/passkeys/register/options');
        $this->assertContainsPasskeyEndpoint($response, '/passkeys/register');
    }

    private function assertContainsPasskeyEndpoint(TestResponse $response, string $endpoint): void
    {
        $normalized = preg_replace('/\\\\+/', '/', html_entity_decode($response->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $normalized = preg_replace('#/+#', '/', (string) $normalized);

        $this->assertStringContainsString($endpoint, (string) $normalized);
    }

    private function createUserWithRole(string $roleName): User
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['label' => $roleName]
        );

        $user = User::factory()->create();
        $user->forceFill(['is_active' => true, 'tenant_id' => $this->tenantId])->save();
        $user->roles()->sync([$role->id]);

        return $user->fresh();
    }
}
