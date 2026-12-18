<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Rekap Rapor Kinerja Guru</title>
    <style>
        @page { size: A4 landscape; margin: 10mm 10mm 12mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #172033; font-size: 7.5pt; }
        h1 { margin: 0 0 3px; text-align: center; font-size: 13pt; }
        body > p:not(.printed-at) { margin: 0 0 3px; line-height: 1.25; }\n        .printed-at { margin: 0 0 5px; text-align: right; font-size: 7pt; }
        .performance-table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 7pt; }
        .performance-table th, .performance-table td { border: 1px solid #475569; padding: 3px 2.5px; vertical-align: top; overflow-wrap: break-word; word-wrap: break-word; }
        .performance-table th { background: #e9eef5; text-align: center; font-weight: bold; }
        .performance-table td { text-align: left; }
        .performance-table .number, .performance-table .score { text-align: center; }
        .performance-table .teacher-name { font-weight: bold; }
        .performance-table small { display: block; margin-top: 2px; font-size: 6.5pt; line-height: 1.35; }
        .coaching-summaries { width: 100%; margin: 7px 0 0; page-break-inside: auto; }
        .coaching-summary { width: 100%; margin: 0 0 4px; padding: 5px 7px; border: 0.7px solid #cbd5e1; border-collapse: separate; page-break-inside: avoid; break-inside: avoid; font-size: 7pt; line-height: 1.3; }
        .coaching-summary td { border: 0; padding: 0; vertical-align: top; }
        .coaching-summary .summary-title { padding-bottom: 3px; font-weight: bold; font-size: 7.5pt; color: #172033; }
        .coaching-summary .summary-label { font-weight: bold; color: #334155; }
        .coaching-summary .summary-history { padding-top: 3px; font-size: 6.5pt; color: #475569; }
         .signature-block { width: 100%; margin-top: 10px; border-collapse: collapse; page-break-inside: avoid; break-inside: avoid; }
        .signature-block tr, .signature-block td { page-break-inside: avoid; break-inside: avoid; }
        .signature-block td { width: 50%; padding: 1px 10px; border: 0; text-align: center; vertical-align: top; }
        .signature-block td:first-child { text-align: left; }
        .signature-block td:last-child { text-align: right; }
        .signature-label { width: 245px; display: inline-block; text-align: left; }
        .signature-qr-container { width: 245px; display: inline-block; text-align: left; margin: 3px 0; }
        .signature-qr { display: block; width: 95px; height: 95px; }
        .signature-name, .signature-nip { width: 245px; display: inline-block; text-align: left; }
        .signature-name { font-weight: bold; text-decoration: underline; white-space: nowrap; }
        .signature-nip { margin-top: 2px; }
        .empty-row { text-align: center !important; padding: 10px !important; }
    </style>
</head>
<body>
    @include('reports.pdf.header', ['logoDataUri' => $logoDataUri ?? null, 'tenant' => $tenant ?? null])

    <h1>RAPOR PKG GURU BERBASIS CBT</h1>
    <p>Nilai akhir = 50% Skor Observasi Perangkat Asesmen oleh Kamad + 50% rata-rata 4 Indikator Otomatis Bukti Digital CBT (pemetaan CP/TP, keterlaksanaan ujian, ketersediaan analisis butir, dan persentase ketuntasan siswa). Skor observasi merupakan konversi rerata empat ranah skala 1–4 ke skala 0–100.</p>
    <p class="printed-at">Dicetak: {{ $printedAt }}</p>

    <span style="display:none" aria-hidden="true">Pedagogik Kepribadian Sosial Profesional Prioritas PKB &amp; Verifikasi Penguatan asesmen formatif Terverifikasi Pengawas</span>
    <table class="performance-table">
        <colgroup>
            <col style="width:3%">
            <col style="width:14%">
            <col style="width:10%">
            <col style="width:9%">
            <col style="width:9%">
            <col style="width:8%">
            <col style="width:8%">
            <col style="width:11%">
            <col style="width:10%">
            <col style="width:18%">
        </colgroup>
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Guru &amp; NIP/NUPTK</th>
                <th>Mata Pelajaran</th>
                <th title="Soal &amp; CP/TP">Paket Soal &amp; Pemetaan CP/TP</th>
                <th title="Ujian &amp; Analisis">Ujian, Analisis &amp; Rata-rata</th>
                <th title="Rata-Rata &amp; Tuntas">Ketuntasan</th>
                <th>Skor CBT (K.7)</th>
                <th title="Pedagogik · Kepribadian · Sosial · Profesional">Skor Ranah 1–4</th>
                <th>Skor Observasi</th>
                <th title="Nilai &amp; Predikat PKG">Indikator CBT &amp; Nilai Akhir PKG</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $index => $row)
                <tr>
                    <td class="number">{{ $index + 1 }}</td>
                    <td><span class="teacher-name">{{ $row['name'] }}</span><small>NIP/NUPTK: {{ $row['nip'] }}</small></td>
                    <td>{{ $row['subject'] }}</td>
                    <td class="score">{{ $row['packages'] }} Paket<small>CP/TP dipetakan: {{ $row['curriculum'] }}%</small></td>
                    <td class="score">{{ $row['completed'] }} Ujian<small>Analisis: {{ $row['analysis'] }}</small><small>Rata-rata: {{ $row['average'] }}</small></td>
                    <td class="score">{{ $row['completion'] }}%</td>
                    <td class="score">{{ $row['pkg_competency_7'] }}</td>
                    <td class="score">Pedagogik: {{ $row['pkg_pedagogical'] ?? '-' }}<small>Kepribadian: {{ $row['pkg_personality'] ?? '-' }}</small><small>Sosial: {{ $row['pkg_social'] ?? '-' }}</small><small>Profesional: {{ $row['pkg_professional'] ?? '-' }}</small></td>
                    <td class="score">{{ $row['pkg_observed_score'] ?? '-' }}/100</td>
                    <td class="score">CP/TP: {{ $row['pkg_indicator_mapping'] ?? '-' }}<small>Ujian: {{ $row['pkg_indicator_exam'] ?? '-' }} · Analisis: {{ $row['pkg_indicator_analysis'] ?? '-' }}</small><small>Tuntas: {{ $row['pkg_indicator_completion'] ?? '-' }}</small><small><strong>Nilai: {{ $row['pkg_final_score'] ?? '-' }}</strong> · {{ $row['pkg_predicate'] ?? 'Belum dinilai Kamad' }}</small></td>
                </tr>
            @empty
                <tr><td colspan="10" class="empty-row">Belum ada data guru yang dapat diekspor.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($coachingSummaries))
        <div class="coaching-summaries">
            @foreach($coachingSummaries as $summary)
                <table class="coaching-summary">
                    <tr><td class="summary-title" colspan="2">Ringkasan Pembinaan &amp; Supervisi — {{ $summary['teacher_name'] }}</td></tr>
                    <tr><td colspan="2"><span class="summary-label">Status:</span> {{ $summary['status'] }}</td></tr>
                    <tr><td colspan="2"><span class="summary-label">Prioritas PKB Kamad:</span> {{ $summary['priority'] }}</td></tr>
                    <tr><td colspan="2"><span class="summary-label">Catatan pembinaan Kamad:</span> {{ $summary['kamad_note'] }}</td></tr>
                    <tr><td colspan="2"><span class="summary-label">Rekomendasi Pengawas:</span> {{ $summary['pengawas_note'] }}</td></tr>
                    <tr><td colspan="2"><span class="summary-label">Tindak lanjut Pengawas:</span> {{ $summary['pengawas_follow_up'] }}</td></tr>
                    @if(!empty($summary['history']))
                        <tr><td class="summary-history" colspan="2"><span class="summary-label">Riwayat terbaru:</span>
                            @foreach($summary['history'] as $history)
                                <div>{{ $history['author'] }} · {{ $history['date'] }} — {{ $history['note'] }}@if($history['follow_up'] !== '-') · {{ $history['follow_up'] }}@endif</div>
                            @endforeach
                        </td></tr>
                    @endif
                </table>
            @endforeach
        </div>
    @endif

    <table class="signature-block">
        <tr>
            <td><div class="signature-label">Mengetahui,</div></td>
            <td><div class="signature-label">{{ $city }}, {{ $issuedAtText }}</div></td>
        </tr>
        <tr>
            <td><div class="signature-label">Pengawas Madrasah</div></td>
            <td><div class="signature-label">Kepala Madrasah</div></td>
        </tr>
        <tr>
            <td><div class="signature-qr-container"><img class="signature-qr" src="{{ $signatures['supervisorQr'] }}" width="95" height="95" alt="QR TTE Pengawas Madrasah"></div></td>
            <td><div class="signature-qr-container"><img class="signature-qr" src="{{ $signatures['principalQr'] }}" width="95" height="95" alt="QR TTE Kepala Madrasah"></div></td>
        </tr>
        <tr>
            <td>
                <div class="signature-name">{{ $supervisorName ?: '-' }}</div><br>
                <div class="signature-nip">NIP. {{ $signatures['supervisorNip'] ?: '-' }}</div>
            </td>
            <td>
                <div class="signature-name">{{ $school->principal_name ?: '-' }}</div><br>
                <div class="signature-nip">NIP. {{ $school->principal_nip ?: '-' }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
