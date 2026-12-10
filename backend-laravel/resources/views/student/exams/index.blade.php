@if (request()->routeIs('student.exams.index'))
        @php($tickerMessages = \App\Models\Announcement::activeTickerMessages('SISWA'))
        <div class="student-announcement" role="status" aria-label="Pengumuman madrasah"><strong>INFORMASI</strong><div class="student-announcement-track"><div class="student-announcement-text">@foreach($tickerMessages as $tickerMessage)<span>{{ $tickerMessage }}</span>@endforeach</div></div></div>
        <style>.student-announcement{display:flex;align-items:center;gap:14px;padding:12px max(20px,calc((100% - 1180px)/2));background:#e8f8ef;color:#123b2b;border-bottom:1px solid #c8ead6;font-size:14px;overflow:hidden}.student-announcement>strong{flex:none;border-radius:999px;background:#16794b;color:#fff;padding:6px 10px;font-size:10px;letter-spacing:.08em}.student-announcement-track{min-width:0;overflow:hidden;flex:1}.student-announcement-text{display:flex;width:max-content;gap:48px;white-space:nowrap;animation:student-ticker 30s linear infinite}.student-announcement-text span{display:block}.student-announcement:hover .student-announcement-text{animation-play-state:paused}@keyframes student-ticker{from{transform:translateX(100%)}to{transform:translateX(-100%)}}</style>
    @endif
    <main class="student-main student-exams-content">
        <section class="student-welcome">
            <div class="student-welcome-copy"><span class="student-eyebrow">RUANG BELAJAR DIGITAL</span><h1>Selamat datang, <span dir="auto">{{ $student->name }}</span></h1><p>Semua ujian yang ditugaskan kepadamu ada di sini. Perhatikan jadwal dan pastikan koneksi siap sebelum memulai.</p><a href="#student-exam-list" class="student-mobile-hero-cta">Lihat daftar ujian <span aria-hidden="true">→</span></a></div>
            <div class="student-welcome-avatar" aria-label="Foto profil {{ $student->name }}">
                @if (filled($student->avatar_path))
                    <img src="{{ \Illuminate\Support\Facades\Storage::url($student->avatar_path) }}" alt="Foto {{ $student->name }}" class="h-full w-full rounded-full object-cover">
                @else
                    {{ strtoupper(substr($student->name, 0, 1)) }}
                @endif
            </div>
            @if (filled($student->bio_status))
                <p class="student-welcome-status">{{ $student->bio_status }}</p>
            @endif
            <div class="student-welcome-orbit" aria-hidden="true"></div>
        </section>
        @php($todayExamRows = $examRows->getCollection()->filter(function ($row) {
            $start = $row['exam']->start_at;
            $end = $row['exam']->end_at;
            return $start && $start->lte(now()->endOfDay()) && (!$end || $end->gte(now()->startOfDay()));
        }))
        @if ($todayExamRows->isNotEmpty())
            <section class="mb-6 space-y-4 rounded-2xl border-2 border-amber-400 bg-amber-50 p-4 shadow-sm sm:p-5" aria-label="Petunjuk wajib ujian hari ini">
                <div><span class="inline-flex rounded-full bg-amber-700 px-3 py-1 text-xs font-black tracking-wide text-white">PENTING — BACA SEBELUM UJIAN</span>
                    <h2 class="mt-2 text-xl font-extrabold text-amber-950">Ada ujian hari ini. Yuk, siapkan perangkatmu!</h2>
                    <p class="mt-1 text-sm text-amber-900">Perhatikan cara internet yang benar untuk setiap ujian. Ikuti langkahnya satu per satu.</p></div>
                @foreach ($todayExamRows as $todayRow)
                    @php($todayDeliveryMode = $todayRow['participant']->resolveEffectiveDeliveryMode($todayRow['exam']))
                    <article class="rounded-xl border border-amber-200 bg-white p-4"><h3 class="font-extrabold text-slate-900">{{ $todayRow['exam']->title }}</h3><details class="student-mobile-guide-details"><summary>Lihat panduan Mode Pesawat / koneksi</summary>
                        @if ($todayDeliveryMode === 'SEMI_ONLINE')
                            <span class="mt-2 inline-flex rounded-lg bg-red-700 px-3 py-2 text-sm font-black text-white">UJIAN SEMI-ONLINE — PAKAI MODE PESAWAT</span>
                            <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm leading-relaxed text-slate-800">
                                <li><strong>Langkah 1:</strong> Biarkan internet menyala sekarang, lalu klik <strong>Masuk / Mulai Ujian</strong> agar soal terunduh ke perangkat.</li>
                                <li><strong>Langkah 2:</strong> <strong>Nyalakan Mode Pesawat SETELAH soal muncul di layar.</strong> Jangan nyalakan sebelum soal terlihat! Lalu kerjakan soal sampai selesai.</li>
                                <li><strong>Langkah 3:</strong> Setelah selesai menjawab semua soal, <strong>matikan Mode Pesawat</strong> agar internet menyala kembali, lalu tekan <strong>Kumpulkan Jawaban</strong>.</li>
                            </ol>
                        @else
                            <span class="mt-2 inline-flex rounded-lg bg-blue-800 px-3 py-2 text-sm font-black text-white">UJIAN FULL ONLINE — INTERNET TETAP NYALA</span>
                            <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm leading-relaxed text-slate-800">
                                <li><strong>Langkah 1:</strong> Pastikan Wi-Fi / paket data tetap aktif. <strong>Jangan nyalakan Mode Pesawat.</strong></li>
                                <li><strong>Langkah 2:</strong> Kerjakan semua soal sampai selesai. Jawaban tersimpan otomatis.</li>
                                <li><strong>Langkah 3:</strong> Tekan <strong>Kumpulkan Jawaban</strong> di akhir ujian hingga muncul tanda <strong>Ujian Selesai</strong>.</li>
                            </ol>
                        @endif
                        </details>
                    </article>
                @endforeach
            </section>
        @endif
        <section class="student-stat-grid" aria-label="Ringkasan ujian">
            <article class="student-stat-card"><span class="student-stat-icon">▤</span><span class="student-stat-label">Total ujian</span><strong>{{ $examRows->total() }}</strong><small>Ujian yang ditugaskan</small></article>
            <article class="student-stat-card"><span class="student-stat-icon is-blue">◷</span><span class="student-stat-label">Sedang berjalan</span><strong>{{ $examRows->getCollection()->where('statusLabel', 'Sedang dikerjakan')->count() }}</strong><small>Ujian yang dapat dilanjutkan</small></article>
            <article class="student-stat-card"><span class="student-stat-icon is-green">✓</span><span class="student-stat-label">Selesai</span><strong>{{ $examRows->getCollection()->where('statusLabel', 'Selesai')->count() }}</strong><small>Attempt sudah dikirim</small></article>
        </section>
        @if (session('status'))<div class="student-alert student-alert-success" role="status">{{ session('status') }}</div>@endif
        <div class="student-section-heading" id="student-exam-list"><div><span class="student-eyebrow">UJIAN SAYA</span><h2>Daftar Ujian</h2><p>Pilih ujian untuk melihat petunjuk, token, dan jadwal pelaksanaan.</p></div><span class="student-count-pill">{{ $examRows->total() }} ujian</span></div>
        <form method="GET" action="{{ route('student.exams.index') }}" class="mb-6 space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
            <div class="flex flex-wrap gap-2" role="tablist" aria-label="Kategori ujian">
                <a href="{{ route('student.exams.index', array_merge(request()->except('page'), ['tab' => 'active'])) }}" class="rounded-full px-4 py-2 text-sm font-semibold {{ ($tab ?? 'active') === 'active' ? 'bg-blue-700 text-white' : 'bg-slate-100 text-slate-700' }}">Ujian Aktif &amp; Terjadwal</a>
                <a href="{{ route('student.exams.index', array_merge(request()->except('page'), ['tab' => 'history'])) }}" class="rounded-full px-4 py-2 text-sm font-semibold {{ ($tab ?? 'active') === 'history' ? 'bg-blue-700 text-white' : 'bg-slate-100 text-slate-700' }}">Riwayat &amp; Selesai</a>
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                <label class="text-sm font-medium text-slate-700">Tahun Ajaran
                    <select name="academic_year" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Semua tahun</option>@foreach(($yearOptions ?? []) as $year)<option value="{{ $year->id }}" @selected((string)($selectedYear ?? '') === (string)$year->id)>{{ $year->name }}</option>@endforeach</select>
                </label>
                <label class="text-sm font-medium text-slate-700">Semester
                    <select name="semester" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Semua semester</option>@foreach(($semesterOptions ?? []) as $semester)<option value="{{ $semester->id }}" @selected((string)($selectedSemester ?? '') === (string)$semester->id)>{{ $semester->term }}</option>@endforeach</select>
                </label>
                <label class="text-sm font-medium text-slate-700 sm:col-span-2">Cari ujian / mata pelajaran
                    <input type="search" name="q" value="{{ $search ?? '' }}" placeholder="Ketik nama ujian atau mapel..." class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                </label>
            </div>
            <input type="hidden" name="tab" value="{{ $tab ?? 'active' }}">
            <div class="flex justify-end"><button type="submit" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Terapkan filter</button></div>
        </form>
        @if ($examRows->isEmpty())
            <section class="student-empty-state"><div class="student-empty-icon">▤</div><h3>Belum ada ujian yang ditugaskan</h3><p>Jika menurut Guru kamu sudah mendapat tugas ujian, silakan hubungi Guru atau Admin Madrasah.</p></section>
        @else
            <div class="student-exam-grid">
                @foreach ($examRows as $row)
                    <article class="student-exam-card">
                        <div class="student-exam-card-top"><span class="student-exam-subject">{{ $row['exam']->assessment?->subject?->name ?? 'Mata pelajaran' }}</span><span class="student-status-pill {{ $row['activeAttempt'] ? 'is-running' : ($row['statusLabel'] === 'Selesai' ? 'is-done' : '') }}">{{ $row['statusLabel'] }}</span></div>
                        <h3 dir="auto">{{ $row['exam']->title }}</h3>
                        @php($rowDeliveryMode = $row['participant']->resolveEffectiveDeliveryMode($row['exam']))
                        <details class="student-mobile-exam-guide mt-3"><summary>Panduan Mode Pesawat / koneksi</summary><div class="mt-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                            @if ($rowDeliveryMode === 'SEMI_ONLINE')
                                <span class="inline-flex rounded-lg bg-red-700 px-3 py-2 text-xs font-black text-white">UJIAN SEMI-ONLINE — PAKAI MODE PESAWAT</span>
                                <ol class="mt-2 list-decimal space-y-1 pl-5 text-xs leading-relaxed text-slate-700">
                                    <li>Internet tetap menyala, lalu klik <strong>Masuk / Mulai Ujian</strong> sampai soal terunduh.</li>
                                    <li>Setelah soal terlihat di layar, baru nyalakan <strong>Mode Pesawat</strong>. Kerjakan sampai selesai.</li>
                                    <li>Setelah selesai, matikan Mode Pesawat lalu tekan <strong>Kumpulkan Jawaban</strong>.</li>
                                </ol>
                            @else
                                <span class="inline-flex rounded-lg bg-blue-800 px-3 py-2 text-xs font-black text-white">UJIAN FULL ONLINE — INTERNET TETAP NYALA</span>
                                <ol class="mt-2 list-decimal space-y-1 pl-5 text-xs leading-relaxed text-slate-700">
                                    <li>Wi-Fi / paket data harus tetap aktif. Jangan nyalakan Mode Pesawat.</li>
                                    <li>Kerjakan semua soal sampai selesai; jawaban tersimpan otomatis.</li>
                                    <li>Tekan <strong>Kumpulkan Jawaban</strong> sampai muncul tanda <strong>Ujian Selesai</strong>.</li>
                                </ol>
                            @endif
                        </div></details>
                        <div class="student-exam-meta">
                            <div><span>Mulai</span><strong>{{ optional($row['exam']->start_at)->format('d M Y · H:i') }} WIB</strong></div>
                            <div><span>Selesai</span><strong>{{ optional($row['exam']->end_at)->format('d M Y · H:i') }} WIB</strong></div>
                            <div><span>Durasi</span><strong>{{ ceil($row['exam']->duration_seconds / 60) }} menit</strong></div>
                            <div><span>Percobaan</span><strong>{{ $row['attemptCount'] }} / {{ $row['attemptLimit'] }}</strong></div>
                        </div>
                        @if ($row['exam']->isLocked() && $row['exam']->require_token)
                            <div class="student-token-panel" aria-label="Token ujian"><div class="student-token-heading"><span aria-hidden="true">▣</span> TOKEN UJIAN</div>
                                @if (filled($row['exam']->token))
                                    <div class="student-token-value">{{ $row['exam']->token }}</div><p>Token dibuat otomatis saat Guru menerbitkan ujian. Token akan digunakan otomatis ketika kamu memulai ujian.</p>
                                @else
                                    <div class="student-token-pending">Token belum tersedia</div><p>Ujian sudah diterbitkan, tetapi token belum tercatat. Hubungi Guru untuk pemeriksaan.</p>
                                @endif
                            </div>
                        @endif
                        <div class="student-exam-card-footer"><span class="student-exam-footnote">{{ $row['exam']->timezone ?: 'Waktu server madrasah' }}</span>
                            @if ($row['canOpen'])
                                <a href="{{ route('student.exams.show', $row['exam']->id) }}" data-student-exam-detail data-offline-attempt-id="{{ $row['activeAttempt']?->id ?? '' }}" class="student-action-button">{{ $row['activeAttempt'] ? 'Lanjutkan ujian' : 'Lihat detail ujian' }} <span aria-hidden="true">→</span></a>
                            @elseif ($row['resultAvailable'] && $row['latestAttempt'])
                                <a href="{{ route('student.results.show', $row['latestAttempt']->id) }}" class="student-action-button is-result">Lihat hasil ujian <span aria-hidden="true">→</span></a>
                            @else
                                <button disabled class="student-action-button is-disabled">Belum dapat dikerjakan</button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
        <p class="student-time-note"><span aria-hidden="true">◷</span> Jadwal resmi dan batas waktu mengikuti waktu server madrasah (WIB).</p>
    </main>
<style>
    @media (max-width:1023.98px) {
        .student-mobile-guide-details>summary,.student-mobile-exam-guide>summary { cursor:pointer; color:#047857; font-size:.78rem; font-weight:750; list-style:none; }
        .student-mobile-guide-details>summary::-webkit-details-marker,.student-mobile-exam-guide>summary::-webkit-details-marker { display:none; }
        .student-mobile-guide-details>summary::before,.student-mobile-exam-guide>summary::before { content:"+ "; font-weight:900; }
        .student-mobile-guide-details[open]>summary::before,.student-mobile-exam-guide[open]>summary::before { content:"− "; }
        .student-mobile-guide-details>summary { margin-top:.65rem; padding:.45rem 0; }
        .student-mobile-exam-guide { padding:.55rem .7rem; border:1px solid #d1fae5; border-radius:.75rem; background:#f0fdf4; }
        .student-exams-content form button[type="submit"],.student-exam-card-footer .student-action-button { background:#059669; border-color:#047857; color:#fff; box-shadow:0 1px 3px rgba(5,150,105,.16); }
        .student-exams-content form button[type="submit"]:hover,.student-exam-card-footer .student-action-button:hover { background:#047857; }
        .student-exam-card-footer .student-action-button.is-disabled { background:#e2e8f0; border-color:#cbd5e1; color:#64748b; }
    }
    @media (min-width:1024px) {
        .student-mobile-guide-details>summary,.student-mobile-exam-guide>summary { display:none; }
        .student-mobile-guide-details:not([open]) > :not(summary),.student-mobile-exam-guide:not([open]) > :not(summary) { display:block; }
    }
</style>
<script>
    (() => {
        const offlineMessage = 'Matikan Mode Pesawat terlebih dahulu sebelum masuk ke ruang ujian agar soal dapat diunduh ke HP.';

        function hasSavedBundle(attemptId) {
            return new Promise(resolve => {
                if (!window.indexedDB || !attemptId) return resolve(false);
                const request = indexedDB.open('niskala_cbt_offline_db', 1);
                request.onupgradeneeded = () => {
                    const db = request.result;
                    if (!db.objectStoreNames.contains('bundles')) db.createObjectStore('bundles', { keyPath: 'key' });
                    if (!db.objectStoreNames.contains('answers')) db.createObjectStore('answers', { keyPath: 'key' });
                };
                request.onerror = () => resolve(false);
                request.onsuccess = () => {
                    const db = request.result;
                    if (!db.objectStoreNames.contains('bundles')) {
                        db.close();
                        return resolve(false);
                    }
                    const transaction = db.transaction(['bundles'], 'readonly');
                    const lookup = transaction.objectStore('bundles').get(String(attemptId));
                    lookup.onsuccess = () => {
                        const found = Boolean(lookup.result && lookup.result.bundle);
                        db.close();
                        resolve(found);
                    };
                    lookup.onerror = () => {
                        db.close();
                        resolve(false);
                    };
                };
            });
        }

        document.addEventListener('click', async event => {
            const link = event.target.closest('a[data-student-exam-detail]');
            if (!link || navigator.onLine !== false) return;

            event.preventDefault();
            const attemptId = link.dataset.offlineAttemptId || '';
            if (!attemptId || !await hasSavedBundle(attemptId)) {
                window.alert(offlineMessage);
                return;
            }

            window.location.assign(link.href);
        });
    })();
</script>
