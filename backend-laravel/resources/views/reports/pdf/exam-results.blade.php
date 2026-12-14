<!DOCTYPE html>
<html>
<head>
    <title>Exam Results - {{ $exam->title }}</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; margin: 0; }
        .info { margin-bottom: 20px; }
        .info table { width: 100%; }
        .info td { padding: 2px 0; }
        .results-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .results-table th, .results-table td { border: 1px solid #ccc; padding: 8px; text-align: left; }
        .results-table th { background-color: #f2f2f2; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        @page { margin: 18mm 12mm 18mm 12mm; }
        .footer { position: fixed; bottom: 0; left: 0; right: 0; padding: 0 12mm; box-sizing: border-box; text-align: right; font-size: 10px; }
    </style>
</head>
<body>
    @include('reports.pdf.header')

    <div class="info">
        <h2 style="text-align: center;">LAPORAN HASIL UJIAN</h2>
        <table>
            <tr>
                <td width="15%">Ujian</td>
                <td width="2%">:</td>
                <td>{{ $exam->title }}</td>
                <td width="15%">Mata Pelajaran</td>
                <td width="2%">:</td>
                <td>{{ $exam->assessment->subject->name ?? '-' }}</td>
            </tr>
            <tr>
                <td>Tahun Pelajaran</td>
                <td>:</td>
                <td>{{ $exam->assessment->academicYear->name ?? '-' }}</td>
                <td>Semester</td>
                <td>:</td>
                <td>{{ $exam->assessment->semester->term ?? '-' }}</td>
            </tr>
        </table>
    </div>

    <table class="results-table">
        <thead>
            <tr>
                <th width="5%">No</th>
                <th>Nama Siswa</th>
                <th>Rombel</th>
                <th width="11%">Kehadiran</th>
                <th width="10%">Keterangan</th>
                <th width="10%">Skor</th>
                <th width="9%">Persen</th>
                <th width="15%">Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($results as $index => $attempt)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $attempt->participant?->user?->name ?? '-' }}</td>
                    <td>{{ $attempt->participant?->room_name ?? data_get($attempt->participant?->roster_snapshot, 'rombel_name', '-') }}</td>
                    <td>
                        @switch($attempt->participant?->attendance_status ?? 'UNMARKED')
                            @case('PRESENT') Hadir @break
                            @case('ABSENT') Tidak Hadir @break
                            @case('EXCUSED') Izin @break
                            @default Belum Ditandai
                        @endswitch
                    </td>
                    <td>{{ ($attempt->participant?->is_makeup ?? ($attempt->participant?->eligible_until !== null)) ? 'Susulan' : 'Reguler' }}</td>
                    <td>
                        @if($attempt->status === 'NOT_ATTEMPTED')
                            -
                        @else
                            {{ number_format((float) ($attempt->score?->raw_score ?? 0), 2, ',', '.') }} / {{ number_format((float) ($attempt->score?->max_score ?? 0), 2, ',', '.') }}
                        @endif
                    </td>
                    <td>
                        @if($attempt->status === 'NOT_ATTEMPTED')
                            -
                        @else
                            {{ number_format((float) ($attempt->score?->percentage ?? 0), 2, ',', '.') }}%
                        @endif
                    </td>
                    <td>{{ $attempt->status === 'NOT_ATTEMPTED' ? 'Belum Mengerjakan' : ($attempt->score ? $attempt->score->grading_status : $attempt->status) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @php
        $signatureExamTitle = $exam->title ?? '-';
        $signatureSubjectName = data_get($exam, 'assessment.subject.name', '-');
        $signatureClassNames = collect($results)
            ->map(fn ($attempt) => data_get($attempt, 'participant.room_name') ?? data_get($attempt, 'participant.roster_snapshot.rombel_name'))
            ->filter()
            ->unique()
            ->values();
        $signatureClassName = $signatureClassNames->count() > 1
            ? 'Semua Rombel Peserta'
            : ($signatureClassNames->first() ?? data_get($exam, 'assessment.rombel.name', data_get($exam, 'rombel.name', '-')));
    @endphp
    @include('reports.pdf.partials.signature-block', ['documentType' => 'Laporan Hasil Ujian', 'examTitle' => $signatureExamTitle, 'subjectName' => $signatureSubjectName, 'className' => $signatureClassName])

    <div class="footer">
        Dicetak pada: {{ now()->format('d/m/Y H:i:s') }}
    </div>
</body>
</html>
