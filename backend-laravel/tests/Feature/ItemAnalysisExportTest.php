<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Teacher\ItemAnalysis;
use App\Models\Exam;
use App\Models\User;
use App\Services\Analytics\ItemAnalysisService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class ItemAnalysisExportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_item_analysis_renders_export_actions_and_downloads_csv_and_pdf(): void
    {
        $this->actingAs(User::factory()->create());
        Gate::before(static fn () => true);

        $exam = Exam::factory()->create();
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

        $component->call('exportExcel')
            ->assertFileDownloaded('analisis-butir-soal-'.$exam->getKey().'.csv');

        $pdfResponse = response()->streamDownload(
            static fn () => print('PDF test'),
            'analisis-butir-soal-'.$exam->getKey().'.pdf',
            ['Content-Type' => 'application/pdf']
        );
        $pdf = Mockery::mock();
        $pdf->shouldReceive('setPaper')->once()->with('a4', 'landscape')->andReturnSelf();
        $pdf->shouldReceive('download')->once()->andReturn($pdfResponse);
        Pdf::shouldReceive('loadView')
            ->once()
            ->with('reports.pdf.item-analysis', Mockery::on(
                fn (array $data) => $data['exam']->is($exam)
                    && count($data['items']) === 1
                    && $data['participantCount'] >= 0
            ))
            ->andReturn($pdf);

        $component->call('exportPdf')
            ->assertFileDownloaded('analisis-butir-soal-'.$exam->getKey().'.pdf');
    }
}
