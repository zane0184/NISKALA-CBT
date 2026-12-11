<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $exam->title }} - CBT Madrasah</title>
    <link rel="stylesheet" href="{{ asset('css/student-portal.css') }}">
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        html { width: 100%; max-width: 100%; overflow-x: hidden !important; overflow-y: auto !important; height: auto !important; position: static !important; -webkit-overflow-scrolling: touch; overscroll-behavior-y: auto; }
        body { width: 100%; max-width: 100%; min-width: 320px; overflow-x: clip !important; overflow-y: visible !important; height: auto !important; min-height: 100vh; position: static !important; padding-bottom: env(safe-area-inset-bottom); overscroll-behavior-y: auto; }
        html.exam-offline-lock { overflow-y: auto !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }
        body.exam-offline-lock { overflow-y: visible !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }
        #exam-font-controls { display:flex; align-items:center; gap:.25rem; }
        #exam-font-controls button { min-width:40px; min-height:40px; border:1px solid #cbd5e1; border-radius:.6rem; padding:.35rem .55rem; font-weight:800; background:#fff; color:#0f172a; }
        #exam-font-controls button[aria-pressed="true"] { background:#dbeafe; border-color:#2563eb; color:#1d4ed8; }
        #exam-app { --exam-font-scale:1; }
        #question-stem, #question-stimulus, #question-math, #question-tables, #question-input { font-size:calc(1rem * var(--exam-font-scale)); }
        #question-stem *, #question-stimulus *, #question-math *, #question-tables *, #question-input * { font-size:inherit !important; }
        #question-stem sup { font-size:.75em !important; vertical-align:super; }
        #question-stem sub { font-size:.75em !important; vertical-align:sub; }
        #question-input input, #question-input select, #question-input textarea, #question-input button { font-size:calc(16px * var(--exam-font-scale)) !important; }
        .exam-mobile-actionbar { display:none; }
        #airplane-gate { z-index:140; }
        .exam-lightbox { position:fixed; inset:0; z-index:100; display:none; align-items:center; justify-content:center; padding:1rem; background:rgb(2 6 23 / 94%); }
        .exam-lightbox.is-open { display:flex; }
        .exam-lightbox img { max-width:95vw; max-height:85vh; width:auto; height:auto; object-fit:contain; }
        .exam-lightbox-close { position:absolute; top:max(1rem,env(safe-area-inset-top)); right:1rem; min-width:52px; min-height:52px; border:0; border-radius:999px; background:#fff; color:#0f172a; font-size:2rem; font-weight:800; }
        #question-stem img, #question-input img { cursor:zoom-in; }
        button, input, select, textarea { font: inherit; }
        button { min-height: 44px; touch-action: manipulation; }
        #exam-app { width: 100%; min-width: 0; }
        .exam-workspace { display:block; }
        .runner-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; align-items: start; }
        .question-card { min-width: 0; overflow-wrap: anywhere; padding-bottom: 1.25rem; }
        #question-stem, #question-media, #question-input { min-width: 0; max-width: 100%; overflow-wrap: anywhere; }
        #question-stem { font-size: clamp(1rem, 4.2vw, 1.125rem); line-height: 1.75; }
        #question-stem p, #question-stem div { margin: .45rem 0; }
        #question-stem h2 { font-size: 1.2rem; font-weight: 800; margin: .75rem 0 .4rem; }
        #question-stem h3 { font-size: 1.05rem; font-weight: 700; margin: .65rem 0 .35rem; }
        #question-stem ul { list-style: disc; padding-inline-start: 1.5rem; margin: .5rem 0; }
        #question-stem ol { list-style: decimal; padding-inline-start: 1.5rem; margin: .5rem 0; }
        #question-stem table { width: 100%; border-collapse: collapse; margin: .75rem 0; }
        #question-stem td, #question-stem th { border: 1px solid #cbd5e1; padding: .5rem; vertical-align: top; }
        #question-stem img { display: inline-block; max-width: 100%; max-height: 24rem; height: auto; object-fit: contain; margin: .75rem 0; }
        #question-math math { max-width: 100%; font-size: 1.2em; }
        #question-tables table { border-collapse: collapse; min-width: 100%; width: max-content; max-width: 100%; }
        #question-tables td { border: 1px solid #cbd5e1; padding: .65rem; vertical-align: top; }
        #question-tables td table { margin: .35rem 0; width: 100%; }
        #question-media img, #question-media video { display: block; max-width: 100%; max-height: 60vh; height: auto; object-fit: contain; }
        #question-media audio { width: 100%; max-width: 100%; }
        #question-input label { min-height: 48px; align-items: flex-start; }
        #question-input img { display: inline-block; max-width: min(100%, 18rem); max-height: 16rem; width: auto; height: auto; object-fit: contain; border-radius: .5rem; }
        #question-input input[type="radio"], #question-input input[type="checkbox"] { width: 1.25rem; height: 1.25rem; flex: 0 0 auto; }
        #question-input input[type="text"], #question-input textarea, #question-input select { width: 100%; min-width: 0; max-width: 100%; font-size: 16px; }
        .question-copy-protected { -webkit-user-select: none; user-select: none; -webkit-touch-callout: none; }
        .question-copy-protected input, .question-copy-protected textarea, .question-copy-protected select,
        .question-copy-protected [contenteditable="true"] { -webkit-user-select: text; user-select: text; -webkit-touch-callout: default; }
        .question-nav-panel { position: relative; z-index: 30; width: auto; min-width: 0; }
        .question-nav-toggle { display: flex; min-height: 48px; align-items: center; justify-content: center; border-radius: 999px; background: #0f172a; padding: .75rem 1rem; color: white; font-weight: 700; box-shadow: 0 8px 24px rgb(15 23 42 / 25%); cursor: pointer; list-style: none; }
        .question-nav-toggle::-webkit-details-marker { display: none; }
        .question-nav-header { display:flex; align-items:center; justify-content:space-between; gap:.75rem; }
        .question-nav-close { display:inline-flex; align-items:center; justify-content:center; gap:.4rem; min-width:88px; min-height:48px; border:1px solid #cbd5e1; border-radius:.75rem; background:#f8fafc; padding:.6rem .85rem; color:#0f172a; font-weight:800; }
        .question-nav-content { position: absolute; right: 0; bottom: calc(100% + 8px); width: min(92vw, 340px); max-height: min(65vh, 520px); overflow: auto; overscroll-behavior: contain; border: 1px solid #e2e8f0; border-radius: 1rem; background: white; padding: 1rem; box-shadow: 0 12px 32px rgb(15 23 42 / 20%); }
        #question-nav { grid-template-columns: repeat(6, minmax(0, 1fr)); }
        #question-nav button { min-width: 0; min-height: 44px; padding: .5rem .25rem; }
        #previous-button, #next-button, #submit-button { min-height: 48px; }
        #fatal-error { overflow-wrap: anywhere; }
        @media (min-width: 640px) {
            .question-card { padding-bottom: 1.25rem; }
            #question-nav { grid-template-columns: repeat(5, minmax(0, 1fr)); }
        }
        @media (min-width: 1024px) {
            .exam-workspace { display:grid; grid-template-columns:minmax(0,1fr) minmax(16rem,20rem); gap:1rem; align-items:start; }
            .runner-layout { display:contents; }
            .exam-mobile-actionbar { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); grid-column:1; grid-row:2; gap:.75rem; align-items:stretch; padding:1rem 0 2.5rem; margin-bottom:1rem; }
            .exam-mobile-actionbar > button { width:100%; min-width:0; }
            .question-card { grid-column:1; grid-row:1; position:relative; z-index:0; padding-bottom:1.25rem; }
            .question-nav-panel { grid-column:2; grid-row:1 / span 2; position:sticky; top:6rem; right:auto; bottom:auto; width:auto; align-self:start; z-index:1; }
            .question-nav-toggle { display:none !important; }
            .question-nav-content { position:static; width:auto; max-height:calc(100vh - 8rem); overflow:auto; border:1px solid #e2e8f0; padding:1rem; box-shadow:0 8px 24px rgb(15 23 42 / 8%); }
            .question-nav-close { display:none !important; }
        }
        @media (max-width: 1023px) {
            .mobile-final-actions { grid-column:1 / -1; display:flex; justify-content:flex-end; gap:.5rem; align-items:center; }
            .mobile-final-actions.hidden { display:none !important; }
            .answer-sync-progress { display:block; }
            .answer-sync-progress.hidden { display:none !important; }
        }
        @media (min-width: 1024px) {
            .answer-sync-progress { display:none !important; }
        }
        @media (max-width: 1023px) {
            #next-button.final-submit-action { background:#059669 !important; color:#fff !important; font-weight:900 !important; }
        }
        @media (min-width: 1024px) {
            .mobile-final-actions { display:none !important; }
        }
        @media (max-width: 767px) {
            .question-card { padding-bottom: calc(10rem + env(safe-area-inset-bottom)); }
            .exam-mobile-actionbar { position:fixed; display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.5rem; left:0; right:0; bottom:calc(4.4rem + env(safe-area-inset-bottom)); z-index:150; pointer-events:auto; padding:.65rem .75rem; background:#fff; border-top:1px solid #cbd5e1; box-shadow:0 -8px 24px rgb(15 23 42 / 12%); }
            .exam-mobile-actionbar > button { min-width:0; min-height:48px; border-radius:.75rem; padding:.55rem .5rem; }
            #previous-button { grid-column:1; grid-row:1; background:#fff; border:1px solid #cbd5e1; }
            #next-button { grid-column:2; grid-row:1; background:#1d4ed8; color:#fff; }
            .question-nav-panel:not([open]) { position:fixed; left:.75rem; right:.75rem; bottom:calc(.65rem + env(safe-area-inset-bottom)); z-index:151; width:auto; pointer-events:auto; }
            .question-nav-toggle { display:flex; width:100%; min-height:48px; align-items:center; justify-content:center; border:1px solid #334155; border-radius:999px; background:#0f172a; padding:.75rem 1rem; color:white; font-weight:700; }
            .question-nav-content { width:100%; }
            .question-nav-close { flex:0 0 auto; }
            #doubt-button { background:#fef3c7; color:#92400e; border:1px solid #f59e0b; }
            #doubt-button[aria-pressed="true"] { background:#f59e0b; color:#422006; }
        }
        @media (max-width: 1023px) {
            .question-nav-panel[open] { position:fixed; inset:0; z-index:152; display:flex; pointer-events:auto; align-items:flex-end; justify-content:center; padding:calc(1rem + env(safe-area-inset-top)) .75rem calc(1rem + env(safe-area-inset-bottom)); background:rgb(15 23 42 / 72%); }
            .question-nav-panel[open] > .question-nav-toggle { display:none; }
            .question-nav-panel[open] > .question-nav-content { position:relative; right:auto; bottom:auto; width:min(100%,32rem); max-height:calc(100dvh - 2rem - env(safe-area-inset-top) - env(safe-area-inset-bottom)); overflow:auto; padding:1rem; border-radius:1.25rem; }
        }
        @media (min-width: 768px) and (max-width: 1023px) {
            .exam-mobile-actionbar { position:relative; z-index:150; display:flex; align-items:flex-start; gap:.75rem; padding:1rem 0; pointer-events:auto; }
            .exam-mobile-actionbar > button { min-width:9rem; }
            .question-nav-panel { position:relative; z-index:151; min-width:16rem; pointer-events:auto; }
        }
        @media (max-width: 639px) {
            header > div { gap: .75rem; padding: .75rem; }
            header h1 { max-width: 58vw; overflow-wrap: anywhere; font-size: .95rem; line-height: 1.25rem; }
            header a { flex: 0 0 auto; padding: .55rem .7rem; }
            #exam-app { padding-left: .75rem; padding-right: .75rem; padding-top: 1rem; }
            #instruction-panel { padding: 1rem; border-radius: 1rem; }
            #instruction-panel h2 { font-size: 1.25rem; line-height: 1.6rem; }
            #runner-panel > div:first-child { position: sticky; top: 0; z-index: 20; padding: .75rem; border-radius: .9rem; }
            #exam-timer { font-size: 1.5rem; }
            #save-status { max-width: 58vw; overflow-wrap: anywhere; font-size: .75rem; }
            .question-nav-content { padding: .85rem; }
            #completion-panel { padding: 2rem 1rem; }
        }
        .download-progress-overlay.hidden { display:none; }
        .download-progress-overlay { position:fixed; inset:0; z-index:150; display:flex; align-items:center; justify-content:center; padding:1.25rem; background:rgb(15 23 42 / 78%); }
        .download-progress-card { width:min(100%, 32rem); border-radius:1.25rem; background:#fff; padding:1.5rem; box-shadow:0 24px 64px rgb(15 23 42 / 30%); }
        .download-progress-spinner { width:2.5rem; height:2.5rem; border:4px solid #dbeafe; border-top-color:#1d4ed8; border-radius:999px; animation:download-spin .8s linear infinite; }
        .download-progress-track { height:.8rem; overflow:hidden; border-radius:999px; background:#e2e8f0; }
        .download-progress-fill { height:100%; width:0; border-radius:999px; background:linear-gradient(90deg,#2563eb,#0d9488); transition:width .35s ease; }
        @keyframes download-spin { to { transform:rotate(360deg); } }
        @media (prefers-reduced-motion:reduce) { .download-progress-spinner { animation:none; } .download-progress-fill { transition:none; } }
        @media print { body { display: none !important; } }
        .student-exam-title-mobile { display:none; }
        .student-exam-title-desktop { display:inline; }
        @media (min-width:1024px) { .student-exam-summary { display:none !important; } }
        @media (min-width:1024px) {
            .student-exam-title-mobile { display:none !important; }
            .student-exam-title-desktop { display:inline !important; }
        }
        @media (max-width:1023.98px) {
            .student-exam-title-mobile { display:inline !important; }
            .student-exam-title-desktop { display:none !important; }
            .student-exam-summary { grid-template-columns:repeat(2,minmax(0,1fr)); }
            .student-exam-summary>div { min-width:0; padding:.8rem; border:1px solid #e2e8f0; border-radius:.85rem; background:#f8fafc; }
            .student-exam-summary dt { color:#64748b; font-size:.72rem; }
            .student-exam-summary dd { margin-top:.25rem; color:#0f172a; font-size:.9rem; font-weight:800; overflow-wrap:anywhere; }
            .student-exam-page>header.student-topbar {
                display:block !important; width:100% !important; max-width:100% !important;
                box-sizing:border-box !important; overflow:hidden !important; text-align:left !important;
                min-width:0 !important; margin:0 !important;
            }
            .student-exam-page>header.student-topbar .student-topbar-inner {
                display:flex !important; flex-direction:row !important; flex-wrap:nowrap !important;
                align-items:center !important; justify-content:space-between !important; gap:.75rem !important;
                width:100% !important; max-width:100% !important; min-width:0 !important;
                box-sizing:border-box !important; overflow:hidden !important; text-align:left !important;
                min-height:56px !important; padding:.75rem 1rem !important; margin:0 !important;
            }
            .student-exam-page>header.student-topbar .student-topbar-inner>div {
                display:block !important; width:auto !important; max-width:100% !important;
                min-width:0 !important; flex:1 1 auto !important; text-align:left !important; overflow:hidden !important;
            }
            .student-exam-page>header.student-topbar .student-topbar-inner>div>.text-xs { display:none !important; }
            .student-exam-page>header.student-topbar .student-topbar-inner h1 {
                display:block !important; width:100% !important; max-width:100% !important;
                min-width:0 !important; margin:0 !important; overflow:hidden !important;
                text-overflow:ellipsis !important; white-space:nowrap !important; text-align:left !important;
                font-size:.9rem !important; line-height:1.25rem !important;
            }
            .student-exam-page>header.student-topbar .student-topbar-inner>a {
                display:inline-flex !important; flex:0 0 auto !important; flex-shrink:0 !important;
                align-items:center !important; justify-content:center !important; min-height:40px !important;
                margin:0 !important; padding:.45rem .7rem !important; white-space:nowrap !important;
            }
            #exam-app { padding:1rem .85rem 11rem; }
            #runner-panel>.sticky { display:flex; flex-wrap:wrap; align-items:center; gap:.6rem; padding:.7rem; border:1px solid #e2e8f0; border-radius:1rem; box-shadow:0 2px 10px rgba(15,23,42,.05); }
            #runner-panel>.sticky>div:first-child { min-width:5rem; }
            #exam-timer { font-size:1.45rem; line-height:1.2; font-variant-numeric:tabular-nums; }
            #runner-panel>.sticky>div:nth-child(2) { min-width:0; flex:1; justify-content:flex-end; flex-wrap:wrap; gap:.5rem; }
            #save-status { max-width:100%; padding:.25rem .55rem; border:1px solid #e2e8f0; border-radius:999px; background:#f8fafc; color:#334155; font-size:.72rem; font-weight:750; }
            #question-progress { font-variant-numeric:tabular-nums; }
            #exam-font-controls { flex:0 0 auto; gap:.2rem; }
            #exam-font-controls button { min-width:38px; min-height:40px; border-radius:.7rem; }
            .question-card { border:1px solid rgba(226,232,240,.9); border-radius:1.1rem; box-shadow:0 1px 3px rgba(15,23,42,.06); }
            #question-input { display:grid; gap:.75rem; }
            #question-input .exam-answer-option { position:relative; display:flex; align-items:center; gap:.8rem; min-height:52px; padding:.8rem .9rem; border:1px solid #e2e8f0; border-radius:.85rem; background:#fff; box-shadow:0 1px 2px rgba(15,23,42,.035); transition:border-color .15s ease,background .15s ease,box-shadow .15s ease; }
            #question-input .exam-answer-option::before { content:attr(data-option-letter); display:grid; place-items:center; flex:0 0 2rem; width:2rem; height:2rem; border-radius:50%; background:#f1f5f9; color:#475569; font-size:.85rem; font-weight:800; }
            #question-input .exam-answer-option:has(input:checked) { border-color:#10b981; background:#ecfdf5; box-shadow:0 0 0 1px rgba(16,185,129,.12); }
            #question-input .exam-answer-option:has(input:checked)::before { color:#fff; background:#059669; }
            #question-input .exam-answer-option input { position:absolute; width:1px; height:1px; opacity:0; pointer-events:none; }
            #question-input .exam-answer-option>span { min-width:0; flex:1; line-height:1.55; }
        }
        @media (max-width:639px) {
            #runner-panel>.sticky>div:nth-child(2) { justify-content:space-between; }
            #runner-panel>.sticky>div:nth-child(2)>div.text-right { flex:1 1 100%; text-align:left; }
        }
    </style>
</head>
<body class="student-portal student-exam-page">
    <header class="student-topbar">
        <div class="student-topbar-inner">
            <div><div class="text-xs uppercase tracking-widest text-slate-300">CBT Madrasah</div><h1 dir="auto" class="text-lg font-bold"><span class="student-exam-title-mobile">{{ $exam->assessment?->activity_name ?: $exam->title }}</span><span class="student-exam-title-desktop">{{ $exam->title }}</span></h1></div>
            <a href="{{ route('student.exams.index') }}" class="rounded-lg border border-slate-500 px-3 py-2 text-sm">Daftar Ujian</a>
        </div>
    </header>
    <main class="student-exam-main" id="exam-app"
        data-login-url="{{ route('login') }}"
        data-exam-id="{{ $exam->id }}"
        data-student-id="{{ $student->id }}"
        data-device-binding="{{ $deviceBindingId }}"
        data-require-token="{{ $exam->require_token ? '1' : '0' }}"
        data-delivery-mode="{{ $deliveryMode }}"
        data-session-recovery-url="{{ route('student.exams.session-recovery', $exam) }}"
        data-offline-worker-url="{{ route('student.exams.offline-worker') }}"
        data-require-camera="{{ $requireCamera ? '1' : '0' }}"
        data-attempt-status="{{ $attemptStatus }}"
        data-attempt-id="{{ $activeAttempt?->id }}"
        data-has-active-attempt="{{ $activeAttempt ? '1' : '0' }}"
        data-can-start="{{ $canStart ? '1' : '0' }}">
        <section id="download-progress-overlay" class="download-progress-overlay hidden" role="status" aria-live="polite" aria-atomic="true" aria-label="Proses menyiapkan paket ujian">
            <div class="download-progress-card">
                <div class="flex items-center gap-3">
                    <div class="download-progress-spinner shrink-0" aria-hidden="true"></div>
                    <div><h2 class="text-lg font-extrabold text-slate-900">Sedang menyiapkan ujian</h2><p class="text-sm text-slate-600">Mohon tunggu sebentar, ya.</p></div>
                </div>
                <div class="mt-6 flex items-center justify-between gap-3 text-sm font-bold text-slate-800"><span id="download-progress-message">Menghubungkan ke ruang ujian...</span><span id="download-progress-percent" class="tabular-nums">0%</span></div>
                <div class="download-progress-track mt-3" role="progressbar" aria-label="Kemajuan persiapan ujian" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="download-progress-bar"><div id="download-progress-fill" class="download-progress-fill"></div></div>
                <p class="mt-4 text-xs leading-relaxed text-slate-500">Jangan tutup halaman ini sampai lembar soal terbuka.</p>
            </div>
        </section>
        <section id="instruction-panel" class="rounded-2xl bg-white p-4 shadow-sm sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="text-sm text-slate-500">Peserta: {{ $student->name }}</p>
                    <h2 dir="auto" class="mt-1 text-2xl font-bold">{{ $exam->title }}</h2>
                </div>
                <div class="rounded-xl bg-blue-50 px-4 py-3 text-blue-900"><div class="text-xs">Durasi</div><div class="text-xl font-bold">{{ ceil($exam->duration_seconds / 60) }} menit</div></div>
            </div>
            <div dir="auto" class="prose mt-6 max-w-none whitespace-pre-line text-slate-700">{{ $exam->instructions ?: 'Bacalah setiap soal dengan teliti dan periksa kembali jawaban sebelum mengirim ujian.' }}</div>
            <dl class="student-exam-summary mt-5 grid grid-cols-2 gap-3" aria-label="Ringkasan ujian">
                <div><dt>Durasi</dt><dd class="tabular-nums">{{ ceil($exam->duration_seconds / 60) }} menit</dd></div>
                <div><dt>Jumlah Soal</dt><dd class="tabular-nums">{{ $exam->questions_count ?? $exam->question_count ?? '—' }}</dd></div>
                <div><dt>Mode Ujian</dt><dd>{{ $deliveryMode === 'SEMI_ONLINE' ? 'Semi-Online' : 'Full Online' }}</dd></div>
                <div><dt>Status</dt><dd>{{ ucfirst(strtolower(str_replace('_', ' ', $attemptStatus ?? 'Belum dimulai'))) }}</dd></div>
            </dl>
            <dl class="mt-4 grid gap-3 rounded-xl bg-slate-50 p-4 text-sm sm:grid-cols-2">
                <div><dt class="text-slate-500">Jadwal mulai reguler (WIB)</dt><dd class="font-semibold">{{ optional($exam->start_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</dd></div>
                <div><dt class="text-slate-500">Jadwal selesai reguler (WIB)</dt><dd class="font-semibold">{{ optional($exam->end_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</dd></div>
                <div><dt class="text-slate-500">Percobaan</dt><dd class="font-semibold">{{ $attemptCount }} / {{ $attemptLimit }}</dd></div>
                <div><dt class="text-slate-500">Token</dt><dd class="font-semibold">{{ $exam->require_token ? 'Diperlukan' : 'Tidak diperlukan' }}</dd></div>
            </dl>
            @if ($eligibleFrom || $eligibleUntil)
                <section class="mt-4 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-950" aria-label="Jadwal akses susulan peserta">
                    <h3 class="font-bold">Jadwal akses susulan Anda (WIB)</h3>
                    <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div><dt class="text-blue-800">Mulai akses</dt><dd class="font-semibold">{{ $eligibleFrom ?: 'Tidak ditentukan' }}</dd></div>
                        <div><dt class="text-blue-800">Batas akhir akses</dt><dd class="font-semibold">{{ $eligibleUntil ?: 'Tidak ditentukan' }}</dd></div>
                    </dl>
                    @if (!$eligible && $participant->eligible_from && now()->lt($participant->eligible_from))
                        <p class="mt-2 font-semibold">Jadwal susulan belum dimulai. Tombol mulai ujian akan tersedia saat waktu akses dibuka.</p>
                    @elseif ($eligibleUntil && $exam->end_at && now()->gt($exam->end_at))
                        <p class="mt-2">Jendela susulan ini menggantikan jadwal reguler yang telah berakhir.</p>
                    @endif
                </section>
            @endif
            @if (!$eligible)
                <p class="mt-5 rounded-xl bg-amber-50 p-4 text-amber-800">Waktu akses peserta belum dimulai atau sudah berakhir. Hubungi Guru jika ada ketidaksesuaian.</p>
            @elseif (!$activeAttempt && !$canStart)
                <p class="mt-5 rounded-xl bg-amber-50 p-4 text-amber-800">Ujian belum dapat dimulai. Pastikan jadwal telah dimulai dan batas percobaan masih tersedia.</p>
            @endif
            @if ($exam->require_token)
                <div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4">
                    <div class="text-xs font-bold uppercase tracking-wide text-amber-800">Token ujian otomatis</div>
                    <div class="mt-1 text-sm text-amber-900">Mata pelajaran: {{ $exam->assessment?->subject?->name ?? 'Ujian ini' }}</div>
                    @if (filled($exam->token))
                        <div class="mt-2 font-mono text-2xl font-extrabold tracking-[0.2em] text-amber-950">{{ $exam->token }}</div>
                        <p class="mt-1 text-xs text-amber-800">Token ini sudah terhubung dengan ujian Anda dan akan digunakan otomatis saat mulai.</p>
                    @else
                        <p class="mt-2 text-sm text-red-700">Token belum tersedia. Hubungi Guru untuk pemeriksaan penerbitan ujian.</p>
                    @endif
                </div>
                <input id="exam-token" type="hidden" value="{{ $exam->token }}" autocomplete="off">
            @endif
            <div id="server-locked-panel" class="{{ $attemptStatus === 'LOCKED' ? 'mt-6 rounded-2xl border-2 border-red-300 bg-red-50 p-5 text-red-950' : 'hidden mt-6 rounded-2xl border-2 border-red-300 bg-red-50 p-5 text-red-950' }}" role="alert">
                    <div class="text-lg font-black">TERKUNCI (LOCKED)</div>
                    <p id="server-locked-reason" class="mt-2 font-semibold">{{ $lockedReason ?: 'Sesi ujian dikunci oleh sistem.' }}</p>
                    <p class="mt-2 text-sm">Hubungi Proktor/Pengawas Ruang untuk pemeriksaan dan pembukaan kunci. Jangan menutup halaman ujian.</p>
                    <button id="check-lock-status" type="button" class="mt-4 rounded-xl bg-red-800 px-4 py-3 font-bold text-white">Cek Status Kunci</button>
                    <p id="lock-status-feedback" class="mt-2 text-sm" aria-live="polite"></p>
                </div>
            <section id="exam-preparation-guidance" class="mt-6 rounded-xl border-2 border-blue-300 bg-blue-50 p-4 text-sm text-blue-950" aria-labelledby="exam-preparation-title">
                <h3 id="exam-preparation-title" class="text-base font-extrabold">Petunjuk Persiapan Ujian — Baca Sebelum Mulai</h3>
                @if ($deliveryMode === 'SEMI_ONLINE')
                    <span class="mt-3 inline-flex rounded-lg bg-red-700 px-3 py-2 text-sm font-black text-white">UJIAN SEMI-ONLINE — PAKAI MODE PESAWAT</span>
                    <ol class="mt-3 list-decimal space-y-2 pl-5 leading-relaxed">
                        <li><strong>Langkah 1:</strong> Biarkan internet menyala sekarang, lalu klik <strong>Masuk / Mulai Ujian</strong> agar soal terunduh ke perangkat.</li>
                        <li><strong>Langkah 2:</strong> <strong>Nyalakan Mode Pesawat SETELAH soal muncul di layar.</strong> Jangan nyalakan sebelum soal terlihat! Lalu kerjakan soal sampai selesai.</li>
                        <li><strong>Langkah 3:</strong> Setelah selesai menjawab semua soal, <strong>matikan Mode Pesawat</strong> agar internet menyala kembali, lalu tekan <strong>Kumpulkan Jawaban</strong>.</li>
                    </ol>
                @else
                    <span class="mt-3 inline-flex rounded-lg bg-blue-800 px-3 py-2 text-sm font-black text-white">UJIAN FULL ONLINE — INTERNET TETAP NYALA</span>
                    <ol class="mt-3 list-decimal space-y-2 pl-5 leading-relaxed">
                        <li><strong>Langkah 1:</strong> Pastikan Wi-Fi / paket data tetap aktif. <strong>Jangan nyalakan Mode Pesawat.</strong></li>
                        <li><strong>Langkah 2:</strong> Kerjakan semua soal sampai selesai. Jawaban tersimpan otomatis.</li>
                        <li><strong>Langkah 3:</strong> Tekan <strong>Kumpulkan Jawaban</strong> di akhir ujian hingga muncul tanda <strong>Ujian Selesai</strong>.</li>
                    </ol>
                @endif
            </section>
            <div id="offline-start-warning" class="mt-4 hidden rounded-xl border border-amber-400 bg-amber-100 p-4 text-sm font-bold text-amber-950" role="alert" aria-live="assertive">Perangkat dalam keadaan Offline / Mode Pesawat. Matikan Mode Pesawat terlebih dahulu agar sistem dapat memuat soal ujian.</div>
            <div class="mt-6 flex flex-wrap items-center gap-3">
                <button id="start-button" type="button" {{ ($attemptStatus === 'LOCKED' || (!$activeAttempt && !$canStart)) ? 'disabled' : '' }} class="rounded-xl bg-blue-700 px-6 py-3 font-semibold text-white disabled:cursor-not-allowed disabled:bg-slate-300">{{ $attemptStatus === 'LOCKED' ? 'Ujian Terkunci' : ($activeAttempt ? 'Lanjutkan Ujian' : 'Mulai Ujian') }}</button>
                <span id="start-status" class="text-sm text-slate-500" aria-live="polite">{{ $activeAttempt ? 'Attempt aktif ditemukan. Jawaban akan dipulihkan dari server.' : 'Ujian hanya dapat dimulai sesuai jadwal server.' }}</span>
            </div>
        </section>

        <section id="runner-panel" class="hidden">
            @if ($deliveryMode === 'SEMI_ONLINE')
                <div id="semi-online-saved-banner" class="mb-4 rounded-xl border-2 border-emerald-400 bg-emerald-50 p-4 text-sm font-extrabold leading-relaxed text-emerald-950" role="status" aria-live="polite">
                    <span class="block text-base">✓ Soal sudah tersimpan di perangkat.</span>
                    <span class="mt-1 block">Silakan nyalakan Mode Pesawat sekarang untuk fokus mengerjakan.</span>
                </div>
                <div id="semi-online-ready-banner" class="hidden mb-4 rounded-xl border-2 border-blue-400 bg-blue-50 p-4 text-sm font-bold leading-relaxed text-blue-950" role="status" aria-live="polite">
                    <span class="block">Matikan Mode Pesawat Sekarang untuk Sinkronisasi &amp; Kirim Ujian.</span>
                    <span id="semi-online-sync-status" class="mt-1 block text-xs font-semibold">Menunggu koneksi internet…</span>
                    <button id="ready-phase-back-button" type="button" class="mt-3 rounded-lg border border-blue-700 bg-white px-4 py-2 font-bold text-blue-800">Kembali Mengerjakan Soal</button>
                </div>
            @endif
            <div id="question-announcement" class="sr-only" aria-live="polite" aria-atomic="true"></div>
            <div class="sticky top-0 z-10 mb-3 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-white p-3 shadow sm:mb-4 sm:gap-3 sm:p-4">
                <div><div class="text-xs text-slate-500">Sisa waktu</div><div id="exam-timer" class="text-2xl font-black tabular-nums">--:--</div></div>
                <div class="flex items-center gap-2"><div id="exam-font-controls" role="group" aria-label="Ukuran huruf soal"><button type="button" data-font-scale="small" aria-pressed="false">A-</button><button type="button" data-font-scale="normal" aria-pressed="true">A</button><button type="button" data-font-scale="large" aria-pressed="false">A+</button></div><div class="text-right"><div id="save-status" class="text-sm font-semibold" aria-live="polite">Memuat jawaban…</div><div id="question-progress" class="text-xs text-slate-500"></div><div id="reconnect-sync-banner" class="hidden mt-2 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-bold text-blue-900" role="status" aria-live="polite"></div>
                    <section id="answer-sync-progress" class="answer-sync-progress hidden mt-3 w-full rounded-xl border border-emerald-200 bg-white p-3 text-left shadow-sm" aria-live="polite" aria-label="Progress Bar Sinkronisasi Jawaban">
                        <div class="flex items-center justify-between gap-2 text-xs font-bold text-emerald-900">
                            <span id="answer-sync-progress-label">Memulihkan sesi &amp; keamanan perangkat...</span>
                            <span id="answer-sync-progress-count" class="shrink-0 tabular-nums">0%</span>
                        </div>
                        <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-emerald-100">
                            <div id="answer-sync-progress-bar" class="h-full rounded-full bg-emerald-500 transition-[width] duration-200" style="width:0%" role="progressbar" aria-label="Progres sinkronisasi jawaban" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div>
                        </div>
                    </section>
                </div></div>
            </div>
            <div class="exam-workspace">
            <div class="runner-layout">
                <div class="question-card rounded-2xl bg-white p-4 shadow-sm sm:p-5">
                    <div class="mb-4 flex items-center justify-between gap-2"><span id="question-number" class="text-sm font-semibold text-blue-700"></span><span id="question-points" class="shrink-0 text-xs text-slate-500"></span></div>
                    <div id="question-media" class="question-copy-protected mb-5 space-y-3"></div>
                    <div id="question-stimulus" class="question-copy-protected mb-5 hidden rounded-xl border border-blue-200 bg-blue-50 p-4 text-base leading-relaxed text-slate-800"></div>
                    <div id="question-stem" dir="auto" class="question-copy-protected mb-3 whitespace-pre-wrap text-lg leading-relaxed"></div>
                    <div id="question-math" class="question-copy-protected mb-4 flex flex-wrap items-center gap-4 overflow-x-auto text-xl"></div>
                    <div id="question-tables" class="question-copy-protected mb-6 space-y-3 overflow-x-auto"></div>
                    <div id="question-input" class="question-copy-protected space-y-3"></div>
                    
                </div>

            </div>
            <div class="exam-mobile-actionbar" aria-label="Navigasi ujian">
                <button id="previous-button" type="button" disabled>Sebelumnya</button>
                <button id="next-button" type="button">Berikutnya</button>
                <div id="mobile-final-actions" class="hidden mobile-final-actions">
                    <button id="mobile-sync-retry" type="button" class="min-h-11 rounded-lg border border-emerald-700 bg-white px-3 py-2 text-xs font-bold text-emerald-800">Sinkronkan Ulang</button>
                </div>
            </div>
            <details id="question-nav-panel" class="question-nav-panel">
                <summary class="question-nav-toggle">Nomor soal &amp; kirim ujian</summary>
                <div class="question-nav-content">
                    <div class="question-nav-header">
                        <h3 class="font-bold">Navigasi Soal</h3>
                        <button id="question-nav-close" type="button" class="question-nav-close" aria-label="Tutup navigasi soal"><span aria-hidden="true">✕</span> Tutup</button>
                    </div>
                    <button id="doubt-button" type="button" aria-pressed="false" class="mb-3 w-full rounded-xl border border-amber-400 bg-amber-50 px-4 py-3 font-bold text-amber-900">Ragu-Ragu</button>
                    <div id="question-nav" class="mt-3 grid grid-cols-5 gap-2"></div>
                    <button id="ready-submit-button" type="button" class="hidden mt-5 w-full rounded-xl bg-blue-700 px-4 py-3 font-bold text-white">Selesai Ujian &amp; Siap Kirim</button>
                    <button id="submit-button" type="button" class="mt-3 w-full rounded-xl bg-emerald-700 px-4 py-3 font-bold text-white">Kirim Ujian</button>
                </div>
            </details>
            </div>
        </section>

        <section id="completion-panel" class="hidden rounded-2xl bg-white p-10 text-center shadow-sm">
            <div class="text-4xl">✓</div><h2 id="completion-title" class="mt-3 text-2xl font-bold">Ujian berhasil dikirim</h2><p id="completion-message" class="mt-2 text-slate-600">Jawaban Anda telah diterima server. Silakan kembali ke daftar ujian.</p><a href="{{ route('student.exams.index') }}" class="mt-6 inline-flex rounded-xl bg-blue-700 px-6 py-3 font-semibold text-white">Kembali ke Daftar Ujian</a>
        </section>
        <div id="fatal-error" class="mt-4 hidden rounded-xl bg-red-50 p-4 text-red-800" role="alert"></div>
        <div id="airplane-gate" class="hidden fixed inset-0 z-[140] flex items-center justify-center bg-slate-950/90 p-5" role="alertdialog" aria-modal="true" aria-labelledby="airplane-gate-title">
            <div class="w-full max-w-lg rounded-2xl border-2 border-amber-400 bg-white p-6 text-center shadow-2xl">
                <h2 id="airplane-gate-title" class="text-xl font-black text-red-800">Koneksi Internet Terdeteksi!</h2>
                <p id="airplane-gate-message" class="mt-3 text-sm font-semibold leading-relaxed text-slate-800">Ujian Semi-Online mewajibkan Mode Pesawat aktif selama pengerjaan soal. Aktifkan kembali Mode Pesawat untuk melanjutkan.</p>
                <p id="airplane-gate-status" class="mt-3 font-bold text-amber-800" aria-live="polite"></p>
                <button id="airplane-gate-back" type="button" class="hidden mt-5 min-h-12 rounded-xl bg-slate-800 px-5 py-3 font-bold text-white">Kembali Mengerjakan Soal</button>
            </div>
        </div>
        <div id="reconnect-gate" class="hidden fixed inset-0 z-[121] flex items-center justify-center bg-slate-950/80 p-5" role="alertdialog" aria-modal="true" aria-labelledby="reconnect-gate-title">
            <div class="w-full max-w-lg max-h-[calc(100dvh-12rem)] overflow-y-auto rounded-2xl bg-white mb-44 p-6 text-center shadow-2xl">
                <h2 id="reconnect-gate-title" class="text-xl font-black text-blue-900">📶 Matikan Mode Pesawat &amp; Nyalakan Data Internet / Wi-Fi Sekarang untuk Mengirim Jawaban</h2>
                <p class="mt-3 text-sm text-slate-700">Jawaban tetap tersimpan di perangkat. Sistem akan menyinkronkan jawaban saat koneksi kembali; setelah selesai, tekan tombol Kumpulkan untuk mengirim ujian.</p>
                <p id="reconnect-gate-status" class="mt-3 font-bold text-blue-800">Menunggu koneksi internet…</p>
            </div>
        </div>
        <div id="camera-active-indicator" class="hidden fixed right-3 top-3 z-[90] rounded-full border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs font-black text-emerald-900 shadow-lg">● KAMERA AKTIF</div>
        <button id="check-submit-status" type="button" class="mt-3 hidden rounded-xl border border-amber-500 px-4 py-2 text-sm font-semibold text-amber-900" aria-live="polite">Periksa status pengiriman</button>
    </main>
    <div id="exam-image-lightbox" class="exam-lightbox" role="dialog" aria-modal="true" aria-label="Perbesar gambar soal" aria-hidden="true"><button type="button" class="exam-lightbox-close" aria-label="Tutup gambar">&times;</button><img alt="Gambar soal diperbesar"></div>

<script>
(() => {
    const app = document.getElementById('exam-app');
    const examId = app.dataset.examId;
    const deviceBinding = app.dataset.deviceBinding;
    // Backfill browsers that began an Attempt before persistent login identity
    // was introduced, while never replacing an existing browser identity.
    try {
        const persistentDeviceKey = 'niskala_cbt_student_device_binding_v1';
        if (!window.localStorage.getItem(persistentDeviceKey)
            && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(deviceBinding || '')) {
            window.localStorage.setItem(persistentDeviceKey, deviceBinding);
        }
    } catch (_) { /* Keep the server session binding; recovery fails closed without persistent storage. */ }
    const requireToken = app.dataset.requireToken === '1';
    const deliveryMode = app.dataset.deliveryMode === 'ONLINE' ? 'ONLINE' : 'SEMI_ONLINE';
    const requireCamera = app.dataset.requireCamera === '1';
    const initialAttemptStatus = app.dataset.attemptStatus || 'NOT_STARTED';
    const initialAttemptId = app.dataset.attemptId || null;
    let csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const apiBase = `/api/v1/exams/${encodeURIComponent(examId)}`;
    const state = { attemptLocked: initialAttemptStatus === 'LOCKED', pendingViolationReason: null, airplaneGateActive: false, isReadyToSubmitPhase: false, readyPhaseSynced: false, networkOffline: navigator.onLine === false, connectivityProbeBusy: false, connectivityIntervalId: null, waitingForReconnect: false, hiddenSince: null, visibilityTimer: null, cameraStream: null, offlineDb: null, attemptId: initialAttemptId, questions: [], answers: new Map(), revisions: new Map(), current: 0, flaggedQuestions: new Set(), serverEpoch: 0, monotonicAtSync: 0, saving: new Map(), timers: new Map(), pending: new Map(), conflicts: new Map(), undurable: new Set(), localDb: null, timerIntervalId: null, heartbeatIntervalId: null, heartbeatBusy: false, fenceGeneration: null, leaseExpiresAt: null, leaseToken: null, deviceLeaseId: null, fenceBlocked: false, syncProgressActive: false, syncProgressSynced: 0, syncProgressTotal: 0, mediaObjectUrls: new Set(), mediaRenderVersion: 0, submitting: false, submitOutcomeUnknown: false, expired: false, attemptCompleted: ['SUBMITTED', 'EXPIRED'].includes(initialAttemptStatus), allowNavigation: false };
    const el = id => document.getElementById(id);

    const syncPullToRefreshGuard = () => {
        const locked = Boolean(state.attemptId) && deliveryMode === 'SEMI_ONLINE' && !state.attemptCompleted;
        document.documentElement.classList.toggle('exam-offline-lock', locked);
        document.body.classList.toggle('exam-offline-lock', locked);
    };
    syncPullToRefreshGuard();


    async function refreshSameDeviceSession() {
        if (deliveryMode !== 'SEMI_ONLINE' || !state.attemptId) return false;
        try {
            const controller = new AbortController();
            const timeoutId = window.setTimeout(() => controller.abort(), 10000);
            let response;
            try {
                response = await fetch(app.dataset.sessionRecoveryUrl, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Device-Binding-ID': deviceBinding },
                    body: JSON.stringify({ attempt_id: state.attemptId }),
                    signal: controller.signal
                });
            } finally {
                window.clearTimeout(timeoutId);
            }
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || payload.success !== true
                || String(payload.data?.attempt_id) !== String(state.attemptId)
                || !Number.isSafeInteger(Number(payload.data?.fence_generation))
                || Number(payload.data.fence_generation) < 1
                || typeof payload.data?.csrf_token !== 'string'
                || typeof payload.data?.device_lease_id !== 'string'
                || typeof payload.data?.lease_token !== 'string'
                || String(payload.data?.fencing_token) !== String(payload.data.fence_generation)) return false;
            csrf = payload.data.csrf_token;
            document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', csrf);
            state.fenceGeneration = Number(payload.data.fence_generation);
            state.deviceLeaseId = payload.data.device_lease_id;
            state.leaseToken = payload.data.lease_token;
            state.leaseExpiresAt = payload.data.lease_expires_at || null;
            await persistAttemptContext();
            return true;
        } catch (_) {
            return false;
        }
    }

    async function api(path, options = {}) {
        const attemptScoped = path === '/execution' || path.startsWith('/attempts/') || (path === '/attempts' && Boolean(state.attemptId));
        if (attemptScoped && state.attemptId && (!Number.isSafeInteger(state.fenceGeneration) || state.fenceGeneration < 1)) {
            throw new Error('Fencing generation belum dipulihkan secara durable. Permintaan ujian dihentikan untuk mencegah akses tanpa fence.');
        }
        const method = String(options.method || 'GET').toUpperCase();
        const mutating = !['GET', 'HEAD', 'OPTIONS'].includes(method);
        const readXsrfCookie = () => {
            const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
            return match ? decodeURIComponent(match[1]) : '';
        };
        const refreshCsrfCookie = async () => {
            if (deliveryMode === 'SEMI_ONLINE') return refreshSameDeviceSession();
            try {
                const refreshed = await fetch('/sanctum/csrf-cookie', {
                    method: 'GET', credentials: 'same-origin', cache: 'no-store',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (!refreshed.ok) return false;
                csrf = document.querySelector('meta[name="csrf-token"]')?.content || csrf;
                return readXsrfCookie() !== '';
            } catch (_) {
                return false;
            }
        };
        const buildHeaders = () => {
            const headers = {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrf,
                'X-XSRF-TOKEN': readXsrfCookie(),
                'X-Device-Binding-ID': deviceBinding,
                ...(options.headers || {})
            };
            if (attemptScoped && state.attemptId) {
                headers['X-CBT-Fence-Generation'] = String(state.fenceGeneration);
                if (state.leaseToken) headers['X-CBT-Lease-Token'] = state.leaseToken;
            }
            if (deliveryMode === 'SEMI_ONLINE' && attemptScoped) headers['X-CBT-OFFLINE-RECOVERY'] = '1';
            return headers;
        };
        const send = async () => {
            if (mutating && deliveryMode === 'SEMI_ONLINE' && !csrf) {
                throw new Error('Token keamanan halaman tidak tersedia. Muat ulang halaman ujian sebelum memulai.');
            }
            // Build request data before the fetch try/catch so JavaScript/runtime
            // errors cannot be mislabeled as an offline network failure.
            const url = `${apiBase}${path}`;
            const controller = deliveryMode === 'SEMI_ONLINE' ? new AbortController() : null;
            const timeoutId = controller ? window.setTimeout(() => controller.abort(), 10000) : null;
            const requestOptions = {
                ...options, method, credentials: 'same-origin',
                ...(controller ? { signal: controller.signal } : {}),
                referrerPolicy: deliveryMode === 'SEMI_ONLINE' ? 'strict-origin-when-cross-origin' : options.referrerPolicy, headers: buildHeaders()
            };
            try {
                return await fetch(url, requestOptions);
            } catch (fetchError) {
                if (fetchError?.name === 'AbortError') {
                    const timeoutError = new Error('Permintaan ke server melewati batas waktu 10 detik. Periksa koneksi lalu sinkronkan ulang.');
                    timeoutError.isNetworkError = true;
                    timeoutError.cause = fetchError;
                    throw timeoutError;
                }
                if (deliveryMode === 'SEMI_ONLINE' && fetchError instanceof TypeError) {
                    const networkError = new Error('Koneksi jaringan gagal saat menghubungi server.');
                    networkError.isNetworkError = true;
                    networkError.cause = fetchError;
                    throw networkError;
                }
                throw fetchError;
            } finally {
                if (timeoutId !== null) window.clearTimeout(timeoutId);
            }
        };
        // Semi-Online starts with the CSRF token rendered by Blade and must not
        // depend on a speculative cookie-refresh request. Preserve the existing
        // Online preflight behavior and camera flow.
        if (mutating && deliveryMode !== 'SEMI_ONLINE' && !readXsrfCookie()) await refreshCsrfCookie();
        let response = await send();
        if (mutating && deliveryMode === 'SEMI_ONLINE') {
            // Recover stale sessions and fencing/lease generations only for this
            // persistent device, then replay the exact idempotent request body.
            for (let recoveryAttempt = 0; recoveryAttempt < 3; recoveryAttempt += 1) {
                const retryBody = await response.clone().json().catch(() => ({}));
                const fenceMismatch = response.status === 409 && [
                    'ATTEMPT_FENCE_MISMATCH', 'ATTEMPT_LEASE_INVALID', 'ATTEMPT_SESSION_MISMATCH'
                ].includes(String(retryBody.code || ''));
                if (![401, 419].includes(response.status) && !fenceMismatch) break;
                await new Promise(resolve => window.setTimeout(resolve, 250 * (recoveryAttempt + 1)));
                const recovered = await refreshCsrfCookie();
                if (!recovered) break;
                response = await send();
            }
        } else if (response.status === 419 && mutating) {
            const csrfRefreshed = await refreshCsrfCookie();
            if (csrfRefreshed) response = await send();
        }
        const body = await response.json().catch(() => ({}));
        if (!response.ok || body.success === false) {
            const backendCode = typeof body.code === 'string' ? body.code : '';
            const backendMessage = typeof body.message === 'string' ? body.message : (typeof body.error === 'string' ? body.error : '');
            let message = backendMessage || `Permintaan gagal (${response.status})`;
            if (response.status === 419) message = `Token keamanan halaman kedaluwarsa (419 CSRF). ${backendCode ? '[' + backendCode + '] ' : ''}${backendMessage || 'Segarkan halaman ujian, lalu coba mulai kembali.'}`;
            else if (response.status === 401 && backendCode === 'AUTH_SESSION_REQUIRED') {
                message = 'Sesi login belum terautentikasi pada API (401) [401 AUTH_SESSION_REQUIRED]. API tidak dapat membaca sesi browser di server. Segarkan halaman dan login kembali; jika berulang, hubungi Admin.';
            } else if (response.status === 401) {
                const diagnosticCode = backendCode ? ` [${backendCode}]` : '';
                const diagnosticMessage = backendMessage || 'Segarkan halaman dan login kembali; jika berulang, hubungi Admin.';
                message = `Sesi login belum terautentikasi pada API (401).${diagnosticCode} ${diagnosticMessage}`;
            }
            const error = new Error(message);
            error.status = response.status; error.body = body; throw error;
        }
        await applyFenceFromResponse(body);
        return body;
    }

    async function applyFenceFromResponse(body, required = false) {
        const data = body?.data || {};
        const attempt = data.attempt || {};
        const rawGeneration = data.fence_generation ?? attempt.fence_generation ?? body?.fence_generation;
        if (rawGeneration === undefined || rawGeneration === null) {
            if (required) {
                // Preserve the server-created Attempt ID even when the server
                // violates the start contract. Never lose the local link or
                // silently create a second Attempt on a later reload.
                if (state.attemptId && state.localDb) await persistAttemptContext();
                throw new Error('Server belum mengembalikan fencing generation. Attempt tidak dapat dilanjutkan dengan aman.');
            }
            return false;
        }
        const generation = Number(rawGeneration);
        if (!Number.isSafeInteger(generation) || generation < 1) throw new Error('Fencing generation dari server tidak valid.');
        if (state.fenceGeneration !== null && generation < state.fenceGeneration) {
            throw new Error('Respons server membawa fencing generation yang lebih lama. Respons diabaikan dan runner dihentikan.');
        }
        const previousGeneration = state.fenceGeneration;
        state.fenceGeneration = generation;
        const lease = data.lease_expires_at ?? attempt.lease_expires_at ?? body?.lease_expires_at;
        if (typeof lease === 'string' && Number.isFinite(Date.parse(lease))) state.leaseExpiresAt = lease;
        const leaseToken = data.lease_token ?? attempt.lease_token ?? body?.lease_token;
        const deviceLeaseId = data.device_lease_id ?? attempt.device_lease_id ?? body?.device_lease_id;
        if (typeof leaseToken === 'string' && leaseToken) state.leaseToken = leaseToken;
        if (typeof deviceLeaseId === 'string' && deviceLeaseId) state.deviceLeaseId = deviceLeaseId;
        if (previousGeneration !== null && generation !== previousGeneration
            && deliveryMode === 'SEMI_ONLINE' && !leaseToken) {
            const recovered = await refreshSameDeviceSession();
            if (!recovered) throw new Error('Lease berubah tetapi token lease terbaru gagal dipulihkan; sinkronisasi dihentikan.');
        }
        if (state.attemptId && state.localDb) await persistAttemptContext();
        return true;
    }

    function stopHeartbeat() {
        if (state.heartbeatIntervalId !== null) window.clearInterval(state.heartbeatIntervalId);
        state.heartbeatIntervalId = null;
    }

    function startHeartbeat() {
        stopHeartbeat();
        if (!state.attemptId || !Number.isSafeInteger(state.fenceGeneration)) return;
        state.heartbeatIntervalId = window.setInterval(() => sendHeartbeat(), 60000);
    }

    async function sendHeartbeat() {
        if (!state.attemptId || state.heartbeatBusy || state.submitting || state.submitOutcomeUnknown || state.expired
            || (deliveryMode === 'SEMI_ONLINE' && state.connectivityProbeBusy)) return false;
        state.heartbeatBusy = true;
        let heartbeatSucceeded = false;
        try {
            await api(`/attempts/${encodeURIComponent(state.attemptId)}/heartbeat`, { method: 'POST', body: JSON.stringify({}) });
            heartbeatSucceeded = true;
            setSaveStatus('Koneksi server dan lease ujian aktif');
            return true;
        } catch (error) {
            const code = error.body?.code;
            if (error.status === 409 && code === 'ATTEMPT_NOT_ACTIVE') {
                try {
                    const status = await api(`/attempts/${encodeURIComponent(state.attemptId)}`, { method: 'GET' });
                    if (status.data?.status === 'SUBMITTED' || status.data?.status === 'EXPIRED') {
                        await persistSubmitState('CONFIRMED', status.data.status).catch(() => {});
                        showCompletion(status.data.status, status.data.result_url, status.data.grading_status, status.data.result_visibility);
                        return false;
                    }
                } catch (_) {
                    // A terminal status could not be proven; keep the runner fail-closed.
                }
            }
            if (error.status === 409 && ['ATTEMPT_FENCE_MISMATCH', 'ATTEMPT_SESSION_MISMATCH', 'ATTEMPT_LEASE_INVALID', 'ATTEMPT_NOT_ACTIVE', 'CONCURRENT_DEVICE_DENIED'].includes(code)) {
                state.fenceBlocked = true;
                stopHeartbeat();
                setRunnerLocked(true);
                setSaveStatus('Sesi atau fencing ujian tidak lagi valid. Draft lokal dipertahankan; pengiriman dihentikan.', true);
                showError('Sesi ujian tidak lagi memegang lease aktif. Jangan membuka ujian pada perangkat atau sesi lain. Hubungi Guru/Admin untuk pemulihan yang tercatat.');
            } else if (deliveryMode === 'SEMI_ONLINE' && (state.networkOffline || error.isNetworkError === true)) {
                setSemiOnlineOfflineStatus();
            } else {
                setSaveStatus(`Heartbeat belum tersambung: ${error.message}. Draft tetap disimpan di perangkat.`, true);
            }
            return false;
        } finally {
            state.heartbeatBusy = false;
            // On reconnect, never race answer writes against a lease-recovery
            // response that may advance fence_generation.
            if (heartbeatSucceeded && state.pending.size && !state.submitting && !state.submitOutcomeUnknown
                && (deliveryMode !== 'SEMI_ONLINE' || state.isReadyToSubmitPhase)) {
                flushPendingSaves().then(() => setSaveStatus('Koneksi pulih; jawaban tertunda tersimpan dan receipt server terverifikasi'))
                    .catch(error => {
                        if (deliveryMode === 'SEMI_ONLINE' && (state.networkOffline || error.isNetworkError === true)) setSemiOnlineOfflineStatus();
                        else setSaveStatus(`Sinkronisasi ulang gagal: ${error.message}`, true);
                    });
            }
        }
    }

    function setDownloadProgress(percent, message) {
        const overlay = el('download-progress-overlay');
        if (!overlay) return;
        const value = Math.max(0, Math.min(100, Number(percent) || 0));
        overlay.classList.remove('hidden');
        el('download-progress-message').textContent = message;
        el('download-progress-percent').textContent = value + '%';
        el('download-progress-fill').style.width = value + '%';
        el('download-progress-bar').setAttribute('aria-valuenow', String(value));
    }
    function finishDownloadProgress() {
        setDownloadProgress(100, 'Paket soal siap! Membuka lembar soal...');
        window.setTimeout(() => el('download-progress-overlay')?.classList.add('hidden'), 450);
    }
    function showError(message) {
        el('fatal-error').textContent = message;
        el('fatal-error').classList.remove('hidden');
    }
    function setSaveStatus(message, bad = false) {
        el('save-status').textContent = message;
        el('save-status').className = `text-sm font-semibold ${bad ? 'text-red-700' : 'text-slate-700'}`;
    }
    function updateAnswerSyncProgress(phase, synced = 0, total = state.questions.length) {
        const card = el('answer-sync-progress');
        if (!card || deliveryMode !== 'SEMI_ONLINE') return;
        state.syncProgressActive = phase !== 'idle';
        state.syncProgressTotal = Math.max(0, Number(total) || 0);
        state.syncProgressSynced = Math.max(0, Math.min(state.syncProgressTotal, Number(synced) || 0));
        card.classList.toggle('hidden', phase === 'idle');
        const count = state.syncProgressSynced;
        const size = state.syncProgressTotal;
        let percent = 0;
        let label = 'Memulihkan sesi & keamanan perangkat...';
        if (phase === 'sending') {
            percent = size ? Math.min(95, 25 + Math.round((count / size) * 70)) : 95;
            label = `Mengirim jawaban ke server: ${count} / ${size} soal tersinkron (${percent}%)`;
        } else if (phase === 'complete') {
            percent = 100;
            label = `Selesai! ${size} / ${size} jawaban tersinkron ke server (100%)`;
        } else if (phase === 'stalled') {
            percent = size ? Math.min(95, 25 + Math.round((count / size) * 70)) : 25;
            label = `Tertahan di ${count} / ${size} soal · Tekan Sinkronkan Ulang`;
        }
        el('answer-sync-progress-label').textContent = label;
        el('answer-sync-progress-count').textContent = `${percent}%`;
        el('answer-sync-progress-bar').style.width = `${percent}%`;
        el('answer-sync-progress-bar').setAttribute('aria-valuenow', String(percent));
    }
    function setSemiOnlineOfflineStatus() {
        if (deliveryMode !== 'SEMI_ONLINE') return;
        state.networkOffline = true;
        state.readyPhaseSynced = false;
        syncPullToRefreshGuard();
        if (state.attemptId) syncSemiOnlineConnectionGate();
        else {
            state.airplaneGateActive = false;
            el('airplane-gate').classList.add('hidden');
            setRunnerLocked(false);
        }
        setSaveStatus('Mode Pesawat / Offline aktif · Jawaban tersimpan di perangkat', false);
        el('save-status').className = 'inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-sm font-semibold text-amber-800';
    }

    async function probeInternetConnectivity(fetcher = window.fetch.bind(window), timeoutMs = 2500) {
        const controller = new AbortController();
        const timeoutId = window.setTimeout(() => controller.abort(), timeoutMs);
        try {
            await fetcher('/up', {
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'Accept': 'text/plain' },
                signal: controller.signal
            });
            return true;
        } catch (error) {
            // A rejected fetch (TypeError, AbortError, or another network failure)
            // means the origin cannot currently be reached, even if Windows reports
            // navigator.onLine=true because a virtual adapter remains connected.
            return false;
        } finally {
            window.clearTimeout(timeoutId);
        }
    }

    async function refreshConnectivityStatus() {
        if (deliveryMode !== 'SEMI_ONLINE') return !state.networkOffline;
        if (state.connectivityProbeBusy) return !state.networkOffline;
        state.connectivityProbeBusy = true;
        let heartbeatAfterReconnect = false;
        try {
            const reachable = await probeInternetConnectivity();
            state.networkOffline = !reachable;
            syncPullToRefreshGuard();
            updateStartConnectivity();
            if (!reachable) {
                setSemiOnlineOfflineStatus();
            } else {
                syncSemiOnlineConnectionGate();
                if (state.attemptId && !state.isReadyToSubmitPhase) {
                    setSaveStatus('Koneksi Internet Terdeteksi! Aktifkan kembali Mode Pesawat untuk melanjutkan.', true);
                } else if (state.attemptId && state.isReadyToSubmitPhase && !state.readyPhaseSynced && state.localDb && !state.attemptLocked) {
                    for (const timer of state.timers.values()) clearTimeout(timer);
                    state.timers.clear();
                    const banner = el('reconnect-sync-banner');
                    banner.classList.remove('hidden');
                    banner.textContent = 'Internet tersambung · Menyinkronkan jawaban akhir...';
                    el('semi-online-sync-status').textContent = 'Sedang menyinkronkan jawaban dan memverifikasi receipt...';
                    try {
                        updateAnswerSyncProgress('recovering', 0, state.questions.length);
                        const recovered = await refreshSameDeviceSession();
                        if (!recovered) throw new Error('Sesi belum pulih pada perangkat ini.');
                        updateAnswerSyncProgress('sending', state.questions.length - state.pending.size, state.questions.length);
                        await flushPendingSaves();
                        updateAnswerSyncProgress('complete', state.questions.length, state.questions.length);
                        state.waitingForReconnect = false;
                        state.readyPhaseSynced = true;
                        heartbeatAfterReconnect = true;
                        el('reconnect-gate').classList.add('hidden');
                        banner.textContent = window.innerWidth < 1024
                            ? 'Sinkronisasi selesai · Tekan Kirim Ujian Sekarang untuk mengumpulkan ujian.'
                            : 'Sinkronisasi selesai · Kirim Ujian sudah dapat digunakan.';
                        el('semi-online-sync-status').textContent = 'Jawaban tersinkron dan receipt server terverifikasi. Silakan tekan Kirim Ujian.';
                        setSaveStatus(window.innerWidth < 1024
                            ? 'Jawaban tersinkron dan receipt server terverifikasi. Silakan tekan Kirim Ujian Sekarang.'
                            : 'Jawaban tersinkron dan receipt server terverifikasi. Silakan tekan Kirim Ujian.', false);
                    } catch (error) {
                        state.readyPhaseSynced = false;
                        updateAnswerSyncProgress('stalled', state.questions.length - state.pending.size, state.questions.length);
                        if (error.isNetworkError === true || error instanceof TypeError) setSemiOnlineOfflineStatus();
                        banner.textContent = 'Sinkronisasi belum selesai · Jawaban lokal tetap dipertahankan. Periksa koneksi lalu coba lagi.';
                        el('semi-online-sync-status').textContent = 'Sinkronisasi belum selesai. Periksa koneksi lalu coba lagi.';
                    }
                }
            }
            if (state.attemptId) {
                syncSemiOnlineConnectionGate();
                updateSemiOnlinePhaseControls();
            }
            return reachable;
        } finally {
            state.connectivityProbeBusy = false;
            if (heartbeatAfterReconnect && state.attemptId && state.fenceGeneration && !state.attemptLocked) {
                void sendHeartbeat();
            }
        }
    }

    function startConnectivityMonitor() {
        if (deliveryMode !== 'SEMI_ONLINE' || state.connectivityIntervalId !== null) return;
        state.connectivityIntervalId = window.setInterval(() => {
            refreshConnectivityStatus();
        }, 5000);
    }
    function setRunnerLocked(locked) {
        const panel = el('runner-panel');
        if (!panel) return;
        const shouldLock = Boolean(locked) || state.fenceBlocked || state.attemptLocked
            || state.airplaneGateActive || (state.isReadyToSubmitPhase && state.networkOffline);
        panel.inert = Boolean(locked) || state.fenceBlocked || state.attemptLocked;
        const lockQuestionEditing = shouldLock || state.isReadyToSubmitPhase;
        const questionCard = panel.querySelector('.question-card');
        const questionInput = el('question-input');
        if (questionCard) {
            questionCard.inert = lockQuestionEditing;
            questionCard.style.pointerEvents = lockQuestionEditing ? 'none' : '';
        }
        if (questionInput) questionInput.style.pointerEvents = lockQuestionEditing ? 'none' : '';
        const actionBar = panel.querySelector('.exam-mobile-actionbar');
        if (actionBar) actionBar.inert = false;
        const questionNav = el('question-nav');
        if (questionNav) questionNav.inert = lockQuestionEditing;
        const questionNavPanel = el('question-nav-panel');
        if (questionNavPanel) questionNavPanel.inert = Boolean(locked) || state.fenceBlocked || state.attemptLocked;
        if (el('doubt-button')) el('doubt-button').disabled = lockQuestionEditing;
        if (el('previous-button')) el('previous-button').disabled = lockQuestionEditing || state.current === 0;
        if (el('next-button')) el('next-button').disabled = lockQuestionEditing;
        panel.setAttribute('aria-busy', shouldLock || lockQuestionEditing ? 'true' : 'false');
    }

    function updateSemiOnlinePhaseControls() {
        if (deliveryMode !== 'SEMI_ONLINE') return;
        const isLastQuestion = state.questions.length > 0 && state.current >= state.questions.length - 1;
        el('ready-submit-button').classList.toggle('hidden', state.isReadyToSubmitPhase || !isLastQuestion);
        el('submit-button').classList.toggle('hidden', !state.isReadyToSubmitPhase);
        el('submit-button').disabled = !state.isReadyToSubmitPhase || state.networkOffline || !state.readyPhaseSynced;
        el('mobile-final-actions').classList.toggle('hidden', !state.isReadyToSubmitPhase);
        if (window.innerWidth < 1024) {
            el('next-button').textContent = state.isReadyToSubmitPhase
                ? 'Kirim Ujian Sekarang'
                : (isLastQuestion ? 'Selesai Ujian & Siap Kirim' : 'Berikutnya');
            el('next-button').classList.toggle('final-submit-action', state.isReadyToSubmitPhase);
            el('next-button').disabled = state.isReadyToSubmitPhase
                ? (state.networkOffline || !state.readyPhaseSynced || state.submitting)
                : false;
        }
        el('mobile-sync-retry').disabled = !state.isReadyToSubmitPhase || state.networkOffline || state.connectivityProbeBusy;
        el('semi-online-ready-banner').classList.toggle('hidden', !state.isReadyToSubmitPhase);
        el('ready-phase-back-button').classList.toggle('hidden', !state.isReadyToSubmitPhase);
    }

    function syncSemiOnlineConnectionGate() {
        if (deliveryMode !== 'SEMI_ONLINE' || !state.attemptId) {
            state.airplaneGateActive = false;
            el('airplane-gate').classList.add('hidden');
            setRunnerLocked(false);
            updateSemiOnlinePhaseControls();
            return;
        }
        const onlineDuringWork = !state.networkOffline && !state.isReadyToSubmitPhase;
        const waitingForFinalSync = state.networkOffline && state.isReadyToSubmitPhase;
        state.airplaneGateActive = onlineDuringWork;
        const gate = el('airplane-gate');
        gate.classList.toggle('hidden', !onlineDuringWork && !waitingForFinalSync);
        if (onlineDuringWork) {
            el('airplane-gate-title').textContent = 'Koneksi Internet Terdeteksi!';
            el('airplane-gate-message').textContent = 'Ujian Semi-Online mewajibkan Mode Pesawat aktif selama pengerjaan soal. Aktifkan kembali Mode Pesawat untuk melanjutkan.';
            el('airplane-gate-status').textContent = 'Soal dan navigasi dikunci sampai perangkat kembali offline.';
            el('airplane-gate-back').classList.add('hidden');
        } else if (waitingForFinalSync) {
            el('airplane-gate-title').textContent = 'Tahap Pengumpulan Akhir';
            el('airplane-gate-message').textContent = 'Matikan Mode Pesawat Sekarang untuk Sinkronisasi & Kirim Ujian.';
            el('airplane-gate-status').textContent = 'Jawaban tetap tersimpan di perangkat sampai koneksi aktif.';
            el('airplane-gate-back').classList.remove('hidden');
        }
        setRunnerLocked(false);
        updateSemiOnlinePhaseControls();
    }

    function setReadyToSubmitPhase(ready) {
        if (deliveryMode !== 'SEMI_ONLINE' || !state.attemptId) return;
        state.isReadyToSubmitPhase = Boolean(ready);
        state.readyPhaseSynced = false;
        state.waitingForReconnect = state.isReadyToSubmitPhase;
        syncSemiOnlineConnectionGate();
        if (window.innerWidth < 1024) {
            const savedBanner = el('semi-online-saved-banner');
            if (savedBanner) {
                const title = savedBanner.querySelector('span:first-child');
                const instruction = savedBanner.querySelector('span:nth-child(2)');
                if (title) title.textContent = state.isReadyToSubmitPhase ? '✓ Tahap pengumpulan akhir dimulai.' : '✓ Soal sudah tersimpan di perangkat.';
                if (instruction) instruction.textContent = state.isReadyToSubmitPhase
                    ? 'Nyalakan internet untuk memulihkan sesi dan menyinkronkan jawaban, lalu tekan Kirim Ujian Sekarang.'
                    : 'Silakan nyalakan Mode Pesawat sekarang untuk fokus mengerjakan.';
            }
            if (state.isReadyToSubmitPhase) {
                const banner = el('reconnect-sync-banner');
                banner.classList.remove('hidden');
                banner.textContent = state.networkOffline
                    ? 'Tahap pengumpulan akhir: nyalakan internet untuk menyinkronkan jawaban, lalu tekan Kirim Ujian Sekarang.'
                    : 'Tahap pengumpulan akhir: memulihkan sesi dan menyinkronkan jawaban sebelum tombol kirim diaktifkan.';
            }
        }
        updateSemiOnlinePhaseControls();
        if (state.isReadyToSubmitPhase && !state.networkOffline) void refreshConnectivityStatus();
    }
    function requestId() {
        return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
    }
    function canonicalizeJson(value) {
        if (Array.isArray(value)) return value.map(canonicalizeJson);
        if (value && typeof value === 'object') {
            const normalized = {};
            Object.keys(value).sort().forEach(key => { normalized[key] = canonicalizeJson(value[key]); });
            return normalized;
        }
        return value;
    }
    async function sha256Hex(value) {
        if (!window.crypto?.subtle || typeof TextEncoder === 'undefined') {
            throw new Error('Browser tidak mendukung verifikasi SHA-256 receipt. Jawaban tetap disimpan lokal dan belum dikonfirmasi.');
        }
        const digest = await window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(value));
        return [...new Uint8Array(digest)].map(byte => byte.toString(16).padStart(2, '0')).join('');
    }
    async function sha256BlobHex(blob) {
        if (!window.crypto?.subtle || !(blob instanceof Blob)) throw new Error('Browser tidak mendukung verifikasi SHA-256 media soal.');
        const digest = await window.crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
        return [...new Uint8Array(digest)].map(byte => byte.toString(16).padStart(2, '0')).join('');
    }
    async function expectedAnswerPayloadHash(snapshotId, payload) {
        // Must match Agent 2's canonical SHA-256 contract exactly:
        // sorted object keys, list order preserved, UTF-8 JSON, no escaped slash/Unicode.
        const canonical = canonicalizeJson({
            snapshot_id: String(snapshotId),
            answer_state: 'ANSWERED',
            answer_payload: payload
        });
        const serialized = JSON.stringify(canonical).replace(/\u2028/g, '\\u2028').replace(/\u2029/g, '\\u2029');
        return sha256Hex(serialized);
    }
    async function verifyAnswerReceipt(result, question, pendingItem) {
        const receipt = result?.receipt;
        const revision = Number(result?.data?.revision_number);
        if (!receipt || typeof receipt !== 'object') throw new Error('Respons server tidak menyertakan receipt jawaban. Draft lokal dipertahankan.');
        if (String(receipt.client_request_id || '') !== String(pendingItem.clientRequestId)) {
            throw new Error('Receipt server tidak mengikat client_request_id yang sama. Draft lokal dipertahankan dan submit ditahan.');
        }
        if (String(receipt.attempt_id || '') !== String(state.attemptId)
            || String(receipt.snapshot_id || '') !== String(question.id)
            || !Number.isSafeInteger(revision) || revision < 1
            || Number(receipt.revision_number) !== revision) {
            throw new Error('Receipt server tidak cocok dengan Attempt, snapshot, atau revision jawaban lokal. Draft dipertahankan.');
        }
        if (typeof receipt.id !== 'string' || !receipt.id
            || typeof receipt.payload_hash !== 'string' || !/^[a-f0-9]{64}$/.test(receipt.payload_hash)
            || !Number.isFinite(Date.parse(receipt.committed_at || ''))) {
            throw new Error('Receipt server tidak lengkap atau tidak valid. Draft lokal dipertahankan.');
        }
        const expectedHash = await expectedAnswerPayloadHash(question.id, pendingItem.payload);
        if (receipt.payload_hash !== expectedHash) {
            throw new Error('Hash payload pada receipt berbeda dari jawaban lokal. Draft dipertahankan dan submit ditahan.');
        }
        return receipt;
    }
    function optionLabel(option) { return option.content ?? option.text ?? option.label ?? option.title ?? ''; }
    function stripOptionLetterPrefix(value) {
        return String(value ?? '').replace(/^\s*[A-Ea-e][\.\)]\s*/, '');
    }
    function stripOptionLetterPrefixFromBlocks(blocks) {
        let prefixHandled = false;
        return (blocks || []).map(block => ({
            ...block,
            runs: (block.runs || []).map(run => {
                if (prefixHandled || run?.type !== 'text') return run;
                prefixHandled = true;
                return { ...run, text: stripOptionLetterPrefix(run.text) };
            })
        }));
    }

    const LOCAL_DB_NAME = 'cbt-madrasah-student-v1';
    const LOCAL_STORES = ['attempt_context', 'answers', 'sync_queue', 'server_receipts', 'conflicts', 'local_meta'];

    function openSemiOnlineDatabase() {
        return new Promise((resolve, reject) => {
            if (!window.indexedDB) return reject(new Error('IndexedDB tidak tersedia; paket Semi-Online tidak dapat diamankan.'));
            const request = indexedDB.open('niskala_cbt_offline_db', 2);
            request.onupgradeneeded = () => {
                const db = request.result;
                if (!db.objectStoreNames.contains('bundles')) db.createObjectStore('bundles', { keyPath: 'key' });
                if (!db.objectStoreNames.contains('answers')) db.createObjectStore('answers', { keyPath: 'key' });
                if (!db.objectStoreNames.contains('media')) db.createObjectStore('media', { keyPath: 'key' });
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error || new Error('Database Semi-Online gagal dibuka.'));
        });
    }

    async function persistSemiOnlineBundle(examData) {
        if (deliveryMode !== 'SEMI_ONLINE') return;
        if (!state.offlineDb) state.offlineDb = await openSemiOnlineDatabase();
        const bundle = { examId: String(examId), attemptId: String(state.attemptId), exam: examData.exam || {}, attempt: examData.attempt || {}, questions: state.questions, capturedAt: new Date().toISOString() };
        const serialized = JSON.stringify(canonicalizeJson(bundle));
        const integrityHash = await sha256Hex(serialized);
        await new Promise((resolve, reject) => {
            const tx = state.offlineDb.transaction(['bundles'], 'readwrite');
            tx.objectStore('bundles').put({ key: String(state.attemptId), bundle, integrityHash, algorithm: 'SHA-256', updatedAt: Date.now() });
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error || new Error('Paket soal gagal disimpan.'));
        });
    }

    async function cacheSemiOnlineMedia(examData) {
        if (deliveryMode !== 'SEMI_ONLINE') return;
        if (!state.offlineDb) state.offlineDb = await openSemiOnlineDatabase();
        const mediaById = new Map();
        for (const question of examData.questions || []) {
            for (const media of question.snapshot_media || []) {
                if (media?.id && media?.mime_type) mediaById.set(String(media.id), media);
            }
        }
        const supported = new Set(['image/jpeg', 'image/png', 'image/webp', 'audio/mpeg', 'video/mp4', 'application/pdf']);
        for (const [mediaId, media] of mediaById) {
            const mime = String(media.mime_type).toLowerCase().split(';')[0].trim();
            if (!supported.has(mime)) continue;
            try {
                const response = await fetch('/api/v1/media/' + encodeURIComponent(mediaId), {
                    method: 'GET', credentials: 'same-origin', referrerPolicy: 'strict-origin-when-cross-origin', cache: 'no-store',
                    headers: { 'Accept': 'application/json, ' + mime, 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf, 'X-Device-Binding-ID': deviceBinding, 'X-CBT-Fence-Generation': String(state.fenceGeneration) }
                });
                if (!response.ok) { console.warn('Media soal ' + mediaId + ' gagal diunduh (' + response.status + ').'); continue; }
                const responseMime = String(response.headers.get('Content-Type') || '').toLowerCase().split(';')[0].trim();
                const blob = await response.blob();
                if (responseMime !== mime || blob.type.toLowerCase().split(';')[0].trim() !== mime || blob.size > 10 * 1024 * 1024) {
                    console.warn('Validasi media soal ' + mediaId + ' gagal; paket teks tetap dilanjutkan.');
                    continue;
                }
                const integrityHash = await sha256BlobHex(blob);
                await new Promise((resolve, reject) => {
                    const tx = state.offlineDb.transaction(['media'], 'readwrite');
                    tx.objectStore('media').put({ key: mediaId, blob, mime, integrityHash, algorithm: 'SHA-256', updatedAt: Date.now() });
                    tx.oncomplete = resolve;
                    tx.onerror = () => reject(tx.error || new Error('Media soal gagal disimpan ke perangkat.'));
                });
            } catch (mediaError) {
                console.warn('Media soal ' + mediaId + ' tidak dapat disimpan; soal teks tetap tersedia.', mediaError);
            }
        }
    }

    async function readCachedSemiOnlineMedia(mediaId) {
        if (deliveryMode !== 'SEMI_ONLINE') return null;
        if (!state.offlineDb) state.offlineDb = await openSemiOnlineDatabase();
        return new Promise((resolve, reject) => {
            const tx = state.offlineDb.transaction(['media'], 'readonly');
            const request = tx.objectStore('media').get(String(mediaId));
            request.onsuccess = async () => {
                try {
                    const row = request.result;
                    if (!row) { resolve(null); return; }
                    if (row.algorithm !== 'SHA-256' || !/^[a-f0-9]{64}$/.test(String(row.integrityHash || ''))
                        || await sha256BlobHex(row.blob) !== row.integrityHash) {
                        reject(new Error('Pemeriksaan integritas SHA-256 media offline gagal.'));
                        return;
                    }
                    resolve(row.blob);
                } catch (error) { reject(error); }
            };
            request.onerror = () => reject(request.error || new Error('Media offline gagal dibaca.'));
        });
    }

    async function questionMediaResponse(mediaId, mime, headers) {
        const cached = await readCachedSemiOnlineMedia(mediaId);
        if (cached) return new Response(cached, { status: 200, headers: { 'Content-Type': mime } });
        return fetch('/api/v1/media/' + encodeURIComponent(mediaId), { method: 'GET', credentials: 'same-origin', referrerPolicy: deliveryMode === 'SEMI_ONLINE' ? 'strict-origin-when-cross-origin' : undefined, headers: deliveryMode === 'SEMI_ONLINE' ? { ...headers, 'Accept': 'application/json, */*', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf } : headers, cache: 'no-store' });
    }

    async function readSemiOnlineBundle(attemptId) {
        if (!state.offlineDb) state.offlineDb = await openSemiOnlineDatabase();
        return new Promise((resolve, reject) => {
            const tx = state.offlineDb.transaction(['bundles'], 'readonly');
            const request = tx.objectStore('bundles').get(String(attemptId));
            request.onsuccess = () => resolve(request.result || null);
            request.onerror = () => reject(request.error || new Error('Paket soal offline gagal dibaca.'));
        });
    }

    async function restoreOfflineBundle(context) {
        state.attemptId = String(context.attemptId);
        state.fenceGeneration = Number(context.fenceGeneration);
        state.leaseExpiresAt = context.leaseExpiresAt || null;
        state.deviceLeaseId = context.deviceLeaseId || null;
        state.leaseToken = context.leaseToken || null;
        syncPullToRefreshGuard();
        const stored = await readSemiOnlineBundle(state.attemptId);
        if (!stored || !stored.bundle) throw new Error('Snapshot paket soal untuk Attempt aktif tidak ditemukan di IndexedDB.');
        const bundle = stored.bundle;
        const expectedHash = await sha256Hex(JSON.stringify(canonicalizeJson(bundle)));
        if (stored.algorithm !== 'SHA-256' || !stored.integrityHash || expectedHash !== stored.integrityHash) {
            throw new Error('Pemeriksaan integritas SHA-256 paket soal offline gagal. Data dipertahankan; hubungi Guru/Admin.');
        }
        if (String(bundle.examId) !== String(app.dataset.examId)
            || String(bundle.attemptId) !== state.attemptId
            || !Array.isArray(bundle.questions) || !bundle.questions.length
            || String(context.deviceBinding) !== String(deviceBinding)) {
            throw new Error('Identitas paket soal tidak cocok dengan akun, ujian, Attempt, atau perangkat ini.');
        }
        state.questions = bundle.questions;
        state.serverEpoch = Date.parse(bundle.exam?.server_now || '');
        state.monotonicAtSync = performance.now();
        const answerRows = await new Promise((resolve, reject) => {
            const tx = state.offlineDb.transaction(['answers'], 'readonly');
            const request = tx.objectStore('answers').getAll();
            request.onsuccess = () => resolve(request.result || []);
            request.onerror = () => reject(request.error || new Error('Jawaban offline gagal dibaca.'));
        });
        for (const row of answerRows.filter(item => String(item.attemptId) === state.attemptId)) {
            const answerData = { attemptId: row.attemptId, snapshotId: row.snapshotId, payload: row.payload, updatedAt: row.updatedAt };
            const hash = await sha256Hex(JSON.stringify(canonicalizeJson(answerData)));
            if (row.algorithm !== 'SHA-256' || hash !== row.integrityHash) {
                throw new Error('Pemeriksaan integritas SHA-256 jawaban offline gagal. Data dipertahankan.');
            }
            state.answers.set(String(row.snapshotId), { payload: row.payload, state: 'ANSWERED' });
        }
        const pending = await readPersistedPending();
        const conflicts = await readPersistedConflicts();
        pending.forEach(row => {
            state.pending.set(String(row.snapshotId), { payload: row.payload, clientRequestId: row.clientRequestId, baseRevision: row.baseRevision ?? null });
            state.answers.set(String(row.snapshotId), { payload: row.payload, state: 'ANSWERED' });
        });
        conflicts.forEach(row => {
            state.answers.set(String(row.snapshotId), { payload: row.localPayload, state: 'ANSWERED' });
            state.conflicts.set(String(row.snapshotId), { local: row.localPayload, server: row.serverAnswer, revision: row.serverRevision });
        });
        el('instruction-panel').classList.add('hidden');
        el('runner-panel').classList.remove('hidden');
        finishDownloadProgress();
        updateAirplaneGate();
        startConnectivityMonitor();
        renderNavigation();
        renderQuestion();
        if (state.timerIntervalId !== null) window.clearInterval(state.timerIntervalId);
        if (bundle.attempt?.expires_at) {
            state.timerIntervalId = window.setInterval(() => updateTimer(bundle.attempt.expires_at), 1000);
            updateTimer(bundle.attempt.expires_at);
        } else {
            el('exam-timer').textContent = 'OFFLINE';
        }
        setSaveStatus(pending.length ? pending.length + ' jawaban tersimpan lokal; menunggu internet' : 'Paket soal dan jawaban dipulihkan dari IndexedDB', true);
        if (state.networkOffline) setSemiOnlineOfflineStatus();
        showError('Mode offline aktif. Paket soal dan progres jawaban dipulihkan dari perangkat. Jangan hapus data browser; sambungkan internet sebelum mengumpulkan ujian.');
    }

    async function persistSemiOnlineAnswer(snapshotId, payload) {
        if (deliveryMode !== 'SEMI_ONLINE') return;
        if (!state.offlineDb) state.offlineDb = await openSemiOnlineDatabase();
        const row = { attemptId: String(state.attemptId), snapshotId: String(snapshotId), payload, updatedAt: Date.now() };
        const integrityHash = await sha256Hex(JSON.stringify(canonicalizeJson(row)));
        await new Promise((resolve, reject) => {
            const tx = state.offlineDb.transaction(['answers'], 'readwrite');
            tx.objectStore('answers').put({ key: localKey(state.attemptId, snapshotId), ...row, integrityHash, algorithm: 'SHA-256' });
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error || new Error('Jawaban offline gagal disimpan.'));
        });
    }

    function updateAirplaneGate() {
        if (deliveryMode !== 'SEMI_ONLINE' || !state.attemptId) return;
        syncSemiOnlineConnectionGate();
        if (state.networkOffline) {
            el('airplane-gate-status').textContent = state.isReadyToSubmitPhase
                ? 'Menunggu koneksi untuk sinkronisasi akhir...'
                : 'Perangkat offline terdeteksi. Silakan lanjutkan ujian.';
        }
    }

    async function lockForViolation(reason) {
        if (!state.attemptId) return;
        if (state.attemptLocked && !state.pendingViolationReason) return;
        reason = String(reason || 'Pelanggaran integritas sesi ujian terdeteksi.').slice(0, 300);
        state.attemptLocked = true;
        state.pendingViolationReason = reason;
        if (state.localDb) {
            await localTransaction(['local_meta'], 'readwrite', tx => tx.objectStore('local_meta').put({
                key: 'violation:' + String(state.attemptId), attemptId: String(state.attemptId),
                reason, status: 'PENDING_REPORT', updatedAt: Date.now()
            })).catch(() => {});
        }
        if (state.cameraStream) state.cameraStream.getTracks().forEach(track => track.stop());
        el('camera-active-indicator').classList.add('hidden');
        stopHeartbeat();
        setRunnerLocked(true);
        el('runner-panel').classList.add('hidden');
        el('instruction-panel').classList.remove('hidden');
        const panel = el('server-locked-panel');
        panel?.classList.remove('hidden');
        if (el('server-locked-reason')) el('server-locked-reason').textContent = reason;
        try {
            const response = await fetch('/api/v1/student/attempts/' + encodeURIComponent(state.attemptId) + '/violation-lock', {
                method: 'POST', credentials: 'same-origin', referrerPolicy: deliveryMode === 'SEMI_ONLINE' ? 'strict-origin-when-cross-origin' : undefined,
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ reason })
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || result.success !== true) throw new Error(result.message || 'Status kunci belum dapat dikonfirmasi server.');
            state.pendingViolationReason = null;
            if (state.localDb) {
                await localTransaction(['local_meta'], 'readwrite', tx => tx.objectStore('local_meta').delete('violation:' + String(state.attemptId))).catch(() => {});
            }
            if (el('lock-status-feedback')) el('lock-status-feedback').textContent = 'Status LOCKED telah dicatat server. Hubungi Proktor/Pengawas Ruang.';
        } catch (error) {
            if (el('lock-status-feedback')) el('lock-status-feedback').textContent = 'Kunci lokal aktif; pelaporan server gagal: ' + error.message;
        }
    }

    async function checkServerLockStatus() {
        const feedback = el('lock-status-feedback');
        if (!state.attemptId) { feedback.textContent = 'ID Attempt belum tersedia.'; return; }
        feedback.textContent = 'Memeriksa status kunci dan sesi pada server…';
        try {
            const response = await fetch('/api/v1/student/attempts/' + encodeURIComponent(state.attemptId) + '/resume', {
                method: 'POST', credentials: 'same-origin', referrerPolicy: deliveryMode === 'SEMI_ONLINE' ? 'strict-origin-when-cross-origin' : undefined,
                headers: {
                    'Accept': 'application/json', 'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf,
                    'X-Device-Binding-ID': deviceBinding
                },
                body: JSON.stringify({})
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || result.success !== true) throw new Error(result.message || 'Pemeriksaan status gagal.');
            if (result.data?.status === 'LOCKED') {
                if (result.data.locked_reason && el('server-locked-reason')) el('server-locked-reason').textContent = result.data.locked_reason;
                feedback.textContent = 'Masih terkunci. Hubungi Proktor/Pengawas Ruang.';
                return;
            }
            if (result.data?.status === 'IN_PROGRESS' && Number.isSafeInteger(Number(result.data.fence_generation))) {
                state.fenceGeneration = Number(result.data.fence_generation);
                state.leaseExpiresAt = result.data.lease_expires_at || null;
                state.attemptLocked = false;
                setRunnerLocked(false);
                feedback.textContent = 'Proktor telah membuka kunci. Sesi dan lease perangkat dipulihkan…';
                await loadExecution();
                return;
            }
            feedback.textContent = 'Status server tidak dapat dilanjutkan. Hubungi Proktor/Pengawas Ruang.';
        } catch (error) { feedback.textContent = 'Pemeriksaan/pemulihan gagal: ' + error.message; }
    }

    async function startOnlineCameraGuard() {
        if (deliveryMode !== 'ONLINE' || !requireCamera) return true;
        try {
            if (!navigator.mediaDevices?.getUserMedia) throw new Error('Browser tidak mendukung akses kamera.');
            state.cameraStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false });
            const track = state.cameraStream.getVideoTracks()[0];
            if (!track || track.readyState !== 'live' || !track.enabled) throw new Error('Kamera depan tidak aktif.');
            el('camera-active-indicator').classList.remove('hidden');
            track.addEventListener('ended', () => lockForViolation('Kamera dinonaktifkan atau izin kamera dicabut selama ujian.'));
            track.addEventListener('mute', () => lockForViolation('Aliran kamera terputus selama ujian.'));
            return true;
        } catch (error) {
            if (state.attemptId) await lockForViolation('Akses kamera wajib ditolak atau tidak aktif: ' + error.message);
            else showError('Ujian ONLINE memerlukan kamera depan aktif. Izinkan akses kamera sebelum memulai. ' + error.message);
            return false;
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            state.hiddenSince = Date.now();
            state.visibilityTimer = window.setTimeout(() => {
                if (document.hidden && state.hiddenSince && Date.now() - state.hiddenSince > 2000) lockForViolation('Siswa meninggalkan tab/aplikasi ujian lebih dari 2 detik.');
            }, 2100);
        } else {
            if (state.visibilityTimer !== null) window.clearTimeout(state.visibilityTimer);
            state.visibilityTimer = null;
            if (state.hiddenSince && Date.now() - state.hiddenSince > 2000) lockForViolation('Siswa meninggalkan tab/aplikasi ujian lebih dari 2 detik.');
            state.hiddenSince = null;
        }
    });

    function openLocalDatabase() {
        return new Promise((resolve, reject) => {
            if (!window.indexedDB) return reject(new Error('Browser tidak mendukung IndexedDB. Gunakan browser terbaru; ujian belum dimulai.'));
            const request = indexedDB.open(LOCAL_DB_NAME, 2);
            request.onupgradeneeded = event => {
                const db = request.result;
                const tx = request.transaction;
                LOCAL_STORES.forEach(name => {
                    if (!db.objectStoreNames.contains(name)) db.createObjectStore(name, { keyPath: 'key' });
                });
                if (!db.objectStoreNames.contains('pending-answers')) {
                    // Fresh install; no legacy queue to migrate.
                } else {
                    const legacy = tx.objectStore('pending-answers');
                    const cursorRequest = legacy.openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return;
                        const row = cursor.value;
                        tx.objectStore('answers').put({
                            key: row.key, attemptId: row.attemptId, snapshotId: row.snapshotId,
                            payload: row.payload, localStatus: 'PENDING', updatedAt: row.updatedAt || Date.now()
                        });
                        tx.objectStore('sync_queue').put({
                            key: row.key, attemptId: row.attemptId, snapshotId: row.snapshotId,
                            payload: row.payload, clientRequestId: row.clientRequestId,
                            baseRevision: null, updatedAt: row.updatedAt || Date.now(), status: 'PENDING'
                        });
                        cursor.continue();
                    };
                }
                tx.objectStore('local_meta').put({ key: 'schema_version', value: 2, updatedAt: Date.now() });
            };
            request.onsuccess = () => {
                request.result.onversionchange = () => request.result.close();
                resolve(request.result);
            };
            request.onerror = () => reject(request.error || new Error('Penyimpanan lokal tidak dapat dibuka.'));
            request.onblocked = () => reject(new Error('Penyimpanan lokal sedang dipakai tab lain. Tutup tab CBT lain lalu muat ulang.'));
        });
    }

    function localTransaction(storeNames, mode, operation) {
        return new Promise((resolve, reject) => {
            if (!state.localDb) return reject(new Error('Penyimpanan lokal belum siap.'));
            const tx = state.localDb.transaction(storeNames, mode);
            let result;
            try { result = operation(tx); } catch (error) { reject(error); return; }
            tx.oncomplete = () => resolve(result);
            tx.onerror = () => reject(tx.error || new Error('Transaksi penyimpanan lokal gagal.'));
            tx.onabort = () => reject(tx.error || new Error('Penyimpanan lokal dibatalkan.'));
        });
    }

    function localKey(attemptId, snapshotId) { return String(attemptId) + ':' + String(snapshotId); }
    async function persistAttemptContext() {
        const key = String(state.attemptId);
        await localTransaction(['attempt_context'], 'readwrite', tx => tx.objectStore('attempt_context').put({
            key, attemptId: key, examId: String(app.dataset.examId), studentId: String(app.dataset.studentId), deviceBinding,
            fenceGeneration: state.fenceGeneration, leaseExpiresAt: state.leaseExpiresAt,
            deviceLeaseId: state.deviceLeaseId, leaseToken: state.leaseToken, csrfToken: csrf,
            updatedAt: Date.now()
        }));
        try {
            window.localStorage.setItem('niskala_cbt_attempt_fence_v1:' + key, JSON.stringify({
                attemptId: key, deviceBinding, fenceGeneration: state.fenceGeneration,
                fencingToken: String(state.fenceGeneration), deviceLeaseId: state.deviceLeaseId,
                leaseToken: state.leaseToken, leaseExpiresAt: state.leaseExpiresAt, csrfToken: csrf,
                updatedAt: Date.now()
            }));
        } catch (_) {
            throw new Error('Token fencing terbaru gagal disimpan ke penyimpanan lokal.');
        }
    }
    async function readAttemptContext(attemptId) {
        return new Promise((resolve, reject) => {
            const tx = state.localDb.transaction(['attempt_context'], 'readonly');
            const request = tx.objectStore('attempt_context').get(String(attemptId));
            request.onsuccess = () => resolve(request.result || null);
            request.onerror = () => reject(request.error || new Error('Konteks Attempt lokal gagal dibaca.'));
        });
    }
    async function findAttemptContextForExam() {
        return new Promise((resolve, reject) => {
            const tx = state.localDb.transaction(['attempt_context'], 'readonly');
            const request = tx.objectStore('attempt_context').getAll();
            request.onsuccess = () => {
                const rows = (request.result || []).filter(row =>
                    row.examId === String(app.dataset.examId) && row.studentId === String(app.dataset.studentId)
                );
                rows.sort((a, b) => Number(b.updatedAt || 0) - Number(a.updatedAt || 0));
                resolve(rows[0] || null);
            };
            request.onerror = () => reject(request.error || new Error('Riwayat konteks Attempt lokal gagal dibaca.'));
        });
    }
    async function persistSubmitState(status, terminalStatus = null) {
        const key = 'submit:' + String(state.attemptId);
        await localTransaction(['local_meta'], 'readwrite', tx => tx.objectStore('local_meta').put({
            key, attemptId: String(state.attemptId), examId: String(app.dataset.examId),
            studentId: String(app.dataset.studentId), deviceBinding, status, terminalStatus, updatedAt: Date.now()
        }));
    }
    async function findUncertainSubmitForExam() {
        const rows = await new Promise((resolve, reject) => {
            const tx = state.localDb.transaction(['attempt_context', 'local_meta'], 'readonly');
            const contextsRequest = tx.objectStore('attempt_context').getAll();
            const statesRequest = tx.objectStore('local_meta').getAll();
            tx.oncomplete = () => resolve({
                contexts: contextsRequest.result || [],
                states: statesRequest.result || []
            });
            tx.onerror = () => reject(tx.error || new Error('Status submit lokal gagal dibaca.'));
        });
        const statesByAttempt = new Map(rows.states.filter(row => row.attemptId).map(row => [String(row.attemptId), row]));
        return rows.contexts
            .filter(row => row.examId === String(app.dataset.examId) && row.studentId === String(app.dataset.studentId))
            .map(row => ({ context: row, submit: statesByAttempt.get(String(row.attemptId)) }))
            .filter(row => row.submit && ['SUBMITTING', 'UNKNOWN'].includes(row.submit.status))
            .sort((a, b) => Number(b.submit.updatedAt || 0) - Number(a.submit.updatedAt || 0))[0] || null;
    }
    async function persistPending(snapshotId, item) {
        await persistSemiOnlineAnswer(snapshotId, item.payload);
        const key = localKey(state.attemptId, snapshotId);
        await localTransaction(['answers', 'sync_queue'], 'readwrite', tx => {
            tx.objectStore('answers').put({
                key, attemptId: String(state.attemptId), snapshotId: String(snapshotId),
                payload: item.payload, localStatus: 'PENDING', updatedAt: Date.now()
            });
            tx.objectStore('sync_queue').put({
                key, attemptId: String(state.attemptId), snapshotId: String(snapshotId),
                payload: item.payload, clientRequestId: item.clientRequestId,
                baseRevision: item.baseRevision ?? null, updatedAt: Date.now(), status: 'PENDING'
            });
        });
    }
    async function acknowledgePersistedPending(snapshotId, item, serverRevision) {
        const key = localKey(state.attemptId, snapshotId);
        await localTransaction(['answers', 'sync_queue'], 'readwrite', tx => {
            tx.objectStore('answers').put({
                key, attemptId: String(state.attemptId), snapshotId: String(snapshotId),
                payload: item.payload, serverRevision: Number(serverRevision),
                localStatus: 'SERVER_ACKNOWLEDGED_NO_VERIFIED_RECEIPT', updatedAt: Date.now()
            });
            tx.objectStore('sync_queue').delete(key);
        });
    }
    async function persistConflict(snapshotId, item, serverAnswer, serverRevision) {
        const key = localKey(state.attemptId, snapshotId);
        await localTransaction(['conflicts'], 'readwrite', tx => tx.objectStore('conflicts').put({
            key, attemptId: String(state.attemptId), snapshotId: String(snapshotId),
            localPayload: item.payload, clientRequestId: item.clientRequestId,
            baseRevision: item.baseRevision ?? null, serverAnswer,
            serverRevision: Number(serverRevision), updatedAt: Date.now(), status: 'OPEN'
        }));
    }
    async function readPersistedPending() {
        const rows = await new Promise((resolve, reject) => {
            const tx = state.localDb.transaction(['sync_queue'], 'readonly');
            const request = tx.objectStore('sync_queue').getAll();
            request.onsuccess = () => resolve(request.result || []);
            request.onerror = () => reject(request.error || new Error('Draft lokal gagal dibaca.'));
        });
        return rows.filter(row => row.attemptId === String(state.attemptId));
    }
    async function readPersistedConflicts() {
        const rows = await new Promise((resolve, reject) => {
            const tx = state.localDb.transaction(['conflicts'], 'readonly');
            const request = tx.objectStore('conflicts').getAll();
            request.onsuccess = () => resolve(request.result || []);
            request.onerror = () => reject(request.error || new Error('Arsip konflik lokal gagal dibaca.'));
        });
        return rows.filter(row => row.attemptId === String(state.attemptId));
    }

    async function startOrResume() {
        if (state.attemptLocked) return;
        if (deliveryMode === 'SEMI_ONLINE') await refreshConnectivityStatus();
        if (state.networkOffline && deliveryMode === 'SEMI_ONLINE') {
            el('start-button').disabled = true;
            el('start-status').textContent = 'Memulihkan paket ujian dari penyimpanan perangkat…';
            try {
                state.localDb = await openLocalDatabase();
                state.offlineDb = await openSemiOnlineDatabase();
                const context = await findAttemptContextForExam();
                if (!context || String(context.deviceBinding) !== String(deviceBinding)
                    || !Number.isSafeInteger(Number(context.fenceGeneration)) || Number(context.fenceGeneration) < 1) {
                    throw new Error('Konteks Attempt aktif tidak ditemukan atau tidak cocok dengan perangkat ini. Data lokal dipertahankan.');
                }
                await restoreOfflineBundle(context);
                finishDownloadProgress();
                updateStartConnectivity();
                return;
            } catch (offlineError) {
                el('start-button').disabled = false;
                const message = 'Pemulihan offline belum berhasil: ' + offlineError.message + ' Jangan hapus data browser. Sambungkan internet atau hubungi Guru/Admin.';
                el('start-status').textContent = message;
                showError(message);
                updateStartConnectivity();
                return;
            }
        }
        if (deliveryMode === 'SEMI_ONLINE' ? state.networkOffline : !navigator.onLine) {
            const message = 'Gagal terhubung ke server (perangkat dalam Mode Pesawat / tidak ada internet). Matikan Mode Pesawat sebentar untuk mengunduh soal, lalu nyalakan kembali setelah soal muncul.';
            el('start-status').textContent = message;
            showError(message);
            updateStartConnectivity();
            return;
        }
        if (deliveryMode === 'ONLINE' && requireCamera && !await startOnlineCameraGuard()) return;
        setDownloadProgress(25, 'Menghubungkan ke ruang ujian...');
        el('start-button').disabled = true;
        el('start-status').textContent = 'Memeriksa penyimpanan perangkat…';
        try {
            state.localDb = await openLocalDatabase();
            const uncertainSubmit = await findUncertainSubmitForExam();
            if (uncertainSubmit) {
                state.attemptId = String(uncertainSubmit.context.attemptId);
                const savedContext = await readAttemptContext(state.attemptId);
                if (!savedContext || !Number.isSafeInteger(Number(savedContext.fenceGeneration)) || Number(savedContext.fenceGeneration) < 1) {
                    throw new Error('Konteks fencing untuk Attempt sebelumnya tidak ditemukan. Data lokal dipertahankan; jangan membuat Attempt baru. Hubungi Guru/Admin.');
                }
                state.fenceGeneration = Number(savedContext.fenceGeneration);
                state.leaseExpiresAt = savedContext.leaseExpiresAt || null;
                state.submitOutcomeUnknown = true;
                setRunnerLocked(true);
                await persistSubmitState('UNKNOWN').catch(() => {});
                el('submit-button').disabled = true;
                el('check-submit-status').classList.remove('hidden');
                showError('Ditemukan pengiriman sebelumnya yang belum memiliki hasil definitif. Sistem tidak akan membuat Attempt baru atau mengirim ulang; periksa status Attempt di server.');
                await recoverSubmitStatus();
                return;
            }

            // A normal page reload must resume the same server Attempt using the
            // fence generation persisted in IndexedDB. Do not POST start again.
            const savedContext = await findAttemptContextForExam();
            if (savedContext) {
                if (savedContext.deviceBinding !== deviceBinding) {
                    throw new Error('Konteks ujian lokal terikat pada identitas browser berbeda. Data dipertahankan; jangan membuat Attempt baru. Hubungi Guru/Admin.');
                }
                if (!Number.isSafeInteger(Number(savedContext.fenceGeneration)) || Number(savedContext.fenceGeneration) < 1) {
                    throw new Error('Konteks Attempt tidak memiliki fencing generation yang valid. Data dipertahankan; jangan membuat Attempt baru. Hubungi Guru/Admin.');
                }
                state.attemptId = String(savedContext.attemptId);
                state.fenceGeneration = Number(savedContext.fenceGeneration);
                state.leaseExpiresAt = savedContext.leaseExpiresAt || null;
                try {
                    // Heartbeat is the only authorized same-session lease recovery
                    // path; a successful response may advance the generation.
                    await api(`/attempts/${encodeURIComponent(state.attemptId)}/heartbeat`, { method: 'POST', body: JSON.stringify({}) });
                    const status = await api(`/attempts/${encodeURIComponent(state.attemptId)}`, { method: 'GET' });
                    if (status.data?.status === 'IN_PROGRESS') {
                        const execution = await api('/execution', { method: 'GET' });
                        await loadExecution(execution, state.attemptId);
                        return;
                    }
                    if (status.data?.status !== 'SUBMITTED' && status.data?.status !== 'EXPIRED') {
                        throw new Error('Status Attempt tersimpan tidak dikenal. Tidak ada Attempt baru yang dibuat.');
                    }
                    state.attemptId = null;
                    state.fenceGeneration = null;
                    state.leaseExpiresAt = null;
                } catch (resumeError) {
                    if (resumeError.body?.code === 'ATTEMPT_NOT_ACTIVE') {
                        const status = await api(`/attempts/${encodeURIComponent(state.attemptId)}`, { method: 'GET' });
                        if (status.data?.status === 'SUBMITTED' || status.data?.status === 'EXPIRED') {
                            state.attemptId = null;
                            state.fenceGeneration = null;
                            state.leaseExpiresAt = null;
                        } else {
                            throw new Error('Server belum menyatakan Attempt lama terminal. Data tetap dipertahankan dan Attempt baru tidak dibuat.');
                        }
                    } else {
                        throw resumeError;
                    }
                }
            }

            el('start-status').textContent = 'Menghubungkan ke server…';
            const payload = {};
            if (requireToken) {
                payload.token = (el('exam-token')?.value || '').trim().toUpperCase();
                if (!payload.token) throw new Error('Token ujian wajib diisi sebelum memulai.');
            }
            const started = await api('/attempts', { method: 'POST', body: JSON.stringify(payload) });
            state.attemptId = String(started.data.id);
        syncPullToRefreshGuard();
            await applyFenceFromResponse(started, true);
            await loadExecution();
        } catch (error) {
            el('download-progress-overlay')?.classList.add('hidden');
            el('start-button').disabled = false;
            const rawMessage = String(error.message || 'Terjadi kesalahan saat menyiapkan ujian.');
            const message = deliveryMode === 'SEMI_ONLINE'
                ? (error.isNetworkError === true
                    ? 'Gagal terhubung ke server (perangkat dalam Mode Pesawat / tidak ada internet). Matikan Mode Pesawat sebentar untuk mengunduh soal, lalu nyalakan kembali setelah soal muncul.'
                    : rawMessage)
                : ((!navigator.onLine || /NetworkError|Failed to fetch|Unauthenticated\\./i.test(rawMessage))
                    ? 'Gagal terhubung ke server (perangkat dalam Mode Pesawat / tidak ada internet). Matikan Mode Pesawat sebentar untuk mengunduh soal, lalu nyalakan kembali setelah soal muncul.'
                    : rawMessage);
            el('start-status').textContent = message;
            showError(message);
            if (error.status === 409) {
                showError('Attempt sedang aktif pada browser/perangkat lain. Jangan membuka ujian pada perangkat berbeda. Hubungi Guru atau Admin jika perangkat sebelumnya rusak.');
            }
        }
    }

    function updateStartConnectivity() {
        const warning = el('offline-start-warning');
        if (!warning) return;
        const offline = deliveryMode === 'SEMI_ONLINE' ? state.networkOffline : navigator.onLine !== true;
        warning.classList.toggle('hidden', !offline);
        if (offline) warning.textContent = 'Perangkat dalam keadaan Offline / Mode Pesawat. Matikan Mode Pesawat terlebih dahulu agar sistem dapat memuat soal ujian.';
    }

    window.addEventListener('online', () => {
        updateStartConnectivity();
        if (deliveryMode === 'SEMI_ONLINE') void refreshConnectivityStatus();
    });
    window.addEventListener('offline', () => {
        updateStartConnectivity();
        if (deliveryMode === 'SEMI_ONLINE') setSemiOnlineOfflineStatus();
    });
    updateStartConnectivity();

    async function loadExecution(executionResponse = null, expectedAttemptId = null) {
        setDownloadProgress(60, 'Sedang mengunduh paket soal & gambar ke perangkat...');
        const execution = executionResponse || await api('/execution', { method: 'GET' });
        await applyFenceFromResponse(execution, true);
        const data = execution.data;
        if (expectedAttemptId && String(data?.attempt?.id) !== String(expectedAttemptId)) {
            throw new Error('Server mengembalikan Attempt berbeda dari pengiriman yang sedang dipulihkan. Runner dihentikan untuk mencegah jawaban masuk ke Attempt lain.');
        }
        state.attemptId = data.attempt.id;
        syncPullToRefreshGuard();
        state.questions = data.questions || [];
        state.serverEpoch = Date.parse(data.exam.server_now);
        state.monotonicAtSync = performance.now();
        const answersResponse = await api(`/attempts/${encodeURIComponent(state.attemptId)}/answers`, { method: 'GET' });
        (answersResponse.data || []).forEach(answer => {
            state.answers.set(answer.exam_question_snapshot_id, { payload: answer.answer_payload, state: answer.answer_state });
            state.revisions.set(answer.exam_question_snapshot_id, Number(answer.revision_number || 0));
        });
        if (deliveryMode === 'SEMI_ONLINE') {
            await Promise.all((answersResponse.data || []).map(answer => persistSemiOnlineAnswer(answer.exam_question_snapshot_id, answer.answer_payload)));
        }
        await cacheSemiOnlineMedia(data);
        setDownloadProgress(90, 'Menyimpan paket soal agar aman untuk Mode Pesawat...');
        await persistSemiOnlineBundle(data);
        await persistAttemptContext();
        const localPending = await readPersistedPending();
        const localConflicts = await readPersistedConflicts();
        const assignedSnapshotIds = new Set(state.questions.map(question => String(question.id)));
        const orphanedLocalState = [...localPending, ...localConflicts]
            .filter(row => !assignedSnapshotIds.has(String(row.snapshotId)));
        if (orphanedLocalState.length) {
            throw new Error('Draft lokal tidak cocok dengan daftar snapshot Attempt ini. Data dipertahankan dan runner dihentikan untuk mencegah jawaban salah kirim.');
        }
        localPending.forEach(row => {
            const item = { payload: row.payload, clientRequestId: row.clientRequestId, baseRevision: row.baseRevision ?? null };
            state.pending.set(row.snapshotId, item);
            state.answers.set(row.snapshotId, { payload: row.payload, state: 'ANSWERED' });
        });
        localConflicts.forEach(row => {
            // Restore the student's local draft into the editor while retaining
            // the server version separately in state.conflicts. The conflict
            // marker and submit barrier remain active until the conflict is
            // resolved through an authorized workflow.
            state.answers.set(row.snapshotId, { payload: row.localPayload, state: 'ANSWERED' });
            state.conflicts.set(row.snapshotId, {
                local: row.localPayload, server: row.serverAnswer, revision: row.serverRevision
            });
        });
        if (localConflicts.length) {
            showError(`${localConflicts.length} soal memiliki konflik jawaban. Draft lokal dan versi server tersimpan terpisah; pengiriman ditahan sampai konflik ditangani oleh Guru/Admin.`);
        }
        setDownloadProgress(100, 'Paket soal siap! Membuka lembar soal...');
        el('instruction-panel').classList.add('hidden');
        el('runner-panel').classList.remove('hidden');
        finishDownloadProgress();
        if (deliveryMode === 'SEMI_ONLINE') {
            await refreshConnectivityStatus();
            updateAirplaneGate();
            startConnectivityMonitor();
        }
        renderNavigation(); renderQuestion();
        if (state.timerIntervalId !== null) window.clearInterval(state.timerIntervalId);
        state.timerIntervalId = window.setInterval(() => updateTimer(data.attempt.expires_at), 1000);
        startHeartbeat();
        // Install the interval before the first tick: an already-expired Attempt
        // may auto-submit immediately, and its terminal path must be able to clear it.
        updateTimer(data.attempt.expires_at);
        setSaveStatus(localPending.length ? `${localPending.length} draft lokal menunggu sinkronisasi` : 'Jawaban dipulihkan dari server', localPending.length > 0);
        if (state.networkOffline) setSemiOnlineOfflineStatus();
        if (localPending.length && (deliveryMode !== 'SEMI_ONLINE' || state.isReadyToSubmitPhase)) flushPendingSaves()
            .then(() => setSaveStatus('Draft lokal tersinkron dan receipt server terverifikasi'))
            .catch(error => {
                if (state.networkOffline || error.isNetworkError === true || error instanceof TypeError) setSemiOnlineOfflineStatus();
                else setSaveStatus(`Draft lokal belum tersinkron: ${error.message}`, true);
            });
    }

    function updateTimer(expiresAt) {
        const estimatedServerNow = state.serverEpoch + (performance.now() - state.monotonicAtSync);
        const remaining = Math.max(0, Date.parse(expiresAt) - estimatedServerNow);
        const seconds = Math.ceil(remaining / 1000);
        el('exam-timer').textContent = `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
        if (remaining <= 0 && !state.expired) {
            state.expired = true;
            setSaveStatus('Waktu habis. Menyiapkan pengumpulan akhir…');
            if (deliveryMode === 'SEMI_ONLINE') setReadyToSubmitPhase(true);
            else submitExam(true);
        }
    }

    function closeQuestionNavigation() {
        const panel = el('question-nav-panel');
        if (panel && window.innerWidth < 1024) panel.open = false;
    }

    function renderNavigation() {
        const nav = el('question-nav'); nav.replaceChildren();
        state.questions.forEach((question, index) => {
            const button = document.createElement('button');
            button.type = 'button'; button.textContent = String(index + 1);
            const conflicted = state.conflicts.has(question.id);
            button.className = `rounded-lg border px-2 py-2 text-sm font-semibold ${conflicted ? 'border-red-500 bg-red-50 text-red-800' : (state.answers.has(question.id) && state.answers.get(question.id).state === 'ANSWERED' ? 'border-emerald-500 bg-emerald-50 text-emerald-800' : 'border-slate-300')} ${index === state.current ? 'ring-2 ring-blue-600' : ''}`;
            button.setAttribute('aria-label', conflicted ? `Soal ${index + 1}, konflik jawaban` : `Soal ${index + 1}, ${state.answers.has(question.id) ? 'ada draft jawaban' : 'belum dijawab'}`);
            if (index === state.current) button.setAttribute('aria-current', 'step');
            button.addEventListener('click', () => { state.current = index; closeQuestionNavigation(); renderQuestion(); }); nav.appendChild(button);
        });
        el('question-progress').textContent = `${state.current + 1} dari ${state.questions.length} soal`;
    }

    function currentPayload(question) {
        const saved = state.answers.get(question.id);
        return saved && saved.payload ? JSON.parse(JSON.stringify(saved.payload)) : null;
    }
    function createOptionControl(question, option, type, selected) {
        const label = document.createElement('label');
        label.dir = 'auto';
        label.className = 'exam-answer-option flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 hover:bg-slate-50';
        label.dataset.optionLetter = String.fromCharCode(65 + el('question-input').querySelectorAll('.exam-answer-option').length);
        const input = document.createElement('input'); input.type = type; input.name = `question-${question.id}`; input.value = option.id; input.className = 'mt-1';
        input.checked = Array.isArray(selected) ? selected.includes(option.id) : selected === option.id;
        input.addEventListener('change', () => {
            let payload;
            if (type === 'checkbox') {
                const ids = [...el('question-input').querySelectorAll('input[type="checkbox"]:checked')].map(item => item.value);
                payload = { selected_option_ids: ids };
            } else payload = { selected_option_id: option.id };
            queueSave(question, payload);
        });
        const content = document.createElement('span'); content.dir = 'auto'; content.className = 'min-w-0 flex-1';
        const optionBlocks = option?.metadata?.render_blocks;
        if (Array.isArray(optionBlocks) && optionBlocks.length) {
            void appendStructuredContent(content, stripOptionLetterPrefixFromBlocks(optionBlocks), question.snapshot_media || [], state.mediaRenderVersion);
        } else {
            content.textContent = stripOptionLetterPrefix(optionLabel(option));
        }
        label.append(input, content); return label;
    }

    function revokeMediaObjectUrls() {
        for (const url of state.mediaObjectUrls) URL.revokeObjectURL(url);
        state.mediaObjectUrls.clear();
    }

    async function renderSnapshotMedia(mediaArea, mediaItems, inlineImageIds = []) {
        const version = ++state.mediaRenderVersion;
        const inlineSet = new Set(inlineImageIds || []);
        const allowed = new Set(['image/jpeg', 'image/png', 'image/webp', 'audio/mpeg', 'video/mp4', 'application/pdf']);
        for (const media of mediaItems || []) {
            if (!media || !media.id) continue;
            if (inlineSet.has(String(media.id)) && String(media.mime_type || '').toLowerCase().startsWith('image/')) continue;
            const declaredMime = String(media.mime_type || '').toLowerCase().split(';')[0].trim();
            if (!allowed.has(declaredMime)) {
                const warning = document.createElement('p'); warning.className = 'text-amber-700'; warning.textContent = 'Format media soal tidak didukung atau tidak diizinkan.'; mediaArea.appendChild(warning); continue;
            }
            try {
                const headers = { 'Accept': declaredMime, 'X-Device-Binding-ID': deviceBinding, 'X-CBT-Fence-Generation': String(state.fenceGeneration) };
                const response = await questionMediaResponse(media.id, declaredMime, headers);
                if (!response.ok) {
                    const error = new Error(`Media gagal dimuat (${response.status}).`); error.status = response.status; throw error;
                }
                const responseMime = String(response.headers.get('Content-Type') || '').toLowerCase().split(';')[0].trim();
                if (responseMime !== declaredMime) throw new Error('Jenis file media dari server tidak sesuai snapshot soal.');
                const declaredLength = Number(response.headers.get('Content-Length') || 0);
                if (declaredLength > 10 * 1024 * 1024) throw new Error('Ukuran media melebihi batas 10 MB.');
                const blob = await response.blob();
                if (blob.size > 10 * 1024 * 1024 || blob.type.toLowerCase().split(';')[0].trim() !== declaredMime) throw new Error('Ukuran atau MIME media tidak valid.');
                if (version !== state.mediaRenderVersion || !mediaArea.isConnected) continue;
                const objectUrl = URL.createObjectURL(blob); state.mediaObjectUrls.add(objectUrl);
                if (declaredMime.startsWith('image/')) {
                    const image = document.createElement('img'); image.src = objectUrl; image.alt = 'Media soal'; image.loading = 'lazy'; image.referrerPolicy = 'no-referrer'; image.className = 'max-h-96 max-w-full rounded-xl border border-slate-200 object-contain'; mediaArea.appendChild(image);
                } else if (declaredMime.startsWith('audio/')) {
                    const audio = document.createElement('audio'); audio.controls = true; audio.preload = 'metadata'; audio.src = objectUrl; audio.className = 'w-full'; mediaArea.appendChild(audio);
                } else if (declaredMime.startsWith('video/')) {
                    const video = document.createElement('video'); video.controls = true; video.preload = 'metadata'; video.src = objectUrl; video.className = 'max-h-96 w-full rounded-xl bg-black'; mediaArea.appendChild(video);
                } else if (declaredMime === 'application/pdf') {
                    const link = document.createElement('a'); link.href = objectUrl; link.target = '_blank'; link.rel = 'noopener noreferrer'; link.textContent = 'Buka lampiran PDF soal'; link.className = 'inline-flex rounded-lg border border-blue-300 px-3 py-2 text-blue-700'; mediaArea.appendChild(link);
                }
            } catch (error) {
                const warning = document.createElement('p'); warning.className = 'text-amber-700'; warning.textContent = `Media tidak dapat dimuat: ${error.message}`; mediaArea.appendChild(warning);
                if (error.status === 409 || error.status === 401 || error.status === 403) {
                    state.fenceBlocked = true;
                    setRunnerLocked(true);
                    showError('Otorisasi media atau fencing tidak valid. Draft jawaban tetap dipertahankan dan pengiriman ditahan. Hubungi Guru/Admin.');
                }
            }
        }
    }

    function renderMathMl(mathArea, fragments) {
        mathArea.replaceChildren();
        const parser = new DOMParser();
        for (const fragment of fragments || []) {
            if (!fragment || fragment.supported !== true || typeof fragment.mathml !== 'string') {
                const fallback = document.createElement('p');
                fallback.className = 'text-sm text-amber-700';
                fallback.textContent = 'Rumus Word belum dapat dirender otomatis secara lengkap. Teks fallback dipertahankan; hubungi Guru bila bentuk rumus tidak sesuai.';
                mathArea.appendChild(fallback);
                continue;
            }

            try {
                const parsed = parser.parseFromString(fragment.mathml, 'application/xml');
                const root = parsed.documentElement;
                if (!root || root.localName !== 'math'
                    || root.namespaceURI !== 'http://www.w3.org/1998/Math/MathML'
                    || parsed.getElementsByTagName('parsererror').length > 0) {
                    throw new Error('MathML tidak valid.');
                }
                mathArea.appendChild(document.importNode(root, true));
            } catch (_) {
                const fallback = document.createElement('p');
                fallback.className = 'text-sm text-amber-700';
                fallback.textContent = fragment.fallback_text || 'Rumus tidak dapat ditampilkan; periksa kembali dokumen sumber.';
                mathArea.appendChild(fallback);
            }
        }
    }

    function buildNestedTable(rows) {
        const table = document.createElement('table');
        table.className = 'rounded-lg bg-white text-sm';
        for (const row of rows || []) {
            const tr = document.createElement('tr');
            for (const cell of row.cells || []) {
                const td = document.createElement('td');
                for (const item of cell.content || []) {
                    if (item.type === 'paragraph') {
                        const paragraph = document.createElement('p');
                        paragraph.className = 'whitespace-pre-wrap leading-6';
                        paragraph.dir = ['ltr', 'rtl', 'auto'].includes(item.direction) ? item.direction : 'auto';
                        paragraph.textContent = item.text || '';
                        td.appendChild(paragraph);
                    } else if (item.type === 'table') {
                        td.appendChild(buildNestedTable(item.rows || []));
                    }
                }
                tr.appendChild(td);
            }
            table.appendChild(tr);
        }
        return table;
    }

    function renderQuestionTables(container, structures) {
        container.replaceChildren();
        const groups = new Map();
        for (const item of structures || []) {
            const key = Number(item.table_index || 0);
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(item);
        }
        for (const [tableIndex, entries] of groups) {
            const wrapper = document.createElement('section');
            wrapper.className = 'rounded-xl border border-slate-200 bg-slate-50 p-3';
            const heading = document.createElement('p');
            heading.className = 'mb-2 text-xs font-bold text-slate-600';
            heading.textContent = 'Tabel sumber ' + tableIndex;
            wrapper.appendChild(heading);
            entries.sort((a, b) => Number(a.row_index || 0) - Number(b.row_index || 0));
            wrapper.appendChild(buildNestedTable(entries.map(entry => entry.row || {})));
            container.appendChild(wrapper);
        }
    }

    function stripStudentAnswerKeyLines(value) {
        const parsed = new DOMParser().parseFromString('<div>' + String(value || '') + '</div>', 'text/html');
        const root = parsed.body.firstElementChild;
        const keyPrefix = /^\s*KUNCI(?:\s+JAWABAN)?\s*:/iu;
        root.querySelectorAll('p, li, blockquote, h2, h3').forEach(element => {
            if (keyPrefix.test(element.textContent || '')) element.remove();
        });
        const walker = parsed.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        const textNodes = [];
        while (walker.nextNode()) textNodes.push(walker.currentNode);
        textNodes.forEach(node => {
            const filtered = (node.nodeValue || '').split(/\r?\n/)
                .filter(line => !keyPrefix.test(line)).join('\n');
            if (keyPrefix.test(filtered.trim())) node.remove();
            else node.nodeValue = filtered;
        });
        return root.innerHTML;
    }

    async function appendStructuredContent(container, blocks, mediaItems, version) {
        const mediaById = new Map((mediaItems || []).filter(item => item && item.id).map(item => [String(item.id), item]));
        container.replaceChildren();
        for (const block of blocks || []) {
            if (!block || block.type !== 'paragraph' || !Array.isArray(block.runs)) continue;
            const paragraph = document.createElement('p');
            paragraph.dir = ['rtl', 'ltr', 'auto'].includes(block.dir) ? block.dir : 'auto';
            if (['left', 'right', 'center', 'justify'].includes(block.align)) paragraph.style.textAlign = block.align;
            paragraph.className = 'my-1 whitespace-pre-wrap leading-7';
            for (const run of block.runs) {
                if (run?.type === 'break') { paragraph.appendChild(document.createElement('br')); continue; }
                if (run?.type === 'text') {
                    let node = document.createTextNode(String(run.text || ''));
                    const validLanguage = typeof run.lang === 'string' && /^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/.test(run.lang);
                    if (['rtl', 'ltr'].includes(run.dir) || validLanguage) {
                        const isolated = document.createElement('span');
                        if (['rtl', 'ltr'].includes(run.dir)) { isolated.dir = run.dir; isolated.style.unicodeBidi = 'isolate'; }
                        if (validLanguage) isolated.lang = run.lang;
                        isolated.appendChild(node); node = isolated;
                    }
                    for (const tag of ['underline', 'italic', 'bold']) {
                        if (!run[tag]) continue;
                        const wrapper = document.createElement(tag === 'underline' ? 'u' : (tag === 'italic' ? 'em' : 'strong'));
                        wrapper.appendChild(node); node = wrapper;
                    }
                    paragraph.appendChild(node); continue;
                }
                if (run?.type === 'image') {
                    const id = String(run.media_id || '');
                    const media = mediaById.get(id);
                    const mime = String(media?.mime_type || '').toLowerCase().split(';')[0].trim();
                    if (!/^[0-9a-f-]{36}$/i.test(id) || !media || !['image/jpeg', 'image/png', 'image/webp'].includes(mime)) continue;
                    try {
                        const response = await questionMediaResponse(id, mime, { 'Accept': mime, 'X-Device-Binding-ID': deviceBinding, 'X-CBT-Fence-Generation': String(state.fenceGeneration) });
                        if (!response.ok) throw new Error('Gambar tidak dapat dimuat.');
                        const responseMime = String(response.headers.get('Content-Type') || '').toLowerCase().split(';')[0].trim();
                        if (responseMime !== mime) throw new Error('Jenis gambar tidak sesuai snapshot.');
                        const blob = await response.blob();
                        if (blob.size > 10 * 1024 * 1024 || version !== state.mediaRenderVersion || !container.isConnected) continue;
                        const url = URL.createObjectURL(blob); state.mediaObjectUrls.add(url);
                        const image = document.createElement('img'); image.src = url; image.alt = String(run.alt || 'Ilustrasi soal'); image.loading = 'lazy'; image.referrerPolicy = 'no-referrer'; image.className = 'inline-block max-h-64 max-w-full object-contain align-middle';
                        paragraph.appendChild(image);
                    } catch (error) {
                        const warning = document.createElement('span'); warning.className = 'text-amber-700 text-xs'; warning.textContent = error.message || 'Gambar gagal dimuat.'; paragraph.appendChild(warning);
                    }
                }
            }
            container.appendChild(paragraph);
        }
    }

    async function renderRichQuestionStem(container, plainText, mediaItems, version, inlineImageIds = [], structuredBlocks = []) {
        if (Array.isArray(structuredBlocks) && structuredBlocks.length) {
            const safeBlocks = structuredBlocks.filter(block => {
                const text = (block?.runs || []).filter(run => run?.type === 'text').map(run => String(run.text || '')).join('');
                return !/^\s*KUNCI(?:\s+JAWABAN)?\s*:/iu.test(text);
            }).map(block => ({
                ...block,
                runs: (block?.runs || []).map(run => run?.type === 'text'
                    ? { ...run, text: stripStudentAnswerKeyLines(run.text) }
                    : run)
            }));
            await appendStructuredContent(container, safeBlocks, mediaItems, version);
            return;
        }
        const mediaById = new Map((mediaItems || []).filter(item => item && item.id).map(item => [String(item.id), item]));
        container.replaceChildren();
        const parsedStem = new DOMParser().parseFromString(stripStudentAnswerKeyLines(plainText), 'text/html');
        const allowedTags = new Set(['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'blockquote', 'h2', 'h3', 'sub', 'sup', 'span', 'div', 'table', 'thead', 'tbody', 'tr', 'td', 'th']);
        const blockedTags = new Set(['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button']);
        const copySafeNode = (source, target) => {
            if (source.nodeType === Node.TEXT_NODE) {
                target.appendChild(document.createTextNode(source.nodeValue || ''));
                return;
            }
            if (source.nodeType !== Node.ELEMENT_NODE) return;
            const tag = source.tagName.toLowerCase();
            if (blockedTags.has(tag) || tag === 'img') return;
            if (!allowedTags.has(tag)) {
                source.childNodes.forEach(child => copySafeNode(child, target));
                return;
            }
            const safeElement = document.createElement(tag);
            const direction = source.getAttribute('dir');
            const alignment = source.getAttribute('align');
            if (['ltr', 'rtl', 'auto'].includes(direction)) safeElement.setAttribute('dir', direction);
            if (['left', 'center', 'right'].includes(alignment)) safeElement.setAttribute('align', alignment);
            source.childNodes.forEach(child => copySafeNode(child, safeElement));
            target.appendChild(safeElement);
        };
        const richRoot = document.createElement('div');
        richRoot.className = 'whitespace-pre-wrap leading-7';
        parsedStem.body.childNodes.forEach(node => copySafeNode(node, richRoot));
        if (!richRoot.hasChildNodes()) {
            const paragraph = document.createElement('p');
            paragraph.className = 'whitespace-pre-wrap leading-7';
            paragraph.textContent = String(plainText || '');
            richRoot.appendChild(paragraph);
        }
        container.appendChild(richRoot);

        for (const rawId of inlineImageIds || []) {
            const id = String(rawId || '');
            if (!/^[0-9a-f-]{36}$/i.test(id)) continue;
            const media = mediaById.get(id);
            const mime = String(media?.mime_type || '').toLowerCase().split(';')[0].trim();
            if (!media || !['image/jpeg', 'image/png', 'image/webp'].includes(mime)) continue;

            try {
                const headers = { 'Accept': mime, 'X-Device-Binding-ID': deviceBinding, 'X-CBT-Fence-Generation': String(state.fenceGeneration) };
                const response = await questionMediaResponse(id, mime, headers);
                if (!response.ok) throw new Error(`Gambar gagal dimuat (${response.status}).`);
                const responseMime = String(response.headers.get('Content-Type') || '').toLowerCase().split(';')[0].trim();
                if (responseMime !== mime) throw new Error('Jenis gambar tidak sesuai snapshot.');
                const blob = await response.blob();
                if (blob.size > 10 * 1024 * 1024 || version !== state.mediaRenderVersion || !container.isConnected) return;
                const url = URL.createObjectURL(blob);
                state.mediaObjectUrls.add(url);
                const image = document.createElement('img');
                image.src = url;
                image.alt = 'Ilustrasi soal';
                image.loading = 'lazy';
                image.referrerPolicy = 'no-referrer';
                image.className = 'my-3 block max-h-96 max-w-full rounded-xl border border-slate-200 object-contain';
                container.appendChild(image);
            } catch (error) {
                const warning = document.createElement('p');
                warning.className = 'text-amber-700 text-sm';
                warning.textContent = error.message || 'Gambar tidak dapat dimuat.';
                container.appendChild(warning);
            }
        }
    }

    function collectInlineQuestionImageIds(stemText, snapshotMedia = [], structuredBlocks = []) {
        return [...new Set([
            ...[...String(stemText || '').matchAll(/data-media-id=["']([0-9a-f-]{36})["']/gi)].map(match => match[1]),
            ...structuredBlocks.flatMap(block => (block?.runs || [])
                .filter(run => run?.type === 'image' && /^[0-9a-f-]{36}$/i.test(String(run.media_id || '')))
                .map(run => String(run.media_id))),
            ...[...String(stemText || '').matchAll(/<img\b[^>]*\bsrc=["']([^"']+)["'][^>]*>/gi)].flatMap(match => {
                const sourceUrl = match[1];
                return snapshotMedia
                    .filter(media => media && ['url', 'src', 'media_url', 'original_url'].some(key =>
                        typeof media[key] === 'string' && media[key] === sourceUrl))
                    .map(media => String(media.id || ''))
                    .filter(id => /^[0-9a-f-]{36}$/i.test(id));
            })
        ])];
    }

    function renderQuestion() {
        const question = state.questions[state.current]; if (!question) return;
        const metadata = question.metadata || {}; const type = metadata.question_type || 'MC';
        const saved = state.answers.get(question.id); const payload = currentPayload(question) || {};
        el('question-number').textContent = `Soal ${state.current + 1} dari ${state.questions.length}`;
        el('question-announcement').textContent = `Soal ${state.current + 1} dari ${state.questions.length}`;
        el('question-points').textContent = `${question.points ?? 0} poin`;
        const stemArea = el('question-stem');
        // DOCX imports may provide a safe server-generated rich fragment with
        // inline media markers. Fall back to the legacy plain-text stem.
        let stemText = question.snapshot_stem || '';
        const mathFragments = metadata.rich_content?.mathml_fragments || [];
        for (const formula of mathFragments) {
            if (formula?.supported === true && typeof formula.fallback_text === 'string' && formula.fallback_text !== '') {
                const fallbackIndex = stemText.indexOf(formula.fallback_text);
                if (fallbackIndex >= 0) {
                    stemText = stemText.slice(0, fallbackIndex) + stemText.slice(fallbackIndex + formula.fallback_text.length);
                }
            }
        }
        stemArea.dir = ['ltr', 'rtl', 'auto'].includes(metadata.rich_content?.text_direction)
            ? metadata.rich_content.text_direction
            : 'auto';
        const snapshotMedia = question.snapshot_media || [];
        const structuredBlocks = metadata.rich_content?.render_blocks || [];
        const inlineImageIds = collectInlineQuestionImageIds(stemText, snapshotMedia, structuredBlocks);
        renderMathMl(el('question-math'), mathFragments);
        renderQuestionTables(el('question-tables'), metadata.rich_content?.table_structure || []);
        const stimulusArea = el('question-stimulus');
        const stimulusText = metadata.shared_stimulus?.content || '';
        stimulusArea.textContent = stimulusText;
        stimulusArea.dir = ['ltr', 'rtl', 'auto'].includes(metadata.shared_stimulus?.text_direction)
            ? metadata.shared_stimulus.text_direction
            : 'auto';
        stimulusArea.classList.toggle('hidden', !stimulusText);
        const mediaArea = el('question-media');
        state.mediaRenderVersion++;
        revokeMediaObjectUrls();
        mediaArea.replaceChildren();
        renderSnapshotMedia(mediaArea, snapshotMedia, inlineImageIds);
        renderRichQuestionStem(stemArea, stemText, snapshotMedia, state.mediaRenderVersion, inlineImageIds, structuredBlocks);
        const inputArea = el('question-input'); inputArea.replaceChildren();
        const options = question.snapshot_options || [];
        if (['MC', 'MULTIPLE_CHOICE', 'TRUE_FALSE'].includes(type)) {
            options.forEach(option => inputArea.appendChild(createOptionControl(question, option, 'radio', payload.selected_option_id)));
        } else if (['MULTIPLE_RESPONSE', 'COMPLEX_MULTIPLE_CHOICE'].includes(type)) {
            options.forEach(option => inputArea.appendChild(createOptionControl(question, option, 'checkbox', payload.selected_option_ids || [])));
        } else if (type === 'TRUE_FALSE_GROUP') {
            const statements = Array.isArray(metadata.statement_items) ? metadata.statement_items : [];
            const priorAnswers = payload.statement_answers || {};
            if (statements.length !== 3) {
                const note = document.createElement('p');
                note.className = 'rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-900';
                note.textContent = 'Struktur soal Benar/Salah kelompok tidak lengkap. Hubungi Guru sebelum mengirim ujian.';
                inputArea.appendChild(note);
            } else {
                statements.forEach((statement, index) => {
                    const fieldset = document.createElement('fieldset');
                    fieldset.dir = 'auto';
                    fieldset.className = 'rounded-xl border border-slate-200 p-4';
                    const legend = document.createElement('legend');
                    legend.className = 'mb-3 font-semibold';
                    legend.textContent = `Pernyataan ${index + 1}. ${statement.text || ''}`;
                    fieldset.appendChild(legend);
                    [['Benar', true], ['Salah', false]].forEach(([labelText, booleanValue]) => {
                        const label = document.createElement('label');
                        label.className = 'mr-5 inline-flex cursor-pointer items-center gap-2 rounded-lg px-2 py-2';
                        const input = document.createElement('input');
                        input.type = 'radio';
                        input.name = `tf-group-${question.id}-${statement.id}`;
                        input.value = booleanValue ? 'true' : 'false';
                        input.checked = priorAnswers[String(statement.id)] === booleanValue;
                        input.addEventListener('change', () => {
                            const existingPayload = currentPayload(question) || {};
                            const statementAnswers = { ...(existingPayload.statement_answers || {}) };
                            statementAnswers[String(statement.id)] = booleanValue;
                            queueSave(question, { statement_answers: statementAnswers });
                        });
                        const textNode = document.createElement('span');
                        textNode.textContent = labelText;
                        label.append(input, textNode);
                        fieldset.appendChild(label);
                    });
                    inputArea.appendChild(fieldset);
                });
            }
        } else if (type === 'ESSAY') {
            const textarea = document.createElement('textarea'); textarea.dir = 'auto'; textarea.rows = type === 'ESSAY' ? 8 : 3; textarea.maxLength = 20000;
            textarea.setAttribute('aria-label', `${type === 'ESSAY' ? 'Jawaban uraian' : 'Jawaban singkat'} untuk soal ${state.current + 1}`);
            textarea.className = 'w-full rounded-xl border border-slate-300 p-4'; textarea.placeholder = 'Ketik jawaban Anda…'; textarea.value = payload.text || '';
            textarea.addEventListener('input', () => queueSave(question, { text: textarea.value })); inputArea.appendChild(textarea);
        } else if (type === 'SHORT_ANSWER') {
            const input = document.createElement('input');
            input.type = 'text'; input.dir = 'auto'; input.maxLength = 5000;
            input.setAttribute('aria-label', 'Jawaban singkat untuk soal ' + (state.current + 1));
            input.className = 'w-full rounded-xl border border-slate-300 p-4';
            input.placeholder = 'Ketik jawaban singkat Anda…';
            input.autocomplete = 'off';
            input.value = typeof payload.text === 'string' ? payload.text : '';
            input.addEventListener('input', () => queueSave(question, { text: input.value }));
            inputArea.appendChild(input);
        } else if (type === 'MATCHING') {
            const left = options.filter(option => option.option_key === 'LEFT');
            const right = options.filter(option => option.matching_key === 'RIGHT');
            if (!left.length || !right.length) {
                const note = document.createElement('p'); note.className = 'rounded-lg bg-amber-50 p-3 text-amber-800'; note.textContent = 'Format pasangan soal belum lengkap. Hubungi Guru sebelum mengirim ujian.'; inputArea.appendChild(note);
            } else {
                const existing = Array.isArray(payload.matches) ? payload.matches : [];
                left.forEach(leftOption => {
                    const wrap = document.createElement('label'); wrap.dir = 'auto'; wrap.className = 'block rounded-xl border border-slate-200 p-3';
                    const title = document.createElement('span'); title.dir = 'auto'; title.className = 'mb-2 block font-semibold'; title.textContent = optionLabel(leftOption);
                    const select = document.createElement('select'); select.dir = 'auto'; select.className = 'w-full rounded-lg border border-slate-300 p-3';
                    select.setAttribute('aria-label', `Pasangan untuk ${optionLabel(leftOption)}`);
                    const empty = document.createElement('option'); empty.value = ''; empty.textContent = 'Pilih pasangan…'; select.appendChild(empty);
                    right.forEach(rightOption => { const option = document.createElement('option'); option.value = rightOption.id; option.textContent = optionLabel(rightOption); select.appendChild(option); });
                    const prior = existing.find(item => item.left_id === leftOption.id); if (prior) select.value = prior.right_id;
                    select.addEventListener('change', () => {
                        const matches = [...inputArea.querySelectorAll('select')].map((node, index) => ({ left_id: left[index].id, right_id: node.value })).filter(item => item.right_id);
                        queueSave(question, { matches });
                    });
                    wrap.append(title, select); inputArea.appendChild(wrap);
                });
            }
        } else {
            const note = document.createElement('p'); note.className = 'text-amber-700'; note.textContent = `Tipe soal ${type} belum didukung oleh tampilan ujian ini.`; inputArea.appendChild(note);
        }
        el('previous-button').disabled = state.current === 0;
        const isLastQuestion = state.current >= state.questions.length - 1;
        el('next-button').disabled = false;
        el('next-button').textContent = isLastQuestion
            ? (deliveryMode === 'SEMI_ONLINE' ? 'Selesai Ujian & Siap Kirim' : 'Kumpulkan')
            : 'Berikutnya';
        updateSemiOnlinePhaseControls();
        const flagged = state.flaggedQuestions.has(question.id);
        el('doubt-button').setAttribute('aria-pressed', flagged ? 'true' : 'false');
        el('doubt-button').textContent = flagged ? 'Ditandai' : 'Ragu-Ragu';
        renderNavigation();
    }

    async function queueSave(question, payload) {
        state.answers.set(question.id, { payload, state: 'ANSWERED' });
        const pendingItem = { payload, clientRequestId: requestId(), baseRevision: null };
        state.pending.set(question.id, pendingItem);
        state.undurable.add(question.id);
        setSaveStatus('Menyimpan draft pada perangkat…');
        try {
            await persistPending(question.id, pendingItem);
            if (state.pending.get(question.id) !== pendingItem) return;
            state.undurable.delete(question.id);
            if (deliveryMode === 'SEMI_ONLINE' && state.networkOffline) setSemiOnlineOfflineStatus();
            else setSaveStatus('Draft tersimpan di perangkat; menunggu server');
            if (state.timers.has(question.id)) clearTimeout(state.timers.get(question.id));
            state.timers.set(question.id, setTimeout(() => saveAnswer(question, pendingItem).catch(() => {}), 500));
        } catch (error) {
            setSaveStatus(`Draft tidak dapat disimpan: ${error.message}`, true);
            showError('Penyimpanan lokal gagal. Jangan tutup atau muat ulang halaman; hubungi Guru/Admin sebelum melanjutkan.');
        }
        renderNavigation();
    }

    async function saveAnswer(question, pendingItem) {
        if (deliveryMode === 'SEMI_ONLINE' && (!state.isReadyToSubmitPhase || state.networkOffline)) return;
        const payload = pendingItem.payload;
        const previous = state.saving.get(question.id) || Promise.resolve();
        const task = previous.catch(() => {}).then(async () => {
            // A newer local edit supersedes this not-yet-sent item. Never let an
            // obsolete request overwrite the durable queue record for the latest edit.
            if (state.pending.get(question.id) !== pendingItem) return;
            setSaveStatus('Menyimpan jawaban…');
            if (pendingItem.baseRevision === null || pendingItem.baseRevision === undefined) {
                pendingItem.baseRevision = state.revisions.get(question.id) || 0;
                await persistPending(question.id, pendingItem);
            }
            if (state.pending.get(question.id) !== pendingItem) return;
            try {
                const result = await api(`/attempts/${encodeURIComponent(state.attemptId)}/answers/${encodeURIComponent(question.id)}`, {
                    method: 'PUT', body: JSON.stringify({ client_request_id: pendingItem.clientRequestId, base_revision: pendingItem.baseRevision, answer_payload: payload, answer_state: 'ANSWERED' })
                });
                await verifyAnswerReceipt(result, question, pendingItem);
                state.revisions.set(question.id, Number(result.data.revision_number));
                if (state.pending.get(question.id) === pendingItem) {
                    await acknowledgePersistedPending(question.id, pendingItem, result.data.revision_number);
                    // A newer edit may arrive while the IndexedDB acknowledgement
                    // transaction is in flight. Delete only the item that was
                    // acknowledged; never clear the newer in-memory queue entry.
                    if (state.pending.get(question.id) === pendingItem) {
                        state.pending.delete(question.id);
                    }
                }
                if (state.syncProgressActive) updateAnswerSyncProgress('sending', state.syncProgressTotal - state.pending.size, state.syncProgressTotal);
                setSaveStatus(state.pending.size ? `${state.pending.size} jawaban menunggu sinkronisasi` : 'Jawaban tersimpan dan receipt server terverifikasi');
            } catch (error) {
                if (error.status === 409 && error.body?.current_revision !== undefined) {
                    state.revisions.set(question.id, Number(error.body.current_revision));
                    // A newer edit may already be queued while this older request was in flight.
                    // Rebase only that not-yet-sent newer item; do not archive the stale item as a
                    // user-visible conflict because the latest local answer is still available.
                    if (state.pending.get(question.id) !== pendingItem) throw error;
                    const conflict = { local: pendingItem.payload, server: error.body.current_answer || null, revision: Number(error.body.current_revision) };
                    state.conflicts.set(question.id, conflict);
                    await persistConflict(question.id, pendingItem, conflict.server, conflict.revision);
                    setSaveStatus('KONFLIK: draft lokal dipertahankan. Pengiriman ditahan; jangan muat ulang atau tutup halaman.', true);
                    showError('Terjadi konflik revisi. Draft lokal dan versi server diarsipkan terpisah. Pengiriman ditahan; minta Guru/Admin membantu pemulihan sebelum mengirim ujian.');
                    renderNavigation();
                } else if (error.status === 409 && ['ATTEMPT_FENCE_MISMATCH', 'ATTEMPT_SESSION_MISMATCH', 'ATTEMPT_LEASE_INVALID', 'CONCURRENT_DEVICE_DENIED'].includes(error.body?.code)) {
                    state.fenceBlocked = true;
                    stopHeartbeat();
                    setRunnerLocked(true);
                    setSaveStatus('Sesi atau fencing ujian tidak lagi valid. Draft lokal dipertahankan; sinkronisasi dan submit dihentikan.', true);
                    showError('Server menolak penyimpanan karena sesi atau fencing tidak lagi valid. Draft lokal tetap tersimpan. Jangan membuka ujian pada sesi/perangkat lain; hubungi Guru/Admin untuk pemulihan.');
                } else if ((error.status === 401 || error.status === 419) && deliveryMode === 'SEMI_ONLINE') {
                    // Background reconnect failures must never discard the local
                    // exam context or force a navigation to the login page.
                    state.waitingForReconnect = true;
                    el('reconnect-gate').classList.remove('hidden');
                    el('reconnect-gate-status').textContent = 'Sesi perlu disegarkan. Jawaban tetap aman di perangkat; periksa koneksi lalu coba sinkronkan kembali. Jika pesan berulang, hubungi Guru tanpa menutup halaman ini.';
                    showError('Sinkronisasi tertunda karena sesi keamanan perlu dipulihkan. Jawaban lokal tetap tersimpan; jangan tutup halaman ujian.');
                    setSaveStatus('Sinkronisasi tertunda · jawaban lokal tetap dipertahankan.', true);
                } else if (error.status === 401 || error.status === 419) {
                    showError('Sesi login telah kedaluwarsa. Draft jawaban tetap tersimpan di IndexedDB. Silakan login kembali pada perangkat ini untuk melanjutkan sinkronisasi; jangan hapus data browser.');
                    state.allowNavigation = true;
                    window.setTimeout(() => window.location.assign(app.dataset.loginUrl), 1400);
                    setSaveStatus('Sesi login berakhir; draft lokal dipertahankan untuk pemulihan.', true);
                } else if (deliveryMode === 'SEMI_ONLINE' && (state.networkOffline || error.isNetworkError === true)) setSemiOnlineOfflineStatus();
                else setSaveStatus(`Gagal menyimpan: ${error.message}. Periksa koneksi dan coba lagi.`, true);
                throw error;
            }
        });
        state.saving.set(question.id, task);
        try {
            await task;
        } catch (error) {
            throw error;
        } finally {
            if (state.saving.get(question.id) === task) state.saving.delete(question.id);
        }
    }

    async function flushPendingSaves() {
        if (state.undurable.size) throw new Error('Ada jawaban yang gagal disimpan secara lokal. Ubah kembali jawaban tersebut agar draft dapat disimpan sebelum sinkronisasi.');
        if (deliveryMode === 'SEMI_ONLINE' && (!state.isReadyToSubmitPhase || state.networkOffline)) {
            setSaveStatus('Draft tersimpan di perangkat; sinkronisasi ditahan sampai tahap pengumpulan akhir.');
            return;
        }
        await Promise.all([...state.saving.values()].map(promise => promise.catch(() => {})));
        const pendingSaves = [...state.pending.entries()].filter(([snapshotId]) => !state.conflicts.has(snapshotId)).map(([snapshotId, pendingItem]) => {
            const question = state.questions.find(item => item.id === snapshotId);
            return question ? saveAnswer(question, pendingItem) : Promise.resolve();
        });
        await Promise.all(pendingSaves);
        if (state.conflicts.size) throw new Error('Ada konflik jawaban yang belum diselesaikan.');
        if (state.pending.size) throw new Error('Masih ada jawaban yang belum mendapat konfirmasi server.');
    }

    function showCompletion(status, resultUrl = null, gradingStatus = null, resultVisibility = null) {
        state.attemptCompleted = true;
        state.allowNavigation = true;
        syncPullToRefreshGuard();
        stopHeartbeat();
        revokeMediaObjectUrls();
        if (state.timerIntervalId !== null) {
            window.clearInterval(state.timerIntervalId);
            state.timerIntervalId = null;
        }
        state.submitOutcomeUnknown = false;
        el('check-submit-status').classList.add('hidden');

        if (typeof resultUrl === 'string' && resultUrl.startsWith(window.location.origin + '/student/results/')) {
            el('completion-title').textContent = 'Ujian berhasil dikirim';
            el('completion-message').textContent = 'Nilai otomatis tersedia. Membuka halaman hasil ujian…';
            el('runner-panel').classList.add('hidden');
            el('completion-panel').classList.remove('hidden');
            window.location.assign(resultUrl);
            return;
        }

        el('completion-title').textContent = status === 'EXPIRED'
            ? 'Ujian ditutup oleh server'
            : 'Ujian berhasil dikirim';
        if (status === 'EXPIRED') {
            el('completion-message').textContent = 'Waktu ujian berakhir dan server telah menutup Attempt.';
        } else if (resultVisibility === 'HIDDEN') {
            el('completion-message').textContent = 'Jawaban telah diterima. Nilai belum dipublikasikan oleh Guru.';
        } else if (['MANUAL_REVIEW', 'GRADED'].includes(gradingStatus) || resultVisibility === 'PENDING_GRADING') {
            el('completion-message').textContent = 'Jawaban telah diterima. Nilai menunggu pemeriksaan dan finalisasi Guru.';
        } else if (resultVisibility === 'PENDING_SCORING' || gradingStatus === 'BLOCKED') {
            el('completion-message').textContent = 'Ujian berhasil dikirim, tetapi penilaian sedang ditahan untuk pemeriksaan Guru.';
        } else {
            el('completion-message').textContent = 'Server telah mengonfirmasi Attempt berstatus terkirim.';
        }
        el('runner-panel').classList.add('hidden');
        el('completion-panel').classList.remove('hidden');
    }

    async function recoverSubmitStatus() {
        if (!state.attemptId || !state.submitOutcomeUnknown) return;
        const button = el('check-submit-status');
        setRunnerLocked(true);
        button.disabled = true;
        button.textContent = 'Memeriksa status…';
        try {
            const result = await api(`/attempts/${encodeURIComponent(state.attemptId)}`, { method: 'GET' });
            const status = result.data?.status;
            if (status === 'SUBMITTED' || status === 'EXPIRED') {
                await persistSubmitState('CONFIRMED', status).catch(() => {});
                showCompletion(status, result.data?.result_url, result.data?.grading_status, result.data?.result_visibility);
                return;
            }
            if (status === 'IN_PROGRESS') {
                // Resume only through the server's existing active-Attempt execution
                // endpoint. Never POST start here: an unknown submit must not create
                // a second Attempt or silently pass the original admission gate.
                const execution = await api('/execution', { method: 'GET' });
                if (String(execution.data?.attempt?.id) !== String(state.attemptId)) {
                    throw new Error('Attempt aktif di server tidak cocok dengan Attempt yang pengiriman statusnya sedang dipulihkan.');
                }
                // Clear the previous unknown-submit notice before rendering the
                // resumed runner. loadExecution() may raise a new conflict warning.
                el('fatal-error').textContent = '';
                el('fatal-error').classList.add('hidden');
                await loadExecution(execution, state.attemptId);
                await persistSubmitState('RESUMED');
                state.submitOutcomeUnknown = false;
                setRunnerLocked(false);
                // The unknown-submit path locks this control before checking
                // the server. Once the server confirms the same Attempt is
                // still IN_PROGRESS and execution data is restored, allow the
                // student to submit again (the normal save/conflict barrier
                // remains enforced by submitExam()).
                el('submit-button').disabled = false;
                button.classList.add('hidden');
                return;
            }
            await persistSubmitState('UNKNOWN').catch(() => {});
            showError('Server belum mengembalikan status terminal atau Attempt aktif yang dapat dilanjutkan. Tidak ada Attempt baru yang dibuat; hubungi Guru/Admin untuk pemeriksaan.');
        } catch (error) {
            showError(`Status pengiriman belum dapat dipastikan: ${error.message}. Jangan kirim ulang dan jangan hapus data browser; coba periksa status lagi atau hubungi Guru/Admin.`);
        } finally {
            if (state.submitOutcomeUnknown) {
                button.disabled = false;
                button.textContent = 'Periksa status pengiriman';
                button.classList.remove('hidden');
            }
        }
    }

    async function submitExam(auto = false, recoveredRetry = false) {
        if (state.submitting || state.submitOutcomeUnknown || !state.attemptId || state.attemptLocked) return;
        if (deliveryMode === 'SEMI_ONLINE' && !state.isReadyToSubmitPhase) {
            showError('Pilih Selesai Ujian & Siap Kirim terlebih dahulu sebelum sinkronisasi dan pengiriman akhir.');
            return;
        }
        if (deliveryMode === 'SEMI_ONLINE') await refreshConnectivityStatus();
        if (deliveryMode === 'SEMI_ONLINE' && (state.networkOffline || !state.readyPhaseSynced)) {
            state.waitingForReconnect = true;
            el('reconnect-gate').classList.remove('hidden');
            el('reconnect-gate-status').textContent = 'Perangkat masih dalam Mode Pesawat / Offline. Matikan Mode Pesawat terlebih dahulu agar jawaban tersimpan ke server, lalu tekan Kumpulkan kembali.';
            showError('Perangkat masih dalam Mode Pesawat / Offline. Matikan Mode Pesawat terlebih dahulu agar jawaban tersimpan ke server, lalu tekan Kumpulkan kembali. Jawaban lokal tetap dipertahankan.');
            return;
        }
        if (!auto && !window.confirm('Yakin ingin mengirim ujian? Pastikan semua jawaban sudah tersimpan.')) return;
        state.submitting = true; el('submit-button').disabled = true;
        let submitRequestStarted = false;
        try {
            for (const timer of state.timers.values()) clearTimeout(timer);
            state.timers.clear();
            if (deliveryMode === 'SEMI_ONLINE') {
                updateAnswerSyncProgress('recovering', 0, state.questions.length);
                const recovered = await refreshSameDeviceSession();
                if (!recovered) throw new Error('Sesi/CSRF belum berhasil dipulihkan. Jawaban lokal tetap aman; tekan Sinkronkan Ulang.');
                updateAnswerSyncProgress('sending', state.questions.length - state.pending.size, state.questions.length);
            }
            await flushPendingSaves();
            if (deliveryMode === 'SEMI_ONLINE') updateAnswerSyncProgress('complete', state.questions.length, state.questions.length);
            stopHeartbeat();
            // The save barrier is now clear. Lock the runner before the next
            // asynchronous IndexedDB write so no new edit can slip between
            // the final queue check and the submit request.
            setRunnerLocked(true);
            await persistSubmitState('SUBMITTING');
            submitRequestStarted = true;
            // Suppress the browser's unload warning only while the final request
            // and its confirmed result navigation are in progress.
            state.allowNavigation = true;
            if (state.timerIntervalId !== null) {
                window.clearInterval(state.timerIntervalId);
                state.timerIntervalId = null;
            }
            const result = await api(`/attempts/${encodeURIComponent(state.attemptId)}/submit`, { method: 'POST', body: JSON.stringify({}) });
            const status = result.data?.status;
            if (status !== 'SUBMITTED' && status !== 'EXPIRED') {
                throw new Error('Respons submit tidak memuat status terminal yang dapat diverifikasi.');
            }
            await persistSubmitState('CONFIRMED', status).catch(() => {});
            showCompletion(status, result.data?.result_url, result.data?.grading_status, result.data?.result_visibility);
        } catch (error) {
            state.submitting = false;
            state.allowNavigation = false;
            if (deliveryMode === 'SEMI_ONLINE') updateAnswerSyncProgress('stalled', state.questions.length - state.pending.size, state.questions.length);
            if ((error.status === 401 || error.status === 419) && deliveryMode === 'SEMI_ONLINE') {
                if (!recoveredRetry) {
                    const recovered = await refreshSameDeviceSession();
                    if (recovered) {
                        try {
                            await flushPendingSaves();
                            state.submitting = false;
                            await submitExam(true, true);
                            return;
                        } catch (recoveryError) {
                            showError('Pemulihan sesi berhasil, tetapi sinkronisasi jawaban belum selesai: ' + recoveryError.message);
                        }
                    }
                }
                state.waitingForReconnect = true;
                setRunnerLocked(false);
                el('submit-button').disabled = false;
                el('reconnect-gate').classList.remove('hidden');
                el('reconnect-gate-status').textContent = 'Sesi belum pulih. Jawaban lokal tetap tersimpan; sambungkan internet lalu tekan Kumpulkan kembali.';
                showError('Ujian belum terkirim. Jawaban lokal tetap dipertahankan; tidak perlu login ulang pada perangkat yang sama.');
                return;
            }
            if (error.status === 401 || error.status === 419) {
                await persistSubmitState('UNKNOWN').catch(() => {});
                state.submitOutcomeUnknown = true;
                setRunnerLocked(true);
                el('submit-button').disabled = true;
                showError('Sesi login berakhir. Data lokal tetap tersimpan; periksa status Attempt melalui Guru/Admin sebelum tindakan berikutnya.');
                return;
            }
            if (submitRequestStarted) {
                state.submitOutcomeUnknown = true;
                setRunnerLocked(true);
                el('submit-button').disabled = true;
                el('check-submit-status').classList.remove('hidden');
                showError('Respons pengiriman tidak dapat dipastikan. Sistem tidak akan mengirim ulang secara otomatis. Periksa status Attempt di server.');
                await recoverSubmitStatus();
                return;
            }
            setRunnerLocked(false);
            el('submit-button').disabled = false;
            if (auto) setSaveStatus('Waktu habis, tetapi ada jawaban yang belum terkonfirmasi. Attempt mengikuti expiry server; jangan tutup halaman.', true);
            showError(`Ujian belum dapat dikirim: ${error.message}. Draft lokal dipertahankan. Jangan tutup halaman; periksa koneksi lalu coba lagi.`);
        } finally {
            if (state.submitting) state.submitting = false;
        }
    }

    window.addEventListener('offline', () => {
        if (deliveryMode === 'SEMI_ONLINE') {
            state.networkOffline = true;
            syncPullToRefreshGuard();
            setSemiOnlineOfflineStatus();
            updateStartConnectivity();
        }
    });
    window.addEventListener('online', async () => {
        if (state.pendingViolationReason) {
            await lockForViolation(state.pendingViolationReason);
        }
        if (deliveryMode === 'SEMI_ONLINE') {
            await refreshConnectivityStatus();
        }
        if (state.attemptId && state.fenceGeneration && !state.attemptLocked
            && (deliveryMode !== 'SEMI_ONLINE' || !state.isReadyToSubmitPhase || state.readyPhaseSynced)) sendHeartbeat();
    });
    window.addEventListener('beforeunload', event => {
        stopHeartbeat();
        revokeMediaObjectUrls();
        if (state.allowNavigation) return;
        if (state.pending.size || state.conflicts.size || state.undurable.size || state.saving.size || state.submitOutcomeUnknown) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    const questionNavPanel = el('question-nav-panel');
    let desktopQuestionNavMode = window.innerWidth >= 1024;
    function syncQuestionNavigationForViewport() {
        if (!questionNavPanel) return;
        const nextDesktopMode = window.innerWidth >= 1024;
        // Desktop uses a persistent right-column sidebar, never a backdrop.
        // Only close/open the details element when crossing the breakpoint.
        if (nextDesktopMode !== desktopQuestionNavMode) {
            questionNavPanel.open = nextDesktopMode;
            desktopQuestionNavMode = nextDesktopMode;
        }
    }
    if (questionNavPanel && desktopQuestionNavMode) questionNavPanel.open = true;
    syncQuestionNavigationForViewport();
    window.addEventListener('resize', syncQuestionNavigationForViewport);

    function isEditableQuestionTarget(target) {
        return !!(target && target.closest && target.closest('input, textarea, select, button, audio, video, a, [contenteditable="true"]'));
    }
    function installQuestionCopyDeterrents() {
        ['question-stem', 'question-media', 'question-input'].forEach(id => {
            const area = el(id);
            if (!area) return;
            ['copy', 'cut', 'contextmenu', 'dragstart', 'selectstart'].forEach(type => {
                area.addEventListener(type, event => {
                    if (isEditableQuestionTarget(event.target)) return;
                    event.preventDefault();
                });
            });
        });
        document.addEventListener('keydown', event => {
            if (!(event.ctrlKey || event.metaKey) || !['c', 'x', 'p'].includes(String(event.key).toLowerCase())) return;
            const selection = window.getSelection && window.getSelection();
            const anchor = selection && selection.anchorNode;
            const target = anchor && (anchor.nodeType === Node.ELEMENT_NODE ? anchor : anchor.parentElement);
            if (target && target.closest && target.closest('#question-stem, #question-media, #question-input') && !isEditableQuestionTarget(event.target)) {
                event.preventDefault();
            }
        });
    }
    installQuestionCopyDeterrents();


    const fontScaleKey = 'niskala_exam_font_scale';
    const fontScaleValues = { small: '0.9', normal: '1', large: '1.15' };
    function applyExamFontScale(scale) {
        const selected = Object.prototype.hasOwnProperty.call(fontScaleValues, scale) ? scale : 'normal';
        app.style.setProperty('--exam-font-scale', fontScaleValues[selected]);
        app.dataset.fontScale = selected;
        document.querySelectorAll('#exam-font-controls [data-font-scale]').forEach(button => button.setAttribute('aria-pressed', button.dataset.fontScale === selected ? 'true' : 'false'));
        try { window.localStorage.setItem(fontScaleKey, selected); } catch (_) { /* Storage may be disabled. */ }
    }
    let savedFontScale = 'normal';
    try { savedFontScale = window.localStorage.getItem(fontScaleKey) || 'normal'; } catch (_) { /* Use normal scale. */ }
    applyExamFontScale(savedFontScale);
    document.querySelectorAll('#exam-font-controls [data-font-scale]').forEach(button => button.addEventListener('click', () => applyExamFontScale(button.dataset.fontScale)));

    const lightbox = document.getElementById('exam-image-lightbox');
    const lightboxImage = lightbox.querySelector('img');
    function closeExamLightbox() { lightbox.classList.remove('is-open'); lightbox.setAttribute('aria-hidden', 'true'); lightboxImage.removeAttribute('src'); }
    document.addEventListener('click', event => {
        const image = event.target.closest && event.target.closest('#question-stem img, #question-input img');
        if (image) { lightboxImage.src = image.currentSrc || image.src; lightboxImage.alt = image.alt || 'Gambar soal diperbesar'; lightbox.classList.add('is-open'); lightbox.setAttribute('aria-hidden', 'false'); return; }
        if (event.target === lightbox || (event.target.closest && event.target.closest('.exam-lightbox-close'))) closeExamLightbox();
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && lightbox.classList.contains('is-open')) closeExamLightbox(); });

    el('question-nav-close')?.addEventListener('click', closeQuestionNavigation);
    questionNavPanel?.addEventListener('click', event => {
        if (event.target === questionNavPanel) closeQuestionNavigation();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && questionNavPanel?.open && window.innerWidth < 1024) closeQuestionNavigation();
    });

    el('start-button').addEventListener('click', startOrResume);
    el('previous-button').addEventListener('click', () => { if (state.current > 0) { state.current--; renderQuestion(); } });
    el('next-button').addEventListener('click', () => {
        if (state.isReadyToSubmitPhase) {
            submitExam(false);
        } else if (state.current < state.questions.length - 1) {
            state.current++;
            renderQuestion();
        } else if (deliveryMode === 'SEMI_ONLINE') {
            setReadyToSubmitPhase(true);
        } else {
            submitExam(false);
        }
    });
    el('ready-submit-button').addEventListener('click', () => setReadyToSubmitPhase(true));
    el('ready-phase-back-button').addEventListener('click', () => setReadyToSubmitPhase(false));
    el('airplane-gate-back').addEventListener('click', () => setReadyToSubmitPhase(false));
    el('doubt-button').addEventListener('click', () => { const question = state.questions[state.current]; if (!question) return; if (state.flaggedQuestions.has(question.id)) state.flaggedQuestions.delete(question.id); else state.flaggedQuestions.add(question.id); renderQuestion(); });
    el('submit-button').addEventListener('click', () => submitExam(false));
    el('mobile-sync-retry').addEventListener('click', async () => {
        if (state.connectivityProbeBusy || state.networkOffline) return;
        el('mobile-sync-retry').disabled = true;
        try { await refreshConnectivityStatus(); }
        finally { updateSemiOnlinePhaseControls(); }
    });
    el('check-submit-status').addEventListener('click', recoverSubmitStatus);
    el('check-lock-status')?.addEventListener('click', checkServerLockStatus);
    if (initialAttemptStatus === 'LOCKED') {
        el('start-button').disabled = true;
        el('start-status').textContent = 'Attempt terkunci. Hubungi Proktor/Pengawas Ruang.';
        el('runner-panel').classList.add('hidden');
    }
    if (deliveryMode === 'SEMI_ONLINE' && 'serviceWorker' in navigator) {
        navigator.serviceWorker.register(app.dataset.offlineWorkerUrl, { scope: '/student/' })
            .then(async registration => {
                const ready = await navigator.serviceWorker.ready;
                const worker = ready.active || registration.active;
                if (worker) worker.postMessage({ type: 'CACHE_EXAM_SHELL', url: window.location.href });
            })
            .catch(() => {
                // IndexedDB question/answer recovery remains available if Cache API is unavailable.
            });
    }

    window.addEventListener('pagehide', () => { if (state.cameraStream) state.cameraStream.getTracks().forEach(track => track.stop()); });

})();
</script>
</body>
</html>
