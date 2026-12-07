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
        .student-topbar-inner{display:flex;align-items:center;justify-content:space-between;gap:1rem}
        .student-nav{position:fixed;z-index:900;inset:4.5rem auto 0 0;width:17rem;display:flex;flex-direction:column;align-items:stretch;flex-wrap:nowrap;gap:.5rem;padding:1rem;background:#101b35;box-shadow:5px 0 20px rgba(16,27,53,.12);overflow-y:auto;transition:width .2s ease}
        .student-nav-group{border:1px solid rgba(255,255,255,.12);border-radius:.8rem;padding:.35rem}
        .student-nav-group>summary{padding:.55rem .65rem;color:#9eb3d5;font-size:.7rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase;cursor:pointer}
        .student-nav-group>div{display:grid;gap:.2rem}
        .student-nav-link,.student-nav-logout{display:flex;align-items:center;gap:.7rem;padding:.75rem .8rem;border-radius:.65rem;color:#dce6f8;text-decoration:none;background:transparent;border:0;text-align:left}
        .student-nav-link.is-active{background:rgba(255,255,255,.14);color:#fff}
        .student-sidebar-toggle{border:1px solid rgba(255,255,255,.22);border-radius:.65rem;padding:.55rem .75rem;color:#fff;background:#20365c;font-size:.78rem;font-weight:700;cursor:pointer}
        body.student-sidebar-collapsed .student-nav{width:5rem}
        body.student-sidebar-collapsed .student-nav-group{border:0;border-top:1px solid rgba(255,255,255,.18);border-radius:0;padding:.25rem 0 0}
        body.student-sidebar-collapsed .student-nav-group>summary{height:1px;padding:0;font-size:0;overflow:hidden}
        body.student-sidebar-collapsed .student-nav-link,body.student-sidebar-collapsed .student-nav-logout{font-size:0;justify-content:center}
        body.student-sidebar-collapsed .student-nav-link span,body.student-sidebar-collapsed .student-nav-logout span{font-size:1rem}
        body.student-sidebar-collapsed .student-nav-group>div form{display:none}
        .student-main{margin-left:17rem}
        body.student-sidebar-collapsed .student-main{margin-left:5rem}
        .student-footer{margin-left:17rem}
        body.student-sidebar-collapsed .student-footer{margin-left:5rem}
        @media(max-width:760px){
            .student-nav{display:none}
            .student-sidebar-toggle{display:none}
            .student-main,.student-footer{margin-left:0}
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
            <button type="button" class="student-sidebar-toggle" id="student-sidebar-toggle" aria-controls="student-sidebar" aria-expanded="true">Minimize menu</button>
            <nav class="student-nav" id="student-sidebar" aria-label="Navigasi Siswa">
                <details class="student-nav-group" open><summary>Belajar</summary><div>
                    <a href="{{ route('student.exams.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.exams.index')])><span aria-hidden="true">⌂</span> Beranda</a>
                    <a href="{{ route('student.classes.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.classes.*')])><span aria-hidden="true">▦</span> Kelas Saya</a>
                </div></details>
                <details class="student-nav-group" open><summary>Asesmen</summary><div>
                    <a href="{{ route('student.exams.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.exams.*', 'student.results.*')])><span aria-hidden="true">✎</span> Ujian</a>
                    <a href="{{ route('student.grades.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.grades.*')])><span aria-hidden="true">▤</span> Rekap Nilai</a>
                </div></details>
                <details class="student-nav-group" open><summary>Akun</summary><div>
                    <a href="{{ route('student.profile') }}" @class(['student-nav-link', 'student-nav-account', 'is-active' => request()->routeIs('student.profile')])><span aria-hidden="true">◎</span> Pengaturan Akun / Profil</a>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="student-nav-logout" type="submit"><span aria-hidden="true">↗</span> Keluar / Logout</button></form>
                </div></details>
            </nav>
        </div>
    </header>
    <main class="student-main">{{ $slot }}</main>
    <nav class="student-mobile-nav" aria-label="Navigasi Siswa Mobile">
        <a href="{{ route('student.exams.index') }}" @class(['is-active' => request()->routeIs('student.exams.index')])><span aria-hidden="true">⌂</span><span>Beranda</span></a>
        <a href="{{ route('student.classes.index') }}" @class(['is-active' => request()->routeIs('student.classes.*')])><span aria-hidden="true">▦</span><span>Kelas Saya</span></a>
        <a href="{{ route('student.grades.index') }}" @class(['is-active' => request()->routeIs('student.grades.*')])><span aria-hidden="true">▤</span><span>Nilai</span></a>
        <a href="{{ route('student.exams.index') }}" @class(['is-active' => request()->routeIs('student.exams.*', 'student.results.*')])><span aria-hidden="true">✎</span><span>Ujian</span></a>
        <a href="{{ route('student.profile') }}" @class(['is-active' => request()->routeIs('student.profile')])><span aria-hidden="true">◎</span><span>Profil</span></a>
        <form method="POST" action="{{ route('logout') }}" style="display:flex;flex:1">@csrf<button type="submit"><span aria-hidden="true">↗</span><span>Keluar</span></button></form>
    </nav>
    <footer class="student-footer"><span>CBT Madrasah</span><span>Ujian yang tertib, aman, dan jujur.</span></footer>
    <script>
        (() => {
            const sidebar = document.getElementById('student-sidebar');
            if (!sidebar) return;
            const groups = [...sidebar.querySelectorAll('details.student-nav-group')];
            const activeGroup = groups.find(group => group.querySelector('a.is-active'));
            groups.forEach(group => {
                group.open = group === activeGroup;
                group.addEventListener('toggle', () => {
                    if (group.open) groups.forEach(other => { if (other !== group) other.open = false; });
                });
            });
        })();
    </script>
    @livewireScripts
</body>
</html>
