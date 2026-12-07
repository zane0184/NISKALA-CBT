<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\CurriculumRegistryManagement;
use App\Livewire\Admin\UserManagement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUatFixesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.testing_bypass' => true]);

        $this->tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $this->tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $labels = [
            'ADMIN_MADRASAH' => 'Admin Madrasah',
            'KAMAD' => 'Kepala Madrasah',
            'PENGAWAS_MADRASAH' => 'Pengawas Madrasah',
            'GURU' => 'Guru',
            'SISWA' => 'Siswa',
        ];

        foreach ($labels as $name => $label) {
            Role::firstOrCreate(['name' => $name], ['label' => $label]);
        }

        $userPermission = Permission::firstOrCreate(
            ['name' => 'user.manage'],
            ['label' => 'Kelola Akun Pengguna']
        );
        $registryPermission = Permission::firstOrCreate(
            ['name' => 'curriculum.registry.manage'],
            ['label' => 'Kelola Registry Kurikulum']
        );
        $profilePermission = Permission::firstOrCreate(
            ['name' => 'tenant.manage'],
            ['label' => 'Kelola Profil Madrasah']
        );

        $adminRole = Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail();
        $adminRole->permissions()->syncWithoutDetaching([$userPermission->id, $registryPermission->id, $profilePermission->id]);

        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->admin->roles()->sync([$adminRole->id]);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_proxy_https_announcement_layout_and_attempt_recovery_navigation_contracts(): void
    {
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));
        $routes = file_get_contents(base_path('routes/web.php'));
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertIsString($bootstrap);
        $this->assertStringContainsString('$middleware->trustProxies(', $bootstrap);
        $this->assertStringContainsString("at: '*'", $bootstrap);
        $this->assertStringContainsString('HEADER_X_FORWARDED_PROTO', $bootstrap);
        $this->assertStringContainsString('HEADER_X_FORWARDED_HOST', $bootstrap);

        $this->assertIsString($routes);
        $this->assertStringContainsString("view('announcements.manage'", $routes);
        $this->assertStringContainsString("new HtmlString($content->render())", $routes);
        $this->assertStringContainsString("name('admin.student-attempt-recovery')", $routes);

        $this->assertIsString($layout);
        $this->assertSame(2, substr_count($layout, 'href="/admin/student-attempt-recovery"'));
        $this->assertGreaterThanOrEqual(2, substr_count($layout, "hasPermission('exam.attempt.recover')"));
        $this->assertStringContainsString('Pemulihan Attempt', $layout);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->actingAs($this->admin)
            ->get('/admin/announcements')
            ->assertOk()
            ->assertSee('<!DOCTYPE html>', false)
            ->assertSee('Pengumuman Running Text');
        $this->assertTrue(request()->isSecure(), 'Forwarded HTTPS must be trusted for the current proxy request.');
    }

    public function test_shared_portal_layout_exposes_responsive_sidebar_toggle_and_official_executive_labels(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertIsString($layout);
        $this->assertStringContainsString('id="app-portal-sidebar"', $layout);
        $this->assertStringContainsString('id="app-sidebar-toggle"', $layout);
        $this->assertStringContainsString('niskala-app-sidebar-mini', $layout);
        $this->assertStringContainsString('localStorage.setItem', $layout);
        $this->assertStringContainsString('$isPengawas', $layout);
        $this->assertStringContainsString('Pengawas Madrasah', $layout);
        $this->assertStringContainsString('Kepala Madrasah', $layout);
    }

    public function test_user_management_creates_and_filters_all_five_official_roles_with_public_labels(): void
    {
        $component = Livewire::actingAs($this->admin)->test(UserManagement::class);

        $accounts = [
            ['role' => 'ADMIN_MADRASAH', 'username' => 'uat.admin', 'name' => 'Admin UAT'],
            ['role' => 'KAMAD', 'username' => 'uat.kamad', 'name' => 'Kamad UAT'],
            ['role' => 'PENGAWAS_MADRASAH', 'username' => 'uat.pengawas', 'name' => 'Pengawas UAT'],
            ['role' => 'GURU', 'username' => 'uat.guru', 'name' => 'Guru UAT'],
            ['role' => 'SISWA', 'username' => 'uat.siswa', 'name' => 'Siswa UAT'],
        ];

        foreach ($accounts as $index => $account) {
            $component
                ->set('name', $account['name'])
                ->set('username', $account['username'])
                ->set('email', $account['username'].'@example.test')
                ->set('password', 'Secure-UAT-Password-2026')
                ->set('selectedRole', $account['role']);

            if ($account['role'] === 'GURU') {
                $component
                    ->set('employmentStatus', 'PNS')
                    ->set('nip', '198801012345678'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT));
            }

            if ($account['role'] === 'SISWA') {
                $component->set('nisn', '123456'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT));
            }

            $component->call('createUser')->assertHasNoErrors();
            $this->assertDatabaseHas('users', [
                'tenant_id' => $this->tenant->id,
                'username' => $account['username'],
            ]);
        }

        $component->assertSee('Admin Madrasah')
            ->assertSee('Kepala Madrasah')
            ->assertSee('Pengawas Madrasah')
            ->assertSee('Guru')
            ->assertSee('Siswa');

        foreach (['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH', 'GURU', 'SISWA'] as $role) {
            $component->call('setRoleFilter', $role)->assertHasNoErrors()->assertSet('roleFilter', $role);
        }

        $view = file_get_contents(resource_path('views/livewire/admin/user-management.blade.php'));
        foreach ([
            'Admin Madrasah',
            'Kepala Madrasah',
            'Pengawas Madrasah',
            'Guru',
            'Siswa',
        ] as $label) {
            $this->assertStringContainsString($label, $view);
        }
    }

    public function test_admin_can_create_mulok_subject_audit_it_and_reject_duplicate_code_or_name(): void
    {
        $component = Livewire::actingAs($this->admin)->test(CurriculumRegistryManagement::class);

        $migrationCountBefore = count(glob(database_path('migrations/*.php')) ?: []);

        $component
            ->set('localSubjectCode', 'BTH')
            ->set('localSubjectName', 'Bahasa dan Tradisi Daerah')
            ->set('localSubjectShortName', 'BTH')
            ->call('createLocalMulok')
            ->assertHasNoErrors()
            ->assertDispatched('notify');

        $subject = DB::table('subjects')
            ->where('tenant_id', $this->tenant->id)
            ->where('code', 'BTH')
            ->first();

        $this->assertNotNull($subject);
        $this->assertSame('Bahasa dan Tradisi Daerah', $subject->name);
        $this->assertSame('MULOK', $subject->subject_category);
        $this->assertSame('ACTIVE', $subject->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'LOCAL_MULOK_SUBJECT_CREATED',
            'entity_type' => 'Subject',
            'entity_id' => $subject->id,
        ]);

        $component
            ->set('localSubjectCode', 'BTH')
            ->set('localSubjectName', 'Bahasa Tradisi Lain')
            ->call('createLocalMulok')
            ->assertHasErrors(['localSubjectCode']);

        $component
            ->set('localSubjectCode', 'BTH2')
            ->set('localSubjectName', 'Bahasa dan Tradisi Daerah')
            ->call('createLocalMulok')
            ->assertHasErrors(['localSubjectCode']);

        $this->assertSame($migrationCountBefore, count(glob(database_path('migrations/*.php')) ?: []));
        $this->assertSame(95, $migrationCountBefore);
        $this->assertSame(1, DB::table('subjects')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenant->id)->count());
    }
}
