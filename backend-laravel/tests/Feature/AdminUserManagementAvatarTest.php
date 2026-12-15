<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\UserManagement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUserManagementAvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();

        parent::tearDown();
    }

    public function test_user_photos_render_for_admin_teacher_and_student_roles(): void
    {
        [$admin] = $this->createAuthorizedAdmin();
        $this->mockAvatarUrls();

        $accounts = [
            ['name' => 'Admin Pengelola', 'role' => 'ADMIN_MADRASAH', 'avatar_path' => 'admin-avatar.jpg'],
            ['name' => 'Kepala Madrasah', 'role' => 'KAMAD', 'avatar_path' => null],
            ['name' => 'Pengawas Madrasah', 'role' => 'PENGAWAS_MADRASAH', 'avatar_path' => null],
            ['name' => 'Guru Pengajar', 'role' => 'GURU', 'avatar_path' => 'teacher-avatar.jpg'],
            ['name' => 'Siswa Belajar', 'role' => 'SISWA', 'avatar_path' => 'student-avatar.jpg'],
        ];

        foreach ($accounts as $account) {
            $user = User::factory()->create([
                'name' => $account['name'],
                'avatar_path' => $account['avatar_path'],
            ]);
            $role = Role::firstOrCreate(
                ['name' => $account['role']],
                ['label' => str_replace('_', ' ', $account['role'])]
            );
            $user->roles()->attach($role->id);
        }

        $this->actingAs($admin);

        $component = Livewire::test(UserManagement::class)->assertOk();
        foreach (['admin-avatar.jpg', 'teacher-avatar.jpg', 'student-avatar.jpg'] as $avatar) {
            $component->assertSee('https://avatars.test/' . $avatar);
        }

        $component->assertSee('<img', false)
            ->assertSee('alt="Admin Pengelola"', false)
            ->assertSee('alt="Guru Pengajar"', false)
            ->assertSee('alt="Siswa Belajar"', false);
    }

    public function test_accounts_without_photos_render_clean_name_initials_and_photo_error_fallback(): void
    {
        [$admin] = $this->createAuthorizedAdmin();
        $this->mockAvatarUrls();

        $user = User::factory()->create([
            'name' => 'Siti Aminah',
            'email' => null,
            'avatar_path' => null,
        ]);
        $role = Role::firstOrCreate(['name' => 'SISWA'], ['label' => 'Siswa']);
        $user->roles()->attach($role->id);

        // A separate account with a photo URL exercises the broken-image fallback.
        $userWithPhoto = User::factory()->create([
            'name' => 'Rina Putri',
            'email' => null,
            'avatar_path' => 'broken-avatar.jpg',
        ]);
        $userWithPhoto->roles()->attach($role->id);

        $this->actingAs($admin);

        Livewire::test(UserManagement::class)
            ->assertOk()
            ->assertSee('SA')
            ->assertSee('Email belum diisi')
            // Blade HTML-escapes quotes inside the inline event attribute.
            // Assert its behavior markers rather than the pre-escaped source string.
            ->assertSee('onerror=', false)
            ->assertSee('nextElementSibling', false)
            ->assertSee('rounded-full flex items-center justify-center text-xs font-bold uppercase', false);
    }

    /**
     * @return array{0: User, 1: Tenant}
     */
    private function createAuthorizedAdmin(): array
    {
        $tenant = Tenant::factory()->create();
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $permission = Permission::firstOrCreate(
            ['name' => 'user.manage'],
            ['label' => 'Kelola pengguna']
        );
        $role = Role::firstOrCreate(
            ['name' => 'ADMIN_MADRASAH'],
            ['label' => 'Admin Madrasah']
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        $admin = User::factory()->create(['name' => 'Admin Penguji']);
        $admin->roles()->attach($role->id);

        return [$admin, $tenant];
    }

    private function mockAvatarUrls(): void
    {
        $resolver = \Mockery::mock(UserAvatarService::class);
        $resolver->shouldReceive('publicUrl')
            ->andReturnUsing(fn (?string $path): ?string => $path
                ? 'https://avatars.test/' . basename($path)
                : null);

        $this->app->instance(UserAvatarService::class, $resolver);
    }
}
