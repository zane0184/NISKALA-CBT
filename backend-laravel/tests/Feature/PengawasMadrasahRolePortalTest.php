<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\UserManagement;
use App\Models\Announcement;
use App\Models\Assessment;
use App\Models\Exam;
use App\Models\LocalInstallationIdentity;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Support\SupervisionNotesStore;
use App\Services\LoginIdentityResolver;
use App\Services\RolePermissionBootstrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PengawasMadrasahRolePortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_admin_can_create_pengawas_account_and_pengawas_can_use_executive_portal_only(): void
    {
        config(['license.testing_bypass' => true]);
        Storage::fake('local');

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $tenant->id);
        $this->app->instance(TenantContext::class, $context);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'key-' . Str::lower(Str::random(12)),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-encrypted-private-key',
            'key_fingerprint' => hash('sha256', 'test-public-key'),
            'registered_domain' => 'pengawas-portal.example.test',
            'product_code' => (string) config('license.product_code', 'CBT-MI'),
            'product_version' => 'test',
        ]);

        SchoolProfile::create([
            'name' => 'Madrasah Pengawas Portal Test',
            'nsm' => '918273645121',
            'npsn' => '91827365',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) Str::uuid(),
        ]);

        foreach ([
            'ADMIN_MADRASAH' => 'Admin Madrasah',
            'PENGAWAS_MADRASAH' => 'Pengawas Madrasah',
            'GURU' => 'Guru / Pengajar',
            'SISWA' => 'Siswa / Peserta Ujian',
            'KAMAD' => 'Kepala Madrasah',
        ] as $name => $label) {
            Role::updateOrCreate(['name' => $name], ['label' => $label]);
        }

        // Apply the canonical role grants after every required role exists.
        app(RolePermissionBootstrapper::class)->bootstrap();

        $adminRole = Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail();
        $pengawasRole = Role::query()->where('name', 'PENGAWAS_MADRASAH')->firstOrFail();

        $admin = User::create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'name' => 'Admin Uji',
            'username' => 'admin-uji',
            'email' => 'admin-uji@example.test',
            'password' => Hash::make('Password123!'),
        ]);
        $admin->roles()->sync([$adminRole->id]);

        Livewire::actingAs($admin)
            ->test(UserManagement::class)
            ->set('name', 'Pengawas Uji')
            ->set('username', 'pengawas-uji')
            ->set('email', 'pengawas-uji@example.test')
            ->set('password', 'Password123!')
            ->set('selectedRole', 'PENGAWAS_MADRASAH')
            ->set('employmentStatus', 'ASN')
            ->set('nip', '198801012010011205')
            ->call('createUser')
            ->assertHasNoErrors();

        $pengawas = User::query()->where('username', 'pengawas-uji')->firstOrFail();
        $this->assertTrue($pengawas->hasExactRole('PENGAWAS_MADRASAH'));
        $this->assertSame('Pengawas Madrasah', $pengawasRole->fresh()->label);
        $this->assertTrue($pengawasRole->fresh()->permissions()->where('name', 'executive.dashboard')->exists());
        $this->assertTrue($pengawasRole->fresh()->permissions()->where('name', 'report.view')->exists());
        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $pengawas->id]);
        $this->assertDatabaseMissing('student_profiles', ['user_id' => $pengawas->id]);

        $resolver = Mockery::mock(LoginIdentityResolver::class);
        $resolver->shouldReceive('resolve')->once()->with('pengawas-uji')->andReturn($pengawas);
        $this->app->instance(LoginIdentityResolver::class, $resolver);

        $this->post('/login', [
            'identifier' => 'pengawas-uji',
            'password' => 'Password123!',
        ])->assertRedirect(route('pengawas.dashboard'));

        $this->get('/pengawas/dashboard')
            ->assertOk()
            ->assertSee('Dashboard Supervisi')
            ->assertSee('Indikator Kesiapan Bukti Fisik PKKM');

        $teacherUser = User::create([
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'name' => 'Guru Rapor Uji',
            'username' => 'guru-rapor-uji',
            'email' => 'guru-rapor-uji@example.test',
            'password' => Hash::make('Password123!'),
        ]);
        $teacherUser->roles()->sync([Role::query()->where('name', 'GURU')->value('id')]);
        $teacher = TeacherProfile::query()->create([
            'user_id' => $teacherUser->id,
            'employee_identifier' => '123456789012345678',
            'employment_status' => 'PNS',
            'nik' => null,
            'nip' => '123456789012345678',
            'full_name' => 'Guru Rapor Uji',
        ]);

        if (class_exists(\ZipArchive::class)) {
            $profile = SchoolProfile::query()->firstOrFail();
            // Missing optional signer NIPs must not block report downloads.
            $profile->setSupervisorProfile((string) $pengawas->id, null, null);
            $profile->setPrincipalProfile(null, null);
            $profile->save();

            $assignedYear = \App\Models\AcademicYear::factory()->create(['is_active' => true]);
            $unassignedYear = \App\Models\AcademicYear::factory()->create(['is_active' => false]);
            $subject = \App\Models\Subject::factory()->create(['name' => 'Bahasa Indonesia']);
            $semester = \App\Models\Semester::query()->create([
                'academic_year_id' => $assignedYear->id,
                'term' => 'GANJIL',
                'is_active' => true,
            ]);
            $grade = \App\Models\GradeLevel::factory()->create();
            $rombel = \App\Models\Rombel::factory()->create([
                'academic_year_id' => $assignedYear->id,
                'grade_level_id' => $grade->id,
                'name' => 'V-A',
            ]);
            $assignment = \App\Models\TeacherSubjectAssignment::query()->create([
                'teacher_profile_id' => $teacher->id,
                'subject_id' => $subject->id,
                'rombel_id' => $rombel->id,
                'academic_year_id' => $assignedYear->id,
                'semester_id' => $semester->id,
                'status' => 'ACTIVE',
                'created_by' => $teacherUser->id,
            ]);

            $assessment = Assessment::factory()->create([
                'tenant_id' => $tenant->id,
                'academic_year_id' => $assignedYear->id,
                'teacher_subject_assignment_id' => $assignment->id,
                'created_by' => $teacherUser->id,
            ]);
            Exam::factory()->create([
                'tenant_id' => $tenant->id,
                'assessment_id' => $assessment->id,
                'created_by' => $teacherUser->id,
                'title' => 'Ujian Terkunci COMPLETED',
                'status' => 'CLOSED',
                'locked_at' => now(),
            ]);
            Exam::factory()->create([
                'tenant_id' => $tenant->id,
                'assessment_id' => $assessment->id,
                'created_by' => $teacherUser->id,
                'title' => 'Ujian Terkunci PUBLISHED',
                'status' => 'PUBLISHED',
                'end_at' => now()->subMinute(),
                'locked_at' => now(),
            ]);

            $unassignedAssessment = Assessment::factory()->create([
                'tenant_id' => $tenant->id,
                'academic_year_id' => $unassignedYear->id,
                'created_by' => $teacherUser->id,
                'teacher_subject_assignment_id' => null,
            ]);
            Exam::factory()->create([
                'tenant_id' => $tenant->id,
                'assessment_id' => $unassignedAssessment->id,
                'created_by' => $teacherUser->id,
                'title' => 'Ujian Periode Tanpa Assignment',
                'status' => 'CLOSED',
                'locked_at' => now(),
            ]);

            $pdfResponse = $this->get(route('pengawas.teachers.performance.pdf', ['search' => '', 'subject' => '', 'predicate' => '']));
            $pdfResponse->assertOk();
            $this->assertStringContainsString('attachment', (string) $pdfResponse->headers->get('content-disposition'));
            $pdfBytes = $pdfResponse->getContent();
            $this->assertStringStartsWith('%PDF-', $pdfBytes);
            $this->assertMatchesRegularExpression('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+841(?:\.\d+)?\s+595(?:\.\d+)?\s*\]/', $pdfBytes);

            $layoutHtml = view('reports.pdf.teacher-performance', [
                'rows' => [[
                    'name' => 'Guru Contoh',
                    'nip' => 'NIP/NUPTK-TEST',
                    'subject' => 'Bahasa Indonesia',
                    'packages' => 1,
                    'curriculum' => '0,0%',
                    'completed' => 3,
                    'analysis' => 'Tersedia',
                    'average' => '12,44',
                    'completion' => '0,0%',
                    'pkg_competency_7' => '75,0',
                    'pkg_pedagogical' => 3,
                    'pkg_personality' => 3,
                    'pkg_social' => 3,
                    'pkg_professional' => 3,
                    'pkg_final_score' => '75,0',
                    'pkg_predicate' => 'Baik',
                    'priority_pkb' => 'Penguatan asesmen formatif',
                    'supervision' => 'Terverifikasi Pengawas',
                ]],
                'school' => $profile,
                'tenant' => null,
                'logoDataUri' => null,
                'signatures' => [
                    'principalQr' => 'data:image/png;base64,AA==',
                    'supervisorQr' => 'data:image/png;base64,AA==',
                    'supervisorNip' => '-',
                ],
                'supervisorName' => 'Pengawas Contoh',
                'city' => 'Kota Madrasah',
                'issuedAtText' => now('Asia/Jakarta')->locale('id')->translatedFormat('d F Y'),
                'printedAt' => now('Asia/Jakarta')->locale('id')->translatedFormat('d F Y H:i'),
            ])->render();
            $this->assertStringContainsString('kop-container', $layoutHtml);
            $this->assertStringContainsString('table-layout: fixed', $layoutHtml);
            $this->assertStringContainsString('font-size: 7.5pt', $layoutHtml);
            $this->assertStringContainsString('.signature-label { width: 245px; display: inline-block; text-align: left; }', $layoutHtml);
            $this->assertStringContainsString('.signature-qr-container { width: 245px; display: inline-block; text-align: left; margin: 6px 0; }', $layoutHtml);
            $this->assertStringContainsString('.signature-qr { display: block; width: 95px; height: 95px; }', $layoutHtml);
            $this->assertStringNotContainsString('margin: 5px auto 4px', $layoutHtml);
            $this->assertSame(2, substr_count($layoutHtml, 'class="signature-qr-container"'));
            $this->assertStringContainsString('.signature-name, .signature-nip { width: 245px; display: inline-block; text-align: left; }', $layoutHtml);
            $this->assertStringContainsString('.signature-name { font-weight: bold; text-decoration: underline; white-space: nowrap; }', $layoutHtml);
            $this->assertSame(2, substr_count($layoutHtml, 'class="signature-name"'));
            $this->assertSame(2, substr_count($layoutHtml, 'class="signature-nip"'));
            foreach ([
                'Nama Guru &amp; NIP/NUPTK', 'Mata Pelajaran', 'Soal &amp; CP/TP',
                'Ujian &amp; Analisis', 'Rata-Rata &amp; Tuntas', 'Skor CBT (K.7)',
                'Pedagogik', 'Kepribadian', 'Sosial', 'Profesional',
                'Nilai &amp; Predikat PKG', 'Prioritas PKB &amp; Verifikasi',
                'Penguatan asesmen formatif', 'Terverifikasi Pengawas',
                'Mengetahui,', 'Kepala Madrasah', 'Pengawas Madrasah',
                'QR TTE Kepala Madrasah', 'QR TTE Pengawas Madrasah',
            ] as $expectedText) {
                $this->assertStringContainsString($expectedText, $layoutHtml);
            }
            $this->assertSame(1, substr_count($layoutHtml, 'width: 95px; height: 95px'));

            // The official PKG layout places the supervising authority on the left.
            $supervisorHeadingPosition = strpos($layoutHtml, '<div class="signature-label">Pengawas Madrasah</div>');
            $principalHeadingPosition = strpos($layoutHtml, '<div class="signature-label">Kepala Madrasah</div>');
            $supervisorQrPosition = strpos($layoutHtml, 'alt="QR TTE Pengawas Madrasah"');
            $principalQrPosition = strpos($layoutHtml, 'alt="QR TTE Kepala Madrasah"');
            $this->assertNotFalse($supervisorHeadingPosition);
            $this->assertNotFalse($principalHeadingPosition);
            $this->assertNotFalse($supervisorQrPosition);
            $this->assertNotFalse($principalQrPosition);
            $this->assertLessThan($principalHeadingPosition, $supervisorHeadingPosition);
            $this->assertLessThan($principalQrPosition, $supervisorQrPosition);

            $excelResponse = $this->get(route('pengawas.teachers.performance.excel', [
                'search' => '', 'subject' => '', 'predicate' => '', 'academic_year_id' => $assignedYear->id,
            ]));
            $excelResponse->assertOk();
            $this->assertStringContainsString('attachment; filename=rekap-pkg-evaluasi.xlsx', (string) $excelResponse->headers->get('content-disposition'));
            $excelPath = $excelResponse->baseResponse->getFile()->getPathname();
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($excelPath);
            $sheet = $spreadsheet->getActiveSheet();
            $excelRows = $sheet->toArray();
            $this->assertSame([
                'Nama', 'NIP/NUPTK', 'Mata Pelajaran', 'Paket Soal', 'Pemetaan CP/TP (%)',
                'Ujian Terlaksana', 'Analisis Butir', 'Rata-Rata Nilai', 'Ketuntasan (%)',
                'Predikat Kinerja CBT',
            ], $excelRows[0]);
            $excelValues = array_map(
                static fn (string $coordinate) => $sheet->getCell($coordinate)->getValue(),
                ['A2', 'B2', 'C2', 'D2', 'E2', 'F2', 'G2', 'H2', 'I2', 'J2']
            );
            $this->assertSame([
                'Guru Rapor Uji', '123456789012345678', 'Bahasa Indonesia', 0, 0.0, 2,
                'Belum tersedia', '-', '-', 'Perlu Pembinaan',
            ], $excelValues, 'Workbook must preserve all ten CBT report values, including numeric zero versus unavailable markers.');
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
            $this->assertSame('123456789012345678', $sheet->getCell('B2')->getValue(), 'An 18-digit NIP must remain exact text in Excel.');

            $unassignedExcelResponse = $this->get(route('pengawas.teachers.performance.excel', [
                'academic_year_id' => $unassignedYear->id,
            ]));
            $unassignedExcelResponse->assertOk();
            $unassignedPath = $unassignedExcelResponse->baseResponse->getFile()->getPathname();
            $unassignedWorkbook = \PhpOffice\PhpSpreadsheet\IOFactory::load($unassignedPath);
            $unassignedSheet = $unassignedWorkbook->getActiveSheet();
            $this->assertSame(1, $unassignedSheet->getCell('F2')->getValue(), 'Academic-year filtering without a subject assignment must retain only that period’s teacher-owned exam.');
            $this->assertSame('-', $unassignedSheet->getCell('C2')->getValue(), 'A period without an assignment must not inherit another period’s subject.');
            $unassignedWorkbook->disconnectWorksheets();
            $spreadsheet->disconnectWorksheets();

            $this->get(route('pengawas.teachers.performance.excel', [
                'academic_year_id' => 'periode-tidak-terdaftar',
            ]))->assertSessionHasErrors('selectedAcademicYearId');

            $zipResponse = $this->get(route('pengawas.reports.bundle-zip'));
            $zipResponse->assertOk()->assertHeader('content-type', 'application/zip');
            $zipPath = $zipResponse->baseResponse->getFile()->getPathname();
            $this->assertFileExists($zipPath);
            $archive = new \ZipArchive();
            $this->assertSame(true, $archive->open($zipPath));
            $this->assertGreaterThan(0, $archive->numFiles);
            $expectedPdfNames = ['Rekap-Hasil.pdf', 'Analisis-Butir.pdf', 'Ringkasan-Ujian.pdf'];
            $examFolders = [];
            for ($entryIndex = 0; $entryIndex < $archive->numFiles; $entryIndex++) {
                $entryName = $archive->getNameIndex($entryIndex);
                if (is_string($entryName) && str_ends_with($entryName, '/Rekap-Hasil.pdf')) {
                    $examFolders[] = dirname($entryName);
                }
            }
            $this->assertGreaterThanOrEqual(2, count($examFolders), 'ZIP harus memuat folder untuk ujian COMPLETED dan PUBLISHED.');
            foreach ($examFolders as $examFolder) {
                $pdfHashes = [];
                foreach ($expectedPdfNames as $pdfName) {
                    $pdfBytes = $archive->getFromName($examFolder.'/'.$pdfName);
                    $this->assertIsString($pdfBytes, $pdfName.' wajib ada di dalam bundel.');
                    $this->assertStringStartsWith('%PDF-', $pdfBytes);
                    $this->assertGreaterThan(500, strlen($pdfBytes));
                    $pdfHashes[] = hash('sha256', $pdfBytes);
                }
                $this->assertGreaterThanOrEqual(3, count(array_unique($pdfHashes)), 'Tiga laporan inti wajib berasal dari konten/template berbeda.');
            }
            $archive->close();

            Exam::query()->delete();
            $this->get(route('pengawas.reports.bundle-zip'))
                ->assertRedirect(route('pengawas.reports'))
                ->assertSessionHas('warning');
        }

        $this->get('/pengawas/teachers')
            ->assertOk()
            ->assertSee('Guru Rapor Uji')
            ->assertSee('Catatan Pembinaan');
        $this->get('/pengawas/reports')
            ->assertOk()
            ->assertSee('Filter Arsip Ujian')
            ->assertSee('Semua guru')
            ->assertSee('Semua mata pelajaran')
            ->assertDontSee('bg-red-50 px-4 py-2 text-sm font-semibold text-red-700');


        $supervisionPortal = Livewire::actingAs($pengawas)->test(\App\Livewire\Kamad\KamadDashboard::class, ['pageName' => 'pengawas.teachers'])
            ->assertSee('Detail & Catatan')
            ->assertSeeHtml('wire:key="teacher-'.$teacher->user_id.'"')
            ->call('selectTeacher', (string) $teacher->user_id)
            ->assertSet('noteTeacherId', (string) $teacher->user_id)
            ->assertSee('Riwayat Pembinaan')
            ->assertSee('Tutup')
            ->assertSee('Sisipkan draf rekomendasi')
            ->assertSee('Sisipkan draf tindak lanjut')
            ->call('insertSupervisionDraft')->assertHasNoErrors();

        $generatedRecommendation = $supervisionPortal->get('note');
        $this->assertStringContainsString('Hasil pemantauan CBT', $generatedRecommendation);
        $this->assertStringContainsString('Rekomendasi supervisi', $generatedRecommendation);
        $this->assertCount(0, SupervisionNotesStore::forTeacher((string) $teacher->user_id), 'Menyisipkan draf tidak boleh menyimpan catatan otomatis.');

        $supervisionPortal->set('note', $generatedRecommendation."\nCatatan manual pengawas.")
            ->set('followUpDraftPreset', 'analisis')->call('insertFollowUpDraft')->assertHasNoErrors();
        $this->assertStringContainsString('Catatan manual pengawas.', $supervisionPortal->get('note'));
        $this->assertStringContainsString('Tindak lanjut:', $supervisionPortal->get('followUp'));
        $supervisionPortal->set('note', 'Revisi manual rekomendasi pengawas.')
            ->set('followUp', 'Revisi manual rencana tindak lanjut.')
            ->assertSet('note', 'Revisi manual rekomendasi pengawas.')
            ->assertSet('followUp', 'Revisi manual rencana tindak lanjut.')
            ->set('teacherSearch', 'nama-yang-tidak-ada')
            ->assertSet('noteTeacherId', '')
            ->assertDontSee('Riwayat Pembinaan');
        $supervisionPortal->set('teacherSearch', '')
            ->call('selectTeacher', (string) $teacher->user_id)
            ->assertSee('Riwayat Pembinaan')
            ->call('closeTeacherDetails')
            ->assertSet('noteTeacherId', '')
            ->assertDontSee('Riwayat Pembinaan');

        Livewire::actingAs($pengawas)->test(\App\Livewire\Kamad\KamadDashboard::class)
            ->call('selectTeacher', (string) $teacher->user_id)
            ->set('note', 'Rekomendasi supervisi: perkuat asesmen formatif.')
            ->set('followUp', 'Tinjau tindak lanjut pada supervisi berikutnya.')
            ->call('saveSupervisionNote')->assertHasNoErrors();

        $savedNotes = SupervisionNotesStore::forTeacher((string) $teacher->user_id);
        $this->assertCount(1, $savedNotes);
        $this->assertSame('PENGAWAS_MADRASAH', $savedNotes[0]['author_role']);
        $this->assertSame('Rekomendasi supervisi: perkuat asesmen formatif.', $savedNotes[0]['note']);

        foreach (['KAMAD', 'GURU', 'SISWA'] as $deniedRole) {
            $deniedUser = User::create([
                'tenant_id' => $tenant->id,
                'is_active' => true,
                'name' => 'Akun '.$deniedRole,
                'username' => 'akun-'.strtolower($deniedRole),
                'email' => strtolower($deniedRole).'@example.test',
                'password' => Hash::make('Password123!'),
            ]);
            $deniedUser->roles()->sync([Role::query()->where('name', $deniedRole)->value('id')]);
            $this->actingAs($deniedUser)->get('/pengawas/teachers')->assertForbidden();
            $this->actingAs($deniedUser)->get('/pengawas/reports')->assertForbidden();
            $this->actingAs($deniedUser)->get('/pengawas/teachers/performance.pdf')->assertForbidden();
            $this->actingAs($deniedUser)->get('/pengawas/teachers/performance.xlsx')->assertForbidden();
            $this->actingAs($deniedUser)->get('/pengawas/reports/bundle-zip')->assertForbidden();
        }

        $this->actingAs($pengawas);
        $this->post('/kamad/announcements', [
            'message' => 'Informasi running text dari Pengawas Madrasah',
            'target_audience' => Announcement::AUDIENCE_ALL,
            'is_active' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('announcements', [
            'message' => 'Informasi running text dari Pengawas Madrasah',
            'target_audience' => Announcement::AUDIENCE_ALL,
            'created_by' => $pengawas->id,
        ]);

        $this->get('/admin/dashboard')->assertForbidden();
        $this->get('/guru/dashboard')->assertForbidden();
    }
}
