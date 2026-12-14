<?php

namespace App\Livewire\Teacher;

use App\Models\Exam;
use App\Models\ExamParticipant;
use App\Services\Analytics\ItemAnalysisService;
use App\Services\TenantBrandingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Livewire\Component;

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
        $filename = 'analisis-butir-soal-'.$this->exam->getKey().'.csv';

        return response()->streamDownload(function () use ($items): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");

            fputcsv($output, [
                'No',
                'Tipe Soal',
                'Total Respon',
                'Tingkat Kesulitan (P)',
                'Daya Pembeda (D)',
                'Status Evaluasi',
            ]);

            foreach ($items as $item) {
                $discrimination = ($item['discrimination_status'] ?? null) === 'insufficient_sample'
                    ? 'Sampel Minimal < 20'
                    : ($item['discrimination_index'] ?? '-');

                fputcsv($output, [
                    $item['sequence'] ?? '-',
                    $item['question_type'] ?? '-',
                    $item['response_count'] ?? 0,
                    $item['difficulty_index'] ?? '-',
                    $discrimination,
                    $item['difficulty_status'] ?? '-',
                ]);
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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

        $participantCount = ExamParticipant::query()
            ->where('tenant_id', $this->exam->tenant_id)
            ->where('exam_id', $this->exam->getKey())
            ->count();

        $pdf = Pdf::loadView('reports.pdf.item-analysis', [
            'exam' => $this->exam,
            'items' => collect($this->items),
            'school' => $school,
            'logoDataUri' => $logoDataUri,
            'participantCount' => $participantCount,
            'printedAt' => now(),
        ])->setPaper('a4', 'landscape');

        $contents = $pdf->output();

        return response()->streamDownload(
            static function () use ($contents): void {
                echo $contents;
            },
            'analisis-butir-soal-'.$this->exam->getKey().'.pdf',
            [
                'Content-Type' => 'application/pdf',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function render()
    {
        return view('livewire.teacher.item-analysis')->layout('layouts.teacher');
    }
}
