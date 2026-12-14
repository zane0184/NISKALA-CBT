<?php

namespace App\Livewire\Teacher;

use App\Exports\FormattedAssessmentExport;
use App\Models\Exam;
use App\Models\ExamParticipant;
use App\Services\Analytics\ItemAnalysisService;
use App\Services\TenantBrandingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Str;

class ItemAnalysis extends Component
{
    public Exam $exam;
    public $items = [];

    public function mount(Exam $exam)
    {
        $this->authorize('viewExamResults', $exam);
        $this->exam = $exam;
        $this->items = app(ItemAnalysisService::class)->getAnalysis($exam);
    }

    public function exportExcel()
    {
        $this->authorize('viewExamResults', $this->exam);

        $items = collect($this->items);
        $filename = $this->readableExportFilename('xlsx');

        return Excel::download(
            new FormattedAssessmentExport($this->exam, $items, 'item-analysis'),
            $filename,
            \Maatwebsite\Excel\Excel::XLSX,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    public function exportPdf()
    {
        $this->authorize('viewExamResults', $this->exam);

        $branding = app(TenantBrandingService::class);
        $school = $branding->currentSchoolProfile();
        $logoDataUri = null;
        $logoPath = $school?->logoPath ? $branding->localPath($school->logoPath) : null;

        if (is_string($logoPath) && is_readable($logoPath)) {
            $mime = mime_content_type($logoPath) ?: 'image/png';
            $logoDataUri = 'data:'.$mime.';base64,'.base64_encode(file_get_contents($logoPath));
        }

        $participantQuery = ExamParticipant::query()
            ->where('tenant_id', $this->exam->tenant_id)
            ->where('exam_id', $this->exam->getKey());
        $participantCount = (clone $participantQuery)->count();
        $participantRombels = $participantQuery->get(['roster_snapshot'])
            ->map(fn (ExamParticipant $participant) => data_get($participant->roster_snapshot, 'rombel_name'))
            ->filter()->unique()->values();

        $pdf = Pdf::loadView('reports.pdf.item-analysis', [
            'exam' => $this->exam,
            'items' => collect($this->items),
            'school' => $school,
            'logoDataUri' => $logoDataUri,
            'participantCount' => $participantCount,
            'participantRombels' => $participantRombels,
            'printedAt' => now(),
        ])->setPaper('a4', 'landscape');

        $contents = $pdf->output();

        return response()->streamDownload(
            static function () use ($contents): void {
                echo $contents;
            },
            $this->readableExportFilename('pdf'),
            [
                'Content-Type' => 'application/pdf',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function readableExportFilename(string $extension): string
    {
        $className = ExamParticipant::query()
            ->where('tenant_id', $this->exam->tenant_id)
            ->where('exam_id', $this->exam->getKey())
            ->get(['roster_snapshot'])
            ->map(fn (ExamParticipant $participant) => data_get($participant->roster_snapshot, 'rombel_name'))
            ->filter()
            ->unique()
            ->implode('_') ?: 'Semua_Kelas';

        return 'Analisis_Butir_Soal_'.Str::slug((string) $this->exam->title, '_')
            .'_'.Str::slug($className, '_').'.'.$extension;
    }

    public function render()
    {
        return view('livewire.teacher.item-analysis')->layout('layouts.teacher');
    }
}
