<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Exam;
use App\Models\LocalInstallationIdentity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class KamadPengawasNipAndReportSignerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_pdf_teacher_signer_and_verification_payload_use_exam_creator_not_logged_in_kamad(): void
    {
        $tenant = Tenant::factory()->create();
        $this->setLocalTenant($tenant);
        $this->createLocalSchoolProfile($tenant);

        $kamad = $this->userWithRole($tenant, 'KAMAD', 'Kepala Madrasah UAT');
        $teacher = $this->userWithRole($tenant, 'GURU', 'Guru Pembuat Ujian');
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'full_name' => 'Guru Pembuat Ujian',
            'employment_status' => 'PNS',
            'nip' => '198801012010011201',
            'employee_identifier' => '198801012010011201',
        ]);

        Storage::disk('local')->deleteDirectory('qr-verifications');
        auth()->login($kamad);
        $exam = new Exam(['title' => 'Ujian UAT', 'created_by' => $teacher->id]);
        $html = view('reports.pdf.partials.signature-block', ['exam' => $exam])->render();

        $this->assertStringContainsString('Kepala Madrasah UAT', $html);
        $this->assertStringContainsString('Guru Pembuat Ujian', $html);
        $this->assertStringContainsString('198801012010011201', $html);

        $payloads = collect(Storage::disk('local')->files('qr-verifications'))
            ->map(fn (string $path) => json_decode(Storage::disk('local')->get($path), true))
            ->filter();
        $teacherPayload = $payloads->firstWhere('role', 'Guru Mata Pelajaran');

        $this->assertSame('Guru Pembuat Ujian', $teacherPayload['signer_name'] ?? null);
        $this->assertSame('198801012010011201', $teacherPayload['signer_nip'] ?? null);
        $this->assertNotSame('Kepala Madrasah UAT', $teacherPayload['signer_name'] ?? null);
    }

    public function test_admin_can_create_kamad_and_pengawas_accounts_with_optional_nip(): void
    {
        $tenant = Tenant::factory()->create();
        $this->setLocalTenant($tenant);
        $this->createLocalSchoolProfile($tenant);

        $admin = $this->userWithRole($tenant, 'ADMIN_MADRASAH', 'Admin Penguji');
        $adminRole = $admin->roles()->firstOrFail();
        $permission = Permission::create(['name' => 'user.manage', 'label' => 'Manage Users']);
        $adminRole->permissions()->attach($permission->id);
        Role::firstOrCreate(['name' => 'KAMAD'], ['label' => 'Kepala Madrasah']);
        Role::firstOrCreate(['name' => 'PENGAWAS_MADRASAH'], ['label' => 'Pengawas Madrasah']);

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\UserManagement::class)
            ->set('name', 'Kepala Madrasah Baru')
            ->set('username', 'kamad.baru')
            ->set('email', 'kamad.baru@example.test')
            ->set('password', 'Secure-Password-2026')
            ->set('selectedRole', 'KAMAD')
            ->set('employmentStatus', 'ASN')
            ->set('nip', '198801012010011202')
            ->call('createUser')
            ->assertHasNoErrors();

        $kamad = User::query()->where('username', 'kamad.baru')->firstOrFail();
        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $kamad->id]);
        $schoolProfile = SchoolProfile::query()->firstOrFail();
        $this->assertSame('198801012010011202', $schoolProfile->principal_nip);
        $this->assertSame('ASN', $schoolProfile->principalEmploymentStatus());

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\UserManagement::class)
            ->set('name', 'Pengawas Baru')
            ->set('username', 'pengawas.baru')
            ->set('email', 'pengawas.baru@example.test')
            ->set('password', 'Secure-Password-2026')
            ->set('selectedRole', 'PENGAWAS_MADRASAH')
            ->set('employmentStatus', 'ASN')
            ->set('nip', '198801012010011203')
            ->call('createUser')
            ->assertHasNoErrors();

        $pengawas = User::query()->where('username', 'pengawas.baru')->firstOrFail();
        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $pengawas->id]);
        $this->assertSame([
            'nip' => '198801012010011203',
            'employment_status' => 'ASN',
        ], SchoolProfile::query()->firstOrFail()->supervisorProfileData($pengawas->id));
    }

    public function test_kamad_can_update_own_nip_from_account_profile_without_schema_change(): void
    {
        $tenant = Tenant::factory()->create();
        $this->setLocalTenant($tenant);
        $this->createLocalSchoolProfile($tenant);
        $kamad = $this->userWithRole($tenant, 'KAMAD', 'Kepala Profil');
        $schoolProfile = SchoolProfile::query()->firstOrFail();
        $schoolProfile->principal_name = $kamad->name;
        $schoolProfile->save();

        $this->withoutMiddleware()->actingAs($kamad)->put('/account/profile', [
            'name' => 'Kepala Profil Diperbarui',
            'email' => $kamad->email,
            'bio_status' => 'Profil diperbarui',
            'nip' => '198801012010011204',
            'employment_status' => 'ASN',
        ])->assertRedirect('/account/profile');

        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $kamad->id]);
        $schoolProfile = SchoolProfile::query()->firstOrFail();
        $this->assertSame('198801012010011204', $schoolProfile->principal_nip);
        $this->assertSame('ASN', $schoolProfile->principalEmploymentStatus());
        $this->assertSame('Kepala Profil Diperbarui', $schoolProfile->principal_name);
    }

    private function setLocalTenant(Tenant $tenant): void
    {
        TenantContext::resetInstance();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);
    }

    private function createLocalSchoolProfile(Tenant $tenant): void
    {
        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'kamad-nip-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'nip-profile.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        SchoolProfile::create([
            'name' => 'Madrasah UAT',
            'principal_name' => 'Kepala Madrasah UAT',
            'status' => 'ACTIVE',
        ]);
    }

    private function userWithRole(Tenant $tenant, string $roleName, string $name): User
    {
        $this->setLocalTenant($tenant);
        $user = User::factory()->create(['name' => $name, 'tenant_id' => $tenant->id, 'is_active' => true]);
        $role = Role::firstOrCreate(['name' => $roleName], ['label' => $roleName]);
        $user->roles()->attach($role->id);

        return $user;
    }
}
