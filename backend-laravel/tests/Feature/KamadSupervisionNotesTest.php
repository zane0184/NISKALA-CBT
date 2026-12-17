<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Exam;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Support\SupervisionNotesStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class KamadSupervisionNotesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    private function userWithRole(string $roleName, bool $dashboardPermission = false): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_active' => true])->save();

        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['label' => $roleName]
        );
        $role->users()->syncWithoutDetaching([$user->id]);

        if ($dashboardPermission) {
            foreach (['executive.dashboard', 'report.view'] as $permissionName) {
                $permission = Permission::query()->firstOrCreate(
                    ['name' => $permissionName],
                    ['label' => $permissionName]
                );
                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }
        }

        return $user->fresh();
    }

    public function test_supervision_note_is_persisted_as_teacher_scoped_json_with_local_timestamp(): void
    {
        Storage::fake('local');

        $kamad = $this->userWithRole('KAMAD', true);
        $this->actingAs($kamad);
        $entry = SupervisionNotesStore::append(
            'teacher-user-123',
            'KAMAD',
            'Kepala Madrasah',
            'Perlu penguatan asesmen formatif.',
            'Tinjau perangkat ajar pada supervisi berikutnya.'
        );

        $this->assertSame('KAMAD', $entry['author_role']);
        $this->assertSame('teacher-user-123', $entry['teacher_user_id']);
        $this->assertStringContainsString('+07:00', $entry['created_at']);
        Storage::disk('local')->assertExists('supervision/teacher-teacher-user-123.json');
        $this->assertCount(1, SupervisionNotesStore::forTeacher('teacher-user-123'));
        $this->assertSame('Perlu penguatan asesmen formatif.', SupervisionNotesStore::forTeacher('teacher-user-123')[0]['note']);
    }

    public function test_supervision_note_rejects_roles_outside_leadership_scope(): void
    {
        Storage::fake('local');

        $this->expectException(\InvalidArgumentException::class);

        SupervisionNotesStore::append('teacher-user-123', 'GURU', 'Guru', 'Catatan tidak diizinkan.');
    }


    public function test_store_mutations_fail_closed_without_an_authenticated_leadership_actor(): void
    {
        Storage::fake('local');
        auth()->logout();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        SupervisionNotesStore::append(
            'teacher-user-123',
            'KAMAD',
            'Kepala Madrasah',
            'Catatan tanpa aktor terautentikasi.'
        );
    }


    public function test_corrupt_existing_json_fails_closed_and_preserves_original_bytes(): void
    {
        Storage::fake('local');
        $this->actingAs($this->userWithRole('KAMAD', true));
        $path = 'supervision/teacher-corrupt-user.json';
        $corrupt = '{"existing": [this is not valid JSON';
        Storage::disk('local')->put($path, $corrupt);

        try {
            SupervisionNotesStore::append('corrupt-user', 'KAMAD', 'Kepala Madrasah', 'Catatan tidak boleh menimpa file rusak.');
            $this->fail('Mutasi seharusnya ditolak ketika JSON yang ada rusak.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('JSON rusak', $exception->getMessage());
        }

        $this->assertSame($corrupt, Storage::disk('local')->get($path));
    }

    public function test_concurrent_mutations_preserve_both_records_under_exclusive_lock(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('pcntl_waitpid') || ! function_exists('pcntl_exec')) {
            $this->markTestSkipped('pcntl fork/exec support is required for the concurrent writer regression test.');
        }

        Storage::fake('local');
        $children = [];

        foreach (['Penulis pertama', 'Penulis kedua'] as $note) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('Tidak dapat membuat proses penulis paralel.');
            }
            if ($pid === 0) {
                try {
                    $mutate = new \ReflectionMethod(SupervisionNotesStore::class, 'mutate');
                    $mutate->setAccessible(true);
                    $mutate->invoke(null, 'parallel-user', static function (array &$notes) use ($note): void {
                        usleep(50000);
                        $notes[] = ['note' => $note];
                    });

                    // Exec a clean PHP process so inherited PDO destructors never run.
                    pcntl_exec(PHP_BINARY, ['-r', 'exit(0);']);
                } catch (\Throwable) {
                    exit(1);
                }

                exit(1);
            }
            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
        }

        $entries = SupervisionNotesStore::forTeacher('parallel-user');
        $this->assertCount(2, $entries);
        $this->assertEqualsCanonicalizing(['Penulis pertama', 'Penulis kedua'], array_column($entries, 'note'));
    }

    public function test_failed_atomic_write_keeps_original_path_untouched(): void
    {
        Storage::fake('local');
        $this->actingAs($this->userWithRole('KAMAD', true));
        $path = 'supervision/teacher-write-failure.json';
        Storage::disk('local')->makeDirectory($path);

        try {
            SupervisionNotesStore::append('write-failure', 'KAMAD', 'Kepala Madrasah', 'Catatan gagal.');
            $this->fail('Penulisan seharusnya gagal ketika target adalah direktori.');
        } catch (\RuntimeException) {
            $this->assertTrue(Storage::disk('local')->directoryExists($path));
        }
    }

    public function test_kamad_cannot_escalate_to_pengawas_pkg_verification(): void
    {
        $this->actingAs($this->userWithRole('KAMAD', true));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        SupervisionNotesStore::verifyPkg('teacher-user-123', 'pkg-id', 'Terverifikasi Pengawas', 'Kamad');
    }

    public function test_pengawas_cannot_escalate_to_kamad_pkg_assessment(): void
    {
        $this->actingAs($this->userWithRole('PENGAWAS_MADRASAH', true));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        SupervisionNotesStore::appendPkgAssessment('teacher-user-123', 'Pengawas', 'Penilaian tidak diizinkan.', null, ['pedagogical' => 3]);
    }

    public function test_leadership_actor_without_executive_dashboard_permission_is_denied(): void
    {
        $this->actingAs($this->userWithRole('KAMAD'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        SupervisionNotesStore::append('teacher-user-123', 'KAMAD', 'Kamad', 'Tanpa izin dashboard.');
    }

    public function test_kamad_can_open_all_three_portal_pages_and_save_teacher_coaching_note(): void
    {
        Storage::fake('local');
        $kamad = $this->userWithRole('KAMAD', true);
        $teacherUser = $this->userWithRole('GURU');
        $teacher = TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'employee_identifier' => '3201010101010101',
            'employment_status' => 'HONORER',
            'nik' => '3201010101010101',
            'full_name' => 'Guru Pengujian',
        ]);

        $this->actingAs($kamad)->get('/kamad/dashboard')->assertOk();
        $this->actingAs($kamad)->get('/kamad/teachers')
            ->assertOk()
            ->assertSee('Guru Pengujian')
            ->assertSee('Analisis butir');
        $this->actingAs($kamad)->get('/kamad/reports')->assertOk();

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('note', 'Perkuat asesmen formatif.')
            ->set('followUp', 'Lakukan observasi pada pekan berikutnya.')
            ->call('saveSupervisionNote')
            ->assertHasNoErrors();

        Storage::disk('local')->assertExists('supervision/teacher-'.$teacher->user_id.'.json');
        $this->assertSame(
            'Perkuat asesmen formatif.',
            SupervisionNotesStore::forTeacher((string) $teacher->user_id)[0]['note']
        );
    }

    public function test_kamad_pkg_assessment_is_saved_and_visible_to_pengawas(): void
    {
        Storage::fake('local');
        $schoolProfile = SchoolProfile::create([
            'name' => 'Madrasah Supervisi Test',
            'status' => 'ACTIVE',
        ]);
        $schoolProfile->setPrincipalProfile(null, 'Non-ASN');
        $schoolProfile->save();
        $kamad = $this->userWithRole('KAMAD', true);
        $pengawas = $this->userWithRole('PENGAWAS_MADRASAH', true);
        $teacherUser = $this->userWithRole('GURU');
        $teacher = TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'employee_identifier' => '3201010101010198',
            'employment_status' => 'HONORER',
            'nik' => '3201010101010198',
            'full_name' => 'Guru PKG Uji',
        ]);

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('pkgPedagogical', 4)
            ->set('pkgPersonality', 3)
            ->set('pkgSocial', 4)
            ->set('pkgProfessional', 3)
            ->set('pkgPriority', 'Penguatan asesmen formatif')
            ->set('pkgCoachingNote', 'Lakukan refleksi pembelajaran berkala')
            ->call('savePkgAssessment')
            ->assertHasNoErrors();

        $saved = SupervisionNotesStore::forTeacher((string) $teacher->user_id);
        $pkg = collect($saved)->last();
        $this->assertSame('KAMAD', $pkg['author_role']);
        $this->assertSame('PKG', $pkg['entry_type']);
        $this->assertSame(4, $pkg['pkg_assessment']['pedagogical']);
        $this->assertSame(3, $pkg['pkg_assessment']['professional']);
        $this->assertSame('Penguatan asesmen formatif', $pkg['pkg_assessment']['priority_pkb']);
        $this->assertContains($pkg['pkg_assessment']['predicate'], ['Amat Baik', 'Baik', 'Cukup', 'Sedang', 'Kurang']);

        $this->actingAs($pengawas)->get('/pengawas/teachers')
            ->assertOk()
            ->assertSee('Hasil PKG dari Kepala Madrasah')
            ->assertSee('Penguatan asesmen formatif')
            ->assertSee((string) $pkg['pkg_assessment']['predicate']);
    }

    public function test_teacher_and_student_are_forbidden_from_kamad_supervision_and_report_pages(): void
    {
        foreach (['GURU', 'SISWA'] as $role) {
            $user = $this->userWithRole($role);

            $this->actingAs($user)->get('/kamad/teachers')->assertForbidden();
            $this->actingAs($user)->get('/kamad/reports')->assertForbidden();
        }
    }

    public function test_kamad_and_pengawas_can_download_all_official_locked_exam_pdfs_read_only(): void
    {
        $exam = Exam::factory()->create([
            'status' => 'CLOSED',
            'locked_at' => now(),
        ]);

        foreach (['KAMAD', 'PENGAWAS_MADRASAH'] as $role) {
            $leader = $this->userWithRole($role, true);

            $this->actingAs($leader)
                ->get(route('kamad.exams.export.pdf', $exam))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');

            $this->actingAs($leader)
                ->get(route('kamad.exams.summary.pdf', $exam))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');

            $this->actingAs($leader)
                ->get(route('kamad.exams.analysis.pdf', $exam))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');

            $this->actingAs($leader)
                ->get(route('kamad.exams.minutes.pdf', $exam))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');
        }
    }
}
