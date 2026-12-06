<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#101b35">
    <title>Ujian Saya - CBT Madrasah</title>
    <link rel="stylesheet" href="{{ asset('css/student-portal.css') . '?v=20261201-mobile-first' }}">
</head>
<body class="student-portal">
    <header class="student-topbar">
        <div class="student-topbar-inner">
            <a class="student-brand" href="{{ route('student.exams.index') }}"><span class="student-brand-mark">CM</span><span class="student-brand-copy"><span class="student-brand-school">CBT MADRASAH</span><strong>Portal Siswa</strong></span></a>
            <nav class="student-nav" aria-label="Navigasi Siswa">
                <a href="{{ route('student.exams.index') }}" class="student-nav-link is-active"><span aria-hidden="true">▦</span> Ujian Saya</a>
                <a href="{{ route('student.profile') }}" class="student-nav-link"><span aria-hidden="true">◎</span> Profil Saya</a>
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="student-nav-logout" type="submit"><span aria-hidden="true">↗</span> Keluar</button></form>
            </nav>
        </div>
    </header>
    @if (request()->routeIs('student.exams.index'))
        @php($tickerMessages = \App\Models\Announcement::activeTickerMessages('SISWA'))
        <div class="student-announcement" role="status" aria-label="Pengumuman madrasah"><strong>INFORMASI</strong><div class="student-announcement-track"><div class="student-announcement-text">@foreach($tickerMessages as $tickerMessage)<span>{{ $tickerMessage }}</span>@endforeach</div></div></div>
        <style>.student-announcement{display:flex;align-items:center;gap:14px;padding:12px max(20px,calc((100% - 1180px)/2));background:#e8f8ef;color:#123b2b;border-bottom:1px solid #c8ead6;font-size:14px;overflow:hidden}.student-announcement>strong{flex:none;border-radius:999px;background:#16794b;color:#fff;padding:6px 10px;font-size:10px;letter-spacing:.08em}.student-announcement-track{min-width:0;overflow:hidden;flex:1}.student-announcement-text{display:flex;width:max-content;gap:48px;white-space:nowrap;animation:student-ticker 30s linear infinite}.student-announcement-text span{display:block}.student-announcement:hover .student-announcement-text{animation-play-state:paused}@keyframes student-ticker{from{transform:translateX(100%)}to{transform:translateX(-100%)}}</style>
    @endif
    <main class="student-main">
        <section class="student-welcome">
            <div class="student-welcome-copy"><span class="student-eyebrow">RUANG BELAJAR DIGITAL</span><h1>Selamat datang, <span dir="auto">{{ $student->name }}</span></h1><p>Semua ujian yang ditugaskan kepadamu ada di sini. Perhatikan jadwal dan pastikan koneksi siap sebelum memulai.</p></div>
            <div class="student-welcome-avatar" aria-hidden="true">{{ strtoupper(substr($student->name, 0, 1)) }}</div>
            <div class="student-welcome-orbit" aria-hidden="true"></div>
        </section>
        <section class="student-stat-grid" aria-label="Ringkasan ujian">
            <article class="student-stat-card"><span class="student-stat-icon">▤</span><span class="student-stat-label">Total ujian</span><strong>{{ $examRows->count() }}</strong><small>Ujian yang ditugaskan</small></article>
            <article class="student-stat-card"><span class="student-stat-icon is-blue">◷</span><span class="student-stat-label">Sedang berjalan</span><strong>{{ $examRows->where('statusLabel', 'Sedang dikerjakan')->count() }}</strong><small>Ujian yang dapat dilanjutkan</small></article>
            <article class="student-stat-card"><span class="student-stat-icon is-green">✓</span><span class="student-stat-label">Selesai</span><strong>{{ $examRows->where('statusLabel', 'Selesai')->count() }}</strong><small>Attempt sudah dikirim</small></article>
        </section>
        @if (session('status'))<div class="student-alert student-alert-success" role="status">{{ session('status') }}</div>@endif
        <div class="student-section-heading"><div><span class="student-eyebrow">AKADEMIK</span><h2>Daftar Ujian</h2><p>Pilih ujian untuk melihat petunjuk, token, dan jadwal pelaksanaan.</p></div><span class="student-count-pill">{{ $examRows->count() }} ujian</span></div>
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
    <footer class="student-footer"><span>CBT Madrasah</span><span>Kerjakan dengan jujur dan percaya diri.</span></footer>
</body>
</html>
