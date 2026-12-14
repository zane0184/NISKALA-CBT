@php
    $school = app(\App\Services\SchoolProfileResolver::class)->resolve();
    $principal = \App\Models\SchoolProfile::query()->first() ?? \App\Models\Tenant::query()->first();
    $teacher = auth()->user()?->teacherProfile;
    $city = data_get($principal, 'city') ?: config('app.name');
    $principalName = data_get($principal, 'principal_name') ?: '';
    $principalNip = data_get($principal, 'principal_nip') ?: '';
    $teacherName = $teacher?->full_name ?: auth()->user()?->name ?: '';
    $teacherIdentity = $teacher?->nip ?: $teacher?->nik ?: '';
    $issuedAt = now();
    $typeCode = match ($documentType ?? '') {
        'Laporan Hasil Ujian Siswa' => 'student',
        'Analisis Butir Soal' => 'items',
        'Ringkasan Hasil Ujian' => 'summary',
        default => 'exam',
    };
    // Keep the signed QR payload compact enough for a standards-compliant V1-V6 symbol.
    // School and signer are read from the current standalone school profile at verification time.
    $payload = ['t' => $typeCode, 'd' => $issuedAt->format('Ymd')];
    $verificationUrl = \App\Support\DocumentVerificationQr::signUrl($payload);
    $qrData = \App\Support\DocumentVerificationQr::dataUri($verificationUrl, 64);
@endphp
<style>
    .signature-block { page-break-inside: avoid; break-inside: avoid; margin-top: 24px; font-size: 10px; }
    .signature-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .signature-table td { width: 50%; border: 0; padding: 4px 12px; text-align: center; vertical-align: top; }
    .signature-role { padding-bottom: 8px; }
    .signature-qr { display: block; width: 68px; height: 68px; margin: 4px auto 10px auto; }
    .signature-name { display: inline-block; min-width: 130px; border-bottom: 1px solid #111; font-weight: bold; padding-bottom: 2px; }
    .signature-print-time { margin-top: 14px; padding-top: 6px; border-top: 1px solid #e2e8f0; font-size: 8.5px; color: #64748b; text-align: right; }
</style>
<div class="signature-block">
    <table class="signature-table">
        <colgroup><col style="width: 50%"><col style="width: 50%"></colgroup>
        <tr>
            <td>Mengetahui,</td>
            <td>{{ $city }}, {{ $issuedAt->locale('id')->translatedFormat('d F Y') }}</td>
        </tr>
        <tr>
            <td class="signature-role">Kepala Madrasah</td>
            <td class="signature-role">Guru Mata Pelajaran</td>
        </tr>
        <tr>
            <td><img class="signature-qr" src="{{ $qrData }}" width="68" height="68" alt="QR verifikasi dokumen"></td>
            <td><img class="signature-qr" src="{{ $qrData }}" width="68" height="68" alt="QR verifikasi dokumen"></td>
        </tr>
        <tr>
            <td>
                <div class="signature-name">{{ $principalName }}</div>
                @if (filled($principalNip))
                    <div>NIP / NIK: {{ $principalNip }}</div>
                @endif
            </td>
            <td>
                <div class="signature-name">{{ $teacherName }}</div>
                @if (filled($teacherIdentity))
                    <div>NIP / NIK: {{ $teacherIdentity }}</div>
                @endif
            </td>
        </tr>
    </table>
    <div class="signature-print-time">Dicetak: {{ $issuedAt->locale('id')->translatedFormat('d F Y H:i') }}</div>
</div>