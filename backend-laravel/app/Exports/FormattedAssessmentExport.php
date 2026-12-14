<?php

namespace App\Exports;

use App\Models\Exam;
use App\Services\TenantBrandingService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class FormattedAssessmentExport extends DefaultValueBinder implements FromArray, WithStyles, ShouldAutoSize, WithTitle, WithCustomValueBinder
{
    private array $rows;
    private array $headings;
    private int $columnCount;

    public function __construct(
        protected Exam $exam,
        protected Collection $records,
        protected string $reportType = 'exam-results'
    ) {
        $this->headings = $reportType === 'item-analysis'
            ? ['No', 'Tipe Soal', 'Total Respon', 'Tingkat Kesulitan (P)', 'Daya Pembeda (D)', 'Status Evaluasi']
            : ['No', 'Nama Siswa', 'Kelas/Rombel', 'Ujian', 'Mata Pelajaran', 'Perolehan Poin', 'Maksimal Poin', 'Nilai (Skala 100)', 'Status', 'Kehadiran', 'Keterangan Susulan', 'Submitted At', 'Finalized At'];
        $this->columnCount = count($this->headings);
        $this->rows = $reportType === 'item-analysis'
            ? $this->mapItemAnalysis()
            : $this->mapExamResults();
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function array(): array
    {
        $school = app(TenantBrandingService::class)->currentSchoolProfile();
        $schoolName = data_get($school, 'name', config('app.name', 'Madrasah'));
        $subjectName = data_get($this->exam, 'assessment.subject.name', '-');
        $classNames = $this->exam->classrooms?->pluck('name')->filter()->unique()->values() ?? collect();
        if ($classNames->isEmpty()) {
            $classroomName = $this->exam->classroom?->name ?? '-';
            if ($classroomName !== '-') {
                $classNames = collect([$classroomName]);
            }
        }
        if ($classNames->isEmpty()) {
            $classNames = $this->records->map(fn ($record) => data_get($record, 'participant.roster_snapshot.rombel_name'))->filter()->unique()->values();
        }
        $className = $classNames->isNotEmpty() ? $classNames->implode(', ') : '-';
        $timezone = data_get($school, 'timezone') ?: config('app.timezone', 'Asia/Jakarta');
        $place = data_get($school, 'city') ?: data_get($school, 'regency') ?: data_get($school, 'address') ?: 'Tempat';
        $localNow = now($timezone);
        $timezoneAbbreviation = match ($timezone) {
            'Asia/Jakarta' => 'WIB',
            'Asia/Makassar' => 'WITA',
            'Asia/Jayapura' => 'WIT',
            default => $localNow->format('T'),
        };
        $localDate = $localNow->locale('id')->translatedFormat('d F Y').' '.$timezoneAbbreviation;
        $principalName = data_get($school, 'principal_name') ?: 'Kepala Madrasah';
        $principalNip = data_get($school, 'principal_nip') ?: '-';
        $teacher = auth()->user();
        $teacherName = $teacher?->name ?: 'Guru Mata Pelajaran';
        $teacherNip = data_get($teacher, 'nip') ?: '-';

        $blankRow = array_fill(0, $this->columnCount, null);
        $signatureDate = array_fill(0, $this->columnCount, null);
        $signatureDate[$this->columnCount - 2] = $place.', '.$localDate;
        $signatureRoles = array_fill(0, $this->columnCount, null);
        $signatureRoles[0] = 'Mengetahui, Kepala Madrasah';
        $signatureRoles[$this->columnCount - 2] = 'Guru Mata Pelajaran';
        $signatureNames = array_fill(0, $this->columnCount, null);
        $signatureNames[0] = $principalName;
        $signatureNames[$this->columnCount - 2] = $teacherName;
        $signatureNips = array_fill(0, $this->columnCount, null);
        $signatureNips[0] = 'NIP. '.($principalNip ?: '-');
        $signatureNips[$this->columnCount - 2] = 'NIP. '.($teacherNip ?: '-');

        return array_merge([
            ['LAPORAN '.($this->reportType === 'item-analysis' ? 'ANALISIS BUTIR SOAL' : 'HASIL UJIAN')],
            ['Madrasah', $schoolName],
            ['Nama Ujian', $this->exam->title ?: '-'],
            ['Mata Pelajaran', $subjectName],
            ['Kelas/Rombel', $className],
            [],
            $this->headings,
        ], $this->rows, [
            $blankRow,
            $blankRow,
            $signatureDate,
            $signatureRoles,
            $blankRow,
            $blankRow,
            $blankRow,
            $signatureNames,
            $signatureNips,
        ]);
    }

    public function title(): string
    {
        return $this->reportType === 'item-analysis' ? 'Analisis Butir Soal' : 'Rekap Hasil Ujian';
    }

    public function styles(Worksheet $sheet): array
    {
        $lastColumn = $sheet->getHighestColumn();
        $lastColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($lastColumn);
        $dataLastRow = 7 + count($this->rows);
        $signatureDateRow = $dataLastRow + 3;
        $signatureRoleRow = $dataLastRow + 4;
        $signatureNameRow = $dataLastRow + 8;
        $signatureNipRow = $dataLastRow + 9;
        $leftLastColumn = 'B';
        $rightFirstColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastColumnIndex - 1);

        $sheet->mergeCells('A1:'.$lastColumn.'1');
        foreach ([2, 3, 4, 5] as $row) {
            $sheet->mergeCells('B'.$row.':'.$lastColumn.$row);
        }
        $sheet->mergeCells($rightFirstColumn.$signatureDateRow.':'.$lastColumn.$signatureDateRow);
        foreach ([$signatureRoleRow, $signatureNameRow, $signatureNipRow] as $row) {
            $sheet->mergeCells('A'.$row.':'.$leftLastColumn.$row);
            $sheet->mergeCells($rightFirstColumn.$row.':'.$lastColumn.$row);
        }

        $sheet->getStyle('A7:'.$lastColumn.$dataLastRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('A7:'.$lastColumn.'7')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '1E293B']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A2:A5')->getFont()->setBold(true);
        $sheet->getStyle($rightFirstColumn.$signatureDateRow.':'.$lastColumn.$signatureDateRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle('A'.$signatureRoleRow.':'.$lastColumn.$signatureNipRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('A'.$signatureNameRow.':'.$lastColumn.$signatureNameRow)->getFont()->setBold(true)->setUnderline(true);
        $sheet->getStyle('A'.$signatureNipRow.':'.$lastColumn.$signatureNipRow)->getFont()->setBold(false);
        $sheet->getStyle('A8:'.$lastColumn.$dataLastRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getStyle('A7:'.$lastColumn.$dataLastRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        if ($this->reportType !== 'item-analysis' && $dataLastRow >= 8) {
            $sheet->getStyle('F8:H'.$dataLastRow)->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $sheet->getRowDimension(7)->setRowHeight(30);

        return [];
    }

    private function mapItemAnalysis(): array
    {
        return $this->records->map(function (array $item): array {
            $discrimination = ($item['discrimination_status'] ?? null) === 'insufficient_sample'
                ? 'Sampel Minimal < 20'
                : ($item['discrimination_index'] ?? '-');

            return [
                $item['sequence'] ?? '-',
                $item['question_type'] ?? '-',
                $item['response_count'] ?? 0,
                $item['difficulty_index'] ?? '-',
                $discrimination,
                $item['difficulty_status'] ?? '-',
            ];
        })->all();
    }

    private function mapExamResults(): array
    {
        return $this->records->values()->map(function ($attempt, int $index): array {
            $rombel = data_get($attempt->participant?->roster_snapshot, 'rombel_name')
                ?: data_get($attempt->exam?->assessment_context_snapshot, 'assignment.rombel_name', '-');
            $subject = $attempt->exam->assessment->subject?->name ?? '-';
            $notAttempted = $attempt->status === 'NOT_ATTEMPTED';
            $rawScore = $notAttempted ? '-' : ($attempt->score ? (float) $attempt->score->raw_score : 0.0);
            $maxScore = $notAttempted ? '-' : ($attempt->score ? (float) $attempt->score->max_score : 0.0);
            $grade = $notAttempted ? '-' : ($maxScore > 0 ? round(($rawScore / $maxScore) * 100, 2) : 0.0);
            $attendance = ['PRESENT' => 'Hadir', 'ABSENT' => 'Tidak Hadir', 'EXCUSED' => 'Izin', 'UNMARKED' => 'Belum Ditandai'];

            return [
                $index + 1,
                $attempt->participant->user->name,
                $rombel,
                $attempt->exam->title,
                $subject,
                $rawScore,
                $maxScore,
                $grade,
                $notAttempted ? 'Belum Mengerjakan' : $attempt->status,
                $attendance[$attempt->attendance_status ?: 'UNMARKED'] ?? 'Belum Ditandai',
                $attempt->is_makeup ? 'Susulan' : 'Reguler',
                $attempt->submitted_at?->toDateTimeString(),
                $attempt->score?->finalized_at?->toDateTimeString(),
            ];
        })->all();
    }
}
