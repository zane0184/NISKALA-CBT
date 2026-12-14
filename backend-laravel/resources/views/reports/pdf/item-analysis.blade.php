<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Analisis Butir Soal</title>
    <style>
        @page { margin: 22mm 12mm 18mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #172033; font-size: 9px; }
        .kop { text-align: center; border-bottom: 3px double #172033; padding-bottom: 10px; margin-bottom: 16px; }
        .kop img { max-height: 64px; max-width: 64px; float: left; }
        .school-name { font-size: 16px; font-weight: bold; text-transform: uppercase; margin: 3px 0; }
        .school-meta { font-size: 8px; margin: 2px 0; }
        h1 { font-size: 14px; text-align: center; margin: 12px 0 4px; text-transform: uppercase; }
        .subtitle { text-align: center; margin: 0 0 14px; font-size: 9px; }
        table { width: 100%; border-collapse: collapse; }
        .identity td { padding: 4px 6px; vertical-align: top; }
        .report th, .report td { border: 1px solid #667085; padding: 6px 5px; }
        .report th { background: #e9edf3; text-align: center; font-weight: bold; }
        .report td.center { text-align: center; }
        .footer { margin-top: 16px; font-size: 8px; text-align: right; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    <header class="kop">
        @if($logoDataUri)
            <img src="{{ $logoDataUri }}" alt="Logo madrasah">
        @endif
        <div class="school-name">{{ data_get($school, 'name', config('app.name', 'Madrasah')) }}</div>
        @if(data_get($school, 'address'))
            <p class="school-meta">{{ data_get($school, 'address') }}</p>
        @endif
        @if(data_get($school, 'phone') || data_get($school, 'email'))
            <p class="school-meta">
                {{ data_get($school, 'phone') }}
                @if(data_get($school, 'phone') && data_get($school, 'email')) | @endif
                {{ data_get($school, 'email') }}
            </p>
        @endif
    </header>

    <h1>Laporan Analisis Butir Soal</h1>
    <p class="subtitle">Evaluasi tingkat kesulitan (P) dan daya pembeda (D) butir soal</p>

    @php
        $className = $exam->classrooms?->pluck('name')->filter()->implode(', ');
        if (blank($className)) {
            $className = $exam->classroom?->name ?: collect($participantRombels ?? [])->filter()->unique()->implode(', ');
        }
        $className = filled($className) ? $className : '-';
        $examTitle = $exam->title ?? '-';
        $subjectName = data_get($exam, 'assessment.subject.name', '-');
    @endphp

    <table class="identity">
        <tr>
            <td width="16%"><strong>Nama Ujian</strong></td>
            <td width="34%">: {{ $exam->title }}</td>
            <td width="16%"><strong>Mata Pelajaran</strong></td>
            <td width="34%">: {{ data_get($exam, 'assessment.subject.name', '-') }}</td>
        </tr>
        <tr>
            <td><strong>Kelas</strong></td>
            <td>: {{ $className }}</td>
            <td><strong>Tanggal</strong></td>
            <td>: {{ optional(data_get($exam, 'scheduled_at', data_get($exam, 'start_at', $exam->created_at)))->format('d/m/Y') ?? '-' }}</td>
        </tr>
        <tr>
            <td><strong>Jumlah Peserta</strong></td>
            <td colspan="3">: {{ $participantCount }}</td>
        </tr>
    </table>

    <table class="report">
        <thead>
            <tr>
                <th width="6%">No</th>
                <th width="17%">Tipe Soal</th>
                <th width="13%">Total Respon</th>
                <th width="17%">Tingkat Kesulitan (P)</th>
                <th width="17%">Daya Pembeda (D)</th>
                <th width="30%">Status Evaluasi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($items as $item)
                <tr>
                    <td class="center">{{ $item['sequence'] }}</td>
                    <td>{{ $item['question_type'] }}</td>
                    <td class="center">{{ $item['response_count'] }}</td>
                    <td class="center">{{ $item['difficulty_index'] ?? '-' }}</td>
                    <td class="center">
                        {{ ($item['discrimination_status'] ?? null) === 'insufficient_sample'
                            ? 'Sampel Minimal < 20'
                            : ($item['discrimination_index'] ?? '-') }}
                    </td>
                    <td>{{ $item['difficulty_status'] ?? '-' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="center">Belum ada data analisis butir soal.</td></tr>
            @endforelse
        </tbody>
    </table>

    @php
        $signatureExamTitle = $examTitle;
        $signatureSubjectName = $subjectName;
        $signatureClassName = $className;
    @endphp
    @include('reports.pdf.partials.signature-block', ['documentType' => 'Analisis Butir Soal', 'examTitle' => $signatureExamTitle, 'subjectName' => $signatureSubjectName, 'className' => $signatureClassName])

    <p class="footer">Dicetak pada: {{ $printedAt->format('d/m/Y H:i:s') }}</p>
</body>
</html>
