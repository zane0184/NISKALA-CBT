<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Security\TeacherAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherAccessProfileUniquenessTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_teacher_access_fails_closed_when_one_user_has_multiple_teacher_profiles(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'GURU', 'label' => 'Guru']);
        $user->roles()->attach($role->id);

        TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'PNS',
            'nip' => '198801012010011201',
            'nik' => null,
            'nuptk' => null,
            'employee_identifier' => '198801012010011201',
            'full_name' => 'Profil Guru Pertama',
        ]);

        TeacherProfile::create([
            'user_id' => $user->id,
            'employment_status' => 'PNS',
            'nip' => '198801012010011202',
            'nik' => null,
            'nuptk' => null,
            'employee_identifier' => '198801012010011202',
            'full_name' => 'Profil Guru Kedua',
        ]);

        $this->assertSame(
            [],
            TeacherAccess::profileIds($user),
            'TeacherAccess must not merge assignment scopes from duplicate Guru profiles.'
        );
        $this->assertSame(
            [],
            TeacherAccess::assignedSubjectIds($user),
            'A duplicate profile must not expose subjects through any of its profile rows.'
        );
    }
}
