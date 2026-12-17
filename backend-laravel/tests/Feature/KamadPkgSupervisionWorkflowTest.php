<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\LocalInstallationIdentity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\TeacherProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SupervisionNotesStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class KamadPkgSupervisionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.testing_bypass' => true]);
        Storage::fake('local');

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
            'registered_domain' => 'pkg-workflow.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
        ]);

        $schoolProfile = SchoolProfile::create([
            'name' => 'Madrasah PKG Workflow Test',
            'nsm' => '918273645122',
            'npsn' => '91827366',
            'principal_name' => 'Kepala Madrasah Test',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);
        $schoolProfile->setPrincipalProfile(null, 'Non-ASN');
        $schoolProfile->save();
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    private function userWithRole(string $roleName, bool $reportAccess = false): User
    {
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['label' => $roleName]
        );
        $role->users()->syncWithoutDetaching([$user->id]);

        if ($reportAccess) {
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

    private function teacher(): TeacherProfile
    {
        $teacherUser = $this->userWithRole('GURU');

        return TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'employee_identifier' => '3201010101010197',
            'employment_status' => 'HONORER',
            'nik' => '3201010101010197',
            'full_name' => 'Guru PKG CBT',
        ]);
    }

    public function test_kamad_saves_cbt_pkg_assessment_with_stable_pkg_id(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $teacher = $this->teacher();

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('pkgPedagogical', 4)
            ->set('pkgPersonality', 3)
            ->set('pkgSocial', 4)
            ->set('pkgProfessional', 3)
            ->set('pkgPriority', 'Analisis butir dan penguatan HOTS')
            ->set('pkgCoachingNote', 'Tinjau pemetaan CP/TP sebelum asesmen.')
            ->call('savePkgAssessment')
            ->assertHasNoErrors()
            ->assertSet('pkgPedagogical', 3)
            ->assertSet('pkgPersonality', 3)
            ->assertSet('pkgSocial', 3)
            ->assertSet('pkgProfessional', 3)
            ->assertSet('pkgPriority', '')
            ->assertSet('pkgCoachingNote', '');

        $pkg = collect(SupervisionNotesStore::forTeacher((string) $teacher->user_id))
            ->firstWhere('entry_type', 'PKG');

        $this->assertNotNull($pkg);
        $this->assertNotEmpty($pkg['pkg_id']);
        $this->assertSame(4, $pkg['pkg_assessment']['pedagogical']);
        $this->assertSame('Analisis butir dan penguatan HOTS', $pkg['pkg_assessment']['priority_pkb']);
    }

    public function test_pkg_assessment_fails_closed_when_kamad_employment_status_is_invalid(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $teacher = $this->teacher();
        $schoolProfile = SchoolProfile::query()->firstOrFail();
        $schoolProfile->setPrincipalProfile(null, 'STATUS-TIDAK-VALID');
        $schoolProfile->save();

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->call('savePkgAssessment')
            ->assertHasErrors(['noteTeacherId']);
    }


    public function test_pkg_form_state_resets_when_academic_period_changes(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $teacher = $this->teacher();
        $firstPeriod = AcademicYear::factory()->create(['is_active' => true]);
        $secondPeriod = AcademicYear::factory()->create(['is_active' => false]);

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('pkgPedagogical', 1)
            ->set('pkgPersonality', 2)
            ->set('pkgSocial', 1)
            ->set('pkgProfessional', 2)
            ->set('pkgPriority', 'Prioritas periode pertama')
            ->set('pkgCoachingNote', 'Catatan periode pertama')
            ->assertSet('selectedAcademicYearId', (string) $firstPeriod->id)
            ->set('selectedAcademicYearId', (string) $secondPeriod->id)
            ->assertSet('selectedAcademicYearId', (string) $secondPeriod->id)
            ->assertSet('pkgPedagogical', 3)
            ->assertSet('pkgPersonality', 3)
            ->assertSet('pkgSocial', 3)
            ->assertSet('pkgProfessional', 3)
            ->assertSet('pkgPriority', '')
            ->assertSet('pkgCoachingNote', '');

        $this->assertNotSame((string) $firstPeriod->id, (string) $secondPeriod->id);
    }

    public function test_invalid_academic_period_is_rejected(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->set('selectedAcademicYearId', 'not-a-valid-academic-year')
            ->assertHasErrors(['selectedAcademicYearId']);
    }

    public function test_kamad_identity_matrix_enforces_asn_nip_and_accepts_non_asn_without_nip(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $teacher = $this->teacher();
        $schoolProfile = SchoolProfile::query()->firstOrFail();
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
            $existingEntries = count(SupervisionNotesStore::forTeacher((string) $teacher->user_id));
            $schoolProfile->setPrincipalProfile($case['nip'], $case['status']);
            $schoolProfile->save();

            $component = Livewire::actingAs($kamad)
                ->test(\App\Livewire\Kamad\KamadDashboard::class)
                ->call('selectTeacher', (string) $teacher->user_id)
                ->call('savePkgAssessment');

            if ($case['valid']) {
                $component->assertHasNoErrors();
            } else {
                $component->assertHasErrors(['noteTeacherId']);
                $this->assertCount($existingEntries, SupervisionNotesStore::forTeacher((string) $teacher->user_id));
            }
        }
    }

    public function test_pkg_form_state_resets_when_selected_teacher_changes(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $firstTeacher = $this->teacher();
        $secondUser = $this->userWithRole('GURU');

        $secondTeacher = TeacherProfile::query()->create([
            'user_id' => $secondUser->id,
            'employee_identifier' => '3201010101010198',
            'employment_status' => 'HONORER',
            'nik' => '3201010101010198',
            'full_name' => 'Guru PKG CBT Kedua',
        ]);

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $firstTeacher->user_id)
            ->set('pkgPedagogical', 1)
            ->set('pkgPersonality', 2)
            ->set('pkgSocial', 1)
            ->set('pkgProfessional', 2)
            ->set('pkgPriority', 'Prioritas guru pertama')
            ->set('pkgCoachingNote', 'Catatan guru pertama')
            ->call('selectTeacher', (string) $secondTeacher->user_id)
            ->assertSet('pkgPedagogical', 3)
            ->assertSet('pkgPersonality', 3)
            ->assertSet('pkgSocial', 3)
            ->assertSet('pkgProfessional', 3)
            ->assertSet('pkgPriority', '')
            ->assertSet('pkgCoachingNote', '');
    }

    public function test_pengawas_must_wait_for_kamad_pkg_and_verification_is_bound_to_pkg_id(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $pengawas = $this->userWithRole('PENGAWAS_MADRASAH', true);
        $teacher = $this->teacher();

        Livewire::actingAs($pengawas)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('note', 'Verifikasi bukti PKG.')
            ->set('supervisionStatus', 'Terverifikasi Pengawas')
            ->call('saveSupervisionNote')
            ->assertHasErrors(['supervisionStatus']);

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->call('savePkgAssessment')
            ->assertHasNoErrors();

        $pkgBefore = collect(SupervisionNotesStore::forTeacher((string) $teacher->user_id))
            ->firstWhere('entry_type', 'PKG');
        $pkgId = $pkgBefore['pkg_id'];

        Livewire::actingAs($pengawas)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('note', 'PKG telah diperiksa.')
            ->set('supervisionStatus', 'Terverifikasi Pengawas')
            ->call('saveSupervisionNote')
            ->assertHasNoErrors();

        $pkgAfter = collect(SupervisionNotesStore::forTeacher((string) $teacher->user_id))
            ->firstWhere('pkg_id', $pkgId);
        $this->assertSame($pkgId, $pkgAfter['verified_pkg_id']);
        $this->assertSame('Terverifikasi Pengawas', $pkgAfter['verification_status']);
        $this->assertNotEmpty($pkgAfter['verified_by']);
        $this->assertNotEmpty($pkgAfter['verified_at']);
    }

    public function test_pengawas_bundle_zip_contains_cbt_pkg_teacher_report_pdf(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive extension is required for PKKM bundle tests.');
        }

        $pengawas = $this->userWithRole('PENGAWAS_MADRASAH', true);
        $teacher = $this->teacher();

        $kamad = $this->userWithRole('KAMAD', true);
        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('pkgPedagogical', 4)
            ->set('pkgPersonality', 3)
            ->set('pkgSocial', 4)
            ->set('pkgProfessional', 4)
            ->set('pkgPriority', 'Prioritas PKB CBT')
            ->set('pkgCoachingNote', 'Catatan Kamad CBT')
            ->call('savePkgAssessment')
            ->assertHasNoErrors();

        Exam::factory()->create([
            'tenant_id' => $this->tenant->id,
            'status' => 'CLOSED',
            'locked_at' => now(),
        ]);

        $response = $this->actingAs($pengawas)
            ->get(route('pengawas.reports.bundle-zip'));

        $response->assertOk();
        $this->assertStringContainsString('application/zip', (string) $response->headers->get('content-type'));
        $zipPath = $response->baseResponse->getFile()->getPathname();
        $this->assertFileExists($zipPath);

        try {
            $zip = new \ZipArchive();
            $this->assertSame(true, $zip->open($zipPath));
            $index = $zip->locateName('Rapor-PKG-Guru-Berbasis-CBT.pdf');
            $this->assertNotFalse($index);
            $pdf = $zip->getFromIndex($index);
            $this->assertIsString($pdf);
            $this->assertStringStartsWith('%PDF-', $pdf);
            $zip->close();
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_non_pengawas_roles_are_forbidden_from_pengawas_bundle_route(): void
    {
        foreach (['GURU', 'SISWA'] as $roleName) {
            $user = $this->userWithRole($roleName);
            $this->actingAs($user)
                ->get(route('pengawas.reports.bundle-zip'))
                ->assertForbidden();
        }
    }
}
