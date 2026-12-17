<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Exam;
use App\Models\AcademicYear;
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

    private function createKamadSchoolProfile(): SchoolProfile
    {
        $profile = SchoolProfile::query()->first() ?? SchoolProfile::create([
            'name' => 'Madrasah Supervisi Test',
            'nsm' => '918273645122',
            'npsn' => '91827366',
            'principal_name' => 'Kepala Madrasah Test',
            'status' => 'ACTIVE',
        ]);
        $profile->setPrincipalProfile(null, 'Non-ASN');
        $profile->save();

        return $profile;
    }

    public function test_kamad_pkg_assessment_is_saved_and_visible_to_pengawas(): void
    {
        Storage::fake('local');
        $this->createKamadSchoolProfile();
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

    public function test_pkg_form_state_resets_when_academic_period_changes(): void
    {
        $this->createKamadSchoolProfile();
        $kamad = $this->userWithRole('KAMAD', true);
        $teacherUser = $this->userWithRole('GURU');
        $teacher = TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'employee_identifier' => '3201010101010199',
            'employment_status' => 'HONORER',
            'nik' => '3201010101010199',
            'full_name' => 'Guru PKG Periode',
        ]);
        $firstPeriod = AcademicYear::factory()->create(['is_active' => true]);
        $secondPeriod = AcademicYear::factory()->create(['is_active' => false]);

        Livewire::actingAs($kamad)
            ->test(\\App\\Livewire\\Kamad\\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('pkgPedagogical', 1)
            ->set('pkgPersonality', 2)
            ->set('pkgSocial', 1)
            ->set('pkgProfessional', 2)
            ->set('pkgPriority', 'Prioritas periode pertama')
            ->set('pkgCoachingNote', 'Catatan periode pertama')
            ->assertSet('selectedAcademicYearId', (string) $firstPeriod->id)
            ->set('selectedAcademicYearId', (string) $secondPeriod->id)
            ->assertSet('pkgPedagogical', 3)
            ->assertSet('pkgPersonality', 3)
            ->assertSet('pkgSocial', 3)
            ->assertSet('pkgProfessional', 3)
            ->assertSet('pkgPriority', '')
            ->assertSet('pkgCoachingNote', '');
    }

    public function test_invalid_academic_period_is_rejected(): void
    {
        $this->createKamadSchoolProfile();
        $kamad = $this->userWithRole('KAMAD', true);

        Livewire::actingAs($kamad)
            ->test(\\App\\Livewire\\Kamad\\KamadDashboard::class)
            ->set('selectedAcademicYearId', 'not-a-valid-academic-year')
            ->assertHasErrors(['selectedAcademicYearId']);
    }

    public function test_kamad_identity_matrix_enforces_asn_nip_and_non_asn_rules(): void
    {
        Storage::fake('local');
        $kamad = $this->userWithRole('KAMAD', true);
        $teacherUser = $this->userWithRole('GURU');
        $teacher = TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'employee_identifier' => '3201010101010190',
            'employment_status' => 'HONORER',
            'nik' => '3201010101010190',
            'full_name' => 'Guru PKG Identitas',
        ]);
        $profile = $this->createKamadSchoolProfile();
        $cases = [
            ['nip' => '123456789012345678', 'status' => 'ASN', 'valid' => true],
            ['nip' => '12345678901234567', 'status' => 'ASN', 'valid' => false],
            ['nip' => '1234567890123456789', 'status' => 'ASN', 'valid' => false],
            ['nip' => null, 'status' => 'ASN', 'valid' => false],
            ['nip' => null, 'status' => 'Non-ASN', 'valid' => true],
            ['nip' => '123456789012345678', 'status' => 'Non-ASN', 'valid' => true],
            ['nip' => null, 'status' => '', 'valid' => false],
            ['nip' => null, 'status' => 'STATUS-TIDAK-VALID', 'valid' => false],
        ];

        foreach ($cases as $case) {
            $before = count(SupervisionNotesStore::forTeacher((string) $teacher->user_id));
            $profile->setPrincipalProfile($case['nip'], $case['status']);
            $profile->save();

            $component = Livewire::actingAs($kamad)
                ->test(\\App\\Livewire\\Kamad\\KamadDashboard::class)
                ->call('selectTeacher', (string) $teacher->user_id)
                ->call('savePkgAssessment');

            if ($case['valid']) {
                $component->assertHasNoErrors();
            } else {
                $component->assertHasErrors(['noteTeacherId']);
                $this->assertCount($before, SupervisionNotesStore::forTeacher((string) $teacher->user_id));
            }
        }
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
