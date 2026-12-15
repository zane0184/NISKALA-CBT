<!DOCTYPE html>
<html>
<head>
    <title>Exam Summary - {{ $summary['exam_title'] }}</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; margin: 0; }
        .summary-box { margin-bottom: 30px; }
        .summary-table { width: 100%; border-collapse: collapse; }
        .summary-table td { padding: 10px; border: 1px solid #ccc; }
        .label { font-weight: bold; width: 40%; background-color: #f9f9f9; }
        tr { page-break-inside: avoid; }
        @page { margin: 18mm 12mm 18mm 12mm; }
        .footer { position: fixed; bottom: 0; left: 0; right: 0; padding: 0 12mm; box-sizing: border-box; text-align: right; font-size: 10px; }
    </style>
</head>
<body>
    @include('reports.pdf.header')

    <h2 style="text-align: center; margin-bottom: 15px;">RINGKASAN HASIL UJIAN</h2>

    <div class="summary-box">
        <table class="summary-table">
            <tr>
                <td class="label">Judul Ujian</td>
                <td>{{ $summary['exam_title'] }}</td>
            </tr>
            <tr>
                <td class="label">Total Peserta</td>
                <td>{{ $summary['participant_count'] }}</td>
            </tr>
            <tr>
                <td class="label">Total Percobaan (Attempt)</td>
                <td>{{ $summary['attempt_count'] }}</td>
            </tr>
            <tr>
                <td class="label">Telah Dinilai</td>
                <td>{{ $summary['total_scored'] }}</td>
            </tr>
            <tr>
                <td class="label">Status Final</td>
                <td>{{ $summary['finalized_count'] }}</td>
            </tr>
            <tr>
                <td class="label">Menunggu Koreksi Manual</td>
                <td>{{ $summary['pending_manual_count'] }}</td>
            </tr>
            <tr>
                <td class="label">Rata-rata Persentase</td>
                <td>{{ $summary['average_percentage'] }}%</td>
            </tr>
            <tr>
                <td class="label">Persentase Tertinggi</td>
                <td>{{ $summary['highest_percentage'] }}%</td>
            </tr>
            <tr>
                <td class="label">Persentase Terendah</td>
                <td>{{ $summary['lowest_percentage'] }}%</td>
            </tr>
            <tr>
                <td class="label">Rata-rata Skor</td>
                <td>{{ $summary['average_score'] }}</td>
            </tr>
            <tr>
                <td class="label">Skor Tertinggi</td>
                <td>{{ $summary['highest_score'] }}</td>
            </tr>
            <tr>
                <td class="label">Skor Terendah</td>
                <td>{{ $summary['lowest_score'] }}</td>
            </tr>
        </table>
    </div>

    @php
        $signatureExamTitle = data_get($summary, 'exam_title', '-');
        $signatureSubjectName = data_get($summary, 'subject_name')
            ?? data_get($summary, 'subject.name')
            ?? data_get($summary, 'exam.assessment.subject.name', '-');
        $signatureClassName = data_get($summary, 'class_name')
            ?? data_get($summary, 'rombel_name')
            ?? data_get($summary, 'rombel.name')
            ?? data_get($summary, 'exam.classroom.name')
            ?? data_get($summary, 'exam.assessment.rombel.name')
            ?? data_get($summary, 'exam.rombel.name', '-');
    @endphp
    @include('reports.pdf.partials.signature-block', [
        'documentType' => 'Ringkasan Hasil Ujian',
        'examTitle' => $signatureExamTitle,
        'subjectName' => $signatureSubjectName,
        'className' => $signatureClassName,
    ])

    <div class="footer">
        Dicetak pada: {{ now()->format('d/m/Y H:i:s') }}
    </div>
</body>
</html>
