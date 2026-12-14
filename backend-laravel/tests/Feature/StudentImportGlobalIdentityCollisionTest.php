<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\StudentProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StudentImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StudentImportGlobalIdentityCollisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_rejects_nisn_registered_under_legacy_tenant_after_preview_and_rolls_back_batch(): void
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
        Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        $this->actingAs($admin);

        $rombel = Rombel::factory()->create(['tenant_id' => $tenantA->id, 'status' => 'ACTIVE']);
        $path = tempnam(sys_get_temp_dir(), 'student-global-identity-');
        $this->assertNotFalse($path);
        file_put_contents($path, "nama,nisn\nSiswa Baru,0012345678\n");

        try {
            $preview = app(StudentImportService::class)->preview(
                $path,
                'csv',
                (string) $tenantA->id,
                (string) $rombel->id
            );
            $this->assertSame(1, $preview['valid']);

            $context->setTenantId($tenantB->id);
            $existingUser = User::factory()->create(['tenant_id' => $tenantB->id]);
            StudentProfile::create([
                'user_id' => $existingUser->id,
                'nis' => 'NIS-EXISTING',
                'nisn' => '0012345678',
                'full_name' => 'Siswa Existing',
            ]);

            $context->setTenantId($tenantA->id);
            try {
                app(StudentImportService::class)->import(
                    $preview,
                    (string) $tenantA->id,
                    (string) $admin->id,
                    (string) $rombel->id
                );
                $this->fail('Student import must reject an identity collision created after preview.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('NISN pada baris', $exception->errors()['file'][0] ?? '');
            }

            $this->assertDatabaseCount('student_import_batches', 0);
            $this->assertDatabaseCount('student_profiles', 1);
        } finally {
            @unlink($path);
            TenantContext::resetInstance();
        }
    }
}
