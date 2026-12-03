<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TeacherImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeacherImportGlobalIdentityCollisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_rejects_teacher_identity_registered_under_legacy_tenant_and_rolls_back_batch(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $context = new TenantContext();
        $context->setTenantId($tenantA->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['tenant_id' => $tenantA->id]);
        $adminRole = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'user.manage', 'label' => 'Manage Users']);
        $adminRole->permissions()->attach($permission->id);
        $admin->roles()->attach($adminRole->id);
        $this->actingAs($admin);

        $context->setTenantId($tenantB->id);
        $existingUser = User::factory()->create(['tenant_id' => $tenantB->id]);
        TeacherProfile::create([
            'user_id' => $existingUser->id,
            'full_name' => 'Guru Existing',
            'employment_status' => 'PNS',
            'nip' => '198001012000011001',
            'employee_identifier' => '198001012000011001',
        ]);

        $context->setTenantId($tenantA->id);
        $path = tempnam(sys_get_temp_dir(), 'teacher-global-identity-');
        $this->assertNotFalse($path);
        file_put_contents(
            $path,
            "nama,status_kepegawaian,nip,nik,nuptk,jenis_kelamin,telepon\n".
            "Guru Baru,PNS,198001012000011001,,,L,\n"
        );

        try {
            $preview = app(TeacherImportService::class)->preview(
                $path,
                'csv',
                (string) $tenantA->id
            );
            $this->assertSame(0, $preview['valid']);
            $this->assertStringContainsString('NIP sudah terdaftar', implode(' ', $preview['rows'][0]['errors'] ?? []));

            try {
                app(TeacherImportService::class)->import(
                    $path,
                    'csv',
                    (string) $tenantA->id,
                    (string) $admin->id
                );
                $this->fail('Teacher import must reject an identity collision before inserting the batch.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('Import dibatalkan', $exception->errors()['file'][0] ?? '');
            }

            $this->assertDatabaseCount('teacher_import_batches', 0);
            $this->assertDatabaseCount('teacher_profiles', 1);
        } finally {
            @unlink($path);
            TenantContext::resetInstance();
        }
    }
}
