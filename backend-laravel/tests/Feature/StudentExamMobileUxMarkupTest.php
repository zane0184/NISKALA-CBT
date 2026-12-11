<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class StudentExamMobileUxMarkupTest extends TestCase
{
    public function test_student_portal_main_has_symmetric_mobile_content_gutters(): void
    {
        $source = file_get_contents(resource_path('views/layouts/student.blade.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString('.student-main{', $source);
        $this->assertStringContainsString('padding:0 1rem calc(5.6rem + env(safe-area-inset-bottom))', $source);
        $this->assertStringContainsString('width:100%', $source);
        $this->assertStringContainsString('overflow-x:hidden', $source);
        $this->assertStringContainsString('.student-main>*{max-width:100%;min-width:0;margin-left:0;margin-right:0}', $source);
    }

    public function test_student_mobile_navigation_and_logout_are_compact_and_symmetric(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/student.blade.php'));
        $profile = file_get_contents(resource_path('views/livewire/student/profile.blade.php'));
        $this->assertIsString($layout);
        $this->assertIsString($profile);
        $this->assertStringContainsString('grid-template-columns:repeat(5,minmax(0,1fr))', $layout);
        $this->assertStringContainsString('student-mobile-nav-exam', $layout);
        $this->assertStringContainsString('Portal Ujian Siswa', $layout);
        $home = file_get_contents(resource_path('views/student/exams/index.blade.php'));
        $this->assertStringContainsString('student-mobile-hero-cta', $home);
        $this->assertStringContainsString('id="student-exam-list"', $home);
        $this->assertStringNotContainsString('<form method="POST" action="{{ route(\'logout\') }}" style="display:flex;flex:1">', $layout);
        $this->assertStringContainsString('student-mobile-logout-card', $profile);
        $this->assertStringContainsString('Keluar / Logout', $profile);
        $this->assertStringContainsString('@media (max-width:1023.98px)', $layout);
        $this->assertStringContainsString('.student-sidebar-toggle,.student-sidebar-backdrop,.student-nav { display:none !important; }', $layout);
    }

    public function test_student_exam_mobile_answer_cards_preserve_offline_lock_and_vertical_scroll_contract(): void
    {
        $exam = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $this->assertIsString($exam);
        $this->assertStringContainsString('student-exam-summary', $exam);
        $this->assertStringContainsString('Jumlah Soal', $exam);
        $this->assertStringContainsString('Mode Ujian', $exam);
        $this->assertStringContainsString('exam-answer-option', $exam);
        $this->assertStringContainsString('label.dataset.optionLetter', $exam);
        $this->assertStringContainsString('min-height:52px', $exam);
        $this->assertStringContainsString(':has(input:checked)', $exam);
        $this->assertStringContainsString('html.exam-offline-lock { overflow-y: auto !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }', $exam);
        $this->assertStringContainsString('body.exam-offline-lock { overflow-y: visible !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }', $exam);
        $this->assertStringNotContainsString("document.addEventListener('touchmove'", $exam);
        $this->assertStringNotContainsString('shouldBlockOfflinePullToRefresh', $exam);
    }

    public function test_student_portal_layout_keeps_native_pull_to_refresh_outside_exam(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/student.blade.php'));
        $exam = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($layout);
        $this->assertIsString($exam);
        $this->assertStringNotContainsString('overscroll-behavior-y: none', $layout);
        $this->assertStringNotContainsString("addEventListener('touchmove'", $layout);
        $this->assertStringContainsString('overscroll-behavior-y: auto', $exam);
        $this->assertStringContainsString('.exam-offline-lock', $exam);
        $this->assertStringContainsString('syncPullToRefreshGuard', $exam);
        $this->assertStringContainsString("document.documentElement.classList.toggle('exam-offline-lock', locked)", $exam);
        $this->assertStringContainsString("document.body.classList.toggle('exam-offline-lock', locked)", $exam);
        $this->assertStringNotContainsString("addEventListener('touchmove'", $exam);
        $this->assertStringNotContainsString('touchmove', $exam);
        $this->assertStringNotContainsString('shouldBlockOfflinePullToRefresh', $exam);
        $this->assertSame(1, preg_match('/html\.exam-offline-lock\s*\{([^}]*)\}/', $exam, $htmlLockRule));
        $this->assertSame(1, preg_match('/body\.exam-offline-lock\s*\{([^}]*)\}/', $exam, $bodyLockRule));
        $this->assertStringContainsString('overflow-y: auto !important', $htmlLockRule[1]);
        $this->assertStringContainsString('overflow-y: visible !important', $bodyLockRule[1]);
        foreach ([$htmlLockRule[1], $bodyLockRule[1]] as $lockRule) {
            $this->assertStringContainsString('overscroll-behavior-y: none !important', $lockRule);
            $this->assertStringContainsString('touch-action: pan-y !important', $lockRule);
            $this->assertDoesNotMatchRegularExpression('/overflow(?:-y)?\s*:\s*hidden|position\s*:\s*fixed/i', $lockRule);
        }
        $this->assertStringContainsString("Boolean(state.attemptId) && deliveryMode === 'SEMI_ONLINE' && !state.attemptCompleted", $exam);
        $this->assertStringContainsString('state.attemptCompleted = true;', $exam);
        $this->assertStringContainsString('syncPullToRefreshGuard();', $exam);
        $this->assertStringContainsString("state.attemptId = String(started.data.id);\n        syncPullToRefreshGuard();", $exam);
    }

    public function test_student_exam_view_compiles_and_contains_mobile_exam_controls(): void
    {
        $viewPath = resource_path('views/student/exams/show.blade.php');
        $source = file_get_contents($viewPath);

        $this->assertIsString($source);
        $this->assertNotSame('', $source);
        $compiled = Blade::compileString($source);

        $this->assertStringContainsString('$exam->assessment?->activity_name ?: $exam->title', $source);
        $this->assertStringContainsString('student-exam-title-mobile', $source);
        $this->assertStringContainsString('student-exam-title-desktop', $source);
        $this->assertStringContainsString('.student-exam-title-mobile { display:inline !important; }', $source);
        $this->assertStringContainsString('.student-exam-title-desktop { display:none !important; }', $source);
        $this->assertStringContainsString('<h2 dir="auto" class="mt-1 text-2xl font-bold">{{ $exam->title }}</h2>', $source);
        $this->assertStringContainsString('data-font-scale="small" aria-pressed="false">A-', $source);
        $this->assertStringContainsString('data-font-scale="normal" aria-pressed="true">A</button>', $source);
        $this->assertStringContainsString('data-font-scale="large" aria-pressed="false">A+', $source);
        $this->assertStringContainsString('niskala_exam_font_scale', $source);
        $this->assertStringContainsString('exam-mobile-actionbar', $source);
        $this->assertStringContainsString('grid-template-columns:repeat(2,minmax(0,1fr))', $source);
        $this->assertStringContainsString('.question-nav-panel:not([open]) { position:fixed;', $source);
        $this->assertStringContainsString('padding-bottom: calc(10rem + env(safe-area-inset-bottom))', $source);
        $this->assertStringContainsString('@media (max-width:1023.98px)', $source);
        $this->assertStringContainsString('.student-exam-page>header.student-topbar .student-topbar-inner {', $source);
        $this->assertStringContainsString('display:flex !important; flex-direction:row !important; flex-wrap:nowrap !important;', $source);
        $this->assertStringContainsString('width:100% !important; max-width:100% !important;', $source);
        $this->assertStringContainsString('align-items:center !important; justify-content:space-between !important; gap:.75rem !important;', $source);
        $this->assertStringContainsString('padding:.75rem 1rem !important;', $source);
        $this->assertStringContainsString('min-width:0 !important; flex:1 1 auto !important; text-align:left !important; overflow:hidden !important;', $source);
        $this->assertStringContainsString('text-overflow:ellipsis !important; white-space:nowrap !important;', $source);
        $this->assertStringContainsString('flex:0 0 auto !important; flex-shrink:0 !important;', $source);
        $this->assertStringContainsString('margin:0 !important; padding:.45rem .7rem !important; white-space:nowrap !important;', $source);
        $this->assertStringContainsString('#exam-app { padding:1rem .85rem 11rem; }', $source);
        $this->assertStringContainsString('.question-nav-panel { position: relative;', $source);
        $this->assertMatchesRegularExpression('/<div class="exam-mobile-actionbar"[^>]*>\\s*<button id="previous-button"[^>]*>Sebelumnya<\\/button>\\s*<button id="next-button"[^>]*>Berikutnya<\\/button>\\s*<div id="mobile-final-actions"[^>]*>.*?<\\/div>\\s*<\\/div>\\s*<details id="question-nav-panel"/s', $source);
        $this->assertSame(1, substr_count($source, 'id="previous-button"'));
        $this->assertSame(1, substr_count($source, 'id="next-button"'));
        $this->assertSame(1, substr_count($source, 'id="question-nav-panel"'));
        $this->assertSame(1, substr_count($source, 'id="doubt-button"'));
        $this->assertStringContainsString('id="question-nav-close"', $source);
        $this->assertStringContainsString('aria-label="Tutup navigasi soal"', $source);
        $this->assertStringContainsString('✕</span> Tutup', $source);
        $this->assertStringContainsString('.exam-workspace { display:grid; grid-template-columns:minmax(0,1fr) minmax(16rem,20rem);', $source);
        $this->assertStringContainsString('.runner-layout { display:contents; }', $source);
        $this->assertStringContainsString('.exam-mobile-actionbar { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); grid-column:1; grid-row:2;', $source);
        $this->assertStringContainsString('.question-nav-panel { grid-column:2; grid-row:1 / span 2;', $source);
        $this->assertStringContainsString('<div class="exam-mobile-actionbar" aria-label="Navigasi ujian">', $source);
        $this->assertStringNotContainsString('exam-mobile-controls', $source);
        $this->assertStringContainsString('@media (max-width: 1023px)', $source);
        $this->assertStringContainsString('.question-nav-panel[open] { position:fixed; inset:0; z-index:152;', $source);
        $this->assertStringContainsString('z-index:150; pointer-events:auto;', $source);
        $this->assertStringContainsString('padding:.75rem 1rem;', $source);
        $this->assertStringContainsString('white-space:nowrap !important;', $source);
        $this->assertStringContainsString('if (questionNavPanel && desktopQuestionNavMode) questionNavPanel.open = true;', $source);
        $this->assertStringContainsString('background:rgb(15 23 42 / 72%)', $source);
        $this->assertStringContainsString('z-index:151;', $source);
        $this->assertStringContainsString('z-[140]', $source);
        $this->assertStringContainsString('if (actionBar) actionBar.inert = false;', $source);
        $this->assertStringContainsString("if (questionNavPanel) questionNavPanel.inert = Boolean(locked) || state.fenceBlocked || state.attemptLocked;", $source);
        $this->assertStringContainsString("if (event.target === questionNavPanel) closeQuestionNavigation()", $source);
        $this->assertStringContainsString("event.key === 'Escape' && questionNavPanel?.open", $source);
        $this->assertStringContainsString("if (panel && window.innerWidth < 1024) panel.open = false", $source);
        $this->assertStringContainsString("button.addEventListener('click', () => { state.current = index; closeQuestionNavigation(); renderQuestion(); });", $source);
        $this->assertStringContainsString('position:fixed', $source);
        $this->assertStringContainsString('id="doubt-button"', $source);
        $this->assertStringContainsString('Petunjuk Persiapan Ujian', $source);
        $this->assertStringContainsString('UJIAN SEMI-ONLINE — PAKAI MODE PESAWAT', $source);
        $this->assertStringContainsString('UJIAN FULL ONLINE — INTERNET TETAP NYALA', $source);
        $this->assertStringContainsString('Nyalakan Mode Pesawat SETELAH soal muncul di layar', $source);
        $this->assertStringContainsString('matikan Mode Pesawat', $source);
        $this->assertStringContainsString('Pastikan Wi-Fi / paket data tetap aktif', $source);
        $this->assertStringContainsString('hingga muncul tanda', $source);
        $this->assertStringContainsString('Pastikan Wi-Fi / paket data tetap aktif', $source);
        $this->assertStringContainsString('navigator.onLine', $source);
        $this->assertStringContainsString("async function probeInternetConnectivity(fetcher = window.fetch.bind(window), timeoutMs = 2500)", $source);
        $this->assertStringContainsString("await fetcher('/up'", $source);
        $this->assertStringContainsString("cache: 'no-store'", $source);
        $this->assertStringContainsString('state.networkOffline = !reachable', $source);
        $this->assertStringContainsString('Mode Pesawat / Offline aktif · Jawaban tersimpan di perangkat', $source);
        $this->assertStringContainsString('function stripStudentAnswerKeyLines(value)', $source);
        $this->assertStringContainsString("function setSemiOnlineOfflineStatus()", $source);
        $this->assertStringContainsString("error.isNetworkError === true", $source);
        $this->assertStringContainsString("text-amber-800", $source);
        $this->assertStringContainsString('border-amber-300 bg-amber-50', $source);
        $this->assertStringContainsString('setSaveStatus(`Heartbeat belum tersambung: ${error.message}. Draft tetap disimpan di perangkat.`, true)', $source);
        $this->assertStringContainsString("if (deliveryMode === 'SEMI_ONLINE' && (state.networkOffline || error.isNetworkError === true)) setSemiOnlineOfflineStatus()", $source);
        $this->assertStringContainsString('readSemiOnlineBundle', $source);
        $this->assertStringContainsString('restoreOfflineBundle', $source);
        $this->assertStringContainsString('integrityHash', $source);
        $this->assertStringContainsString('X-CBT-OFFLINE-RECOVERY', $source);
        $this->assertStringContainsString('Perangkat masih dalam Mode Pesawat / Offline. Matikan Mode Pesawat terlebih dahulu agar jawaban tersimpan ke server, lalu tekan Kumpulkan kembali.', $source);
        $this->assertStringContainsString('Sesi login telah kedaluwarsa. Draft jawaban tetap tersimpan di IndexedDB.', $source);
        $this->assertStringContainsString("window.addEventListener('online'", $source);
        $this->assertStringContainsString("window.addEventListener('offline'", $source);
        $this->assertStringContainsString('Gagal terhubung ke server (perangkat dalam Mode Pesawat / tidak ada internet)', $source);
        $this->assertStringContainsString("credentials: 'same-origin'", $source);
        $this->assertStringContainsString("referrerPolicy: 'strict-origin-when-cross-origin'", $source);
        $this->assertStringContainsString("'Accept': 'application/json'", $source);
        $this->assertStringContainsString("'X-Requested-With': 'XMLHttpRequest'", $source);
        $this->assertStringContainsString("'X-CSRF-TOKEN': csrf", $source);
        $this->assertStringContainsString("'X-XSRF-TOKEN': readXsrfCookie()", $source);
        $this->assertStringContainsString('<meta name="csrf-token" content="{{ csrf_token() }}">', $source);
        $this->assertStringContainsString('networkError.isNetworkError = true', $source);
        $this->assertStringContainsString('const requestOptions = {', $source);
        $this->assertStringContainsString('// Semi-Online starts with the CSRF token rendered by Blade and must not', $source);
        $this->assertStringNotContainsString('if (mutating && !readXsrfCookie()) await refreshCsrfCookie();', $source);
        $this->assertStringContainsString("if (mutating && deliveryMode !== 'SEMI_ONLINE' && !readXsrfCookie())", $source);
        $this->assertStringContainsString("const message = deliveryMode === 'SEMI_ONLINE'", $source);
        $this->assertStringContainsString("error.isNetworkError === true", $source);
        $this->assertStringContainsString("fetch('/sanctum/csrf-cookie'", $source);
        $this->assertStringContainsString("response.status === 419 && mutating", $source);
        $this->assertStringContainsString("else if (response.status === 419 && mutating)", $source);
        $this->assertStringContainsString("if (deliveryMode === 'SEMI_ONLINE') return refreshSameDeviceSession();", $source);
        $this->assertStringContainsString('for (let recoveryAttempt = 0; recoveryAttempt < 3', $source);
        $this->assertStringContainsString('await persistAttemptContext()', $source);
        $this->assertStringContainsString('Token keamanan halaman kedaluwarsa (419 CSRF)', $source);
        $this->assertStringContainsString('401 AUTH_SESSION_REQUIRED', $source);
        $this->assertStringContainsString('Sesi login belum terautentikasi pada API (401)', $source);
        $this->assertStringContainsString('soal teks tetap tersedia.', $source);
        $this->assertStringContainsString('id="exam-image-lightbox"', $source);
        $this->assertStringContainsString('#question-stem img, #question-input img', $source);
        $this->assertStringContainsString('id="download-progress-overlay"', $source);
        $this->assertStringContainsString('.download-progress-overlay.hidden { display:none; }', $source);
        $this->assertStringContainsString('Menghubungkan ke ruang ujian...', $source);
        $this->assertStringContainsString('Sedang mengunduh paket soal & gambar ke perangkat...', $source);
        $this->assertStringContainsString('Menyimpan paket soal agar aman untuk Mode Pesawat...', $source);
        $this->assertStringContainsString('Paket soal siap! Membuka lembar soal...', $source);
        $this->assertStringContainsString('Soal sudah tersimpan di perangkat.', $source);
        $this->assertStringContainsString('Silakan nyalakan Mode Pesawat sekarang untuk fokus mengerjakan.', $source);
        $this->assertStringContainsString("indexedDB.open('niskala_cbt_offline_db', 2)", $source);
        $this->assertStringContainsString('cacheSemiOnlineMedia(data)', $source);
        $this->assertStringContainsString('sha256BlobHex(blob)', $source);
        $this->assertStringContainsString("'COMPLEX_MULTIPLE_CHOICE'].includes(type)", $source);
        $this->assertNotSame('', $compiled);
    }

    public function test_semi_online_mid_exam_reconnect_requires_airplane_mode_until_final_submit_phase(): void
    {
        $exam = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($exam);
        $this->assertStringContainsString('isReadyToSubmitPhase: false', $exam);
        $this->assertStringContainsString('function syncSemiOnlineConnectionGate()', $exam);
        $this->assertStringContainsString('function setReadyToSubmitPhase(ready)', $exam);
        $this->assertStringContainsString('Koneksi Internet Terdeteksi!', $exam);
        $this->assertStringContainsString('Ujian Semi-Online mewajibkan Mode Pesawat aktif selama pengerjaan soal. Aktifkan kembali Mode Pesawat untuk melanjutkan.', $exam);
        $this->assertStringContainsString('Matikan Mode Pesawat Sekarang untuk Sinkronisasi &amp; Kirim Ujian.', $exam);
        $this->assertStringContainsString('Kembali Mengerjakan Soal', $exam);
        $this->assertStringContainsString('!state.isReadyToSubmitPhase', $exam);
        $this->assertStringContainsString('state.readyPhaseSynced', $exam);
        $this->assertStringContainsString('await flushPendingSaves()', $exam);
        $this->assertStringContainsString('if (deliveryMode === \'SEMI_ONLINE\' && !state.isReadyToSubmitPhase)', $exam);
    }

    public function test_semi_online_final_submit_is_available_in_mobile_action_bar_after_recovery(): void
    {
        $exam = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($exam);
        $this->assertStringContainsString('id="next-button"', $exam);
        $this->assertStringContainsString('id="mobile-sync-retry"', $exam);
        $this->assertStringContainsString('id="mobile-final-actions"', $exam);
        $this->assertStringContainsString("? 'Kirim Ujian Sekarang'", $exam);
        $this->assertStringContainsString("submitExam(false);", $exam);
        $this->assertStringContainsString('Nyalakan internet untuk memulihkan sesi dan menyinkronkan jawaban', $exam);
        $this->assertStringContainsString('await refreshSameDeviceSession()', $exam);
        $this->assertStringContainsString('state.allowNavigation = true;', $exam);
        $this->assertStringContainsString('window.clearTimeout(timeoutId)', $exam);
        $this->assertStringContainsString('@media (min-width: 1024px)', $exam);
        $this->assertStringContainsString('id="answer-sync-progress"', $exam);
        $this->assertStringContainsString('id="answer-sync-progress-bar"', $exam);
        $this->assertStringContainsString('Memulihkan sesi &amp; keamanan perangkat...', $exam);
        $this->assertStringContainsString('Mengirim jawaban ke server:', $exam);
        $this->assertStringContainsString('soal tersinkron', $exam);
        $this->assertStringContainsString('Selesai!', $exam);
        $this->assertStringContainsString('jawaban tersinkron ke server (100%)', $exam);
        $this->assertStringContainsString('Tertahan di', $exam);
        $this->assertStringContainsString('Tekan Sinkronkan Ulang', $exam);
        $this->assertStringContainsString("setAttribute('aria-valuenow', String(percent))", $exam);
        $this->assertStringContainsString('.answer-sync-progress { display:none !important; }', $exam);
    }

    public function test_student_exam_option_prefixes_are_removed_before_rendering_beside_option_badges(): void
    {
        $exam = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($exam);
        $this->assertStringContainsString('function stripOptionLetterPrefix(value)', $exam);
        $this->assertStringContainsString('function stripOptionLetterPrefixFromBlocks(blocks)', $exam);
        $this->assertStringContainsString('content.textContent = stripOptionLetterPrefix(optionLabel(option))', $exam);
        $this->assertStringContainsString('stripOptionLetterPrefixFromBlocks(optionBlocks)', $exam);
    }

    public function test_student_execution_answer_key_sanitizer_hides_key_lines_without_mutating_source(): void
    {
        $controller = app(\App\Http\Controllers\Api\V1\ExamAttemptController::class);
        $textMethod = new \ReflectionMethod($controller, 'sanitizeStudentAnswerKeyText');
        $textMethod->setAccessible(true);

        $original = "Pertanyaan pilihan ganda.\nKUNCI: B\nKunci Jawaban: Opsi B";
        $sanitized = $textMethod->invoke($controller, $original);

        $this->assertStringContainsString('Pertanyaan pilihan ganda.', $sanitized);
        $this->assertStringNotContainsString('KUNCI:', $sanitized);
        $this->assertStringNotContainsString('Kunci Jawaban:', $sanitized);
        $this->assertStringContainsString('KUNCI: B', $original);

        $html = '<p>Pertanyaan</p><p>KUNCI: B</p><p>Kunci Jawaban: Opsi B</p>';
        $sanitizedHtml = $textMethod->invoke($controller, $html);
        $this->assertStringContainsString('<p>Pertanyaan</p>', $sanitizedHtml);
        $this->assertStringNotContainsString('KUNCI:', $sanitizedHtml);
        $this->assertStringNotContainsString('Kunci Jawaban:', $sanitizedHtml);

        $blocksMethod = new \ReflectionMethod($controller, 'sanitizeStudentAnswerKeyBlocks');
        $blocksMethod->setAccessible(true);
        $blocks = [
            ['type' => 'paragraph', 'runs' => [['type' => 'text', 'text' => 'KUNCI: B']]],
            ['type' => 'paragraph', 'runs' => [['type' => 'text', 'text' => 'Pertanyaan tetap tampil']]],
        ];
        $safeBlocks = $blocksMethod->invoke($controller, $blocks);
        $this->assertCount(1, $safeBlocks);
        $this->assertSame('Pertanyaan tetap tampil', $safeBlocks[0]['runs'][0]['text']);
        $this->assertSame('KUNCI: B', $blocks[0]['runs'][0]['text']);
    }

    public function test_reverse_proxy_forwarded_headers_and_dynamic_trust_configuration_are_present(): void
    {
        $source = file_get_contents(base_path('bootstrap/app.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString("env('TRUSTED_PROXIES', '*')", $source);
        $this->assertStringContainsString('HEADER_X_FORWARDED_PROTO', $source);
        $this->assertStringContainsString('HEADER_X_FORWARDED_HOST', $source);
        $this->assertStringContainsString('HEADER_X_FORWARDED_PORT', $source);
        $this->assertStringContainsString('StartSession::class', $source);
        $this->assertStringContainsString('PreventRequestForgery::class', $source);
        $this->assertStringContainsString('ValidateCsrfToken::class', $source);
    }

    public function test_student_exam_list_shows_today_mode_notice_and_three_child_friendly_steps(): void
    {
        $viewPath = resource_path('views/student/exams/index.blade.php');
        $source = file_get_contents($viewPath);

        $this->assertIsString($source);
        $compiled = Blade::compileString($source);

        $this->assertStringContainsString('Petunjuk wajib ujian hari ini', $source);
        $this->assertStringContainsString('resolveEffectiveDeliveryMode', $source);
        $this->assertStringContainsString('UJIAN SEMI-ONLINE — PAKAI MODE PESAWAT', $source);
        $this->assertStringContainsString('UJIAN FULL ONLINE — INTERNET TETAP NYALA', $source);
        $this->assertStringContainsString('soal terunduh', $source);
        $this->assertStringContainsString('Setelah soal terlihat di layar', $source);
        $this->assertStringContainsString('Kumpulkan Jawaban', $source);
        $this->assertStringContainsString('Jawaban tersimpan otomatis', $source);
        $this->assertNotSame('', $compiled);
    }

    public function test_student_mobile_theme_uses_emerald_header_rose_logout_and_compact_exam_guides(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/student.blade.php'));
        $profile = file_get_contents(resource_path('views/livewire/student/profile.blade.php'));
        $home = file_get_contents(resource_path('views/student/exams/index.blade.php'));

        $this->assertIsString($layout);
        $this->assertIsString($profile);
        $this->assertIsString($home);
        $this->assertStringContainsString('@media (max-width:1023.98px)', $layout);
        $this->assertStringContainsString('linear-gradient(105deg,#064e3b 0%,#065f46 52%,#115e59 100%)', $layout);
        $this->assertStringContainsString('color:#fff; font-size:.82rem; font-weight:650', $layout);
        $this->assertStringContainsString('color:#a7f3d0; font-size:.68rem', $layout);
        $this->assertStringContainsString('border:2px solid rgba(255,255,255,.82)', $layout);
        $this->assertStringContainsString('student-mobile-logout-button', $profile);
        $this->assertStringContainsString('background:#fff1f2; color:#be123c; border:1px solid #fecdd3', $profile);
        $this->assertStringContainsString('⇥', $profile);
        $this->assertStringContainsString('.student-profile-page .student-password-form button { background:#059669; color:#fff;', $profile);
        $this->assertStringContainsString('student-mobile-guide-details', $home);
        $this->assertStringContainsString('student-mobile-exam-guide', $home);
        $this->assertStringContainsString('Lihat panduan Mode Pesawat / koneksi', $home);
        $this->assertStringContainsString('.student-exams-content form button[type="submit"],.student-exam-card-footer .student-action-button { background:#059669;', $home);
        $this->assertStringContainsString('@media (min-width:1024px)', $home);
    }

    public function test_student_header_and_profile_avatars_are_dimension_locked_against_large_uploads(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/student.blade.php'));
        $stylesheet = file_get_contents(public_path('css/student-portal.css'));
        $profile = file_get_contents(resource_path('views/livewire/student/profile.blade.php'));

        $this->assertIsString($layout);
        $this->assertIsString($stylesheet);
        $this->assertIsString($profile);

        $this->assertStringContainsString('w-9 h-9 min-w-[36px] min-h-[36px] max-w-[36px] max-h-[36px] shrink-0 overflow-hidden rounded-full', $layout);
        $this->assertStringContainsString('w-9 h-9 min-w-[36px] min-h-[36px] max-w-[36px] max-h-[36px] object-cover rounded-full shrink-0 overflow-hidden', $layout);
        $this->assertStringContainsString('.student-topbar-avatar{display:block;flex:0 0 36px;width:36px!important;height:36px!important;', $stylesheet);
        $this->assertStringContainsString('.student-topbar-avatar img{display:block;width:36px!important;height:36px!important;', $stylesheet);
        $this->assertStringContainsString('object-fit:cover;border-radius:9999px;overflow:hidden', $stylesheet);
        $this->assertStringContainsString('width="66" height="66"', $profile);
        $this->assertStringContainsString('max-w-full max-h-full rounded-full object-cover overflow-hidden', $profile);
    }

    public function test_student_exam_view_uses_native_mobile_viewport_and_non_overflowing_header(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">', $view);
        $this->assertStringContainsString('html { width: 100%; max-width: 100%; overflow-x: hidden !important; overflow-y: auto !important;', $view);
        $this->assertStringContainsString('body { width: 100%; max-width: 100%; min-width: 320px; overflow-x: clip !important; overflow-y: visible !important;', $view);
        $this->assertStringContainsString('html.exam-offline-lock { overflow-y: auto !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }', $view);
        $this->assertStringContainsString('body.exam-offline-lock { overflow-y: visible !important; overscroll-behavior-y: none !important; touch-action: pan-y !important; }', $view);
        $this->assertStringContainsString('-webkit-overflow-scrolling: touch;', $view);
        $this->assertStringContainsString('.student-exam-page>header.student-topbar {', $view);
        $this->assertStringContainsString('display:block !important; width:100% !important; max-width:100% !important;', $view);
        $this->assertStringContainsString('box-sizing:border-box !important; overflow:hidden !important; text-align:left !important;', $view);
        $this->assertStringContainsString('.student-exam-page>header.student-topbar .student-topbar-inner {', $view);
        $this->assertStringContainsString('display:flex !important; flex-direction:row !important; flex-wrap:nowrap !important;', $view);
        $this->assertStringContainsString('align-items:center !important; justify-content:space-between !important; gap:.75rem !important;', $view);
        $this->assertStringContainsString('padding:.75rem 1rem !important;', $view);
        $this->assertStringContainsString('min-width:0 !important; flex:1 1 auto !important; text-align:left !important;', $view);
        $this->assertStringContainsString('.student-exam-page>header.student-topbar .student-topbar-inner>div>.text-xs { display:none !important; }', $view);
        $this->assertStringContainsString('text-overflow:ellipsis !important; white-space:nowrap !important;', $view);
        $this->assertStringContainsString('flex:0 0 auto !important; flex-shrink:0 !important;', $view);
        $this->assertStringContainsString('margin:0 !important; padding:.45rem .7rem !important; white-space:nowrap !important;', $view);
    }

    public function test_semi_online_worker_versions_exam_cache_and_cleans_previous_shell_caches(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/StudentExamController.php'));

        $this->assertIsString($controller);
        $this->assertStringContainsString("const CACHE_NAME = 'niskala-cbt-exam-shell-v3';", $controller);
        $this->assertStringContainsString("name.startsWith('niskala-cbt-exam-shell-') && name !== CACHE_NAME", $controller);
        $this->assertStringContainsString("self.addEventListener('install', event => event.waitUntil(self.skipWaiting()));", $controller);
        $this->assertStringContainsString("name.startsWith('niskala-cbt-exam-shell-') && name !== CACHE_NAME", $controller);
        $this->assertStringContainsString('caches.delete(name)', $controller);
        $this->assertStringContainsString('await self.clients.claim();', $controller);
    }

}
