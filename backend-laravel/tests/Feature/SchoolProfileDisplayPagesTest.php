<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\AdminProfilePage;
use App\Livewire\Student\StudentProfilePage;
use App\Livewire\Teacher\TeacherProfilePage;
use App\Models\LocalInstallationIdentity;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SchoolProfileDisplayPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_student_and_teacher_profile_pages_display_the_local_school_profile(): void
    {
        $tenant = Tenant::create([
            'name' => 'Nama Madrasah Legacy',
            'code' => 'MI-PROFILE-DISPLAY',
            'nsm' => '222233334444',
            'npsn' => '23445432',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Legacy',
            'status' => 'ACTIVE',
        ]);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'profile-display-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'profile-display.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        SchoolProfile::create([
            'name' => 'Nama Madrasah Lokal',
            'short_name' => 'MI Lokal',
            'nsm' => '222233334445',
            'npsn' => '23445433',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Lokal',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);

        app(TenantContext::class)->setTenantId($tenant->id);

        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH');
        $this->actingAs($admin);
        Livewire::test(AdminProfilePage::class)->assertSee('Nama Madrasah Lokal');

        $student = $this->createUserWithRole($tenant, 'SISWA');
        StudentProfile::create([
            'user_id' => $student->id,
            'nis' => 'S-001',
            'nisn' => '0012345678',
            'full_name' => 'Siswa Pengujian',
        ]);
        $this->actingAs($student);
        Livewire::test(StudentProfilePage::class)->assertSee('Nama Madrasah Lokal');

        $teacher = $this->createUserWithRole($tenant, 'GURU');
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'employment_status' => 'HONORER',
            'nik' => '3174010101900001',
            'employee_identifier' => '3174010101900001',
            'full_name' => 'Guru Pengujian',
        ]);
        $this->actingAs($teacher);
        Livewire::test(TeacherProfilePage::class)->assertSee('Nama Madrasah Lokal');
    }

    private function createUserWithRole(Tenant $tenant, string $roleName): User
    {
        app(TenantContext::class)->setTenantId($tenant->id);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $role = Role::create(['name' => $roleName, 'label' => $roleName]);
        $user->roles()->attach($role->id);

        return $user;
    }
}
