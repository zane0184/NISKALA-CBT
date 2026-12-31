<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use App\Http\Controllers\AuthWebController;
use App\Http\Controllers\WebAuthnPasskeyController;
use App\Http\Controllers\StudentExamController;
use App\Livewire\Teacher\ResultList;
use App\Livewire\Teacher\ResultDetail;
use App\Livewire\Admin\UserManagement;
use App\Livewire\Admin\StudentImport;
use App\Livewire\Admin\TeacherImport;
use App\Livewire\Admin\StudentRombelManagement;
use App\Livewire\Admin\AcademicManagement;
use App\Livewire\Admin\RombelDetail;
use App\Livewire\Admin\TeacherSubjectAssignmentManagement;
use App\Livewire\Admin\CurriculumRegistryManagement;
use App\Livewire\Admin\CurriculumManagement;
use App\Livewire\Admin\ProctorAssignmentManagement;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\StudentAttemptRecovery;
use App\Livewire\Admin\StudentLifecycleManager;
use App\Livewire\Admin\TenantProfileManagement;
use App\Livewire\Admin\TenantBrandingAssetsManagement;
use App\Livewire\Shared\PublicUserProfilePage;
use App\Livewire\Student\StudentMyClassesPage;
use App\Livewire\Student\StudentGradeRecapPage;
use App\Livewire\Kamad\KamadDashboard;
use App\Support\DocumentVerificationQr;

$documentVerificationHandler = function (\Illuminate\Http\Request $request) {
    $token = $request->route('token');
    // Opaque path tokens are emitted in lowercase hexadecimal; reject non-canonical
    // casing rather than accepting alternate URLs for the same signed identifier.
    abort_if(is_string($token) && $token !== strtolower($token), 403, 'Tanda tangan digital tidak valid.');
    $verified = is_string($token)
        ? DocumentVerificationQr::verify($token)
        : DocumentVerificationQr::verify((string) $request->query('payload'), (string) $request->query('sig'));
    abort_if($verified === null, 403, 'Tanda tangan digital tidak valid.');

    $profile = \App\Models\SchoolProfile::query()->first() ?? \App\Models\Tenant::query()->first();
    $schoolName = data_get($profile, 'name') ?: config('app.name');
    $logoDataUri = DocumentVerificationQr::madrasahLogoDataUri();
    $logoHtml = is_string($logoDataUri) ? '<div style="text-align: center; margin-bottom: 12px;"><img src="'.e($logoDataUri).'" alt="Logo Madrasah" style="width: 72px; height: 72px; object-fit: contain; display: inline-block;"></div>' : '';
    $issuedAt = (string) data_get($verified, 'issued_at', data_get($verified, 'd', ''));
    try {
        $issuedAt = is_numeric($issuedAt)
            ? \Carbon\Carbon::createFromTimestamp((int) $issuedAt)->locale('id')->translatedFormat('d F Y H:i:s')
            : \Carbon\Carbon::parse($issuedAt)->locale('id')->translatedFormat('d F Y H:i:s');
    } catch (\Throwable) { $issuedAt = $issuedAt ?: '-'; }
    $code = (string) data_get($verified, 'verification_code', '-');
    $html = '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sertifikat Verifikasi TTE</title><style>'
        .'*{box-sizing:border-box}body{font-family:Arial,sans-serif;background:#f1f5f9;margin:0;padding:32px;color:#172033}.card{max-width:760px;margin:auto;background:#fff;border:1px solid #dbe3ed;border-radius:18px;padding:34px;box-shadow:0 12px 35px #0f172a12}.eyebrow{color:#64748b;font-size:11px;font-weight:700;letter-spacing:2px;text-transform:uppercase}.status{display:inline-block;margin:18px 0;padding:10px 14px;border-radius:999px;background:#dcfce7;color:#166534;font-weight:800;font-size:13px}h1{font-size:clamp(1.35rem,4vw,1.75rem);line-height:1.25;margin:10px 0 8px;overflow-wrap:anywhere;word-break:normal;hyphens:auto}.card>.eyebrow{line-height:1.5;overflow-wrap:anywhere}.status{max-width:100%;line-height:1.45;text-align:center;white-space:normal}.code{font-family:monospace;background:#f1f5f9;border:1px dashed #94a3b8;padding:12px;border-radius:8px;word-break:break-all}.grid{display:grid;grid-template-columns:1fr 1fr;gap:18px 28px;margin-top:24px}dt{font-size:11px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.5px}dd{margin:6px 0 0;font-size:15px;font-weight:600;overflow-wrap:anywhere}.signer{grid-column:1/-1;border-top:1px solid #e2e8f0;padding-top:18px}@media(max-width:560px){body{padding:12px}.card{padding:clamp(18px,5vw,24px);border-radius:14px}.grid{grid-template-columns:1fr;gap:16px;margin-top:20px}.signer{grid-column:auto;padding-top:16px}.status{margin:14px 0;padding:9px 12px;font-size:12px}h1{font-size:clamp(1.25rem,6vw,1.55rem)}}</style></head><body>'
        .'<main class="card">'.$logoHtml.'<p class="eyebrow">Sertifikat Verifikasi Tanda Tangan Elektronik Kedinasan</p><h1>'.e((string) $schoolName).'</h1><p class="status">DOKUMEN SAH &amp; TERVERIFIKASI</p><dl><dt>Kode Verifikasi Elektronik</dt><dd class="code">'.e($code).'</dd><div class="grid">'
        .'<div><dt>Jenis Dokumen / Laporan</dt><dd>'.e((string) data_get($verified, 'document_type', 'Laporan Penilaian')).'</dd></div>'
        .(($examTitle = trim((string) data_get($verified, 'exam_title', '-'))) !== '' && $examTitle !== '-' ? '<div><dt>Nama Ujian</dt><dd>'.e($examTitle).'</dd></div>' : '')
        .(($subjectName = trim((string) data_get($verified, 'subject_name', '-'))) !== '' && $subjectName !== '-' ? '<div><dt>Mata Pelajaran</dt><dd>'.e($subjectName).'</dd></div>' : '')
        .'<div><dt>'.($examTitle === '' || $examTitle === '-' ? (($subjectName === '' || $subjectName === '-') ? 'Cakupan Dokumen' : 'Kelas / Rombel') : 'Kelas / Rombel').'</dt><dd>'.e((string) data_get($verified, 'class_name', '-')).'</dd></div>'
        .'<div class="signer"><dt>Nama Penandatangan</dt><dd>'.e((string) data_get($verified, 'signer_name', '-')).'</dd><dt style="margin-top:12px">Jabatan</dt><dd>'.e((string) data_get($verified, 'role', '-')).'</dd><dt style="margin-top:12px">NIP Penandatangan</dt><dd>NIP. '.e((string) data_get($verified, 'signer_nip', '-')).'</dd></div>'
        .'<div><dt>Nama Madrasah</dt><dd>'.e((string) $schoolName).'</dd></div><div><dt>Tanggal &amp; Waktu Pengesahan Elektronik</dt><dd>'.e($issuedAt).'</dd></div></div>'
        .(is_string(data_get($verified, 'pdf_sha256')) ? '<section style="margin-top:24px;padding:16px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px"><strong>Nilai Hash Dokumen (SHA-256)</strong><p class="code">'.e(substr((string) $verified['pdf_sha256'], 0, 24)).'…</p></section>' : '')
        .'<section style="margin-top:24px;padding:20px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px"><h2>Validasi Keaslian Naskah</h2><p>Unggah berkas naskah PDF yang Anda miliki untuk memeriksa keaslian dan keutuhan isinya terhadap arsip sistem.</p><form method="post" action="/v/'.e((string) $token).'/verify-pdf" enctype="multipart/form-data"><input type="hidden" name="_token" value="'.e(csrf_token()).'"><input type="file" name="document" accept="application/pdf,.pdf" required><button type="submit" style="margin-top:12px;padding:12px 18px;background:#1d4ed8;color:white;border:0;border-radius:8px;font-weight:700">VALIDASI NASKAH</button></form></section></dl></main></body></html>';

    return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
};

Route::get('/verify/document', $documentVerificationHandler)->middleware('throttle:30,1')->name('documents.verify');
Route::post('/v/{token}/verify-pdf', function (\Illuminate\Http\Request $request, string $token) {
    abort_if($token !== strtolower($token), 403, 'Tanda tangan digital tidak valid.');
    $verified = DocumentVerificationQr::verify($token);
    abort_if($verified === null, 403, 'Tanda tangan digital tidak valid.');
    $validated = $request->validate(['document' => ['required', 'file', 'mimes:pdf', 'max:20480']]);
    $archiveHash = data_get($verified, 'pdf_sha256');
    $message = 'Arsip dokumen lama belum merekam hash file biner PDF sehingga pencocokan sidik jari tidak tersedia.';
    $tone = 'neutral';
    if (is_string($archiveHash) && preg_match('/^[a-f0-9]{64}$/', $archiveHash)) {
        $uploadedHash = hash_file('sha256', $validated['document']->getRealPath());
        $matched = is_string($uploadedHash) && hash_equals($archiveHash, $uploadedHash);
        $tone = $matched ? 'success' : 'danger';
        $message = $matched
            ? 'NASKAH ASLI & TERVERIFIKASI — Sidik jari SHA-256 berkas PDF yang diunggah 100% identik dengan dokumen asli yang diterbitkan sistem (tidak mengalami perubahan).'
            : 'PERINGATAN: NASKAH TIDAK COCOK / TELAH DIMODIFIKASI — Sidik jari SHA-256 berkas PDF berbeda dengan dokumen asli yang diterbitkan sistem.';
    }
    $colors = ['success' => '#166534;background:#dcfce7', 'danger' => '#991b1b;background:#fee2e2', 'neutral' => '#334155;background:#f1f5f9'];
    $logoDataUri = DocumentVerificationQr::madrasahLogoDataUri();
    $logoHtml = is_string($logoDataUri) ? '<div style="text-align: center; margin-bottom: 12px;"><img src="'.e($logoDataUri).'" alt="Logo Madrasah" style="width: 72px; height: 72px; object-fit: contain; display: inline-block;"></div>' : '';
    $profile = \App\Models\SchoolProfile::query()->first() ?? \App\Models\Tenant::query()->first();
    $schoolName = data_get($profile, 'name') ?: config('app.name');
    return response('<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Validasi Keaslian Naskah</title><style>*{box-sizing:border-box}body{font-family:Arial,sans-serif;background:#f1f5f9;margin:0;padding:clamp(12px,3vw,28px);color:#172033}.result-card{width:100%;max-width:760px;margin:0 auto;background:#fff;border:1px solid #dbe3ed;border-radius:16px;padding:clamp(18px,4vw,32px);box-shadow:0 12px 35px #0f172a12}.result-card h1{font-size:clamp(1.3rem,4vw,1.8rem);line-height:1.25;margin:12px 0;overflow-wrap:anywhere;word-break:normal;hyphens:auto}.result-card h2{font-size:clamp(1.1rem,3vw,1.35rem);line-height:1.35;margin:18px 0 12px}.result-status{padding:clamp(14px,3vw,20px);border-radius:12px;font-weight:700;line-height:1.6;overflow-wrap:anywhere}.back-link{display:inline-flex;align-items:center;justify-content:center;max-width:100%;margin-top:18px;padding:11px 15px;border:1px solid #cbd5e1;border-radius:9px;color:#1d4ed8;font-weight:700;text-decoration:none;line-height:1.4;overflow-wrap:anywhere}.back-link:hover{background:#eff6ff}@media(max-width:560px){.result-card{border-radius:13px}.result-card h1{font-size:clamp(1.2rem,6vw,1.55rem)}.back-link{width:100%;text-align:center}}</style></head><body><main class="result-card">'.$logoHtml.'<h1>'.e((string) $schoolName).'</h1><h2>Validasi Keaslian Naskah</h2><p class="result-status" style="color:'.explode(';', $colors[$tone])[0].';'.explode(';', $colors[$tone])[1].'">'.e($message).'</p><a class="back-link" href="/v/'.e($token).'">Kembali ke Sertifikat Verifikasi</a></main></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
})->middleware('throttle:10,1')->name('documents.verify.pdf');

Route::get('/v/{token}', $documentVerificationHandler)
    ->where('token', '(?:[A-Za-z0-9]{8,36}\\.[A-Za-z0-9]{16}|[A-Za-z0-9]{8,36}\\.[A-Za-z0-9]{64}|[A-Za-z0-9_-]{1,256}\\.[A-Za-z0-9_-]{14})')->middleware('throttle:30,1')->name('documents.verify.short');

Route::get('/', [AuthWebController::class, 'showLoginForm'])->name('home');

Route::get('/favicon.ico', function () {
    $branding = app(\App\Services\TenantBrandingService::class);
    $school = $branding->currentSchoolProfile();
    $relativePath = $school?->faviconPath ?: $school?->logoPath;
    $absolutePath = $branding->localPath($relativePath);

    if ($absolutePath && is_readable($absolutePath)) {
        $image = @getimagesize($absolutePath);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($absolutePath);

        if ($image !== false && ($image[2] ?? null) === IMAGETYPE_PNG && $mime === 'image/png') {
            $etag = hash_file('sha256', $absolutePath) ?: (string) filemtime($absolutePath);

            return response()->file($absolutePath, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=3600, must-revalidate',
                'ETag' => '"' . $etag . '"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
    }

    $fallback = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGBgAAAABQABpfZFQAAAAABJRU5ErkJggg==', true);

    return response($fallback ?: '', 200, [
        'Content-Type' => 'image/png',
        'Cache-Control' => 'public, max-age=300, must-revalidate',
        'ETag' => '"favicon-fallback-v1"',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->name('favicon');
Route::view('/system-status', 'welcome')->name('system-status');

Route::get('/login', [AuthWebController::class, 'showLoginForm'])->name('login');
Route::post('/login', [AuthWebController::class, 'login']);
Route::post('/logout', [AuthWebController::class, 'logout'])->name('logout');
Route::post('/auth/logout', [AuthWebController::class, 'logout']);

Route::middleware(['guest', 'throttle:20,1'])->group(function (): void {
    Route::post('/passkeys/login/options', [WebAuthnPasskeyController::class, 'authenticationOptions'])->name('passkeys.login.options');
    Route::post('/passkeys/login', [WebAuthnPasskeyController::class, 'authenticate'])->name('passkeys.login');
});

Route::middleware(['auth', 'active.user'])->group(function (): void {
    Route::post('/passkeys/register/options', [WebAuthnPasskeyController::class, 'registrationOptions'])->name('passkeys.register.options');
    Route::post('/passkeys/register', [WebAuthnPasskeyController::class, 'register'])->name('passkeys.register');
    Route::delete('/passkeys/{passkey}', [WebAuthnPasskeyController::class, 'destroy'])->name('passkeys.destroy');
});
Route::get('/license/status', \App\Http\Controllers\LicenseStatusController::class)->middleware(['auth', 'active.user', 'tenant'])->name('license.status');
Route::post('/license/refresh', [\App\Http\Controllers\LicenseStatusController::class, 'refresh'])->middleware(['auth', 'active.user', 'tenant', 'throttle:5,1'])->name('license.refresh');

// Web Installer Wizard Routes
Route::middleware(['prevent_reinstall', 'installer_bootstrap'])->prefix('install')->name('installer.')->group(function () {
    Route::get('/authorize', [\App\Http\Controllers\InstallerController::class, 'authorizeForm'])->name('authorize.form');
    Route::post('/authorize', [\App\Http\Controllers\InstallerController::class, 'authorizeBootstrap'])->middleware('throttle:5,1')->name('authorize');
    Route::get('/', [\App\Http\Controllers\InstallerController::class, 'index'])->name('index');
    Route::get('/requirements', [\App\Http\Controllers\InstallerController::class, 'requirements'])->name('requirements');
    Route::get('/database', [\App\Http\Controllers\InstallerController::class, 'database'])->name('database');
    Route::post('/database/test', [\App\Http\Controllers\InstallerController::class, 'testDatabase'])->name('database.test');
    Route::post('/database/save', [\App\Http\Controllers\InstallerController::class, 'saveDatabase'])->name('database.save');
    Route::get('/migrations', [\App\Http\Controllers\InstallerController::class, 'migrations'])->name('migrations');
    Route::post('/migrations/run', [\App\Http\Controllers\InstallerController::class, 'runMigrations'])->name('migrations.run');
    Route::post('/migrations/batch', [\App\Http\Controllers\InstallerController::class, 'migrationBatch'])->middleware('throttle:60,1')->name('migrations.batch');
    Route::get('/admin', [\App\Http\Controllers\InstallerController::class, 'admin'])->name('admin');
    Route::post('/admin/save', [\App\Http\Controllers\InstallerController::class, 'saveAdmin'])->name('admin.save');
    Route::get('/license', [\App\Http\Controllers\InstallerController::class, 'license'])->name('license');
    Route::post('/license/activate', [\App\Http\Controllers\InstallerController::class, 'activateLicense'])->middleware('throttle:5,1')->name('license.activate');
    Route::post('/license/refresh', [\App\Http\Controllers\InstallerController::class, 'refreshLicense'])->middleware('throttle:10,1')->name('license.refresh');
    Route::get('/complete', [\App\Http\Controllers\InstallerController::class, 'complete'])->name('complete');
    Route::post('/finalize', [\App\Http\Controllers\InstallerController::class, 'finalize'])->name('finalize');
});

Route::get('/exams/{exam}/monitoring', function (\App\Models\Exam $exam) {
    abort_unless(auth()->user()->can('monitor', $exam), 403, 'Anda tidak memiliki izin untuk mengakses monitoring ujian ini.');
    return view('monitoring.dashboard', ['examId' => $exam->id]);
})->middleware(['auth', 'active.user', 'license'])->name('exams.monitoring');

Route::get('/student/exams/{exam}/session-recovery', [StudentExamController::class, 'recoverSemiOnlineSession'])
    ->middleware('throttle:20,1')->name('student.exams.session-recovery');

Route::middleware(['auth', 'active.user', 'license'])->prefix('student')->name('student.')->group(function () {
    Route::get('/exams', [StudentExamController::class, 'index'])->name('exams.index');
    Route::get('/profile', \App\Livewire\Student\StudentProfilePage::class)->name('profile');
    Route::get('/rekap-nilai', StudentGradeRecapPage::class)->name('grades.index');
    Route::get('/kelas-saya', StudentMyClassesPage::class)->name('classes.index');
    Route::get('/kelas-saya/{subject}', StudentMyClassesPage::class)->name('classes.show');
    Route::get('/pengguna/{user}/profil', PublicUserProfilePage::class)->name('users.public-profile');
    Route::get('/exam-offline-worker.js', [StudentExamController::class, 'semiOnlineOfflineWorker'])->name('exams.offline-worker');
    Route::get('/exams/{exam}', [StudentExamController::class, 'show'])->name('exams.show');
    Route::get('/results/{attempt}', [StudentExamController::class, 'result'])->name('results.show');
});

Route::middleware(['auth', 'active.user', 'license'])->group(function () {
    // Dedicated dashboards. Each Livewire component enforces its own exact-role boundary.
    Route::get('/admin/dashboard', Dashboard::class)->name('admin.dashboard');
    Route::get('/kamad/dashboard', KamadDashboard::class)->name('kamad.dashboard');
    Route::get('/kamad/teachers', KamadDashboard::class)->name('kamad.teachers');
    Route::get('/kamad/reports', KamadDashboard::class)->name('kamad.reports');
    Route::prefix('pengawas')->name('pengawas.')
        ->middleware(\App\Http\Middleware\EnsurePengawasMadrasah::class)
        ->group(function () {
        Route::get('/dashboard', KamadDashboard::class)->name('dashboard');
        Route::get('/teachers', KamadDashboard::class)->name('teachers');
        Route::get('/reports', KamadDashboard::class)->name('reports');
        Route::get('/teachers/performance.pdf', function (\Illuminate\Http\Request $request) {
            $component = app(KamadDashboard::class);
            $component->mount();
            $component->teacherSearch = mb_substr(trim((string) $request->query('search', '')), 0, 120);
            $component->teacherSubjectFilter = mb_substr(trim((string) $request->query('subject', '')), 0, 120);
            $component->performanceFilter = mb_substr(trim((string) $request->query('performance', $request->query('predicate', ''))), 0, 80);

            return $component->downloadTeacherPerformancePdf();
        })->name('teachers.performance.pdf');
        Route::get('/teachers/performance.xlsx', function (\Illuminate\Http\Request $request) {
            $component = app(KamadDashboard::class);
            $component->mount();
            $component->teacherSearch = mb_substr(trim((string) $request->query('search', '')), 0, 120);
            $component->teacherSubjectFilter = mb_substr(trim((string) $request->query('subject', '')), 0, 120);
            $component->performanceFilter = mb_substr(trim((string) $request->query('performance', $request->query('predicate', ''))), 0, 80);

            return $component->downloadTeacherPerformanceExcel();
        })->name('teachers.performance.excel');
        Route::get('/reports/bundle-zip', function (\Illuminate\Http\Request $request) {
            $component = app(KamadDashboard::class);
            $component->mount();

            return $component->downloadPkkmEvidenceZipHttp($request);
        })->name('reports.bundle-zip');
    });
    Route::get('/kamad/exams/{exam}/export/pdf', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportPdf'])->name('kamad.exams.export.pdf');
    Route::get('/kamad/exams/{exam}/summary.pdf', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportSummaryPdf'])->name('kamad.exams.summary.pdf');
    Route::get('/kamad/exams/{exam}/analysis', \App\Livewire\Teacher\ItemAnalysis::class)->name('kamad.exams.analysis');
    Route::get('/kamad/exams/{exam}/analysis.pdf', function (\App\Models\Exam $exam) {
        $component = app(\App\Livewire\Teacher\ItemAnalysis::class);
        $component->mount($exam);

        $binary = $component->buildPdfForBundle($exam);
        DocumentVerificationQr::attachPdfSha256([], $binary);

        return response()->streamDownload(static function () use ($binary): void { echo $binary; }, 'analisis-butir-soal.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    })->name('kamad.exams.analysis.pdf');
    Route::get('/kamad/exams/{exam}/minutes.pdf', function (\Illuminate\Http\Request $request, \App\Models\Exam $exam) {
        $actor = $request->user();
        abort_unless(
            $actor
            && $actor->hasExactlyOneOfRoles(['KAMAD', 'PENGAWAS_MADRASAH'])
            && $actor->hasPermission('report.view'),
            403
        );
        abort_unless((string) $actor->tenant_id === (string) $exam->tenant_id, 404);
        abort_unless($exam->locked_at !== null && in_array($exam->status, ['PUBLISHED', 'CLOSED'], true), 404);

        $exam->loadMissing(['assessment.subject']);
        $validated = $request->validate(['room_name' => ['nullable', 'string', 'max:64']]);
        $roomFilter = trim((string) ($validated['room_name'] ?? ''));
        $schoolProfile = \App\Models\SchoolProfile::query()->first();
        $tenant = app(\App\Services\SchoolProfileResolver::class)->resolve();
        $logoDataUri = app(\App\Services\Reporting\ReportHeaderService::class)->getLocalLogoDataUri($tenant);
        $creator = \App\Models\User::query()->with('teacherProfile')->whereKey($exam->created_by)->first();

        $participantQuery = \App\Models\ExamParticipant::query()->where('exam_id', $exam->id);
        if ($roomFilter === '__UNASSIGNED__') {
            $participantQuery->whereNull('room_name');
        } elseif ($roomFilter !== '') {
            $participantQuery->where('room_name', $roomFilter);
        }

        $participants = $participantQuery
            ->with(['user', 'attempts' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id')])
            ->orderBy('id')->get()
            ->map(function (\App\Models\ExamParticipant $participant) use ($exam) {
                $attempt = $participant->attempts->first();
                $snapshot = $participant->roster_snapshot ?? [];
                $attemptStatus = $attempt?->status ?? 'NOT_STARTED';
                $attendance = $participant->attendance_status ?: \App\Models\ExamParticipant::ATTENDANCE_UNMARKED;
                if ($attendance === \App\Models\ExamParticipant::ATTENDANCE_UNMARKED
                    && in_array($attemptStatus, ['IN_PROGRESS', 'SUBMITTED', 'EXPIRED', 'LOCKED'], true)) {
                    $attendance = \App\Models\ExamParticipant::ATTENDANCE_PRESENT;
                }

                return [
                    'student_name' => $participant->user?->name ?? data_get($snapshot, 'student_name', 'Siswa tidak tersedia'),
                    'rombel_name' => data_get($snapshot, 'rombel_name', '-'),
                    'room_name' => $participant->room_name,
                    'eligible_until' => $participant->eligible_until?->toIso8601String(),
                    'roster_number' => data_get($snapshot, 'number', data_get($snapshot, 'student_number', '')),
                    'delivery_mode' => $participant->resolveEffectiveDeliveryMode($exam),
                    'attendance_status' => $attendance,
                    'attempt_status' => $attemptStatus,
                    'notes' => data_get($snapshot, 'notes', ''),
                ];
            })
            ->sort(function (array $a, array $b) {
                $room = strnatcasecmp((string) $a['rombel_name'], (string) $b['rombel_name']);
                if ($room !== 0) return $room;
                $number = strnatcasecmp((string) $a['roster_number'], (string) $b['roster_number']);
                return $number !== 0 ? $number : strnatcasecmp((string) $a['student_name'], (string) $b['student_name']);
            })->values();

        $attendanceStats = [
            'registered' => $participants->count(),
            'present' => $participants->where('attendance_status', 'PRESENT')->count(),
            'absent' => $participants->where('attendance_status', 'ABSENT')->count(),
            'excused' => $participants->where('attendance_status', 'EXCUSED')->count(),
            'unmarked' => $participants->where('attendance_status', 'UNMARKED')->count(),
        ];
        $proctorSigners = \App\Models\ExamProctorAssignment::query()
            ->where('exam_id', $exam->id)->activeNow()->with('proctor.teacherProfile')->get()
            ->map(fn ($assignment) => $assignment->proctor)->filter()->unique('id')->values();
        $proctorSigner = $proctorSigners->first();
        $proctorName = $proctorSigners->pluck('name')->filter()->unique()->implode(', ');
        if ($proctorName === '') {
            $proctorSigner = $creator;
            $proctorName = $proctorSigner?->name ?? '-';
        }

        $rombelNames = $participants->pluck('rombel_name')->filter(fn ($name) => $name !== '-')->unique()->sort()->values();
        $roomName = $roomFilter === '__UNASSIGNED__' ? 'Belum Diatur Ruang' : ($roomFilter !== '' ? $roomFilter : 'Semua Ruang');
        $notes = mb_substr(trim(strip_tags((string) $request->query('notes', ''))), 0, 2000);
        $timezone = $schoolProfile?->timezone ?: 'Asia/Jakarta';
        if (! in_array($timezone, \App\Models\SchoolProfile::ALLOWED_TIMEZONES, true)) $timezone = 'Asia/Jakarta';
        $issuedAt = now($timezone);
        $issuedAtText = $issuedAt->locale('id')->translatedFormat('d F Y H:i:s').' '.\App\Models\SchoolProfile::timezoneShortLabel($timezone);
        $issuedDateText = $issuedAt->locale('id')->translatedFormat('d F Y');
        $signatureClassName = $roomName !== 'Semua Ruang' ? $roomName : ($rombelNames->isNotEmpty() ? $rombelNames->implode(', ') : '-');
        $signatureBase = [
            'school_name' => $schoolProfile?->name ?? data_get($tenant, 'name', '-'),
            'document_type' => 'Berita Acara Pelaksanaan Ujian',
            'exam_title' => $exam->title,
            'subject_name' => $exam->assessment?->subject?->name ?? '-',
            'class_name' => $signatureClassName,
            'issued_at' => $issuedAtText,
            'timezone' => $timezone,
            'timezone_label' => \App\Models\SchoolProfile::timezoneShortLabel($timezone),
        ];
        $principalQrDataUri = \App\Support\DocumentVerificationQr::dataUri(
            \App\Support\DocumentVerificationQr::signUrl($signatureBase + [
                'role' => 'Kepala Madrasah',
                'signer_name' => $schoolProfile?->principal_name ?? '-',
                'signer_nip' => $schoolProfile?->principal_nip ?? '-',
            ]),
            95,
            95
        );
        $proctorQrDataUri = \App\Support\DocumentVerificationQr::dataUri(
            \App\Support\DocumentVerificationQr::signUrl($signatureBase + [
                'role' => 'P',
                'signer_name' => $proctorName,
                'signer_nip' => data_get($proctorSigner?->teacherProfile, 'nip', '-'),
            ]),
            95,
            95
        );

        $binary = \Barryvdh\DomPDF\Facade\Pdf::loadView('reports.pdf.berita-acara', [
            'exam' => $exam,
            'tenant' => $tenant,
            'logoDataUri' => $logoDataUri,
            'schoolProfile' => $schoolProfile,
            'subjectName' => $exam->assessment?->subject?->name ?? '-',
            'participants' => $participants,
            'attendanceStats' => $attendanceStats,
            'proctorName' => $proctorName,
            'rombelNames' => $rombelNames,
            'roomName' => $roomName,
            'roomFilter' => $roomFilter,
            'notes' => $notes,
            'printedAt' => $issuedAt,
            'issuedAtText' => $issuedDateText,
            'principalQrDataUri' => $principalQrDataUri,
            'proctorQrDataUri' => $proctorQrDataUri,
            'proctorNip' => data_get($proctorSigner?->teacherProfile, 'nip'),
        ])->setPaper('a4', 'portrait')->output();
        DocumentVerificationQr::attachPdfSha256([], $binary);

        return response()->streamDownload(static function () use ($binary): void { echo $binary; }, 'berita-acara-'.\Illuminate\Support\Str::slug($exam->title).'.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    })->name('kamad.exams.minutes.pdf');
    Route::get('/admin/student-attempt-recovery', StudentAttemptRecovery::class)->name('admin.student-attempt-recovery');
    Route::get('/admin/student-lifecycle', StudentLifecycleManager::class)->name('admin.student-lifecycle');
    Route::get('/admin/school-profile', TenantProfileManagement::class)->name('admin.school-profile');
    Route::get('/admin/branding-assets', TenantBrandingAssetsManagement::class)->name('admin.branding-assets');

    // Admin Operational Routes
    Route::get('/admin/users', UserManagement::class);
    Route::get('/admin/students/import', StudentImport::class)->name('admin.students.import');
    Route::get('/admin/students/import/template.xlsx', fn () => app(StudentImport::class)->downloadXlsxTemplate())->name('admin.students.import.template.xlsx');
    Route::get('/admin/students/import/template.csv', fn () => app(StudentImport::class)->downloadCsvTemplate())->name('admin.students.import.template.csv');
    Route::get('/admin/teachers/import', TeacherImport::class)->name('admin.teachers.import');
    Route::get('/admin/rombel-students', StudentRombelManagement::class);
    Route::get('/admin/academic', AcademicManagement::class);
    Route::get('/admin/academic/rombels/{rombel}', RombelDetail::class)->name('admin.academic.rombels.show');
    Route::get('/admin/academic/rombels/{rombel}/students', RombelDetail::class)->name('admin.academic.rombels.students');
    Route::get('/admin/teacher-assignments', TeacherSubjectAssignmentManagement::class)->name('admin.teacher-assignments');
    Route::get('/admin/curriculum', CurriculumManagement::class)->name('admin.curriculum');
    Route::get('/admin/curriculum/registry', CurriculumRegistryManagement::class)->name('admin.curriculum.registry');
    Route::get('/admin/curriculum/references/{source}/document', function (\App\Models\CurriculumReferenceSource $source) {
        $user = auth()->user();
        abort_unless($user
            && $user->tenant_id
            && $user->roles()->count() === 1
            && $user->roles()->where('name', 'ADMIN_MADRASAH')->exists()
            && $user->hasPermission('curriculum.registry.manage'), 403);

        $path = app(\App\Services\Curriculum\VerifiedCurriculumReferenceDocument::class)->resolve($source);
        if ($path === null) {
            $fallback = $source->source_uri;
            abort_unless(is_string($fallback)
                && filter_var($fallback, FILTER_VALIDATE_URL) !== false
                && strtolower((string) parse_url($fallback, PHP_URL_SCHEME)) === 'https', 404, 'Dokumen lokal dan rujukan eksternal tidak tersedia.');

            return redirect()->away($fallback);
        }

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.str_replace(['"', "\\", '/', "\r", "\n"], '', basename($path)).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    })->name('admin.curriculum.references.document');
    Route::get('/admin/proctor-assignments', ProctorAssignmentManagement::class)->name('admin.proctor-assignments');

    Route::middleware(\App\Http\Middleware\EnsureTeacherPortalAccess::class)
        ->prefix('guru')
        ->name('teacher.')
        ->group(function (): void {
            Route::get('/exams/{exam}/preview', \App\Http\Controllers\Teacher\ExamPreviewController::class)->name('exams.preview');
            Route::get('/exams/{exam}/export/docx', [\App\Http\Controllers\Teacher\ExamPreviewController::class, 'export'])->name('exams.export.docx');
            Route::get('/exams/{exam}/results', ResultList::class)->name('exams.results');
            Route::get('/exams/{exam}/results/{attempt}', ResultDetail::class)->name('exams.results.detail');
            Route::get('/exams/{exam}/export/excel', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportExcel'])->name('exams.export.excel');
            Route::get('/exams/{exam}/export/pdf', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportPdf'])->name('exams.export.pdf');
            Route::get('/students/{student}/export/pdf', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportStudentPdf'])->name('students.export.pdf');
            Route::get('/students/{student}/results/export/pdf', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportStudentPdf'])->name('students.results.export.pdf');
            Route::get('/exams/{exam}/analytics', \App\Livewire\Teacher\AnalyticsDashboard::class)->name('exams.analytics');
            Route::get('/exams/{exam}/analytics/items', \App\Livewire\Teacher\ItemAnalysis::class)->name('exams.analytics.items');
        });
});


$accountProfileUser = static function (): \App\Models\User {
    $user = auth()->user();
    abort_unless(
        $user instanceof \App\Models\User
        && $user->is_active === true
        && $user->hasExactlyOneOfRoles(['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH']),
        403,
        'Halaman profil akun hanya tersedia bagi Admin Madrasah, Kepala Madrasah, dan Pengawas Madrasah.'
    );

    return $user;
};

Route::middleware(['auth', 'active.user', 'license'])->group(function () use ($accountProfileUser): void {
    Route::get('/account/profile', function () use ($accountProfileUser) {
        $user = $accountProfileUser();
        $avatarUrl = $user->avatar_url;
        $schoolProfile = \App\Models\SchoolProfile::query()->first();
        $isKamad = $user->hasExactRole('KAMAD');
        $isPengawas = $user->hasExactRole('PENGAWAS_MADRASAH');
        $isProfessionalRole = $isKamad || $isPengawas;
        $professionalProfile = $isKamad
            ? ['nip' => $schoolProfile?->principal_nip, 'employment_status' => $schoolProfile?->principalEmploymentStatus()]
            : ($isPengawas ? ($schoolProfile?->supervisorProfileData($user->id) ?? []) : []);
        $employmentStatus = $professionalProfile['employment_status'] ?? '';
        $notice = session('status');
        $content = '<div class="mx-auto max-w-4xl space-y-6">'
            .($notice ? '<div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-800">'.e($notice).'</div>' : '')
            .'<section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm"><p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Pengaturan Akun</p><h1 class="mt-2 text-2xl font-bold text-navy-900">Profil Akun Saya</h1><p class="mt-1 text-sm text-textSecondary">Kelola identitas pribadi dan keamanan akun madrasah Anda.</p></section>'
            .'<section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm"><div class="flex flex-wrap items-center gap-4">'
            .($avatarUrl ? '<img src="'.e($avatarUrl).'" alt="Foto profil" class="h-20 w-20 rounded-full object-cover">' : '<div class="flex h-20 w-20 items-center justify-center rounded-full bg-emerald-50 text-2xl font-bold text-emerald-800">'.e(mb_strtoupper(mb_substr($user->name, 0, 1))).'</div>')
            .'<div><h2 class="font-bold text-navy-900">'.e($user->name).'</h2><p class="text-sm text-textSecondary">'.e($user->email).'</p></div></div>'
            .'<form method="POST" enctype="multipart/form-data" action="'.e(route('account.profile.avatar')).'" class="mt-5 flex flex-wrap items-center gap-3">'.csrf_field().'<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required class="min-w-0 flex-1 rounded-lg border border-cardBorder p-2 text-sm"><button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">Unggah Foto</button></form>'
            .($avatarUrl ? '<form method="POST" action="'.e(route('account.profile.avatar.delete')).'" class="mt-2">'.csrf_field().'<input type="hidden" name="_method" value="DELETE"><button class="text-sm font-semibold text-red-700">Hapus Foto Profil</button></form>' : '')
            .'</section>'
            .'<section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm"><h2 class="font-bold text-navy-900">Identitas Pribadi</h2><form method="POST" action="'.e(route('account.profile.update')).'" class="mt-4 grid gap-4">'.csrf_field().'<input type="hidden" name="_method" value="PUT"><label class="grid gap-1 text-sm font-semibold text-navy-900">Gelar / Nama Lengkap<input name="name" value="'.e($user->name).'" required maxlength="255" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"></label>'.($isPengawas ? '<div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm font-bold text-emerald-800">Status Kepegawaian: ASN (PNS)</div><label class="grid gap-1 text-sm font-semibold text-navy-900">NIP Pengawas (ASN) — wajib<input name="nip" value="'.e($professionalProfile['nip'] ?? '').'" required inputmode="numeric" pattern="[0-9]{18}" maxlength="18" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"></label>' : ($isKamad ? '<label class="grid gap-1 text-sm font-semibold text-navy-900">Status Kepegawaian (opsional)<select name="employment_status" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"><option value="">Belum ditentukan</option><option value="ASN" '.($employmentStatus === 'ASN' ? 'selected' : '').'>ASN</option><option value="Non-ASN" '.($employmentStatus === 'Non-ASN' ? 'selected' : '').'>Non-ASN</option></select></label><label class="grid gap-1 text-sm font-semibold text-navy-900">NIP (Opsional — isi jika ASN)<input name="nip" value="'.e($professionalProfile['nip'] ?? '').'" inputmode="numeric" maxlength="18" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"></label>' : '')).'<label class="grid gap-1 text-sm font-semibold text-navy-900">Email<input type="email" name="email" value="'.e($user->email).'" required maxlength="255" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"></label><label class="grid gap-1 text-sm font-semibold text-navy-900">Status Singkat<textarea name="bio_status" maxlength="160" rows="3" class="rounded-lg border border-cardBorder px-3 py-2 font-normal">'.e($user->bio_status).'</textarea></label><button class="justify-self-start rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">Simpan Identitas</button></form></section>'
            .'<section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm"><h2 class="font-bold text-navy-900">Ubah Password</h2><form method="POST" action="'.e(route('account.profile.password')).'" class="mt-4 grid gap-4">'.csrf_field().'<input type="hidden" name="_method" value="PUT"><label class="grid gap-1 text-sm font-semibold text-navy-900">Password Saat Ini<input type="password" name="current_password" required autocomplete="current-password" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"></label><label class="grid gap-1 text-sm font-semibold text-navy-900">Password Baru<input type="password" name="password" required minlength="8" autocomplete="new-password" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"></label><label class="grid gap-1 text-sm font-semibold text-navy-900">Konfirmasi Password Baru<input type="password" name="password_confirmation" required minlength="8" autocomplete="new-password" class="rounded-lg border border-cardBorder px-3 py-2 font-normal"></label><button class="justify-self-start rounded-lg bg-navy-900 px-4 py-2 text-sm font-bold text-white">Perbarui Password</button></form></section></div>';

        return view('layouts.app', [
            'slot' => new HtmlString($content),
            'title' => 'Profil Akun Saya',
            'pageTitle' => 'Profil Akun Saya',
        ]);
    })->name('account.profile');

    Route::put('/account/profile', function (\Illuminate\Http\Request $request) use ($accountProfileUser) {
        $user = $accountProfileUser();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', \Illuminate\Validation\Rule::unique('users', 'email')->ignore($user->id)],
            'bio_status' => ['nullable', 'string', 'max:160'],
            'nip' => [$user->hasExactRole('PENGAWAS_MADRASAH') ? 'required' : ($user->hasExactRole('KAMAD') ? 'nullable' : 'prohibited'), 'digits:18', 'prohibited_if:employment_status,Non-ASN'],
            'employment_status' => [$user->hasExactRole('KAMAD') ? 'nullable' : 'prohibited', \Illuminate\Validation\Rule::in(['ASN', 'Non-ASN'])],
        ]);
        $originalName = (string) $user->name;
        $user->forceFill([
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'bio_status' => $data['bio_status'] ?? null,
        ])->save();

        if ($user->hasExactRole('KAMAD') || $user->hasExactRole('PENGAWAS_MADRASAH')) {
            $schoolProfile = \App\Models\SchoolProfile::query()->first();
            $nip = filled($data['nip'] ?? null) ? trim($data['nip']) : null;

            if ($schoolProfile && $user->hasExactRole('KAMAD')
                && (blank($schoolProfile->principal_nip)
                    || trim((string) $schoolProfile->principal_name) === trim($originalName))) {
                $schoolProfile->principal_name = trim($data['name']);
                $schoolProfile->setPrincipalProfile($nip, $data['employment_status'] ?? null);
                $schoolProfile->save();
            } elseif ($schoolProfile && $user->hasExactRole('PENGAWAS_MADRASAH')) {
                $schoolProfile->setSupervisorProfile($user->id, $nip, 'ASN');
                $schoolProfile->save();
            }
        }

        return redirect()->route('account.profile')->with('status', 'Identitas akun berhasil diperbarui.');
    })->name('account.profile.update');

    Route::post('/account/profile/avatar', function (\Illuminate\Http\Request $request) use ($accountProfileUser) {
        $user = $accountProfileUser();
        $request->validate(['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240']]);
        app(\App\Services\UserAvatarService::class)->storeAvatar($user, $request->file('photo'));

        return redirect()->route('account.profile')->with('status', 'Foto profil berhasil diperbarui.');
    })->name('account.profile.avatar');

    Route::delete('/account/profile/avatar', function () use ($accountProfileUser) {
        app(\App\Services\UserAvatarService::class)->deleteAvatar($accountProfileUser());

        return redirect()->route('account.profile')->with('status', 'Foto profil berhasil dihapus.');
    })->name('account.profile.avatar.delete');

    Route::put('/account/profile/password', function (\Illuminate\Http\Request $request) use ($accountProfileUser) {
        $user = $accountProfileUser();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ]);
        $role = $user->roles()->value('name');
        abort_unless(is_string($role), 403);
        app(\App\Services\AccountPasswordService::class)->change($user, $data['current_password'], $data['password'], $role);

        return redirect()->route('account.profile')->with('status', 'Password akun berhasil diperbarui.');
    })->name('account.profile.password');
});


$announcementManager = static function (): void {
    $user = auth()->user();
    abort_unless($user && ($user->hasExactRole('ADMIN_MADRASAH') || $user->hasExactRole('KAMAD') || $user->hasExactRole('PENGAWAS_MADRASAH')), 403);
};
$announcementIndex = static function () use ($announcementManager) {
    $announcementManager();
    $content = view('announcements.manage', [
        'announcements' => \App\Models\Announcement::query()->latest()->get(),
        'isKamad' => auth()->user()->hasExactRole('KAMAD'),
        'portalTitle' => auth()->user()->hasExactRole('PENGAWAS_MADRASAH') ? 'Pengawas Madrasah' : 'Kepala Madrasah',
    ]);

    return view('layouts.app', ['slot' => new HtmlString($content->render())]);
};
$announcementStore = static function (\Illuminate\Http\Request $request) use ($announcementManager) {
    $announcementManager();
    $data = $request->validate(['message' => ['required', 'string', 'max:1000'], 'target_audience' => ['required', 'string', 'in:ALL,GURU,SISWA'], 'is_active' => ['nullable', 'boolean']]);
    \App\Models\Announcement::query()->create([
        'message' => trim($data['message']),
        'target_audience' => $data['target_audience'],
        'is_active' => $request->boolean('is_active'),
        'created_by' => auth()->id(),
    ]);
    return redirect()->back()->with('status', 'Pengumuman berhasil ditambahkan.');
};
$announcementUpdate = static function (\Illuminate\Http\Request $request, string $announcement) use ($announcementManager) {
    $announcementManager();
    $data = $request->validate(['message' => ['required', 'string', 'max:1000'], 'target_audience' => ['required', 'string', 'in:ALL,GURU,SISWA']]);
    $item = \App\Models\Announcement::query()->findOrFail($announcement);
    $item->update(['message' => trim($data['message']), 'target_audience' => $data['target_audience']]);
    return redirect()->back()->with('status', 'Pengumuman berhasil diperbarui.');
};
$announcementToggle = static function (string $announcement) use ($announcementManager) {
    $announcementManager();
    $item = \App\Models\Announcement::query()->findOrFail($announcement);
    $item->update(['is_active' => !$item->is_active]);
    return redirect()->back()->with('status', 'Status pengumuman berhasil diperbarui.');
};
$announcementDelete = static function (string $announcement) use ($announcementManager) {
    $announcementManager();
    \App\Models\Announcement::query()->findOrFail($announcement)->delete();
    return redirect()->back()->with('status', 'Pengumuman berhasil dihapus.');
};
foreach (['admin' => 'admin', 'kamad' => 'kamad'] as $portal => $prefix) {
    Route::get('/'.$portal.'/announcements', $announcementIndex)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements');
    Route::post('/'.$portal.'/announcements', $announcementStore)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.store');
    Route::put('/'.$portal.'/announcements/{announcement}', $announcementUpdate)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.update');
    Route::post('/'.$portal.'/announcements/{announcement}/toggle', $announcementToggle)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.toggle');
    Route::delete('/'.$portal.'/announcements/{announcement}', $announcementDelete)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.delete');
}

require __DIR__.'/teacher.php';
