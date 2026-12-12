<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#101b35">
    @php($studentAvatarUser = auth()->user())
    @php($studentAvatarUrl = $studentAvatarUser?->avatar_url)
    @php($schoolProfileForTitle = $schoolProfile ?? app(\App\Services\SchoolProfileResolver::class)->resolve())
    @php($schoolProfile = (object) ['school_name' => data_get($schoolProfileForTitle, 'name') ?: 'NISKALA-CBT', 'name' => data_get($schoolProfileForTitle, 'name'), 'shortName' => data_get($schoolProfileForTitle, 'shortName'), 'logoPath' => data_get($schoolProfileForTitle, 'logoPath'), 'faviconPath' => data_get($schoolProfileForTitle, 'faviconPath')])
    @php($studentBrandingService = app(\App\Services\TenantBrandingService::class))
    @php($studentLogoUrl = $studentBrandingService->publicUrl($schoolProfile->logoPath))
    @php($studentFaviconUrl = route('favicon', ['v' => $schoolProfileForTitle?->updated_at?->timestamp ?? 'fallback-v1'], false))
    <title>{{ $title ?? $pageTitle ?? 'Dashboard' }} — {{ $schoolProfile->school_name ?? 'NISKALA-CBT' }}</title>
    <link rel="icon" type="image/png" href="{{ $studentFaviconUrl }}">
    <link rel="shortcut icon" type="image/png" href="{{ $studentFaviconUrl }}">
    <link rel="stylesheet" href="{{ asset('css/student-portal.css') . '?v=20261211-avatar-size-lock' }}">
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
        .student-sidebar-toggle{order:-1;display:inline-flex;align-items:center;justify-content:center;width:2.65rem;height:2.65rem;border:1px solid rgba(255,255,255,.22);border-radius:.65rem;color:#fff;background:#20365c;cursor:pointer;font-size:1.2rem;line-height:1}.student-sidebar-backdrop{display:none;position:fixed;z-index:1001;inset:4.5rem 0 0;background:rgba(8,15,30,.55)}.student-nav-icon svg{fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        body.student-sidebar-collapsed .student-nav{width:5rem;min-width:5rem;max-width:5rem;overflow-x:hidden}
        body.student-sidebar-collapsed .student-nav-group{border:0;border-top:1px solid rgba(255,255,255,.18);border-radius:0;padding:.25rem 0 0}
        .student-nav-label{display:inline-block}
        body.student-sidebar-collapsed .student-nav-group>summary{display:none!important}
        body.student-sidebar-collapsed .student-nav-label{display:none!important}
        body.student-sidebar-collapsed .student-nav-link,body.student-sidebar-collapsed .student-nav-logout{font-size:0;justify-content:center;padding-inline:0}
        body.student-sidebar-collapsed .student-nav-link span,body.student-sidebar-collapsed .student-nav-logout span{font-size:1rem}
        body.student-sidebar-collapsed .student-nav-group>div form{display:none}
        .student-main{margin-left:17rem}
        body.student-sidebar-collapsed .student-main{margin-left:5rem}
        .student-footer{margin-left:17rem}
        body.student-sidebar-collapsed .student-footer{margin-left:5rem}
        @media(max-width:760px){
            .student-nav{display:none}
            .student-sidebar-toggle{display:inline-flex}
            body.student-sidebar-mobile-open .student-nav{display:flex;position:fixed;z-index:1002;inset:4.5rem auto 0 0;width:17rem;max-width:85vw;flex-direction:column;align-items:stretch;overflow-y:auto;box-shadow:5px 0 20px rgba(16,27,53,.22)}
            body.student-sidebar-mobile-open .student-sidebar-backdrop{display:block}
            body.student-sidebar-mobile-open{overflow:hidden}
            .student-main,.student-footer{margin-left:0}
            .student-mobile-nav{position:fixed;z-index:1000;inset:auto 0 0;display:flex;justify-content:space-around;gap:.2rem;padding:.55rem .35rem calc(.55rem + env(safe-area-inset-bottom));background:#101b35;box-shadow:0 -5px 20px rgba(16,27,53,.18)}
            .student-mobile-nav a,.student-mobile-nav button{display:flex;flex:1;min-width:0;min-height:48px;flex-direction:column;align-items:center;justify-content:center;gap:.15rem;padding-inline:0;border:0;border-radius:.65rem;color:#dce6f8;background:transparent;font:inherit;font-size:.68rem;text-decoration:none}
            .student-mobile-nav a>span:last-child,.student-mobile-nav button>span:last-child{display:block;width:100%;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:center;font-size:10px;line-height:1.1}
            .student-mobile-nav a>span:first-child,.student-mobile-nav button>span:first-child{flex:none;line-height:1}
            .student-mobile-nav a.is-active{color:#fff;background:rgba(255,255,255,.14)}
            .student-main{
                margin-left:0;
                width:100%;
                min-width:0;
                padding:0 1rem calc(5.6rem + env(safe-area-inset-bottom));
                overflow-x:hidden;
            }
            .student-main>*{max-width:100%;min-width:0;margin-left:0;margin-right:0}
            .student-main .student-content,.student-main main,.student-main .mx-auto{max-width:100%}
        }
        @media (max-width:1023.98px) {
            .student-topbar { min-height:56px; background:linear-gradient(105deg,#064e3b 0%,#065f46 52%,#115e59 100%); border-bottom:1px solid rgba(4,120,87,.4); box-shadow:0 5px 16px rgba(6,78,59,.16); }
            .student-topbar-inner { min-height:56px; gap:.65rem; padding:.45rem .9rem; }
            .student-sidebar-toggle,.student-sidebar-backdrop,.student-nav { display:none !important; }
            .student-brand { min-width:0; flex:1 1 auto; display:flex; align-items:center; gap:.65rem; }
            .student-brand-mark { width:2.5rem; height:2.5rem; min-width:2.5rem; display:grid; place-items:center; border:0; border-radius:0; background:transparent; color:inherit; font-weight:900; box-shadow:none; object-fit:contain; }
            .student-brand-copy { min-width:0; display:flex; flex-direction:column; gap:0; line-height:1.15; }
            .student-brand-school { max-width:68vw; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:#fff; font-size:.82rem; font-weight:650; }
            .student-brand-copy strong { font-size:0; font-weight:600; color:#a7f3d0; }
            .student-brand-copy strong::after { content:"Portal Ujian Siswa"; color:#a7f3d0; font-size:.68rem; }
            .student-topbar-avatar { flex:0 0 auto; width:2.35rem; height:2.35rem; border:2px solid rgba(255,255,255,.82); border-radius:50%; background:#d1fae5; color:#065f46; box-shadow:0 0 0 2px rgba(16,185,129,.25); }
            .student-main,.student-footer { margin-left:0 !important; }
            .student-topbar + .student-main { padding-top:.35rem; }
            .student-main { width:100%; min-width:0; padding:0 1rem calc(7rem + env(safe-area-inset-bottom)); overflow-x:hidden; }
            .student-main>* { max-width:100%; min-width:0; margin-left:0; margin-right:0; }
            .student-mobile-nav { position:fixed; z-index:1000; inset:auto 0 0; display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:.15rem; padding:.45rem .35rem calc(.45rem + env(safe-area-inset-bottom)); background:rgba(255,255,255,.95); -webkit-backdrop-filter:blur(14px); backdrop-filter:blur(14px); border-top:1px solid rgba(226,232,240,.8); box-shadow:0 -4px 20px rgba(15,23,42,.06); }
            .student-mobile-nav a { display:flex; min-width:0; min-height:52px; flex-direction:column; align-items:center; justify-content:center; gap:.22rem; padding:.25rem .1rem; border:0; border-radius:.8rem; color:#64748b; background:transparent; text-decoration:none; font:inherit; }
            .student-mobile-nav a>span:first-child { display:grid; place-items:center; width:1.8rem; height:1.8rem; font-size:1.2rem; line-height:1; }
            .student-mobile-nav a>span:last-child { display:block; width:100%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; text-align:center; font-size:.65rem; line-height:1.1; font-weight:650; }
            .student-mobile-nav a.is-active { color:#047857; background:#ecfdf5; }
            .student-mobile-nav .student-mobile-nav-exam { color:#047857; }
            .student-mobile-nav .student-mobile-nav-exam>span:first-child { width:2.2rem; height:2.2rem; border-radius:50%; color:#047857; background:#d1fae5; font-size:1.35rem; }
            .student-mobile-nav .student-mobile-nav-exam.is-active { background:transparent; }
            .student-mobile-nav .student-mobile-nav-exam.is-active>span:first-child { background:#a7f3d0; box-shadow:0 4px 12px rgba(5,150,105,.18); }
            .student-footer { padding-bottom:calc(1rem + env(safe-area-inset-bottom)); }
        }
    </style>
</head>
<body class="student-portal">
    <header class="student-topbar">
        <div class="student-topbar-inner">
            <button type="button" class="student-sidebar-toggle" id="student-sidebar-toggle" aria-controls="student-sidebar" aria-expanded="true" aria-label="Toggle sidebar">☰</button>
            <a class="student-brand" href="{{ route('student.exams.index') }}" aria-label="Beranda Portal Siswa">
                @if($studentLogoUrl)<span style="width: 38px; height: 38px; background: transparent !important; border: none !important; box-shadow: none !important; padding: 0 !important;"><img class="student-brand-mark h-10 w-10 shrink-0 bg-transparent object-contain" src="{{ $studentLogoUrl }}" alt="Logo {{ $schoolProfile->name ?: 'Madrasah' }}" style="width: 38px; height: 38px; max-width: 38px; max-height: 38px; object-fit: contain; background: transparent;"></span>@else<span class="student-brand-mark">CM</span>@endif
                <span class="student-brand-copy"><span class="student-brand-school">{{ ($schoolProfile ?? null)?->shortName ?: (($schoolProfile ?? null)?->name ?: 'CBT Madrasah') }}</span><strong>Portal Siswa</strong></span>
            </a>
            <a href="{{ route('student.profile') }}" data-user-avatar class="student-topbar-avatar w-9 h-9 min-w-[36px] min-h-[36px] max-w-[36px] max-h-[36px] shrink-0 overflow-hidden rounded-full" aria-label="Buka Profil Siswa">
                <img data-avatar-image class="w-9 h-9 min-w-[36px] min-h-[36px] max-w-[36px] max-h-[36px] object-cover rounded-full shrink-0 overflow-hidden" src="{{ $studentAvatarUrl ? $studentAvatarUrl . '?v=' . rawurlencode((string) ($studentAvatarUser?->avatar_path ?? $studentAvatarUser?->updated_at?->timestamp ?? '0')) : '' }}" alt="Foto profil {{ $studentAvatarUser?->name ?? 'Siswa' }}" @if(!$studentAvatarUrl) hidden @endif>
                <span data-avatar-fallback @if($studentAvatarUrl) hidden @endif>{{ strtoupper(substr($studentAvatarUser?->name ?? 'S', 0, 1)) }}</span>
            </a>
            <div class="student-sidebar-backdrop" id="student-sidebar-backdrop" aria-hidden="true"></div>
            <nav class="student-nav" id="student-sidebar" aria-label="Navigasi Siswa">
                <details class="student-nav-group" open><summary>Belajar</summary><div>
                    <a href="{{ route('student.exams.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.exams.index')])><span class="student-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v10h-6v-7H9v7H3z"/></svg></span><span class="student-nav-label">Beranda</span></a>
                    <a href="{{ route('student.classes.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.classes.*')])><span class="student-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg></span><span class="student-nav-label">Kelas Saya</span></a>
                </div></details>
                <details class="student-nav-group" open><summary>Asesmen</summary><div>
                    <a href="{{ route('student.exams.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.exams.*', 'student.results.*')])><span class="student-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m4 16 12-12 4 4L8 20l-4 1z"/></svg></span><span class="student-nav-label">Ujian</span></a>
                    <a href="{{ route('student.grades.index') }}" @class(['student-nav-link', 'is-active' => request()->routeIs('student.grades.*')])><span class="student-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 3h14v18H5zM8 8h8M8 12h8M8 16h5"/></svg></span><span class="student-nav-label">Rekap Nilai</span></a>
                </div></details>
                <details class="student-nav-group" open><summary>Akun</summary><div>
                    <a href="{{ route('student.profile') }}" @class(['student-nav-link', 'student-nav-account', 'is-active' => request()->routeIs('student.profile')])><span class="student-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3"/><circle cx="12" cy="12" r="9"/><path d="M6 19c2-5 10-5 12 0"/></svg></span><span class="student-nav-label">Pengaturan Akun / Profil</span></a>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="student-nav-logout" type="submit"><span class="student-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 17 21 6M12 6h9v9M19 13v6H5V5h6"/></svg></span><span class="student-nav-label">Keluar / Logout</span></button></form>
                </div></details>
            </nav>
        </div>
    </header>
    <div class="student-main">{{ $slot }}</div>
    <nav class="student-mobile-nav" aria-label="Navigasi Siswa Mobile">
        <a href="{{ route('student.exams.index') }}" @class(['is-active' => request()->routeIs('student.exams.index')])><span aria-hidden="true">⌂</span><span>Beranda</span></a>
        <a href="{{ route('student.classes.index') }}" @class(['is-active' => request()->routeIs('student.classes.*')])><span aria-hidden="true">▦</span><span>Kelas Saya</span></a>
        <a class="student-mobile-nav-exam" href="{{ route('student.exams.index') }}" @class(['is-active' => request()->routeIs('student.exams.*', 'student.results.*')])><span aria-hidden="true">✎</span><span>Ujian</span></a>
        <a href="{{ route('student.grades.index') }}" @class(['is-active' => request()->routeIs('student.grades.*')])><span aria-hidden="true">▤</span><span>Nilai</span></a>
        <a href="{{ route('student.profile') }}" @class(['is-active' => request()->routeIs('student.profile')])><span aria-hidden="true">◎</span><span>Profil</span></a>
    </nav>
    <footer class="student-footer"><span>CBT Madrasah</span><span>Ujian yang tertib, aman, dan jujur.</span></footer>
    <script>
        (() => {
            const sidebar = document.getElementById('student-sidebar');
            if (!sidebar) return;
            const toggle = document.getElementById('student-sidebar-toggle');
            const key = 'niskala-student-sidebar-collapsed';
            const backdrop = document.getElementById('student-sidebar-backdrop');
            const mobile = window.matchMedia('(max-width: 760px)');
            const apply = collapsed => {
                document.body.classList.toggle('student-sidebar-collapsed', collapsed);
                if (toggle) {
                    toggle.textContent = '☰';
                    toggle.setAttribute('aria-expanded', String(!collapsed));
                    toggle.setAttribute('aria-label', 'Toggle sidebar');
                }
            };
            const closeMobile = () => document.body.classList.remove('student-sidebar-mobile-open');
            try { apply(localStorage.getItem(key) === '1'); } catch (error) { apply(false); }
            toggle?.addEventListener('click', () => {
                if (mobile.matches) {
                    document.body.classList.toggle('student-sidebar-mobile-open');
                    toggle.setAttribute('aria-expanded', String(document.body.classList.contains('student-sidebar-mobile-open')));
                    return;
                }
                const collapsed = !document.body.classList.contains('student-sidebar-collapsed');
                apply(collapsed);
                try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (error) {}
            });
            backdrop?.addEventListener('click', closeMobile);
            window.addEventListener('keydown', event => { if (event.key === 'Escape') closeMobile(); });
            mobile.addEventListener('change', closeMobile);
            const groups = [...sidebar.querySelectorAll('details.student-nav-group')];
            const activeGroup = groups.find(group => group.querySelector('a.is-active'));
            groups.forEach(group => {
                group.open = group === activeGroup;
                group.addEventListener('toggle', () => {
                    if (group.open) groups.forEach(other => { if (other !== group) other.open = false; });
                });
            });
        })();
        window.addEventListener('user-avatar-updated', event => {
            const avatar = document.querySelector('[data-user-avatar]');
            if (!avatar) return;
            const image = avatar.querySelector('[data-avatar-image]');
            const fallback = avatar.querySelector('[data-avatar-fallback]');
            const url = event.detail?.url ?? null;
            if (url) {
                image.src = url + (url.includes('?') ? '&' : '?') + 'v=' + Date.now();
                image.hidden = false;
                fallback.hidden = true;
            } else {
                image.removeAttribute('src');
                image.hidden = true;
                fallback.hidden = false;
            }
        });
    </script>
    @livewireScripts
</body>
</html>
