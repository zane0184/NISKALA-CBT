<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Role and permission checks are security-boundary reads. They must observe
 * current pivot state instead of trusting stale Eloquent relation caches.
 */
class LiveRolePermissionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Role $adminRole;
    private Role $guruRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $this->tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $this->adminRole = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $this->guruRole = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $this->user = User::factory()->create(['is_active' => true]);
        $this->user->roles()->attach($this->adminRole->id);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_exact_role_check_reads_current_pivot_rows_after_a_second_role_is_attached(): void
    {
        $this->user->load('roles');
        $this->assertTrue($this->user->hasExactRole('ADMIN_MADRASAH'));

        $this->user->roles()->attach($this->guruRole->id);

        $this->assertFalse(
            $this->user->hasExactRole('ADMIN_MADRASAH'),
            'A stale eager-loaded role collection must not preserve portal access after a second role is attached.'
        );
        $this->assertFalse($this->user->hasExactlyOneOfRoles(['ADMIN_MADRASAH', 'GURU']));
    }

    public function test_exact_role_check_recovers_only_after_the_conflicting_role_is_detached(): void
    {
        $this->user->roles()->attach($this->guruRole->id);
        $this->user->load('roles');

        $this->assertFalse($this->user->hasExactRole('ADMIN_MADRASAH'));

        $this->user->roles()->detach($this->guruRole->id);

        $this->assertTrue(
            $this->user->hasExactRole('ADMIN_MADRASAH'),
            'A stale eager-loaded collection must not keep a detached legacy role active.'
        );
    }

    public function test_permission_revocation_takes_effect_without_refreshing_the_user_model(): void
    {
        $permission = Permission::create([
            'name' => 'exam.attempt.recover',
            'label' => 'Pulihkan attempt',
        ]);
        $this->adminRole->permissions()->attach($permission->id);

        $this->user->load('roles.permissions');
        $this->assertTrue($this->user->hasPermission('exam.attempt.recover'));

        $this->adminRole->permissions()->detach($permission->id);

        $this->assertFalse(
            $this->user->hasPermission('exam.attempt.recover'),
            'Permission revocation must be observed immediately even when the user role relation was eager-loaded.'
        );
    }
}
