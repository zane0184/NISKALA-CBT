<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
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
        .teacher-sidebar[data-collapsed="true"] { width:5rem; }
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
        @media(max-width:767px) { .teacher-sidebar { width:18rem; } .teacher-layout-content { margin-left:0; } }
        summary::-webkit-details-marker { display:none; }
    </style>
    @livewireStyles
</head>
<body>
    @php
        $currentUser = auth()->user();
        $hasActiveTeacherAssignment = $currentUser && app(\App\Services\TeacherPortal\TeacherPortalDataService::class)->assignmentOptions($currentUser) !== [];
        $showAssignmentOnboarding = request()->routeIs('teacher.questions.index', 'teacher.exams.index', 'teacher.materials', 'teacher.learning') && !$hasActiveTeacherAssignment;
        $canAccessProctorPortal = $currentUser && $currentUser->hasPermission('exam.monitor');
        $hasTemporaryProctorDuty = $currentUser && \App\Models\ExamProctorAssignment::query()
            ->where('status', 'ACTIVE')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->where('tenant_id', $currentUser->tenant_id)->where('proctor_user_id', $currentUser->id)->exists();
    @endphp
    <div class="min-h-screen md:flex">
        <aside id="teacher-sidebar" data-collapsed="false" class="teacher-sidebar portal-nav hidden shrink-0 flex-col md:fixed md:inset-y-0 md:flex">
            <div class="border-b border-white/10 px-6 py-5">
                <div class="flex items-center gap-3 teacher-brand-copy">
                    <div class="flex h-11 w-11 items-center justify-center rounded-2xl bg-emerald-500 text-lg font-black text-white">C</div>
                    <div>
                        <p class="text-sm font-extrabold tracking-wide">{{ app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->shortName ?: (app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->name ?: 'NISKALA-CBT') }}</p>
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
                    @if($canAccessProctorPortal)<a href="{{ route('teacher.proctor') }}" class="portal-nav-link {{ request()->routeIs('teacher.proctor') ? 'active' : '' }}"><span>◉</span> Ruang Pengawas (Proktor)</a>@endif
                </div></details>
                <details class="teacher-sidebar-group" open><summary>Hasil dan Analitik</summary><div class="space-y-1">
                    @if($canAccessProctorPortal)<a href="{{ route('teacher.proctor') }}" class="portal-nav-link {{ request()->routeIs('teacher.proctor') ? 'active' : '' }}"><span>◉</span> Monitoring Ujian / Ruang Proktor</a>@else<div class="portal-disabled" aria-disabled="true"><span>Monitoring Ujian · Hubungi Admin untuk akses</span></div>@endif
                    <a href="{{ route('teacher.exams.index') }}" class="portal-nav-link"><span>📊</span> Penilaian & Hasil · Pilih ujian</a>
                    <a href="{{ route('teacher.exams.index') }}" class="portal-nav-link"><span>📈</span> Analytics & Ekspor · Pilih ujian</a>
                </div></details>
                <details class="teacher-sidebar-group" open><summary>Akun</summary><div class="space-y-1">
                    <a href="{{ route('teacher.profile') }}" class="portal-nav-link {{ request()->routeIs('teacher.profile') ? 'active' : '' }}"><span>♙</span> Profil Guru</a>
                </div></details>
                <p class="px-3 py-2 text-[11px] leading-relaxed text-emerald-100/60">Penugasan proktor bersifat sementara dan hanya membuka monitoring sesuai lingkup serta jendela waktu tugas.</p>
            </nav>
            <div class="border-t border-white/10 p-4">
                <div class="rounded-xl bg-white/10 p-3 teacher-account">
                    <p class="truncate text-sm font-bold">{{ $currentUser->name ?? 'Guru' }}</p>
                    <p class="mt-1 truncate text-xs text-emerald-100/70">{{ $currentUser->email ?? '' }}</p>
                </div>
                <form method="POST" action="{{ route('logout') }}" class="mt-3">
                    @csrf
                    <button type="submit" class="w-full rounded-xl border border-white/20 px-3 py-2 text-left text-sm font-semibold text-emerald-50 hover:bg-white/10">Keluar</button>
                </form>
            </div>
        </aside>

        <div class="min-w-0 flex-1 teacher-layout-content md:ml-72">
            <header class="sticky top-0 z-20 border-b portal-border" style="background:var(--surface)">
                <div class="flex items-center justify-between gap-3 px-4 py-3 md:px-8">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider portal-muted">{{ app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->shortName ?: (app(\App\Services\TenantBrandingService::class)->currentSchoolProfile()?->name ?: 'NISKALA-CBT') }}</p>
                        <p class="text-sm font-bold">Ruang Kerja Guru</p>
                        @if($hasTemporaryProctorDuty)
                            <span class="mt-1 inline-flex rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-900">Tugas pengawas sementara aktif</span>
                        @endif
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
                                <p class="px-3 pb-1 text-[10px] font-bold uppercase tracking-wider portal-muted">Modul existing — menunggu gate akses</p>
                                <a href="{{ route('teacher.questions.index') }}" class="block rounded-lg px-3 py-2 text-sm">Bank Soal</a>
                                <a href="{{ route('teacher.exams.index') }}" class="block rounded-lg px-3 py-2 text-sm">Asesmen & Ujian</a>
                                @if($canAccessProctorPortal)
                                    <a href="{{ route('teacher.proctor') }}" class="block rounded-lg px-3 py-2 text-sm font-bold text-amber-800 bg-amber-50">◉ Ruang Pengawas / Monitoring Ujian</a>
                                @endif
                                <div class="my-2 border-t portal-border"></div>
                                <p class="px-3 pb-1 text-[10px] font-bold uppercase tracking-wider portal-muted">Hasil dan Analitik</p>
                                @if($canAccessProctorPortal)<a href="{{ route('teacher.proctor') }}" class="block rounded-lg px-3 py-2 text-sm font-semibold">Monitoring Ujian / Ruang Proktor</a>@else<p class="px-3 py-2 text-xs portal-muted">Belum ditugaskan sebagai proktor? Hubungi Admin Madrasah untuk memperoleh akses.</p>@endif
                                <a href="{{ route('teacher.exams.index') }}" class="block rounded-lg px-3 py-2 text-sm">Penilaian & Hasil · Pilih ujian</a>
                                <a href="{{ route('teacher.exams.index') }}" class="block rounded-lg px-3 py-2 text-sm">Analytics & Ekspor · Pilih ujian</a>
                                <p class="px-3 py-2 text-[11px] leading-relaxed portal-muted">Ruang Pengawas menampilkan daftar ujian yang ditugaskan. Layar monitoring terbuka sesuai jendela waktu penugasan.</p>
                                <a href="{{ route('teacher.profile') }}" class="block rounded-lg px-3 py-2 text-sm">Profil Guru</a>
                                <div class="my-2 border-t portal-border"></div>
                                <form method="POST" action="{{ route('logout') }}" class="p-2">
                                    @csrf
                                    <button type="submit" class="portal-button w-full">Keluar</button>
                                </form>
                            </div>
                        </details>
                        <div class="hidden text-right sm:block">
                            <p class="text-sm font-bold">{{ $currentUser->name ?? 'Guru' }}</p>
                            <p class="text-xs portal-muted">Akun Guru</p>
                        </div>
                        <div class="flex h-9 w-9 items-center justify-center rounded-full font-bold" style="background:var(--surface-soft);color:var(--accent)">
                            {{ strtoupper(substr($currentUser->name ?? 'G', 0, 1)) }}
                        </div>
                    </div>
                </div>
            </header>
            @if (request()->routeIs('teacher.dashboard'))
                <div class="border-b portal-border px-4 py-2.5 text-sm md:px-8" style="background:var(--surface-soft);color:var(--text)" role="status" aria-label="Pengumuman madrasah"><div class="flex items-center gap-3"><span class="shrink-0 rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wider" style="background:var(--accent);color:var(--accent-text)">Informasi</span><div class="min-w-0 flex-1 overflow-hidden"><div class="whitespace-nowrap" style="animation:ticker 28s linear infinite">@foreach(\App\Models\Announcement::activeTickerMessages('GURU') as $tickerMessage)<span class="mr-12">{{ $tickerMessage }}</span>@endforeach</div></div></div></div>
                <style>@keyframes ticker { from { transform: translateX(100%); } to { transform: translateX(-100%); } }</style>
            @endif
            <main class="mx-auto w-full max-w-7xl px-4 py-6 md:px-8 md:py-8">
                @if($showAssignmentOnboarding)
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
            const apply = collapsed => { sidebar.dataset.collapsed = String(collapsed); document.body.classList.toggle("teacher-sidebar-collapsed", collapsed); toggle.textContent = collapsed ? 'Maximize menu' : 'Minimize menu'; toggle.setAttribute('aria-expanded', String(!collapsed)); };
            try { apply(localStorage.getItem(key) === '1'); } catch (_) { apply(false); }
            toggle.addEventListener('click', () => { const collapsed = sidebar.dataset.collapsed !== 'true'; apply(collapsed); try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (_) {} });
        })();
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
