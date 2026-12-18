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

    public function test_kamad_teacher_page_and_pkg_form_remain_visible_after_livewire_selection(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $teacher = $this->teacher();
        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class, ['pageName' => 'kamad.teachers'])
            ->assertSee('Rapor Kinerja Guru')
            ->call('selectTeacher', (string) $teacher->user_id)
            ->assertSet('pageName', 'kamad.teachers')
            ->assertSee('Rapor Kinerja Guru')
            ->assertSee('Form Penilaian Kinerja Guru (PKG) Berbasis CBT')
            ->assertSeeHtml('wire:submit="savePkgAssessment"');
    }

    public function test_kamad_can_append_editable_presets_to_all_pkg_and_coaching_fields(): void
    {
        $kamad = $this->userWithRole('KAMAD', true);
        $teacher = $this->teacher();

        Livewire::actingAs($kamad)
            ->test(\App\Livewire\Kamad\KamadDashboard::class, ['pageName' => 'kamad.teachers'])
            ->call('selectTeacher', (string) $teacher->user_id)
            ->assertSee('1 — Perlu bimbingan intensif')
            ->assertSee('2 — Mulai berkembang')
            ->assertSee('3 — Sesuai harapan')
            ->assertSee('4 — Sangat baik / menjadi teladan')
            ->set('pkgPriority', 'Prioritas manual')
            ->call('insertKamadTextPreset', 'pkgPriority', 'analisis')
            ->assertSet('pkgPriority', fn ($value) => str_starts_with($value, 'Prioritas manual') && str_contains($value, 'analisis butir soal'))
            ->set('pkgCoachingNote', 'Catatan Kamad manual')
            ->call('insertKamadTextPreset', 'pkgCoachingNote', 'refleksi')
            ->assertSet('pkgCoachingNote', fn ($value) => str_starts_with($value, 'Catatan Kamad manual') && str_contains($value, 'refleksi berkala'))
            ->set('note', 'Catatan pembinaan manual')
            ->call('insertKamadTextPreset', 'note', 'pendampingan')
            ->assertSet('note', fn ($value) => str_starts_with($value, 'Catatan pembinaan manual') && str_contains($value, 'pendampingan'))
            ->set('followUp', 'Rencana manual')
            ->call('insertKamadTextPreset', 'followUp', 'monitoring')
            ->assertSet('followUp', fn ($value) => str_starts_with($value, 'Rencana manual') && str_contains($value, 'memantau progres'))
            ->set('pkgPriority', 'Teks prioritas hasil edit manual')
            ->set('pkgCoachingNote', 'Teks catatan hasil edit manual')
            ->set('note', 'Teks pembinaan hasil edit manual')
            ->set('followUp', 'Teks tindak lanjut hasil edit manual')
            ->assertSet('pkgPriority', 'Teks prioritas hasil edit manual')
            ->assertSet('pkgCoachingNote', 'Teks catatan hasil edit manual')
            ->assertSet('note', 'Teks pembinaan hasil edit manual')
            ->assertSet('followUp', 'Teks tindak lanjut hasil edit manual')
            ->assertHasNoErrors();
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
            ->assertHasNoErrors();

        $pkg = collect(SupervisionNotesStore::forTeacher((string) $teacher->user_id))
            ->firstWhere('entry_type', 'PKG');

        $this->assertNotNull($pkg);
        $this->assertNotEmpty($pkg['pkg_id']);
        $this->assertSame(4, $pkg['pkg_assessment']['pedagogical']);
        $this->assertSame('Analisis butir dan penguatan HOTS', $pkg['pkg_assessment']['priority_pkb']);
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

    public function test_teacher_performance_pdf_places_long_notes_in_a_full_width_detail_row(): void
    {
        $template = file_get_contents(resource_path('views/reports/pdf/teacher-performance.blade.php'));

        $this->assertIsString($template);
        $this->assertStringNotContainsString('narrative-row', $template);
        $this->assertStringNotContainsString('Prioritas PKB:', $template);
        $this->assertStringContainsString('class="coaching-summary"', $template);
        $this->assertStringContainsString('page-break-inside: avoid', $template);
        $this->assertStringContainsString('Ringkasan Pembinaan &amp; Supervisi', $template);
        $this->assertStringContainsString('Rekomendasi Pengawas:', $template);
        $this->assertStringContainsString('Tindak lanjut Pengawas:', $template);
        $this->assertStringContainsString('Riwayat terbaru:', $template);
        $controllerSource = file_get_contents(app_path('Livewire/Kamad/KamadDashboard.php'));
        $this->assertStringContainsString("'coachingSummaries' => \$coachingSummaries", $controllerSource);
        $this->assertStringContainsString("array_slice(array_reverse(\$notes), 0, 2)", $controllerSource);
                $this->assertStringContainsString("mb_strrpos(\$excerpt, ' ')", $controllerSource);
        $this->assertStringContainsString('$wordBoundary > 0', $controllerSource);
        $this->assertStringContainsString("translatedFormat('d M Y H:i')", $controllerSource);
        $this->assertStringContainsString("margin-top: 10px", $template);
        $this->assertStringContainsString("pkg_indicator_mapping", $template);
        $this->assertStringContainsString("pkg_pedagogical", $template);
        $this->assertStringContainsString("pkg_final_score", $template);
        $this->assertStringNotContainsString("verified_pkg_id", $template);
    }
}
