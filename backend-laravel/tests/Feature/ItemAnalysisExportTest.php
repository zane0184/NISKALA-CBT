<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Exports\ExamResultsExport;
use App\Exports\FormattedAssessmentExport;
use App\Livewire\Teacher\ItemAnalysis;
use App\Models\Exam;
use App\Models\User;
use App\Services\Analytics\ItemAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Mockery;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ItemAnalysisExportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Storage::forgetDisk('local');
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_item_analysis_exports_real_formatted_xlsx_and_pdf(): void
    {
        $this->actingAs(User::factory()->create());
        Gate::before(static fn () => true);

        $exam = Exam::factory()->create(['title' => 'Asesmen Sumatif']);
        $items = [[
            'sequence' => 1,
            'question_type' => 'MULTIPLE_CHOICE',
            'response_count' => 24,
            'difficulty_index' => 0.65,
            'difficulty_status' => 'Sedang',
            'discrimination_index' => 0.32,
            'discrimination_status' => 'sufficient_sample',
        ]];

        $analysis = Mockery::mock(ItemAnalysisService::class);
        $analysis->shouldReceive('getAnalysis')->once()->with(Mockery::on(
            fn (Exam $resolvedExam) => (string) $resolvedExam->getKey() === (string) $exam->getKey()
        ))->andReturn($items);
        $this->app->instance(ItemAnalysisService::class, $analysis);

        $component = Livewire::test(ItemAnalysis::class, ['exam' => $exam])
            ->assertSee('Ekspor Excel')
            ->assertSee('Cetak PDF')
            ->assertSee('Kembali ke Hasil Ujian');

        $excelFilename = 'Analisis_Butir_Soal_asesmen_sumatif_semua_kelas.xlsx';
        $component->call('exportExcel')->assertFileDownloaded($excelFilename);
        $this->assertLessThanOrEqual(65, strlen($excelFilename));
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $excelFilename);
        $this->assertSame(1, substr_count($excelFilename, 'semua_kelas'));

        $exam->setRelation('classrooms', collect([(object) ['name' => 'Kelas 6A']]));
        $export = new FormattedAssessmentExport($exam, collect($items), 'item-analysis');
        $xlsx = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);
        $this->assertSame("PK\x03\x04", substr($xlsx, 0, 4));
        $sheetRows = $export->array();
        $this->assertContains('Tingkat Kesulitan (P)', $sheetRows[6]);
        $this->assertSame(0.65, $sheetRows[7][3]);
        $this->assertContains('LAPORAN ANALISIS BUTIR SOAL', $sheetRows[0]);
        $this->assertSame('Kelas 6A', $sheetRows[4][1]);

        $temporaryXlsx = tempnam(sys_get_temp_dir(), 'niskala-xlsx-');
        file_put_contents($temporaryXlsx, $xlsx);
        try {
            $workbook = IOFactory::load($temporaryXlsx);
            $sheet = $workbook->getActiveSheet();
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, $sheet->getStyle('A8')->getBorders()->getBottom()->getBorderStyle());
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_NONE, $sheet->getStyle('A9')->getBorders()->getTop()->getBorderStyle());
            $findCellWithValue = static function ($worksheet, string $value): string {
                $coordinates = array_values(array_filter(
                    $worksheet->getCellCollection()->getCoordinates(),
                    fn (string $coordinate): bool => $worksheet->getCell($coordinate)->getValue() === $value
                ));

                return $coordinates[0] ?? '';
            };
            $principalRoleCell = $findCellWithValue($sheet, 'Mengetahui, Kepala Madrasah');
            $teacherRoleCell = $findCellWithValue($sheet, 'Guru Mata Pelajaran');
            $this->assertNotSame('', $principalRoleCell);
            $this->assertNotSame('', $teacherRoleCell);
            $this->assertSame('A', preg_replace('/[0-9]+/', '', $principalRoleCell));
            $this->assertSame('E', preg_replace('/[0-9]+/', '', $teacherRoleCell));
            $this->assertGreaterThan(8, $sheet->getCell($principalRoleCell)->getRow());
            $this->assertSame(
                $sheet->getCell($principalRoleCell)->getRow(),
                $sheet->getCell($teacherRoleCell)->getRow()
            );
            $this->assertTrue($sheet->getStyle('A16')->getFont()->getBold());
            $this->assertNotSame(\PhpOffice\PhpSpreadsheet\Style\Font::UNDERLINE_NONE, $sheet->getStyle('A16')->getFont()->getUnderline());
        } finally {
            @unlink($temporaryXlsx);
        }

        $studentSource = file_get_contents(resource_path('views/reports/pdf/student-results.blade.php'));
        $analysisSource = file_get_contents(resource_path('views/reports/pdf/item-analysis.blade.php'));
        $analysisComponentSource = file_get_contents(app_path('Livewire/Teacher/ItemAnalysis.php'));
        $this->assertSame(2, substr_count($analysisComponentSource, 'getLocalLogoDataUri($school)'));
        $this->assertStringNotContainsString('$school?->logoPath', $analysisComponentSource);
        $headerServiceSource = file_get_contents(app_path('Services/Reporting/ReportHeaderService.php'));
        $this->assertStringContainsString('$profile->documentLogoPath', $headerServiceSource);
        $this->assertStringContainsString('$profile->logoPath', $headerServiceSource);

        $this->assertStringContainsString('data_get($attempt, \'exam.title\', \'-\')', $studentSource);
        $this->assertStringContainsString('data_get($attempt, \'exam.assessment.subject.name\', \'-\')', $studentSource);
        $this->assertStringContainsString('data_get($attempt, \'participant.roster_snapshot.rombel_name\', \'-\')', $studentSource);
        $this->assertStringContainsString('$exam->classrooms?->pluck(\'name\')', $analysisSource);
        $this->assertStringContainsString('\'className\' => $signatureClassName', $analysisSource);

        Storage::fake('local');
        view('reports.pdf.partials.signature-block', [
            'documentType' => 'Analisis Butir Soal',
            'examTitle' => 'Asesmen Sumatif',
            'subjectName' => 'Matematika',
            'className' => 'Kelas 6A',
        ])->render();

        $verificationFiles = Storage::disk('local')->allFiles('qr-verifications');
        $this->assertCount(2, $verificationFiles);
        foreach ($verificationFiles as $file) {
            $payload = json_decode(Storage::disk('local')->get($file), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame('Asesmen Sumatif', $payload['exam_title']);
            $this->assertSame('Matematika', $payload['subject_name']);
            $this->assertSame('Kelas 6A', $payload['class_name']);
        }


        $resultsExport = new ExamResultsExport($exam, collect());
        $resultsXlsx = Excel::raw($resultsExport, \Maatwebsite\Excel\Excel::XLSX);
        $resultsPath = tempnam(sys_get_temp_dir(), 'niskala-results-xlsx-');
        file_put_contents($resultsPath, $resultsXlsx);
        try {
            $resultsSheet = IOFactory::load($resultsPath)->getActiveSheet();
            $this->assertSame('Kelas 6A', $resultsSheet->getCell('B5')->getValue());
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, $resultsSheet->getStyle('A7')->getBorders()->getBottom()->getBorderStyle());
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_NONE, $resultsSheet->getStyle('A8')->getBorders()->getTop()->getBorderStyle());
            $principalRoleCell = $findCellWithValue($resultsSheet, 'Mengetahui, Kepala Madrasah');
            $teacherRoleCell = $findCellWithValue($resultsSheet, 'Guru Mata Pelajaran');
            $this->assertNotSame('', $principalRoleCell);
            $this->assertNotSame('', $teacherRoleCell);
            $this->assertSame('A', preg_replace('/[0-9]+/', '', $principalRoleCell));
            $this->assertSame('L', preg_replace('/[0-9]+/', '', $teacherRoleCell));
            $this->assertGreaterThan(7, $resultsSheet->getCell($principalRoleCell)->getRow());
            $this->assertSame(
                $resultsSheet->getCell($principalRoleCell)->getRow(),
                $resultsSheet->getCell($teacherRoleCell)->getRow()
            );
        } finally {
            @unlink($resultsPath);
        }

        $pdfFilename = 'Analisis_Butir_Soal_asesmen_sumatif_semua_kelas.pdf';
        $component->call('exportPdf')->assertFileDownloaded($pdfFilename);
        $this->assertLessThanOrEqual(65, strlen($pdfFilename));
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $pdfFilename);
        $this->assertSame(1, substr_count($pdfFilename, 'semua_kelas'));
    }
    public function test_subject_names_use_standard_kemenag_and_diknas_abbreviations_without_mid_word_truncation(): void
    {
        $reflection = new \ReflectionClass(ItemAnalysis::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('subjectFilenameSegment');

        foreach ([
            ['Ilmu Pengetahuan Alam dan Sosial', 'IPAS'],
            ['Pendidikan Agama Islam dan Budi Pekerti', 'PAIBP'],
            ['Sejarah Kebudayaan Islam', 'SKI'],
            ["Al-Qur'an, Hadis", 'QH'],
            ['Pendidikan Jasmani, Olahraga, dan Kesehatan', 'PJOK'],
            ['Teknik Produksi dan Pengolahan Hasil Pertanian', 'TPPHP'],
        ] as [$subject, $expected]) {
            $this->assertSame($expected, $method->invoke($instance, $subject), $subject);
        }
    }

}
