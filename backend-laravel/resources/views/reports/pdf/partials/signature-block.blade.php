@php
    $school = app(\App\Services\SchoolProfileResolver::class)->resolve();
    $principal = \App\Models\SchoolProfile::query()->first() ?? \App\Models\Tenant::query()->first();
    $teacher = auth()->user()?->teacherProfile;
    $city = data_get($principal, 'city') ?: config('app.name');
    $principalName = data_get($principal, 'principal_name') ?: '-';
    $principalNip = data_get($principal, 'principal_nip') ?: '-';
    $teacherName = $teacher?->full_name ?: auth()->user()?->name ?: '-';
    $teacherNip = $teacher?->nip ?: '-';
    $issuedAt = now();
    $firstAttempt = isset($results) && is_object($results) && method_exists($results, 'first') ? $results->first() : null;
    $examTitle = $examTitle ?? (isset($exam) ? data_get($exam, 'title') : null) ?? (isset($summary) ? data_get($summary, 'exam_title') : null) ?? data_get($firstAttempt, 'exam.title', '-');
    $subjectName = $subjectName ?? (isset($exam) ? data_get($exam, 'assessment.subject.name') : null) ?? data_get($firstAttempt, 'exam.assessment.subject.name', '-');
    $className = $className ?? (isset($exam) ? data_get($exam, 'assessment.rombel.name', data_get($exam, 'rombel.name')) : null) ?? data_get($firstAttempt, 'participant.roster_snapshot.rombel_name', '-');
    $documentType = $documentType ?? 'Laporan Penilaian';
    $principalPayload = ['r' => 'K', 'n' => $principalName, 'i' => $principalNip, 'd' => $documentType, 'u' => $examTitle, 'm' => $subjectName, 'k' => $className, 't' => $issuedAt->timestamp];
    $teacherPayload = ['r' => 'G', 'n' => $teacherName, 'i' => $teacherNip, 'd' => $documentType, 'u' => $examTitle, 'm' => $subjectName, 'k' => $className, 't' => $issuedAt->timestamp];
    $principalQrDataUri = \App\Support\DocumentVerificationQr::dataUri(\App\Support\DocumentVerificationQr::signUrl($principalPayload), 120);
    $teacherQrDataUri = \App\Support\DocumentVerificationQr::dataUri(\App\Support\DocumentVerificationQr::signUrl($teacherPayload), 120);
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
        <tr><td>Mengetahui,</td><td>{{ $city }}, {{ $issuedAt->locale('id')->translatedFormat('d F Y') }}</td></tr>
        <tr><td class="signature-role">Kepala Madrasah</td><td class="signature-role">Guru Mata Pelajaran</td></tr>
        <tr>
            <td style="width: 50%; text-align: center; padding: 6px 0 8px 0; vertical-align: middle;"><img src="{{ $principalQrDataUri }}" width="120" height="120" style="width: 120px; height: 120px; display: inline-block;" alt="QR Verifikasi Kepala Madrasah"></td>
            <td style="width: 50%; text-align: center; padding: 6px 0 8px 0; vertical-align: middle;"><img src="{{ $teacherQrDataUri }}" width="120" height="120" style="width: 120px; height: 120px; display: inline-block;" alt="QR Verifikasi Guru Mata Pelajaran"></td>
        </tr>
        <tr>
            <td style="width: 50%; text-align: center; vertical-align: top;"><div style="display: inline-block; text-align: left; min-width: 170px;"><div style="font-weight: bold; border-bottom: 1px solid #1e293b; padding-bottom: 2px;">{{ $principalName }}</div><div style="padding-top: 2px; font-size: 10px;">NIP. {{ $principalNip }}</div></div></td>
            <td style="width: 50%; text-align: center; vertical-align: top;"><div style="display: inline-block; text-align: left; min-width: 170px;"><div style="font-weight: bold; border-bottom: 1px solid #1e293b; padding-bottom: 2px;">{{ $teacherName }}</div><div style="padding-top: 2px; font-size: 10px;">NIP. {{ $teacherNip }}</div></div></td>
        </tr>
    </table>
    <div class="signature-print-time">Dicetak: {{ $issuedAt->locale('id')->translatedFormat('d F Y H:i') }}</div>
</div>