<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\UserManagement;
use App\Models\Announcement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LoginIdentityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PengawasMadrasahRolePortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_pengawas_account_and_pengawas_can_use_executive_portal_only(): void
    {
        $this->withoutMiddleware();

        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->setTenantId((string) $tenant->id);
        TenantContext::getInstance()?->setTenantId((string) $tenant->id);

        $adminRole = Role::updateOrCreate(['name' => 'ADMIN_MADRASAH'], ['label' => 'Admin Madrasah']);
        $pengawasRole = Role::updateOrCreate(
            ['name' => 'PENGAWAS_MADRASAH'],
            ['label' => 'Pengawas Madrasah']
        );
        $permission = Permission::firstOrCreate(
            ['name' => 'user.manage'],
            ['label' => 'Kelola Akun Pengguna']
        );
        $adminRole->permissions()->syncWithoutDetaching([$permission->id]);

        $admin = User::create([
            'name' => 'Admin Uji',
            'username' => 'admin-uji',
            'email' => 'admin-uji@example.test',
            'password' => Hash::make('Password123!'),
        ]);
        $admin->roles()->sync([$adminRole->id]);

        Livewire::actingAs($admin)
            ->test(UserManagement::class)
            ->set('name', 'Pengawas Uji')
            ->set('username', 'pengawas-uji')
            ->set('email', 'pengawas-uji@example.test')
            ->set('password', 'Password123!')
            ->set('selectedRole', 'PENGAWAS_MADRASAH')
            ->call('createUser')
            ->assertHasNoErrors();

        $pengawas = User::query()->where('username', 'pengawas-uji')->firstOrFail();
        $this->assertTrue($pengawas->hasExactRole('PENGAWAS_MADRASAH'));
        $this->assertSame('Pengawas Madrasah', $pengawasRole->fresh()->label);
        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $pengawas->id]);
        $this->assertDatabaseMissing('student_profiles', ['user_id' => $pengawas->id]);

        $resolver = Mockery::mock(LoginIdentityResolver::class);
        $resolver->shouldReceive('resolve')->once()->with('pengawas-uji')->andReturn($pengawas);
        $this->app->instance(LoginIdentityResolver::class, $resolver);

        $this->post('/login', [
            'identifier' => 'pengawas-uji',
            'password' => 'Password123!',
        ])->assertRedirect(route('kamad.dashboard'));

        $this->get('/kamad/dashboard')
            ->assertOk()
            ->assertSee('Pengawas Madrasah');

        $this->post('/kamad/announcements', [
            'message' => 'Informasi running text dari Pengawas Madrasah',
            'target_audience' => Announcement::AUDIENCE_ALL,
            'is_active' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('announcements', [
            'message' => 'Informasi running text dari Pengawas Madrasah',
            'target_audience' => Announcement::AUDIENCE_ALL,
            'created_by' => $pengawas->id,
        ]);

        $this->get('/admin/dashboard')->assertForbidden();
        $this->get('/guru/dashboard')->assertForbidden();
    }
}
