<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Tests\TestCase;

class RootLoginPageTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }
    public function test_guest_visiting_root_sees_the_madrasah_login_page(): void
    {
        Auth::shouldReceive('check')->once()->andReturnFalse();

        $response = $this->get('/');

        $response->assertOk();
        $response->assertViewIs('auth.login');
        $response->assertSee('USERNAME');
        $response->assertSee('Masukkan username');
        $response->assertDontSee('Username Admin / NIP / NIK / NISN');
        $response->assertDontSee('Admin: username');
        $response->assertSee('Masuk dengan Sidik Jari / PIN Perangkat');
    }

    public function test_authenticated_admin_visiting_root_is_redirected_to_dashboard(): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('hasExactlyOneOfRoles')
            ->once()
            ->with(['ADMIN_MADRASAH', 'GURU', 'SISWA', 'KAMAD', 'PENGAWAS_MADRASAH'])
            ->andReturnTrue();
        $user->shouldReceive('hasExactRole')
            ->once()
            ->with('ADMIN_MADRASAH')
            ->andReturnTrue();

        Auth::shouldReceive('check')->once()->andReturnTrue();
        Auth::shouldReceive('user')->once()->andReturn($user);

        $response = $this->get('/');

        $response->assertRedirect('/admin/dashboard');
    }

    public function test_system_status_page_remains_available_separately(): void
    {
        $response = $this->get('/system-status');

        $response->assertOk();
        $response->assertSee('Status Layanan Sistem CBT Madrasah');
        $response->assertDontSee('Tenant Isolation');
        $response->assertDontSee('aplikasi Android siswa');
    }
}
