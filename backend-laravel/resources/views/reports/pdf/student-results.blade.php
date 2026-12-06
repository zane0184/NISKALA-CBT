<!DOCTYPE html>
<html>
<head>
    <title>Student Results - {{ $student->name }}</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; margin: 0; }
        .info { margin-bottom: 20px; }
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
        <h2 style="text-align: center;">LAPORAN HASIL UJIAN SISWA</h2>
        <p><strong>Nama Siswa:</strong> {{ $student->name }}</p>
        <p><strong>NIS/NISN:</strong> {{ $student->studentProfile?->nis ?? '-' }} / {{ $student->studentProfile?->nisn ?? '-' }}</p>
        <p><strong>Rombel saat ini:</strong> {{ $student->studentProfile?->rombels->first()->name ?? '-' }}</p>
    </div>

    <table class="results-table">
        <thead>
            <tr>
                <th width="5%">No</th>
                <th>Ujian</th>
                <th>Mata Pelajaran</th>
                <th>Rombel saat ujian</th>
                <th width="10%">Skor</th>
                <th width="10%">Persen</th>
                <th width="15%">Tanggal</th>
            </tr>
        </thead>
        <tbody>
            @foreach($results as $index => $attempt)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $attempt->exam->title }}</td>
                    <td>{{ $attempt->exam->assessment->subject->name ?? '-' }}</td>
                    <td>{{ data_get($attempt->participant?->roster_snapshot, 'rombel_name', '-') }}</td>
                    <td>{{ number_format((float) ($attempt->score?->raw_score ?? 0), 2, ',', '.') }} / {{ number_format((float) ($attempt->score?->max_score ?? 0), 2, ',', '.') }}</td>
                    <td>{{ number_format((float) ($attempt->score?->percentage ?? 0), 2, ',', '.') }}%</td>
                    <td>{{ $attempt->submitted_at?->format('d/m/Y') ?? '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer">
        Dicetak pada: {{ now()->format('d/m/Y H:i:s') }}
    </div>
</body>
</html>
