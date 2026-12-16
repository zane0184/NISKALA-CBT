<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Rekap Rapor Kinerja Guru</title>
    <style>
        @page { size: A4 landscape; margin: 10mm 10mm 12mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #172033; font-size: 7.5pt; }
        h1 { margin: 0 0 5px; text-align: center; font-size: 13pt; }
        .printed-at { margin: 0 0 8px; text-align: right; font-size: 7pt; }
        .performance-table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 7.5pt; word-wrap: break-word; }
        .performance-table th, .performance-table td { border: 1px solid #475569; padding: 3px 2px; vertical-align: top; overflow-wrap: break-word; word-wrap: break-word; }
        .performance-table th { background: #e9eef5; text-align: center; font-weight: bold; }
        .performance-table td { text-align: left; }
        .performance-table .number, .performance-table .score { text-align: center; }
        .performance-table .teacher-name { font-weight: bold; }
        .performance-table small { display: block; margin-top: 2px; font-size: 6.5pt; }
        .signature-block { width: 100%; margin-top: 22px; border-collapse: collapse; page-break-inside: avoid; break-inside: avoid; }
        .signature-block tr, .signature-block td { page-break-inside: avoid; break-inside: avoid; }
        .signature-block td { width: 50%; padding: 2px 12px; border: 0; text-align: center; vertical-align: top; }
        .signature-label { width: 245px; display: inline-block; text-align: left; }
        .signature-qr-container { width: 245px; display: inline-block; text-align: left; margin: 6px 0; }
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

    <span style="display:none" aria-hidden="true">Pedagogik Kepribadian Sosial Profesional</span>
    <table class="performance-table">
        <colgroup>
            <col style="width:3%">
            <col style="width:12%">
            <col style="width:9%">
            <col style="width:5%">
            <col style="width:5%">
            <col style="width:5%">
            <col style="width:5%">
            <col style="width:6%">
            <col style="width:6%">
            <col style="width:6%">
            <col style="width:6%">
            <col style="width:5%">
            <col style="width:10%">
            <col style="width:8%">
            <col style="width:9%">
        </colgroup>
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Guru &amp; NIP/NUPTK</th>
                <th>Mata Pelajaran</th>
                <th>Soal &amp; CP/TP</th>
                <th>Ujian &amp; Analisis</th>
                <th>Rata-Rata &amp; Tuntas</th>
                <th>Skor CBT (K.7)</th>
                <th>Perencanaan &amp; Pemetaan CP/TP</th>
                <th>Kedisiplinan &amp; Ketertiban Evaluasi</th>
                <th>Komunikasi &amp; Umpan Balik Hasil Belajar</th>
                <th>Kualitas Konstruksi Butir Soal &amp; PKB</th>
                <th>Skor Observasi</th>
                <th>4 Indikator Otomatis CBT</th>
                <th>Nilai Akhir &amp; Predikat PKG</th>
                <th>Prioritas PKB, Catatan &amp; Verifikasi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $index => $row)
                <tr>
                    <td class="number">{{ $index + 1 }}</td>
                    <td><span class="teacher-name">{{ $row['name'] }}</span><small>NIP/NUPTK: {{ $row['nip'] }}</small></td>
                    <td>{{ $row['subject'] }}</td>
                    <td class="score">{{ $row['packages'] }} Paket<small>({{ $row['curriculum'] }})</small></td>
                    <td class="score">{{ $row['completed'] }} Ujian<small>Analisis: {{ $row['analysis'] }}</small></td>
                    <td class="score">{{ $row['average'] }}<small>Tuntas: {{ $row['completion'] }}</small></td>
                    <td class="score">{{ $row['pkg_competency_7'] }}</td>
                    <td class="score">{{ $row['pkg_pedagogical'] ?? '-' }}</td>
                    <td class="score">{{ $row['pkg_personality'] ?? '-' }}</td>
                    <td class="score">{{ $row['pkg_social'] ?? '-' }}</td>
                    <td class="score">{{ $row['pkg_professional'] ?? '-' }}</td>
                    <td class="score">{{ $row['pkg_observed_score'] ?? '-' }}/100</td>
                    <td>CP/TP {{ $row['pkg_indicator_mapping'] ?? '-' }}<small>Ujian {{ $row['pkg_indicator_exam'] ?? '-' }} · Analisis {{ $row['pkg_indicator_analysis'] ?? '-' }} · Tuntas {{ $row['pkg_indicator_completion'] ?? '-' }}</small></td>
                    <td class="score">{{ $row['pkg_final_score'] ?? '-' }}<small>{{ $row['pkg_predicate'] ?? 'Belum dinilai Kamad' }}</small></td>
                    <td>{{ $row['priority_pkb'] ?? '-' }}<small>Catatan Kamad: {{ $row['kamad_coaching_note'] ?? '-' }}</small><small>Status: {{ $row['supervision'] ?? 'Belum dinilai PKG' }} · Oleh: {{ $row['verified_by'] ?? '-' }} · {{ $row['verified_at'] ?? '-' }}</small><small>ID PKG: {{ $row['pkg_id'] ?? '-' }}</small></td>
                </tr>
            @empty
                <tr><td colspan="15" class="empty-row">Belum ada data guru yang dapat diekspor.</td></tr>
            @endforelse
        </tbody>
    </table>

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
