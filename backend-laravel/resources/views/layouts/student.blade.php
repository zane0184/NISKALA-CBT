<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#101b35">
    <title>{{ $schoolProfile?->shortName ?: ($schoolProfile?->name ?: 'CBT Madrasah') }} - Portal Siswa</title>
    <link rel="stylesheet" href="{{ asset('css/student-portal.css') . '?v=20261201-mobile-first' }}">
    @livewireStyles
    <style>
        .student-nav{display:flex;align-items:center;gap:.35rem;flex-wrap:wrap}
        .student-nav-link,.student-nav-logout{white-space:nowrap}
        .student-nav-account{margin-left:.35rem;padding-left:.7rem;border-left:1px solid rgba(255,255,255,.18)}
        .student-mobile-nav{display:none}
        @media(max-width:760px){
            .student-nav{display:none}
            .student-mobile-nav{position:fixed;z-index:1000;inset:auto 0 0;display:flex;justify-content:space-around;gap:.2rem;padding:.55rem .35rem calc(.55rem + env(safe-area-inset-bottom));background:#101b35;box-shadow:0 -5px 20px rgba(16,27,53,.18)}
            .student-mobile-nav a,.student-mobile-nav button{display:flex;flex:1;min-width:0;min-height:48px;flex-direction:column;align-items:center;justify-content:center;gap:.15rem;border:0;border-radius:.65rem;color:#dce6f8;background:transparent;font:inherit;font-size:.68rem;text-decoration:none}
            .student-mobile-nav a.is-active{color:#fff;background:rgba(255,255,255,.14)}
            .student-main{padding-bottom:calc(5.6rem + env(safe-area-inset-bottom))}
        }
    </style>
</head>
<body class="student-portal">
    <header class="student-topbar">
        <div class="student-topbar-inner">
            <a class="student-brand" href="{{ route('student.exams.index') }}" aria-label="Beranda Portal Siswa">
                <span class="student-brand-mark">CM</span>
                <span class="student-brand-copy"><span class="student-brand-school">{{ $schoolProfile?->shortName ?: ($schoolProfile?->name ?: 'CBT Madrasah') }}</span><strong>Portal Siswa</strong></span>
            </a>
            <nav class="student-nav" aria-label="Navigasi Siswa">
                <a href="{{ route('student.exams.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.exams.index')])><span aria-hidden="true">⌂</span> Beranda</a>
                <a href="{{ route('student.classes.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.classes.*')])><span aria-hidden="true">▦</span> Kelas Saya</a>
                <a href="{{ route('student.exams.index', ['tab' => 'grades']) }}" @class(['student-nav-link', 'is-active' => request()->query('tab') === 'grades'])><span aria-hidden="true">▤</span> Rekap Nilai</a>
                <a href="{{ route('student.exams.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.exams.show')])><span aria-hidden="true">✎</span> Ujian</a>
                <a href="{{ route('student.profile') }}" @class(['student-nav-link', 'student-nav-account', 'is-active' => request()->routeIs('student.profile')])><span aria-hidden="true">◎</span> Pengaturan Akun / Profil</a>
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="student-nav-logout" type="submit"><span aria-hidden="true">↗</span> Keluar / Logout</button></form>
            </nav>
        </div>
    </header>
    <main class="student-main">{{ $slot }}</main>
    <nav class="student-mobile-nav" aria-label="Navigasi Siswa Mobile">
        <a href="{{ route('student.exams.index') }}" @class(['is-active' => request()->routeIs('student.exams.index')])><span aria-hidden="true">⌂</span><span>Beranda</span></a>
        <a href="{{ route('student.classes.index') }}" @class(['is-active' => request()->routeIs('student.classes.*')])><span aria-hidden="true">▦</span><span>Kelas Saya</span></a>
        <a href="{{ route('student.exams.index', ['tab' => 'grades']) }}" @class(['is-active' => request()->query('tab') === 'grades'])><span aria-hidden="true">▤</span><span>Nilai</span></a>
        <a href="{{ route('student.exams.index') }}" @class(['is-active' => request()->routeIs('student.exams.show')])><span aria-hidden="true">✎</span><span>Ujian</span></a>
        <a href="{{ route('student.profile') }}" @class(['is-active' => request()->routeIs('student.profile')])><span aria-hidden="true">◎</span><span>Profil</span></a>
        <form method="POST" action="{{ route('logout') }}" style="display:flex;flex:1">@csrf<button type="submit"><span aria-hidden="true">↗</span><span>Keluar</span></button></form>
    </nav>
    <footer class="student-footer"><span>CBT Madrasah</span><span>Ujian yang tertib, aman, dan jujur.</span></footer>
    @livewireScripts
</body>
</html>
