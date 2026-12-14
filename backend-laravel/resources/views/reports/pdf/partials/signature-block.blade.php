@php
    $school = app(\App\Services\SchoolProfileResolver::class)->resolve();
    $principal = \App\Models\SchoolProfile::query()->first() ?? \App\Models\Tenant::query()->first() ?? null;
    $user = auth()->user();
    $teacher = $user?->teacherProfile ?? null;

    $city = data_get($principal ?? null, 'city') ?? config('app.name') ?? '-';
    $principalName = data_get($principal ?? null, 'principal_name') ?? '-';
    $principalNip = data_get($principal ?? null, 'principal_nip') ?? '-';
    $teacherName = data_get($teacher ?? null, 'full_name') ?? data_get($user ?? null, 'name') ?? '-';
    $teacherNip = data_get($teacher ?? null, 'nip') ?? '-';

    $issuedAt = now();
    $printedAt = ($issuedAt ?? now())->locale('id')->translatedFormat('d F Y H:i');
    $firstAttempt = isset($results) && is_object($results) && method_exists($results, 'first') ? $results->first() : null;
    $examTitle = $examTitle ?? (isset($exam) ? data_get($exam, 'title') : null) ?? (isset($summary) ? data_get($summary, 'exam_title') : null) ?? data_get($firstAttempt, 'exam.title', '-');
    $subjectName = $subjectName ?? (isset($exam) ? data_get($exam, 'assessment.subject.name') : null) ?? data_get($firstAttempt, 'exam.assessment.subject.name', '-');
    $className = $className ?? (isset($exam) ? data_get($exam, 'assessment.rombel.name', data_get($exam, 'rombel.name')) : null) ?? data_get($firstAttempt, 'participant.roster_snapshot.rombel_name', '-');
    $documentType = $documentType ?? 'Laporan Penilaian';

    $principalPayload = ['r' => 'K', 'n' => $principalName ?? '-', 'i' => $principalNip ?? '-', 'd' => $documentType ?? 'Laporan Penilaian', 'u' => $examTitle ?? '-', 'm' => $subjectName ?? '-', 'k' => $className ?? '-', 't' => ($issuedAt ?? now())->timestamp];
    $teacherPayload = ['r' => 'G', 'n' => $teacherName ?? '-', 'i' => $teacherNip ?? '-', 'd' => $documentType ?? 'Laporan Penilaian', 'u' => $examTitle ?? '-', 'm' => $subjectName ?? '-', 'k' => $className ?? '-', 't' => ($issuedAt ?? now())->timestamp];

    $principalQrDataUri = \App\Support\DocumentVerificationQr::dataUri(\App\Support\DocumentVerificationQr::signUrl($principalPayload), 120) ?? '';
    $teacherQrDataUri = \App\Support\DocumentVerificationQr::dataUri(\App\Support\DocumentVerificationQr::signUrl($teacherPayload), 120) ?? '';
@endphp

<div style="page-break-inside: avoid; margin-top: 18px; width: 100%;">
    <table class="signature-table" style="width: 100%; border-collapse: collapse; border: none; font-size: 10.5px; color: #0f172a;">
        <colgroup><col style="width: 50%"><col style="width: 50%"></colgroup>
        <tr>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 2px 8px; border: none;">Mengetahui,</td>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 2px 8px; border: none;">{{ $city ?? '-' }}, {{ ($issuedAt ?? now())->locale('id')->translatedFormat('d F Y') }}</td>
        </tr>
        <tr>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 6px 8px; border: none;">Kepala Madrasah</td>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 6px 8px; border: none;">Guru Mata Pelajaran</td>
        </tr>
        <tr>
            <td align="center" style="width: 50%; text-align: center; vertical-align: middle; padding: 4px 8px 8px 8px; border: none;">
                <p style="margin: 0; padding: 0; text-align: center;"><img src="{{ $principalQrDataUri ?? '' }}" style="width: 88pt; height: 88pt; display: inline-block; margin: 0 auto;" alt="QR Verifikasi Kepala Madrasah"></p>
            </td>
            <td align="center" style="width: 50%; text-align: center; vertical-align: middle; padding: 4px 8px 8px 8px; border: none;">
                <p style="margin: 0; padding: 0; text-align: center;"><img src="{{ $teacherQrDataUri ?? '' }}" style="width: 88pt; height: 88pt; display: inline-block; margin: 0 auto;" alt="QR Verifikasi Guru Mata Pelajaran"></p>
            </td>
        </tr>
        <tr>
            <td align="center" style="width: 50%; text-align: center; vertical-align: top; padding: 2px 8px 0 8px; border: none;">
                <div style="display: inline-block; text-align: left;">
                    <div style="font-weight: bold; text-decoration: underline; margin-bottom: 2px;">{{ $principalName ?? '-' }}</div>
                    <div style="font-size: 9.5px; color: #334155;">NIP. {{ filled($principalNip ?? null) ? $principalNip : '-' }}</div>
                </div>
            </td>
            <td align="center" style="width: 50%; text-align: center; vertical-align: top; padding: 2px 8px 0 8px; border: none;">
                <div style="display: inline-block; text-align: left;">
                    <div style="font-weight: bold; text-decoration: underline; margin-bottom: 2px;">{{ $teacherName ?? '-' }}</div>
                    <div style="font-size: 9.5px; color: #334155;">NIP. {{ filled($teacherNip ?? null) ? $teacherNip : '-' }}</div>
                </div>
            </td>
        </tr>
    </table>
    <div style="margin-top: 12px; padding-top: 5px; border-top: 1px solid #e2e8f0; font-size: 8.5px; color: #64748b; text-align: right;">Dicetak secara elektronik: {{ $printedAt ?? '-' }}</div>
</div>
