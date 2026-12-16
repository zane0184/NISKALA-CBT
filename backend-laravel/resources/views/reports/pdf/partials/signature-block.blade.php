@php
    $school = app(\App\Services\SchoolProfileResolver::class)->resolve();
    $principal = \App\Models\SchoolProfile::query()->first() ?? \App\Models\Tenant::query()->first() ?? null;
    $firstAttempt = isset($results) && is_object($results)
        ? (method_exists($results, 'getCollection') ? $results->getCollection()->first() : (method_exists($results, 'first') ? $results->first() : null))
        : null;
    $reportExam = $exam ?? data_get($firstAttempt, 'exam');
    $teacher = null;
    if ($reportExam && filled(data_get($reportExam, 'created_by'))) {
        $teacher = \App\Models\User::query()
            ->with('teacherProfile')
            ->whereKey(data_get($reportExam, 'created_by'))
            ->first();
    }

    $city = data_get($principal ?? null, 'city') ?? config('app.name') ?? '-';
    $principalName = data_get($principal ?? null, 'principal_name') ?? '-';
    $principalNip = data_get($principal ?? null, 'principal_nip') ?? '-';
    $teacherName = data_get($teacher?->teacherProfile, 'full_name') ?: data_get($teacher, 'name', '-');
    $teacherNip = data_get($teacher?->teacherProfile, 'nip') ?? '-';

    $schoolProfile = $schoolProfile ?? $school ?? null;
    $tenant = $tenant ?? null;
    $exam = $exam ?? null;
    $timezone = $schoolProfile->timezone ?? $tenant->timezone ?? config('app.timezone', 'Asia/Jakarta');
    if (blank($timezone) || $timezone === 'UTC') {
        $timezone = 'Asia/Jakarta';
    }

    $issuedAt = now($timezone);
    $timezoneAbbreviation = match ($timezone) {
        'Asia/Jakarta' => 'WIB',
        'Asia/Makassar' => 'WITA',
        'Asia/Jayapura' => 'WIT',
        default => $issuedAt->format('T'),
    };
    $issuedAtText = $issuedAt->locale('id')->translatedFormat('d F Y H:i:s').' '.$timezoneAbbreviation;
    $printedAt = $issuedAtText;
    $examTitle = $examTitle ?? (isset($exam) ? data_get($exam, 'title') : null) ?? (isset($summary) ? data_get($summary, 'exam_title') : null) ?? data_get($firstAttempt, 'exam.title', '-');
    $subjectName = $subjectName ?? (isset($exam) ? data_get($exam, 'assessment.subject.name') : null) ?? data_get($firstAttempt, 'exam.assessment.subject.name', '-');
    $className = $className
        ?? data_get($firstAttempt, 'classroom.name')
        ?? data_get($exam, 'classroom.name')
        ?? data_get($firstAttempt, 'exam.classroom.name')
        ?? data_get($exam, 'assessment.rombel.name')
        ?? data_get($exam, 'rombel.name')
        ?? data_get($firstAttempt, 'participant.classroom.name')
        ?? data_get($firstAttempt, 'participant.roster_snapshot.rombel_name')
        ?? data_get($exam, 'participant.classroom.name')
        ?? ($rombel ?? '-');
    $documentType = $documentType ?? 'Laporan Penilaian';

    $principalPayload = ['r' => 'K', 'n' => $principalName ?? '-', 'i' => $principalNip ?? '-', 'd' => $documentType ?? 'Laporan Penilaian', 'u' => $examTitle ?? '-', 'm' => $subjectName ?? '-', 'k' => $className ?? '-', 't' => $issuedAtText];
    $teacherPayload = ['r' => 'G', 'n' => $teacherName ?? '-', 'i' => $teacherNip ?? '-', 'd' => $documentType ?? 'Laporan Penilaian', 'u' => $examTitle ?? '-', 'm' => $subjectName ?? '-', 'k' => $className ?? '-', 't' => $issuedAtText];

    $principalName = $signaturePrincipalName ?? $principalName;
    $principalNip = $signaturePrincipalNip ?? $principalNip;
    $teacherName = $signatureTeacherName ?? $teacherName;
    $teacherNip = $signatureTeacherNip ?? $teacherNip;
    $principalQrDataUri = $signaturePrincipalQrDataUri ?? (\App\Support\DocumentVerificationQr::dataUri(\App\Support\DocumentVerificationQr::signUrl($principalPayload), 120) ?? '');
    $teacherQrDataUri = $signatureTeacherQrDataUri ?? (\App\Support\DocumentVerificationQr::dataUri(\App\Support\DocumentVerificationQr::signUrl($teacherPayload), 120) ?? '');
    $signatureLeftHeading = $signatureLeftHeading ?? 'Mengetahui,';
    $signatureLeftRole = $signatureLeftRole ?? 'Kepala Madrasah';
    $signatureRightHeading = $signatureRightHeading ?? (($city ?? '-') . ', ' . ($issuedAt ?? now())->locale('id')->translatedFormat('d F Y'));
    $signatureRightRole = $signatureRightRole ?? 'Guru Mata Pelajaran';
    $signatureLeftQrAlt = $signatureLeftQrAlt ?? 'QR Verifikasi Kepala Madrasah';
    $signatureRightQrAlt = $signatureRightQrAlt ?? 'QR Verifikasi Guru';
@endphp

<div style="page-break-inside: avoid; margin-top: 18px; width: 100%;">
    <table class="signature-table" style="width: 100%; border-collapse: collapse; border: none; font-size: 10.5px; color: #0f172a;">
        <colgroup><col style="width: 50%"><col style="width: 50%"></colgroup>
        <tr>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 2px 8px; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left; white-space: nowrap;">{{ $signatureLeftHeading }}</div>
            </td>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 2px 8px; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left; white-space: nowrap;">{{ $signatureRightHeading }}</div>
            </td>
        </tr>
        <tr>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 6px 8px; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left; white-space: nowrap;">{{ $signatureLeftRole }}</div>
            </td>
            <td style="width: 50%; text-align: center; vertical-align: top; padding: 0 8px 6px 8px; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left; white-space: nowrap;">{{ $signatureRightRole }}</div>
            </td>
        </tr>
        <tr>
            <td align="center" style="width: 50%; text-align: left; vertical-align: middle; padding: 4px 0 6px 0; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left;"><img src="{{ $principalQrDataUri }}" width="95" height="95" style="width: 95px; height: 95px; display: block; margin: 6px 0;" alt="{{ $signatureLeftQrAlt }}"></div>
            </td>
            <td align="center" style="width: 50%; text-align: left; vertical-align: middle; padding: 4px 0 6px 0; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left;"><img src="{{ $teacherQrDataUri }}" width="95" height="95" style="width: 95px; height: 95px; display: block; margin: 6px 0;" alt="{{ $signatureRightQrAlt }}"></div>
            </td>
        </tr>
        <tr>
            <td align="center" style="width: 50%; text-align: center; vertical-align: top; padding: 2px 8px 0 8px; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left; white-space: nowrap;">
                    <div style="font-weight: bold; text-decoration: underline; margin-bottom: 2px;">{{ $principalName ?? '-' }}</div>
                    <div style="font-size: 9.5px; color: #334155;">NIP. {{ filled($principalNip ?? null) ? $principalNip : '-' }}</div>
                </div>
            </td>
            <td align="center" style="width: 50%; text-align: center; vertical-align: top; padding: 2px 8px 0 8px; border: none;">
                <div class="signature-text-block" style="width: 245px; display: inline-block; text-align: left; white-space: nowrap;">
                    <div style="font-weight: bold; text-decoration: underline; margin-bottom: 2px;">{{ $teacherName ?? '-' }}</div>
                    <div style="font-size: 9.5px; color: #334155;">NIP. {{ filled($teacherNip ?? null) ? $teacherNip : '-' }}</div>
                </div>
            </td>
        </tr>
    </table>
    <div style="margin-top: 12px; padding-top: 5px; border-top: 1px solid #e2e8f0; font-size: 8.5px; color: #64748b; text-align: right;">Dicetak secara elektronik: {{ $printedAt ?? '-' }}</div>
</div>
