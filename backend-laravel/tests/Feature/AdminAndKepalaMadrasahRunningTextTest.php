<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\UserManagement;
use App\Models\Announcement;
use App\Models\LocalInstallationIdentity;
use App\Models\Permission;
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

class AdminAndKepalaMadrasahRunningTextTest extends TestCase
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

        LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => hash('sha256', 'test-public-key'),
            'registered_domain' => 'running-text.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
        ]);

        SchoolProfile::create([
            'name' => 'Madrasah Running Text Test',
            'nsm' => '918273645120',
            'npsn' => '91827364',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);

        $adminRole = Role::updateOrCreate(['name' => 'ADMIN_MADRASAH'], ['label' => 'Admin Madrasah']);
        $permission = Permission::updateOrCreate(['name' => 'user.manage'], ['label' => 'Kelola Akun Pengguna']);
        $adminRole->permissions()->sync([$permission->id]);
        $this->admin = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $this->admin->roles()->sync([$adminRole->id]);
        Role::updateOrCreate(['name' => 'KAMAD'], ['label' => 'Kepala Madrasah']);
        Role::updateOrCreate(['name' => 'GURU'], ['label' => 'Guru']);
        Role::updateOrCreate(['name' => 'SISWA'], ['label' => 'Siswa']);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_admin_can_create_kepala_madrasah_account_without_teacher_or_student_identifiers(): void
    {
        Livewire::actingAs($this->admin)
            ->test(UserManagement::class)
            ->set('name', 'Kepala Madrasah Uji')
            ->set('username', 'kepala.madrasah')
            ->set('email', 'kepala@example.test')
            ->set('password', 'StrongPass!123')
            ->set('selectedRole', 'KAMAD')
            ->call('createUser')
            ->assertHasNoErrors();

        $kamad = User::query()->where('username', 'kepala.madrasah')->firstOrFail();
        $this->assertTrue($kamad->hasExactRole('KAMAD'));
        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $kamad->id]);
        $this->assertDatabaseMissing('student_profiles', ['user_id' => $kamad->id]);
        $this->assertSame('Kepala Madrasah', Role::query()->where('name', 'KAMAD')->value('label'));
    }

    public function test_default_ticker_message_is_returned_when_no_active_announcement_exists(): void
    {
        $this->assertSame([
            'Selamat Datang di Sistem Asesmen Berbasis Komputer (NISKALA-CBT) — Junjung Tinggi Kejujuran, Disiplin, dan Prestasi Madrasah.',
        ], Announcement::activeTickerMessages());
    }

    public function test_active_announcement_is_visible_on_teacher_and_student_portals(): void
    {
        Announcement::query()->create([
            'message' => 'Informasi penting untuk Guru dan Siswa.',
            'is_active' => true,
        ]);

        $teacher = $this->userWithRole('GURU', 'guru.running-text');
        TeacherProfile::query()->create([
            'user_id' => $teacher->id,
            'full_name' => $teacher->name,
            'employment_status' => 'PNS',
            'nip' => '198801012345678901',
            'employee_identifier' => '198801012345678901',
        ]);

        $student = $this->userWithRole('SISWA', 'siswa.running-text');
        StudentProfile::query()->create([
            'user_id' => $student->id,
            'nis' => 'SISWA-RUNNING-TEXT',
            'nisn' => '1234567890',
            'full_name' => $student->name,
            'status' => StudentProfile::STATUS_ACTIVE,
        ]);

        $this->actingAs($teacher)->get(route('teacher.dashboard'))
            ->assertOk()
            ->assertSee('Informasi penting untuk Guru dan Siswa.');
        $this->actingAs($student)->get(route('student.exams.index'))
            ->assertOk()
            ->assertSee('Informasi penting untuk Guru dan Siswa.');
    }

    private function userWithRole(string $roleName, string $username): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pengguna ' . $roleName,
            'username' => $username,
            'email' => $username . '@example.test',
            'is_active' => true,
        ]);
        $user->roles()->sync([$role->id]);

        return $user;
    }
}
