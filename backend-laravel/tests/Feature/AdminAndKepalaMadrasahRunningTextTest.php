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

        $this->actingAs($teacher)->get(route('teacher.profile'))
            ->assertOk()
            ->assertDontSee('Informasi penting untuk Guru dan Siswa.');
        $this->actingAs($student)->get(route('student.profile'))
            ->assertOk()
            ->assertDontSee('Informasi penting untuk Guru dan Siswa.');
    }

    public function test_announcement_audience_is_filtered_for_teacher_and_student_but_not_admin(): void
    {
        Announcement::query()->create([
            'message' => 'Untuk semua pengguna.',
            'target_audience' => Announcement::AUDIENCE_ALL,
            'is_active' => true,
        ]);
        Announcement::query()->create([
            'message' => 'Khusus guru.',
            'target_audience' => Announcement::AUDIENCE_GURU,
            'is_active' => true,
        ]);
        Announcement::query()->create([
            'message' => 'Khusus siswa.',
            'target_audience' => Announcement::AUDIENCE_SISWA,
            'is_active' => true,
        ]);

        $teacherMessages = Announcement::activeTickerMessages('GURU');
        $studentMessages = Announcement::activeTickerMessages('SISWA');
        $adminMessages = Announcement::activeTickerMessages('ADMIN_MADRASAH');
        $kamadMessages = Announcement::activeTickerMessages('KAMAD');

        $this->assertContains('Untuk semua pengguna.', $teacherMessages);
        $this->assertContains('Khusus guru.', $teacherMessages);
        $this->assertNotContains('Khusus siswa.', $teacherMessages);
        $this->assertContains('Untuk semua pengguna.', $studentMessages);
        $this->assertNotContains('Khusus guru.', $studentMessages);
        $this->assertContains('Khusus siswa.', $studentMessages);
        $this->assertCount(3, $adminMessages);
        $this->assertCount(3, $kamadMessages);
        $this->assertCount(3, Announcement::activeTickerMessages());

        Announcement::query()->where('target_audience', Announcement::AUDIENCE_ALL)->delete();
        Announcement::query()->where('target_audience', Announcement::AUDIENCE_GURU)->delete();
        Announcement::query()->where('target_audience', Announcement::AUDIENCE_SISWA)->delete();
        $this->assertSame([
            'Selamat Datang di Sistem Asesmen Berbasis Komputer (NISKALA-CBT) — Junjung Tinggi Kejujuran, Disiplin, dan Prestasi Madrasah.',
        ], Announcement::activeTickerMessages('SISWA'));
    }

    public function test_admin_can_create_and_update_announcement_audience_with_strict_validation(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.announcements.store'), [
                'message' => 'Pengumuman khusus siswa.',
                'target_audience' => 'SISWA',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $announcement = Announcement::query()->where('message', 'Pengumuman khusus siswa.')->firstOrFail();
        $this->assertSame('SISWA', $announcement->target_audience);

        $this->actingAs($this->admin)
            ->put(route('admin.announcements.update', $announcement->id), [
                'message' => 'Pengumuman khusus guru.',
                'target_audience' => 'GURU',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('announcements', [
            'id' => $announcement->id,
            'message' => 'Pengumuman khusus guru.',
            'target_audience' => 'GURU',
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.announcements.store'), [
                'message' => 'Audience tidak valid.',
                'target_audience' => 'ADMIN',
                'is_active' => '1',
            ])
            ->assertSessionHasErrors('target_audience');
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
