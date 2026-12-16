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

    public function buildPdfForBundle(Exam $exam): string
    {
        $actor = auth()->user();
        abort_unless(
            $actor
            && $actor->hasExactlyOneOfRoles(['KAMAD', 'PENGAWAS_MADRASAH'])
            && $actor->hasPermission('report.view')
            && (string) $actor->tenant_id === (string) $exam->tenant_id
            && $exam->locked_at !== null
            && in_array($exam->status, ['PUBLISHED', 'CLOSED', 'COMPLETED'], true),
            403
        );

        $items = app(ItemAnalysisService::class)->getAnalysis($exam);
        $branding = app(TenantBrandingService::class);
        $school = $branding->currentSchoolProfile();
        $logoDataUri = null;
        $logoPath = $school?->logoPath ? $branding->localPath($school->logoPath) : null;

        if (is_string($logoPath) && is_readable($logoPath)) {
            $mime = mime_content_type($logoPath) ?: 'image/png';
            $logoDataUri = 'data:'.$mime.';base64,'.base64_encode(file_get_contents($logoPath));
        }

        $participantQuery = ExamParticipant::query()
            ->where('tenant_id', $exam->tenant_id)
            ->where('exam_id', $exam->getKey());
        $participantCount = (clone $participantQuery)->count();
        $participantRombels = $participantQuery->get(['roster_snapshot'])
            ->map(fn (ExamParticipant $participant) => data_get($participant->roster_snapshot, 'rombel_name'))
            ->filter()->unique()->values();

        return Pdf::loadView('reports.pdf.item-analysis', [
            'exam' => $exam,
            'items' => collect($items),
            'school' => $school,
            'logoDataUri' => $logoDataUri,
            'participantCount' => $participantCount,
            'participantRombels' => $participantRombels,
            'printedAt' => now(),
        ])->setPaper('a4', 'landscape')->output();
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

    private function subjectFilenameSegment(?string $subjectName): string
    {
        $normalized = mb_strtolower(trim((string) $subjectName), 'UTF-8');
        $normalized = str_replace(["’", "‘", "'", '"'], '', $normalized);
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;
        $normalized = trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
        $abbreviations = [
            'ilmu pengetahuan alam dan sosial' => 'IPAS', 'ilmu pengetahuan alam' => 'IPA',
            'ilmu pengetahuan sosial' => 'IPS', 'pendidikan pancasila dan kewarganegaraan' => 'PPKn',
            'pendidikan kewarganegaraan' => 'PKn', 'pendidikan pancasila' => 'PP',
            'pendidikan jasmani olahraga dan kesehatan' => 'PJOK', 'pendidikan jasmani dan kesehatan' => 'Penjaskes',
            'seni budaya dan prakarya' => 'SBdP', 'seni budaya dan keterampilan' => 'SBK',
            'prakarya dan kewirausahaan' => 'PKWU', 'teknologi informasi dan komunikasi' => 'TIK',
            'bimbingan dan konseling' => 'BK', 'matematika tingkat lanjut' => 'Matematika_TL',
            'sejarah indonesia' => 'Sejarah_ID', 'bahasa indonesia' => 'B_Indonesia',
            'bahasa inggris tingkat lanjut' => 'B_Inggris_TL', 'bahasa inggris' => 'B_Inggris',
            'bahasa jepang' => 'B_Jepang', 'bahasa jerman' => 'B_Jerman', 'bahasa mandarin' => 'B_Mandarin',
            'bahasa prancis' => 'B_Prancis', 'bahasa perancis' => 'B_Prancis',
            'bahasa korea' => 'B_Korea', 'bahasa dan sastra indonesia' => 'Sastra_ID',
            'bahasa dan sastra inggris' => 'Sastra_EN', 'bahasa dan sastra arab' => 'Sastra_AR',
            'pendidikan agama islam dan budi pekerti' => 'PAIBP', 'pendidikan agama islam' => 'PAI',
            'pendidikan agama kristen dan budi pekerti' => 'PAK', 'pendidikan agama kristen' => 'PAK',
            'pendidikan agama katolik dan budi pekerti' => 'PAKat', 'pendidikan agama katolik' => 'PAKat',
            'pendidikan agama hindu dan budi pekerti' => 'PAH', 'pendidikan agama hindu' => 'PAH',
            'pendidikan agama buddha dan budi pekerti' => 'PAB', 'pendidikan agama buddha' => 'PAB',
            'pendidikan agama khonghucu dan budi pekerti' => 'PAKh', 'pendidikan agama khonghucu' => 'PAKh',
            'sejarah kebudayaan islam' => 'SKI', 'al quran hadis' => 'QH', 'al quran hadits' => 'QH',
            'baca tulis al quran' => 'BTQ', 'bahasa arab' => 'B_Arab', 'ilmu tafsir' => 'Ilmu_Tafsir',
            'ilmu hadis' => 'Ilmu_Hadis', 'ilmu hadits' => 'Ilmu_Hadis',
            'ushul fikih' => 'Ushul_Fikih', 'ushul fiqih' => 'Ushul_Fikih',
            'ilmu kalam' => 'Ilmu_Kalam', 'akhlak tasawuf' => 'Akhlak_Tasawuf',
            'pendidikan lingkungan dan budaya jakarta' => 'PLBJ', 'pendidikan lingkungan budaya jakarta' => 'PLBJ',
            'pendidikan lingkungan hidup' => 'PLH', 'bahasa jawa' => 'B_Jawa', 'bahasa sunda' => 'B_Sunda',
            'bahasa madura' => 'B_Madura', 'bahasa bali' => 'B_Bali', 'bahasa bugis' => 'B_Bugis',
            'bahasa makassar' => 'B_Makassar', 'bahasa minangkabau' => 'B_Minang', 'bahasa batak' => 'B_Batak',
        ];
        if (isset($abbreviations[$normalized])) {
            return $abbreviations[$normalized];
        }
        $words = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ignored = ['dan', 'di', 'ke', 'dari', 'yang', 'untuk', 'pada', 'serta'];
        if (mb_strlen((string) $subjectName, 'UTF-8') > 20 && count($words) >= 3) {
            $initials = array_map(
                static fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8'),
                array_values(array_filter($words, static fn (string $word): bool => !in_array($word, $ignored, true)))
            );
            return implode('', $initials) ?: 'Mapel';
        }
        return Str::slug(trim((string) $subjectName) ?: 'tidak_diketahui', '_');
    }

    private function readableExportFilename(string $extension): string
    {
        $subjectName = $this->exam->assessment?->subject?->name
            ?: (string) $this->exam->title;
        $className = ExamParticipant::query()
            ->where('tenant_id', $this->exam->tenant_id)
            ->where('exam_id', $this->exam->getKey())
            ->get(['roster_snapshot'])
            ->map(fn (ExamParticipant $participant) => data_get($participant->roster_snapshot, 'rombel_name'))
            ->filter()
            ->unique()
            ->first() ?: 'Semua_Kelas';

        $segments = [
            $this->subjectFilenameSegment((string) $subjectName),
            Str::slug((string) $className, '_'),
        ];
        $filename = 'Analisis_Butir_Soal_'.implode('_', array_filter($segments)).'.'.$extension;

        while (strlen($filename) > 65) {
            $changed = false;
            foreach ([0, 1] as $index) {
                if ($segments[$index] === '') {
                    continue;
                }
                $shortened = preg_replace('/_[^_]+$/', '', $segments[$index]);
                $segments[$index] = $shortened === $segments[$index] ? '' : $shortened;
                $changed = true;
                break;
            }
            if (!$changed) {
                break;
            }
            $filename = 'Analisis_Butir_Soal_'.implode('_', array_filter($segments)).'.'.$extension;
        }

        return $filename;
    }

    public function render()
    {
        return view('livewire.teacher.item-analysis')->layout('layouts.teacher');
    }
}
