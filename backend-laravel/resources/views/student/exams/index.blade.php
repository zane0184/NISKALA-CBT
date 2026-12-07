@if (request()->routeIs('student.exams.index'))
        @php($tickerMessages = \App\Models\Announcement::activeTickerMessages('SISWA'))
        <div class="student-announcement" role="status" aria-label="Pengumuman madrasah"><strong>INFORMASI</strong><div class="student-announcement-track"><div class="student-announcement-text">@foreach($tickerMessages as $tickerMessage)<span>{{ $tickerMessage }}</span>@endforeach</div></div></div>
        <style>.student-announcement{display:flex;align-items:center;gap:14px;padding:12px max(20px,calc((100% - 1180px)/2));background:#e8f8ef;color:#123b2b;border-bottom:1px solid #c8ead6;font-size:14px;overflow:hidden}.student-announcement>strong{flex:none;border-radius:999px;background:#16794b;color:#fff;padding:6px 10px;font-size:10px;letter-spacing:.08em}.student-announcement-track{min-width:0;overflow:hidden;flex:1}.student-announcement-text{display:flex;width:max-content;gap:48px;white-space:nowrap;animation:student-ticker 30s linear infinite}.student-announcement-text span{display:block}.student-announcement:hover .student-announcement-text{animation-play-state:paused}@keyframes student-ticker{from{transform:translateX(100%)}to{transform:translateX(-100%)}}</style>
    @endif
    <main class="student-main student-exams-content">
        <section class="student-welcome">
            <div class="student-welcome-copy"><span class="student-eyebrow">RUANG BELAJAR DIGITAL</span><h1>Selamat datang, <span dir="auto">{{ $student->name }}</span></h1><p>Semua ujian yang ditugaskan kepadamu ada di sini. Perhatikan jadwal dan pastikan koneksi siap sebelum memulai.</p></div>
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
        <section class="student-stat-grid" aria-label="Ringkasan ujian">
            <article class="student-stat-card"><span class="student-stat-icon">▤</span><span class="student-stat-label">Total ujian</span><strong>{{ $examRows->total() }}</strong><small>Ujian yang ditugaskan</small></article>
            <article class="student-stat-card"><span class="student-stat-icon is-blue">◷</span><span class="student-stat-label">Sedang berjalan</span><strong>{{ $examRows->getCollection()->where('statusLabel', 'Sedang dikerjakan')->count() }}</strong><small>Ujian yang dapat dilanjutkan</small></article>
            <article class="student-stat-card"><span class="student-stat-icon is-green">✓</span><span class="student-stat-label">Selesai</span><strong>{{ $examRows->getCollection()->where('statusLabel', 'Selesai')->count() }}</strong><small>Attempt sudah dikirim</small></article>
        </section>
        @if (session('status'))<div class="student-alert student-alert-success" role="status">{{ session('status') }}</div>@endif
        <div class="student-section-heading"><div><span class="student-eyebrow">UJIAN SAYA</span><h2>Daftar Ujian</h2><p>Pilih ujian untuk melihat petunjuk, token, dan jadwal pelaksanaan.</p></div><span class="student-count-pill">{{ $examRows->total() }} ujian</span></div>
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
                                <a href="{{ route('student.exams.show', $row['exam']->id) }}" class="student-action-button">{{ $row['activeAttempt'] ? 'Lanjutkan ujian' : 'Lihat detail ujian' }} <span aria-hidden="true">→</span></a>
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
