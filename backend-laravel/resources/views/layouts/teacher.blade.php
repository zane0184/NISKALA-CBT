<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    @php($teacherAvatarUser = auth()->user())
    @php($teacherAvatarUrl = $teacherAvatarUser?->avatar_url)
    @php($schoolProfileForTitle = app(\App\Services\TenantBrandingService::class)->currentSchoolProfile())
    @php($schoolProfile = (object) ['school_name' => data_get($schoolProfileForTitle, 'name') ?: 'NISKALA-CBT'])
    <title>{{ $title ?? $pageTitle ?? 'Dashboard' }} — {{ $schoolProfile->school_name ?? 'NISKALA-CBT' }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        emerald: {
                            50: '#E6F4F1',
                            100: '#D0EAE4',
                            500: '#10B981',
                            600: '#0F8B72',
                            700: '#0B6B58',
                            900: '#053B30',
                        },
                        navy: {
                            800: '#1E3452',
                            900: '#14243A',
                            950: '#0D1827',
                        },
                        contentBg: '#F7F9FB',
                        cardBorder: '#E4E9EF',
                        textPrimary: '#172536',
                        textSecondary: '#68778A',
                    }
                }
            }
        }
    </script>
    <style>
        :root {
            color-scheme: light dark;
            --page: #f4f7f6;
            --surface: #ffffff;
            --surface-soft: #edf4f1;
            --text: #172b25;
            --muted: #62736d;
            --border: #dce7e1;
            --nav: #103b30;
            --nav-soft: #194d3e;
            --accent: #0b8063;
            --accent-strong: #08664f;
            --accent-text: #ffffff;
            --warning-bg: #fff8e6;
            --warning-text: #805b16;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --page: #101a17;
                --surface: #182622;
                --surface-soft: #20332d;
                --text: #e6f1ec;
                --muted: #a7bbb1;
                --border: #31483e;
                --nav: #0b211b;
                --nav-soft: #17372c;
                --accent: #38b58d;
                --accent-strong: #55c9a0;
                --accent-text: #08251c;
                --warning-bg: #3a301d;
                --warning-text: #f1d18a;
            }
        }
        html, body { min-height: 100%; }
        body { margin: 0; background: var(--page); color: var(--text); font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        .teacher-layout-content .bg-white { color: #0f172a; }
        .teacher-layout-content .bg-white :where(h1,h2,h3,h4,p,label,li,dt,dd,th,td) { color: inherit; }
        .portal-card { background: var(--surface); border: 1px solid var(--border); border-radius: 1rem; }
        .portal-soft { background: var(--surface-soft); }
        .portal-muted { color: var(--muted); }
        .portal-border { border-color: var(--border); }
        .portal-nav { background: var(--nav); color: #edf8f3; }
        .portal-nav-link { display:flex; align-items:center; gap:.75rem; border-radius:.75rem; padding:.7rem .85rem; color:#d3e6dd; transition:background .15s ease; }
        .portal-nav-link:hover, .portal-nav-link.active { background:var(--nav-soft); color:#fff; }
        .portal-nav-link.active { box-shadow:inset 3px 0 0 var(--accent); font-weight:700; }
        .portal-disabled { display:flex; align-items:center; justify-content:space-between; gap:.5rem; padding:.7rem .85rem; border-radius:.75rem; color:#93aaa0; cursor:not-allowed; }
        .portal-input { width:100%; border:1px solid var(--border); border-radius:.7rem; padding:.7rem .85rem; background:var(--surface); color:var(--text); }
        .portal-button { display:inline-flex; align-items:center; justify-content:center; border-radius:.7rem; padding:.7rem 1rem; background:var(--accent); color:var(--accent-text); font-weight:700; }
        .portal-button:hover { background:var(--accent-strong); }
        .portal-badge { display:inline-flex; align-items:center; border-radius:999px; padding:.2rem .6rem; background:var(--surface-soft); color:var(--text); font-size:.75rem; font-weight:700; }
        .portal-warning { border:1px solid var(--border); background:var(--warning-bg); color:var(--warning-text); border-radius:.85rem; padding:.85rem 1rem; }
        .portal-table th { color:var(--muted); font-size:.72rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; }
        .portal-table th, .portal-table td { border-bottom:1px solid var(--border); padding:.85rem .75rem; text-align:left; vertical-align:top; }
        summary { list-style:none; }
        .teacher-sidebar { width:18rem; transition:width .2s ease; }
        .teacher-layout-content { margin-left:18rem; transition:margin-left .2s ease; }
        body.teacher-sidebar-collapsed .teacher-layout-content { margin-left:5rem; }
        .teacher-sidebar[data-collapsed="true"] { width:5rem; min-width:5rem; max-width:5rem; flex-basis:5rem; overflow-x:hidden; }
        .teacher-sidebar[data-collapsed="true"] .teacher-brand { justify-content:center; padding-left:.75rem; padding-right:.75rem; }
        .teacher-sidebar-group { margin:.35rem 0; }
        .teacher-sidebar-group > summary { cursor:pointer; padding:.65rem .8rem; color:#a8c8bb; font-size:.68rem; font-weight:800; letter-spacing:.12em; text-transform:uppercase; }
        .teacher-sidebar-group > summary::after { content:"⌄"; float:right; }
        .teacher-sidebar-group[open] > summary::after { content:"⌃"; }
        .teacher-sidebar[data-collapsed="true"] .teacher-sidebar-group { border-top:1px solid rgba(255,255,255,.14); border-radius:0; padding-top:.25rem; }
        .teacher-sidebar[data-collapsed="true"] .teacher-sidebar-group > summary { overflow:hidden; height:1px; padding:0; font-size:0; }
        .teacher-sidebar[data-collapsed="true"] .teacher-sidebar-group > summary::after { display:none; }
        .teacher-sidebar[data-collapsed="true"] nav > p, .teacher-sidebar[data-collapsed="true"] form { display:none; }
        .teacher-sidebar[data-collapsed="true"] .portal-nav-link { justify-content:center; font-size:0; padding:.8rem; }
        .teacher-sidebar[data-collapsed="true"] .portal-nav-link > span:first-child { font-size:1rem; }
        .teacher-sidebar[data-collapsed="true"] .portal-nav-link > span:not(:first-child) { display:none; }
        .teacher-sidebar[data-collapsed="true"] .portal-disabled, .teacher-sidebar[data-collapsed="true"] .teacher-brand-copy, .teacher-sidebar[data-collapsed="true"] .teacher-account { display:none; }
        .teacher-sidebar[data-collapsed="true"] .teacher-sidebar-group > div { display:block; }
        .teacher-sidebar-toggle { border:1px solid var(--border); border-radius:.65rem; padding:.45rem .7rem; font-size:.8rem; font-weight:700; color:var(--text); background:var(--surface); }
        .teacher-sidebar-mobile-backdrop { display:none; }
        @media(max-width:767px) {
            .teacher-sidebar { width:18rem; }
            .teacher-layout-content { margin-left:0; }
            body.teacher-sidebar-mobile-open .teacher-sidebar { display:flex; position:fixed; inset:0 auto 0 0; z-index:50; width:18rem; max-width:85vw; overflow-y:auto; }
            body.teacher-sidebar-mobile-open .teacher-sidebar-mobile-backdrop { display:block; position:fixed; inset:0; z-index:40; background:rgba(8,15,30,.55); }
            body.teacher-sidebar-mobile-open { overflow:hidden; }
        }
        summary::-webkit-details-marker { display:none; }
    </style>
    @livewireStyles
</head>
<body>
    <div class="min-h-screen md:flex">
        <aside id="teacher-sidebar" data-collapsed="false" class="teacher-sidebar portal-nav hidden shrink-0 flex-col md:fixed md:inset-y-0 md:flex">
            <div class="border-b border-white/10 px-6 py-5">
                <div class="flex items-center gap-3 teacher-brand">
                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-emerald-500 text-lg font-black text-white">C</div>
                    <div class="teacher-brand-copy min-w-0">
                        <p class="truncate text-sm font-extrabold tracking-wide">{{ app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->shortName ?: (app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->name ?: 'NISKALA-CBT') }}</p>
                        <p class="mt-1 text-xs text-emerald-100/70">Portal Guru</p>
                    </div>
                </div>
            </div>
            <nav class="flex-1 space-y-1 overflow-y-auto px-3 py-4 text-sm" aria-label="Navigasi Guru">
                <details class="teacher-sidebar-group" open><summary>Ruang Kerja Guru</summary><div class="space-y-1">
                    <a href="{{ route('teacher.dashboard') }}" class="portal-nav-link {{ request()->routeIs('teacher.dashboard') ? 'active' : '' }}"><span>▦</span> Dashboard</a>
                    <a href="{{ route('teacher.assignments') }}" class="portal-nav-link {{ request()->routeIs('teacher.assignments') ? 'active' : '' }}"><span>▤</span> Kelas Saya</a>
                    <a href="{{ route('teacher.curriculum') }}#kurikulum" class="portal-nav-link {{ request()->routeIs('teacher.curriculum', 'teacher.learning') ? 'active' : '' }}"><span>◈</span> Perangkat Kurikulum (CP, TP & ATP)</a>
                    <a href="{{ route('teacher.materials') }}" class="portal-nav-link {{ request()->routeIs('teacher.materials') ? 'active' : '' }}"><span>▤</span> Materi & Topik Pembelajaran</a>
                </div></details>
                <details class="teacher-sidebar-group" open><summary>Perangkat Asesmen</summary><div class="space-y-1">
                    <a href="{{ route('teacher.questions.index') }}" class="portal-nav-link {{ request()->routeIs('teacher.questions.index') ? 'active' : '' }}"><span>▧</span> Bank Soal</a>
                    <a href="{{ route('teacher.exams.index') }}" class="portal-nav-link {{ request()->routeIs('teacher.exams.index') ? 'active' : '' }}"><span>▣</span> Asesmen & Ujian</a>
                    @if(auth()->user()?->hasPermission('exam.monitor'))
                        <a href="{{ route('teacher.proctor') }}" class="portal-nav-link {{ request()->routeIs('teacher.proctor') ? 'active' : '' }}"><span>◷</span> Monitoring Ujian Harian</a>
                        <a href="{{ route('teacher.proctor') }}?scope=assigned" class="portal-nav-link {{ request()->fullUrlIs('*scope=assigned*') ? 'active' : '' }}"><span>◉</span> Tugas Mengawas (Ujian Serentak)</a>
                    @endif
                </div></details>
                <details class="teacher-sidebar-group" open><summary>Hasil dan Analitik</summary><div class="space-y-1">
                    <a href="{{ route('teacher.exams.index') }}" class="portal-nav-link"><span>📊</span> Penilaian & Hasil · Pilih ujian</a>
                    <a href="{{ route('teacher.exams.index') }}" class="portal-nav-link"><span>📈</span> Analytics & Ekspor · Pilih ujian</a>
                </div></details>
                <details class="teacher-sidebar-group" open><summary>Akun</summary><div class="space-y-1">
                    <a href="{{ route('teacher.profile') }}" class="portal-nav-link {{ request()->routeIs('teacher.profile') ? 'active' : '' }}"><span>♙</span> Profil Guru</a>
                </div></details>
                <p class="px-3 py-2 text-[11px] leading-relaxed text-emerald-100/60">Penugasan pengawasan ujian serentak diberikan oleh Admin Madrasah dan hanya berlaku sesuai sesi serta jendela waktu tugas.</p>
            </nav>
            <div class="border-t border-white/10 p-4">
                <div class="rounded-xl bg-white/10 p-3 teacher-account">
                    <p class="truncate text-sm font-bold">{{ auth()->user()?->name ?? 'Guru' }}</p>
                    <p class="mt-1 truncate text-xs text-emerald-100/70">{{ auth()->user()?->email ?? '' }}</p>
                </div>
                <form method="POST" action="{{ route('logout') }}" class="mt-3">
                    @csrf
                    <button type="submit" class="w-full rounded-xl border border-white/20 px-3 py-2 text-left text-sm font-semibold text-emerald-50 hover:bg-white/10">Keluar</button>
                </form>
            </div>
        </aside>
        <button type="button" id="teacher-sidebar-backdrop" class="teacher-sidebar-mobile-backdrop" aria-label="Tutup menu"></button>

        <div class="min-w-0 flex-1 teacher-layout-content md:ml-72">
            <header class="sticky top-0 z-20 border-b portal-border" style="background:var(--surface)">
                <div class="flex items-center justify-between gap-3 px-4 py-3 md:px-8">
                    <div class="flex min-w-0 items-center gap-3">
                        <button type="button" id="teacher-sidebar-toggle" class="teacher-sidebar-toggle inline-flex" aria-controls="teacher-sidebar" aria-expanded="true" aria-label="Toggle sidebar">☰</button>
                        <div class="min-w-0">
                        <p class="text-xs font-semibold uppercase tracking-wider portal-muted">{{ app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->shortName ?: (app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->name ?: 'NISKALA-CBT') }}</p>
                        <p class="text-sm font-bold">Ruang Kerja Guru</p>
                        @if(auth()->user() && \App\Models\ExamProctorAssignment::query()->where('status', 'ACTIVE')->whereNull('revoked_at')->where('expires_at', '>', now())->where('tenant_id', auth()->user()->tenant_id)->where('proctor_user_id', auth()->user()->id)->exists())
                            <span class="mt-1 inline-flex rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-900">Tugas pengawas sementara aktif</span>
                        @endif
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <details class="relative md:hidden">
                            <summary class="cursor-pointer rounded-lg border portal-border px-3 py-2 text-sm font-semibold">☰ Menu</summary>
                            <div class="portal-card absolute right-0 mt-2 w-64 p-2 shadow-xl">
                                <a href="{{ route('teacher.dashboard') }}" class="block rounded-lg px-3 py-2 text-sm">Dashboard</a>
                                <a href="{{ route('teacher.assignments') }}" class="block rounded-lg px-3 py-2 text-sm">Kelas Saya</a>
                                <a href="{{ route('teacher.curriculum') }}#kurikulum" class="block rounded-lg px-3 py-2 text-sm">Perangkat Kurikulum (CP, TP & ATP)</a>
                                <a href="{{ route('teacher.materials') }}" class="block rounded-lg px-3 py-2 text-sm">Materi & Topik Pembelajaran</a>
                                <div class="my-2 border-t portal-border"></div>
                                <p class="px-3 pb-1 text-[10px] font-bold uppercase tracking-wider portal-muted">Perangkat Asesmen</p>
                                <a href="{{ route('teacher.questions.index') }}" class="block rounded-lg px-3 py-2 text-sm">Bank Soal</a>
                                <a href="{{ route('teacher.exams.index') }}" class="block rounded-lg px-3 py-2 text-sm">Asesmen & Ujian</a>
                                @if(auth()->user()?->hasPermission('exam.monitor'))
                                    <a href="{{ route('teacher.proctor') }}" class="block rounded-lg px-3 py-2 text-sm">Monitoring Ujian Harian</a>
                                    <a href="{{ route('teacher.proctor') }}?scope=assigned" class="block rounded-lg px-3 py-2 text-sm font-semibold">Tugas Mengawas (Ujian Serentak)</a>
                                @endif
                                <div class="my-2 border-t portal-border"></div>
                                <p class="px-3 pb-1 text-[10px] font-bold uppercase tracking-wider portal-muted">Hasil dan Analitik</p>
                                <a href="{{ route('teacher.exams.index') }}" class="block rounded-lg px-3 py-2 text-sm">Penilaian & Hasil · Pilih ujian</a>
                                <a href="{{ route('teacher.exams.index') }}" class="block rounded-lg px-3 py-2 text-sm">Analytics & Ekspor · Pilih ujian</a>
                                                                <a href="{{ route('teacher.profile') }}" class="block rounded-lg px-3 py-2 text-sm">Profil Guru</a>
                                <div class="my-2 border-t portal-border"></div>
                                <form method="POST" action="{{ route('logout') }}" class="p-2">
                                    @csrf
                                    <button type="submit" class="portal-button w-full">Keluar</button>
                                </form>
                            </div>
                        </details>
                        <div class="hidden text-right sm:block">
                            <p class="text-sm font-bold">{{ auth()->user()?->name ?? 'Guru' }}</p>
                            <p class="text-xs portal-muted">Akun Guru</p>
                        </div>
                        <a href="{{ route('teacher.profile') }}" data-user-avatar class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-full font-bold" style="background:var(--surface-soft);color:var(--accent)" aria-label="Buka Profil Guru">
                            <img data-avatar-image src="{{ $teacherAvatarUrl ? $teacherAvatarUrl . '?v=' . rawurlencode((string) ($teacherAvatarUser?->avatar_path ?? $teacherAvatarUser?->updated_at?->timestamp ?? '0')) : '' }}" alt="Foto profil {{ $teacherAvatarUser?->name ?? 'Guru' }}" class="h-full w-full object-cover" @if(!$teacherAvatarUrl) hidden @endif>
                            <span data-avatar-fallback @if($teacherAvatarUrl) hidden @endif>{{ strtoupper(substr($teacherAvatarUser?->name ?? 'G', 0, 1)) }}</span>
                        </a>
                    </div>
                </div>
            </header>
            @if (request()->routeIs('teacher.dashboard'))
                <div class="border-b portal-border px-4 py-2.5 text-sm md:px-8" style="background:var(--surface-soft);color:var(--text)" role="status" aria-label="Pengumuman madrasah"><div class="flex items-center gap-3"><span class="shrink-0 rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wider" style="background:var(--accent);color:var(--accent-text)">Informasi</span><div class="min-w-0 flex-1 overflow-hidden"><div class="whitespace-nowrap" style="animation:ticker 28s linear infinite">@foreach(\App\Models\Announcement::activeTickerMessages('GURU') as $tickerMessage)<span class="mr-12">{{ $tickerMessage }}</span>@endforeach</div></div></div></div>
                <style>@keyframes ticker { from { transform: translateX(100%); } to { transform: translateX(-100%); } }</style>
            @endif
            <main class="mx-auto w-full max-w-7xl px-4 py-6 md:px-8 md:py-8">
                @if(request()->routeIs('teacher.questions.index', 'teacher.exams.index', 'teacher.materials', 'teacher.learning') && !(auth()->user() && app(\App\Services\TeacherPortal\TeacherPortalDataService::class)->assignmentOptions(auth()->user()) !== []))
                    <section class="mb-6 rounded-2xl border border-amber-300 bg-amber-50 p-5 text-slate-900 shadow-sm" role="status">
                        <h2 class="text-base font-extrabold text-amber-950">Langkah 1: Buat Kelas Saya terlebih dahulu</h2>
                        <p class="mt-1 text-sm text-amber-950">Menu ini membutuhkan penugasan mapel dan rombel yang aktif. Silakan lengkapi Kelas Saya; setelah disimpan, Bank Soal, Asesmen &amp; Ujian, Materi, dan Pembelajaran akan terbuka otomatis.</p>
                        <a href="{{ route('teacher.assignments') }}" class="mt-3 inline-flex rounded-lg bg-amber-800 px-4 py-2 text-sm font-bold text-white hover:bg-amber-900">Buka Kelas Saya</a>
                    </section>
                @endif
                {{ $slot }}
            </main>
            <footer class="px-4 pb-6 text-center text-xs portal-muted md:px-8">CBT Madrasah · Portal Guru</footer>
        </div>
    </div>
    <div id="teacher-toast" role="status" aria-live="polite" hidden class="fixed bottom-5 right-5 z-50 max-w-sm rounded-xl border border-emerald-200 bg-white px-4 py-3 text-sm font-semibold text-navy-900 shadow-xl transition duration-200"></div>
    @livewireScripts
    <script>
        (() => {
            const sidebar = document.getElementById('teacher-sidebar');
            const toggle = document.getElementById('teacher-sidebar-toggle');
            if (!sidebar || !toggle) return;
            const groups = [...sidebar.querySelectorAll('details.teacher-sidebar-group')];
            const activeGroup = groups.find(group => group.querySelector('a.active'));
            groups.forEach(group => {
                group.open = group === activeGroup;
                group.addEventListener('toggle', () => {
                    if (group.open) groups.forEach(other => { if (other !== group) other.open = false; });
                });
            });
            const key = 'niskala-teacher-sidebar-collapsed';
            const backdrop = document.getElementById('teacher-sidebar-backdrop');
            const mobile = window.matchMedia('(max-width: 767px)');
            const apply = collapsed => {
                sidebar.dataset.collapsed = String(collapsed);
                document.body.classList.toggle('teacher-sidebar-collapsed', collapsed);
                toggle.textContent = '☰';
                toggle.setAttribute('aria-label', 'Toggle sidebar');
                toggle.setAttribute('aria-expanded', String(!collapsed));
            };
            const closeMobile = () => document.body.classList.remove('teacher-sidebar-mobile-open');
            try { apply(localStorage.getItem(key) === '1'); } catch (_) { apply(false); }
            toggle.addEventListener('click', () => {
                if (mobile.matches) {
                    document.body.classList.toggle('teacher-sidebar-mobile-open');
                    toggle.setAttribute('aria-expanded', String(document.body.classList.contains('teacher-sidebar-mobile-open')));
                    return;
                }
                const collapsed = sidebar.dataset.collapsed !== 'true';
                apply(collapsed);
                try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (_) {}
            });
            backdrop?.addEventListener('click', closeMobile);
            window.addEventListener('keydown', event => { if (event.key === 'Escape') closeMobile(); });
            mobile.addEventListener('change', closeMobile);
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
        window.addEventListener('notify', event => {
            const payload = Array.isArray(event.detail) ? event.detail[0] : event.detail;
            const toast = document.getElementById('teacher-toast');
            if (!toast || !payload?.message) return;
            toast.textContent = payload.message;
            toast.hidden = false;
            toast.classList.remove('opacity-0', 'translate-y-2');
            window.clearTimeout(window.__cbtTeacherToastTimer);
            window.__cbtTeacherToastTimer = window.setTimeout(() => {
                toast.classList.add('opacity-0', 'translate-y-2');
                window.setTimeout(() => { toast.hidden = true; }, 250);
            }, 3200);
        });
    </script>
</body>
</html>
