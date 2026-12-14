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
    $payload = [
        'type' => $documentType ?? 'Laporan Penilaian',
        'school' => data_get($school, 'name') ?: config('app.name'),
        'signer' => $principalName,
        'issued_at' => $issuedAt->toIso8601String(),
    ];
    $verificationUrl = \App\Support\DocumentVerificationQr::signUrl($payload);
    $qrData = \App\Support\DocumentVerificationQr::dataUri($verificationUrl, 64);
@endphp
<style>
    .signature-block { page-break-inside: avoid; break-inside: avoid; margin-top: 24px; font-size: 10px; }
    .signature-date { text-align: right; margin-bottom: 8px; }
    .signature-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .signature-table td { width: 50%; border: 0; padding: 4px 12px; text-align: center; vertical-align: top; }
    .signature-qr { width: 64px; height: 64px; margin: 7px auto 2px; }
    .signature-space { height: 34px; }
    .signature-name { display: inline-block; min-width: 130px; border-bottom: 1px solid #111; font-weight: bold; padding-bottom: 2px; }
</style>
<div class="signature-block">
    <div class="signature-date">{{ $city }}, {{ $issuedAt->locale('id')->translatedFormat('d F Y') }}</div>
    <table class="signature-table">
        <tr>
            <td>
                <div>Mengetahui,</div>
                <div>Kepala Madrasah</div>
                <img class="signature-qr" src="{{ $qrData }}" alt="QR verifikasi dokumen">
                <div class="signature-space"></div>
                <div class="signature-name">{{ $principalName }}</div>
                <div>NIP / NIK: {{ $principalNip }}</div>
            </td>
            <td>
                <div>Guru Mata Pelajaran</div>
                <img class="signature-qr" src="{{ $qrData }}" alt="QR verifikasi dokumen">
                <div class="signature-space"></div>
                <div class="signature-name">{{ $teacherName }}</div>
                <div>NIP / NIK: {{ $teacherIdentity }}</div>
            </td>
        </tr>
    </table>
</div>