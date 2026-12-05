<?php

namespace App\Exports;

use App\Models\Exam;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class ExamResultsExport extends DefaultValueBinder implements FromCollection, WithHeadings, WithMapping, WithCustomValueBinder
{
    private int $rowNumber = 0;

    public function __construct(
        protected Exam $exam,
        protected \Illuminate\Support\Collection $results
    ) {}

    public function collection()
    {
        // A reused export instance must always start numbering from row one.
        $this->rowNumber = 0;

        return $this->results;
    }

    /**
     * Treat all untrusted text as literal strings so names/titles beginning with
     * =, +, -, or @ cannot become executable spreadsheet formulas. Numeric values
     * remain numeric through the default binder.
     */
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function headings(): array
    {
        return [
            'No',
            'Nama Siswa',
            'Kelas/Rombel',
            'Exam',
            'Mapel',
            'Perolehan Poin',
            'Maksimal Poin',
            'Nilai (Skala 100)',
            'Status',
            'Kehadiran',
            'Keterangan Susulan',
            'Submitted At',
            'Finalized At',
        ];
    }

    public function map($attempt): array
    {
        $this->rowNumber++;

        $rombel = data_get($attempt->participant?->roster_snapshot, 'rombel_name')
            ?: data_get($attempt->exam?->assessment_context_snapshot, 'assignment.rombel_name', '-');
        $subject = $attempt->exam->assessment->subject?->name ?? '-';

        $notAttempted = $attempt->status === 'NOT_ATTEMPTED';
        $rawScore = $notAttempted ? '-' : ($attempt->score ? (float) $attempt->score->raw_score : 0.0);
        $maxScore = $notAttempted ? '-' : ($attempt->score ? (float) $attempt->score->max_score : 0.0);
        // Recalculate the displayed 0-100 grade from the authoritative current
        // score totals so the spreadsheet cannot show a stale/mismatched percentage.
        $gradeOnHundred = $notAttempted
            ? '-'
            : ($maxScore > 0 ? round(($rawScore / $maxScore) * 100, 2) : 0.0);
        $attendanceLabels = ['PRESENT' => 'Hadir', 'ABSENT' => 'Tidak Hadir', 'EXCUSED' => 'Izin', 'UNMARKED' => 'Belum Ditandai'];
        $attendanceStatus = $attempt->attendance_status ?: 'UNMARKED';

        return [
            $this->rowNumber,
            $attempt->participant->user->name,
            $rombel,
            $attempt->exam->title,
            $subject,
            $rawScore,
            $maxScore,
            $gradeOnHundred,
            $notAttempted ? 'Belum Mengerjakan' : $attempt->status,
            $attendanceLabels[$attendanceStatus] ?? 'Belum Ditandai',
            $attempt->is_makeup ? 'Susulan' : 'Reguler',
            $attempt->submitted_at?->toDateTimeString(),
            $attempt->score?->finalized_at?->toDateTimeString(),
        ];
    }
}
