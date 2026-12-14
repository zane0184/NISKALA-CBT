@php
    $school = app(\App\Services\SchoolProfileResolver::class)->resolve();
    $principal = \App\Models\SchoolProfile::query()->first() ?? \App\Models\Tenant::query()->first();
    $teacher = auth()->user()?->teacherProfile;
    $city = data_get($principal, 'city') ?: config('app.name');
    $principalName = data_get($principal, 'principal_name') ?: '';
    $principalNip = data_get($principal, 'principal_nip') ?: '';
    $teacherName = $teacher?->full_name ?: auth()->user()?->name ?: '';
    $teacherNip = $teacher?->nip ?: '';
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
    $qrDataUri = \App\Support\DocumentVerificationQr::dataUri($verificationUrl, 120);
@endphp
<style>
    .signature-block { page-break-inside: avoid; break-inside: avoid; margin-top: 24px; font-size: 10px; }
    .signature-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .signature-table td { width: 50%; border: 0; padding: 4px 12px; text-align: center; vertical-align: top; }
    .signature-role { padding-bottom: 8px; }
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
            <td style="width: 50%; text-align: center; padding: 6px 0 8px 0; vertical-align: middle;"><img src="{{ $qrDataUri }}" width="120" height="120" style="width: 120px; height: 120px; display: inline-block;" alt="QR Verifikasi"></td>
            <td style="width: 50%; text-align: center; padding: 6px 0 8px 0; vertical-align: middle;"><img src="{{ $qrDataUri }}" width="120" height="120" style="width: 120px; height: 120px; display: inline-block;" alt="QR Verifikasi"></td>
        </tr>
        <tr>
            <td style="width: 50%; text-align: center; vertical-align: top;">
                <div style="display: inline-block; text-align: left; min-width: 170px;">
                    <div style="font-weight: bold; border-bottom: 1px solid #1e293b; padding-bottom: 2px;">{{ $principalName }}</div>
                    <div style="padding-top: 2px; font-size: 10px;">NIP. {{ filled($principalNip) ? $principalNip : '-' }}</div>
                </div>
            </td>
            <td style="width: 50%; text-align: center; vertical-align: top;">
                <div style="display: inline-block; text-align: left; min-width: 170px;">
                    <div style="font-weight: bold; border-bottom: 1px solid #1e293b; padding-bottom: 2px;">{{ $teacherName }}</div>
                    <div style="padding-top: 2px; font-size: 10px;">NIP. {{ filled($teacherNip) ? $teacherNip : '-' }}</div>
                </div>
            </td>
        </tr>
    </table>
    <div class="signature-print-time">Dicetak: {{ $issuedAt->locale('id')->translatedFormat('d F Y H:i') }}</div>
</div>