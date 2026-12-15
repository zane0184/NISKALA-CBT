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
        h2 { page-break-after: avoid; }
        .results-table { page-break-inside: auto; }
        .results-table tr { page-break-inside: avoid; page-break-after: auto; }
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
        <p><strong>Rombel saat ini:</strong> {{ $student->studentProfile?->rombels?->first()?->name ?? '-' }}</p>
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
                    <td>{{ data_get($attempt, 'exam.title', '-') }}</td>
                    <td>{{ data_get($attempt, 'exam.assessment.subject.name', '-') }}</td>
                    <td>{{ data_get($attempt, 'participant.roster_snapshot.rombel_name', '-') }}</td>
                    <td>{{ number_format((float) data_get($attempt, 'score.raw_score', 0), 2, ',', '.') }} / {{ number_format((float) data_get($attempt, 'score.max_score', 0), 2, ',', '.') }}</td>
                    <td>{{ number_format((float) data_get($attempt, 'score.percentage', 0), 2, ',', '.') }}%</td>
                    <td>{{ data_get($attempt, 'submitted_at') ? \Illuminate\Support\Carbon::parse(data_get($attempt, 'submitted_at'))->format('d/m/Y') : '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @foreach($results as $attempt)
        @php
            $detail = $detailedResults[data_get($attempt, 'id')] ?? null;
        @endphp
        @if($detail)
            <h2 style="margin-top: 24px; font-size: 14px;">{{ 'II — REKAP KETERCAPAIAN CP / TP / ATP' }}</h2>
            <p><strong>Ujian:</strong> {{ data_get($attempt, 'exam.title', '-') }}</p>
            <table class="results-table">
                <thead>
                    <tr>
                        <th width="8%">Kategori</th>
                        <th>Kode &amp; Deskripsi</th>
                        <th width="12%">Jumlah Soal</th>
                        <th width="15%">Ketercapaian</th>
                        <th width="18%">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(['CP', 'TP', 'ATP'] as $category)
                        @foreach(data_get($detail, 'curriculum.sections.'.$category, []) as $row)
                            <tr>
                                <td>{{ $category }}</td>
                                <td><strong>{{ $row['code'] ?: 'Tanpa Kode' }}</strong><br>{{ $row['description'] }}</td>
                                <td>{{ $row['question_count'] }}</td>
                                <td>{{ number_format((float) $row['average_achievement'], 2, ',', '.') }}%</td>
                                <td>{{ $row['status'] }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    @if(($detail['curriculum']['unmapped']['question_count'] ?? 0) > 0)
                        <tr>
                            <td colspan="2">Belum Terpetakan</td>
                            <td>{{ $detail['curriculum']['unmapped']['question_count'] }}</td>
                            <td>{{ is_numeric($detail['curriculum']['unmapped']['achievement_percentage'] ?? null) ? number_format((float) $detail['curriculum']['unmapped']['achievement_percentage'], 2, ',', '.') : '-' }}</td>
                            <td>Perlu Penguatan</td>
                        </tr>
                    @endif
                </tbody>
            </table>

            <h2 style="margin-top: 24px; font-size: 14px;">III — RINCIAN JAWABAN SISWA PER NOMOR SOAL</h2>
            <table class="results-table">
                <thead>
                    <tr>
                        <th width="6%">No</th>
                        <th>Ringkasan Soal</th>
                        <th>Jawaban Siswa</th>
                        <th width="15%">Status</th>
                        <th width="14%">Skor</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($detail['questions'] as $question)
                        <tr>
                            <td>{{ $question['number'] }}</td>
                            <td>{{ $question['question'] }}</td>
                            <td>{{ $question['answer'] }}</td>
                            <td>{{ $question['status'] }}</td>
                            <td>{{ number_format($question['awarded'], 2, ',', '.') }} / {{ number_format($question['maximum'], 2, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Rincian jawaban belum tersedia.</td></tr>
                    @endforelse
                </tbody>
            </table>
        @endif
    @endforeach

    @php
        $signatureAttempts = collect($results instanceof \Illuminate\Pagination\AbstractPaginator ? $results->getCollection() : $results);
        $signatureExamTitles = $signatureAttempts->map(fn ($attempt) => data_get($attempt, 'exam.title', '-'))->filter()->unique()->values();
        $signatureSubjectNames = $signatureAttempts->map(fn ($attempt) => data_get($attempt, 'exam.assessment.subject.name', '-'))->filter(fn ($name) => $name !== '-')->unique()->values();
        $signatureClassNames = $signatureAttempts->map(fn ($attempt) => data_get($attempt, 'participant.roster_snapshot.rombel_name', '-'))->filter(fn ($name) => $name !== '-')->unique()->values();
        $signatureExamTitle = $signatureExamTitles->isNotEmpty() ? $signatureExamTitles->implode(', ') : '-';
        $signatureSubjectName = $signatureSubjectNames->isNotEmpty() ? $signatureSubjectNames->implode(', ') : '-';
        if ($signatureClassNames->count() > 1) {
            $signatureClassName = 'Semua Rombel Peserta';
        } else {
            $signatureClassName = $signatureClassNames->first()
                ?? data_get($student, 'studentProfile.rombels.0.name') ?? '-';
        }
    @endphp
    @include('reports.pdf.partials.signature-block', [
        'documentType' => 'Laporan Hasil Ujian Siswa',
        'examTitle' => $signatureExamTitle,
        'subjectName' => $signatureSubjectName,
        'className' => $signatureClassName,
    ])

    <div class="footer">
        Dicetak pada: {{ now()->format('d/m/Y H:i:s') }}
    </div>
</body>
</html>
