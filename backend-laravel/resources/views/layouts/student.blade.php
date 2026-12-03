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
</head>
<body class="student-portal">
    <header class="student-topbar">
        <div class="student-topbar-inner">
            <a class="student-brand" href="{{ route('student.exams.index') }}" aria-label="Beranda Portal Siswa">
                <span class="student-brand-mark">CM</span>
                <span class="student-brand-copy"><span class="student-brand-school">{{ $schoolProfile?->shortName ?: ($schoolProfile?->name ?: 'CBT Madrasah') }}</span><strong>Portal Siswa</strong></span>
            </a>
            <nav class="student-nav" aria-label="Navigasi Siswa">
                <a href="{{ route('student.exams.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.exams.*') || request()->routeIs('student.results.*')])><span aria-hidden="true">▦</span> Ujian Saya</a>
                <a href="{{ route('student.profile') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.profile')])><span aria-hidden="true">◎</span> Profil Saya</a>
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="student-nav-logout" type="submit"><span aria-hidden="true">↗</span> Keluar</button></form>
            </nav>
        </div>
    </header>
    <main class="student-main">{{ $slot }}</main>
    <footer class="student-footer"><span>CBT Madrasah</span><span>Ujian yang tertib, aman, dan jujur.</span></footer>
    @livewireScripts
</body>
</html>
