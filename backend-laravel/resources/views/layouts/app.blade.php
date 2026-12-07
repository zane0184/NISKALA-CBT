<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php
        $tenantBrandingService = app(\App\Services\TenantBrandingService::class);
        $tenantBranding = $tenantBrandingService->currentSchoolProfile();
        $tenantLogoUrl = $tenantBrandingService->publicUrl($tenantBranding?->logoPath);
        $tenantFavicon = $tenantBrandingService->faviconAttributes($tenantBranding?->faviconPath);
    @endphp
    <title>{{ $tenantBranding?->shortName ?: ($tenantBranding?->name ?: config('app.name', 'CBT Madrasah')) }} - CBT Madrasah</title>
    @if($tenantFavicon)
        <link rel="icon" type="{{ $tenantFavicon['mime'] }}" href="{{ $tenantFavicon['url'] }}">
    @else
        <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    @endif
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
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
    </style>
    <style>
        #app-portal-sidebar { transition: width .2s ease, min-width .2s ease; }
        body.sidebar-mini #app-portal-sidebar { width: 5rem; min-width: 5rem; }
        body.sidebar-mini #app-portal-sidebar .sidebar-brand-copy,
        body.sidebar-mini #app-portal-sidebar .sidebar-user-copy,
        body.sidebar-mini #app-portal-sidebar .sidebar-link-label { display: none; }
        body.sidebar-mini #app-portal-sidebar .sidebar-brand,
        body.sidebar-mini #app-portal-sidebar .sidebar-user { justify-content: center; padding-left: .75rem; padding-right: .75rem; }
        body.sidebar-mini #app-portal-sidebar nav a { justify-content: center; padding-left: .75rem; padding-right: .75rem; }
        #app-mobile-navigation[hidden] { display: none; }
        @media (max-width: 767px) { body { min-width: 0; } }
    </style>
    <script>
        try { if (localStorage.getItem('niskala-app-sidebar-mini') === '1') document.documentElement.classList.add('sidebar-mini-pending'); } catch (error) {}
    </script>
    @livewireStyles
</head>
<body class="bg-contentBg text-textPrimary antialiased flex min-h-screen">
    @php
        $u = auth()->user();
        $roles = $u ? $u->roles()->pluck('name')->all() : [];
        $isAdmin = count($roles) === 1 && $roles[0] === 'ADMIN_MADRASAH';
        $isGuru = count($roles) === 1 && $roles[0] === 'GURU';
        $isKamad = count($roles) === 1 && $roles[0] === 'KAMAD';
        $isPengawas = count($roles) === 1 && $roles[0] === 'PENGAWAS_MADRASAH';
        $hasTemporaryProctorDuty = $isGuru && \App\Models\ExamProctorAssignment::query()
            ->activeNow()->where('tenant_id', $u->tenant_id)->where('proctor_user_id', $u->id)->exists();
    @endphp

    <!-- Desktop portal sidebar -->
    <aside id="app-portal-sidebar" data-portal-sidebar class="hidden h-screen w-64 min-w-64 max-w-[80vw] shrink-0 flex-col justify-between overflow-y-auto border-r border-navy-800 bg-navy-900 text-white md:sticky md:top-0 md:flex">
        <div>
            <div class="sidebar-brand flex items-center gap-3 border-b border-navy-800 px-6 py-5">
                @if($tenantLogoUrl)
                    <img src="{{ $tenantLogoUrl }}" alt="Logo {{ $tenantBranding?->name ?: 'Madrasah' }}" class="h-10 w-10 rounded-xl bg-white p-1 object-contain">
                @else
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-600 text-xl font-bold text-white">C</div>
                @endif
                <div class="sidebar-brand-copy min-w-0">
                    <h1 class="max-w-40 truncate text-base font-bold leading-tight" title="{{ $tenantBranding?->name ?: 'CBT MADRASAH' }}">{{ $tenantBranding?->shortName ?: ($tenantBranding?->name ?: 'CBT MADRASAH') }}</h1>
                    <p class="text-xs text-gray-400">{{ $isAdmin ? 'Panel Admin Madrasah' : ($isKamad ? 'Portal Kepala Madrasah' : ($isGuru ? 'Portal Guru' : 'Portal CBT')) }}</p>
                </div>
            </div>

            <nav aria-label="Navigasi portal" class="space-y-1.5 p-4 text-sm font-medium">
                @if($isAdmin)
                    <p class="px-4 pb-1 pt-2 text-[11px] font-bold uppercase tracking-wider text-gray-400">Administrasi</p>
                    <a href="/admin/dashboard" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/dashboard') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">▦</span><span>Dashboard Admin</span>
                    </a>
                    @if($u->hasPermission('tenant.manage'))
                        <a href="/admin/school-profile" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/school-profile*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">⌂</span><span>Profil Madrasah</span>
                        </a>
                        <a href="/admin/branding-assets" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/branding-assets*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">◈</span><span>Logo & Favicon</span>
                        </a>
                    @endif
                    @if($u->hasPermission('academic.manage'))
                        <a href="/admin/academic" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/academic*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">▤</span><span>Data Akademik & Rombel</span>
                        </a>
                        <a href="/admin/teacher-assignments" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/teacher-assignments*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">♧</span><span>Monitoring Kelas</span>
                        </a>
                        <a href="/admin/rombel-students" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/rombel-students*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">♧</span><span>Keanggotaan Rombel</span>
                        </a>
                        <a href="/admin/student-lifecycle" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/student-lifecycle*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">⇧</span><span>Kenaikan Kelas & Mutasi</span>
                        </a>
                    @endif
                    <a href="/admin/announcements" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/announcements*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}"><span aria-hidden="true">▤</span><span>Pengumuman Running Text</span></a>
                    @if($u->hasPermission('user.manage'))
                        <a href="/admin/users" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/users*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">♙</span><span>Pengguna & Akun</span>
                        </a>
                    @endif
                    @if($u->hasPermission('curriculum.view'))
                        <a href="/admin/curriculum" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/curriculum') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">▧</span><span>CP & TP Kurikulum</span>
                        </a>
                    @endif
                    @if($u->hasPermission('curriculum.registry.manage'))
                        <a href="/admin/curriculum/registry" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/curriculum/registry*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">▧</span><span>Registry Kurikulum</span>
                        </a>
                    @endif
                    @if($u->hasPermission('exam.attempt.recover'))
                        <a href="/admin/student-attempt-recovery" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/student-attempt-recovery*') ? 'border-l-4 border-amber-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">↻</span><span>Pemulihan Attempt</span>
                        </a>
                    @endif
                    @if($u->hasPermission('exam.proctor.assign'))
                        <a href="/admin/proctor-assignments" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('admin/proctor-assignments*') ? 'border-l-4 border-amber-500 bg-navy-800 font-bold text-white' : '' }}">
                            <span aria-hidden="true">◷</span><span>Penugasan Guru Pengawas</span>
                        </a>
                    @endif
                    <a href="{{ route('license.status') }}" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->routeIs('license.*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">◉</span><span>Status Lisensi</span>
                    </a>
                @elseif($isKamad || $isPengawas)
                    <p class="px-4 pb-1 pt-2 text-[11px] font-bold uppercase tracking-wider text-gray-400">{{ $isPengawas ? 'Pengawas Madrasah' : 'Kepala Madrasah' }}</p>
                    <a href="/kamad/dashboard" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('kamad/dashboard') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}"><span aria-hidden="true">▦</span><span>{{ $isPengawas ? 'Dashboard Pengawas Madrasah' : 'Dashboard Kepala Madrasah' }}</span></a>
                    <a href="/kamad/announcements" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('kamad/announcements*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}"><span aria-hidden="true">▤</span><span>Pengumuman Running Text</span></a>
                @elseif($isGuru)
                    <p class="px-4 pb-1 pt-2 text-[11px] font-bold uppercase tracking-wider text-gray-400">Pembelajaran & Asesmen</p>
                    <a href="/guru/dashboard" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('guru/dashboard') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">▦</span><span>Dashboard Guru</span>
                    </a>
                    <a href="/guru/penugasan" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('guru/penugasan*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">▤</span><span>Penugasan Mengajar</span>
                    </a>
                    <a href="/guru/pembelajaran" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('guru/pembelajaran*') || request()->is('guru/kurikulum*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">◫</span><span>Pembelajaran & Kurikulum</span>
                    </a>
                    <a href="/guru/bank-soal" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('guru/bank-soal*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">▧</span><span>Bank Soal</span>
                    </a>
                    <a href="/guru/asesmen" class="flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('guru/asesmen*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">◷</span><span>Asesmen & Ujian</span>
                    </a>
                    @if($hasTemporaryProctorDuty)
                        <div class="mt-3 rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-100" role="status">
                            <p class="font-bold">Tugas pengawas sementara aktif</p>
                            <p class="mt-1 text-amber-100/80">Tugas operasional berada di dalam penugasan Guru. Tidak ada portal Proktor permanen.</p>
                        </div>
                    @endif
                    <a href="/guru/profil" class="mt-3 flex items-center gap-3 rounded-lg px-4 py-2.5 text-gray-300 transition hover:bg-navy-800 hover:text-white {{ request()->is('guru/profil*') ? 'border-l-4 border-emerald-500 bg-navy-800 font-bold text-white' : '' }}">
                        <span aria-hidden="true">♙</span><span>Profil Guru</span>
                    </a>
                @endif
            </nav>
        </div>

        <div class="border-t border-navy-800 p-4">
            <div class="flex items-center gap-3 rounded-xl bg-navy-800 p-3">
                <div class="flex h-8 w-8 items-center justify-center rounded-full bg-emerald-600/20 text-sm font-bold text-emerald-400">{{ strtoupper(substr($u->name ?? 'U', 0, 1)) }}</div>
                <div class="sidebar-user-copy min-w-0 truncate text-xs">
                    <p class="truncate font-bold text-white">{{ $u->name ?? 'Pengguna' }}</p>
                    <p class="truncate text-gray-400">{{ $u->email ?? 'user@madrasah.id' }}</p>
                </div>
            </div>
        </div>
    </aside>

    <!-- Mobile portal navigation -->
    <div id="app-mobile-navigation" class="fixed left-0 right-0 top-0 z-40 border-b border-cardBorder bg-white/95 px-4 py-2 shadow-sm backdrop-blur md:hidden">
        <details class="group">
            <summary class="flex cursor-pointer list-none items-center justify-between rounded-lg px-2 py-2 text-sm font-bold text-navy-900 focus:outline-none focus:ring-2 focus:ring-emerald-600">
                <span>{{ $isAdmin ? 'Menu Admin Madrasah' : ($isKamad ? 'Menu Kepala Madrasah' : ($isPengawas ? 'Menu Pengawas Madrasah' : ($isGuru ? 'Menu Guru' : 'Menu CBT Madrasah'))) }}</span>
                <span aria-hidden="true" class="transition group-open:rotate-180">⌄</span>
            </summary>
            <nav aria-label="Navigasi mobile" class="max-h-[70vh] space-y-1 overflow-y-auto border-t border-cardBorder py-3 text-sm">
                @if($isAdmin)
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/dashboard">Dashboard Admin</a>
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/announcements">Pengumuman Running Text</a>
                    @if($u->hasPermission('tenant.manage'))
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/school-profile">Profil Madrasah</a>
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/branding-assets">Logo & Favicon</a>
                    @endif
                    @if($u->hasPermission('academic.manage'))
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/academic">Data Akademik & Rombel</a>
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/teacher-assignments">Monitoring Kelas</a>
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/rombel-students">Keanggotaan Rombel</a>
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg {{ request()->is('admin/student-lifecycle*') ? 'bg-contentBg font-bold text-navy-900' : '' }}" href="/admin/student-lifecycle">Kenaikan Kelas & Mutasi</a>
                    @endif
                    @if($u->hasPermission('user.manage'))
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/users">Pengguna & Akun</a>
                    @endif
                    @if($u->hasPermission('curriculum.view'))
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/curriculum">CP & TP Kurikulum</a>
                    @endif
                    @if($u->hasPermission('curriculum.registry.manage'))
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/curriculum/registry">Registry Kurikulum</a>
                    @endif
                    @if($u->hasPermission('exam.attempt.recover'))
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/student-attempt-recovery">Pemulihan Attempt</a>
                    @endif
                    @if($u->hasPermission('exam.proctor.assign'))
                        <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/admin/proctor-assignments">Penugasan Guru Pengawas</a>
                    @endif
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg {{ request()->routeIs('license.*') ? 'bg-contentBg font-bold text-navy-900' : '' }}" href="{{ route('license.status') }}">Status Lisensi</a>
                @elseif($isKamad || $isPengawas)
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/kamad/dashboard">{{ $isPengawas ? 'Dashboard Pengawas Madrasah' : 'Dashboard Kepala Madrasah' }}</a>
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/kamad/announcements">Pengumuman Running Text</a>
                @elseif($isGuru)
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/guru/dashboard">Dashboard Guru</a>
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/guru/penugasan">Penugasan Mengajar</a>
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/guru/pembelajaran">Pembelajaran & Kurikulum</a>
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/guru/bank-soal">Bank Soal</a>
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/guru/asesmen">Asesmen & Ujian</a>
                    <a class="block rounded-lg px-3 py-2 hover:bg-contentBg" href="/guru/profil">Profil Guru</a>
                @endif
            </nav>
        </details>
    </div>

    <!-- Main Content Area -->
    <div class="flex-1 flex flex-col min-w-0">
        <!-- Top Navbar -->
        <header class="mt-14 flex items-center justify-between border-b border-cardBorder bg-white px-6 py-4 shadow-sm md:mt-0">
            <div class="flex min-w-0 items-center gap-3">
                @if($tenantLogoUrl)
                    <img src="{{ $tenantLogoUrl }}" alt="Logo {{ $tenantBranding?->name ?: 'Madrasah' }}" class="h-9 w-9 rounded-lg border border-cardBorder bg-white p-1 object-contain">
                @endif
                <div class="min-w-0">
                    <p class="max-w-[48vw] truncate text-sm font-bold text-navy-900 md:max-w-md" title="{{ $tenantBranding?->name ?: 'CBT Madrasah' }}">{{ $tenantBranding?->shortName ?: ($tenantBranding?->name ?: 'CBT Madrasah') }}</p>
                    <h2 class="text-xs font-semibold text-textSecondary">{{ $isAdmin ? 'Panel Admin Madrasah' : ($isKamad ? 'Portal Kepala Madrasah' : ($isPengawas ? 'Portal Pengawas Madrasah' : ($isGuru ? 'Portal Guru' : 'CBT Madrasah'))) }}</h2>
                </div>
            </div>
            <div class="flex items-center gap-4">
                <span class="text-sm font-semibold text-textSecondary bg-gray-100 px-3 py-1.5 rounded-full border border-cardBorder">
                    {{ auth()->user()->name ?? 'Pengguna' }}
                </span>
                <form action="/auth/logout" method="POST" class="inline">
                    @csrf
                    <button type="submit" class="text-sm font-semibold text-red-600 hover:text-red-700 bg-red-50 hover:bg-red-100 px-3 py-1.5 rounded-lg border border-red-200 transition">
                        Logout
                    </button>
                </form>
            </div>
        </header>

        <div class="min-w-0 flex-1">
        @if (request()->routeIs('admin.dashboard', 'kamad.dashboard'))
            @php($tickerRole = request()->routeIs('admin.dashboard') ? 'ADMIN_MADRASAH' : 'KAMAD')
            <div class="border-b border-emerald-100 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-950 md:px-8" role="status" aria-label="Pengumuman madrasah"><div class="flex items-center gap-3"><span class="shrink-0 rounded-full bg-emerald-700 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wider text-white">Informasi</span><div class="min-w-0 flex-1 overflow-hidden"><div class="animate-[ticker_28s_linear_infinite] whitespace-nowrap">@foreach(\App\Models\Announcement::activeTickerMessages($tickerRole) as $tickerMessage)<span class="mr-12">{{ $tickerMessage }}</span>@endforeach</div></div></div></div>
            <style>@keyframes ticker { from { transform: translateX(100%); } to { transform: translateX(-100%); } }</style>
        @endif
        <!-- Page Content -->
        <main class="min-w-0 max-w-full flex-1 overflow-x-hidden overflow-y-auto p-6 md:p-8">
            {{ $slot }}
        </main>
        </div>
    </div>

    <div id="app-toast" role="status" aria-live="polite" hidden class="fixed bottom-5 right-5 z-50 max-w-sm rounded-xl border border-emerald-200 bg-white px-4 py-3 text-sm font-semibold text-navy-900 shadow-xl transition duration-200"></div>
    @livewireScripts
    <script>
        (() => {
            const key = 'niskala-app-sidebar-mini';
            const sidebar = document.getElementById('app-portal-sidebar');
            const toggle = document.getElementById('app-sidebar-toggle');
            if (!sidebar || !toggle) return;
            const apply = (mini) => {
                document.body.classList.toggle('sidebar-mini', mini);
                toggle.setAttribute('aria-expanded', mini ? 'false' : 'true');
                toggle.setAttribute('aria-label', mini ? 'Perlebar sidebar' : 'Perkecil sidebar');
            };
            let mini = false;
            try { mini = localStorage.getItem(key) === '1'; } catch (error) {}
            apply(mini);
            toggle.addEventListener('click', () => {
                mini = !document.body.classList.contains('sidebar-mini');
                apply(mini);
                try { localStorage.setItem(key, mini ? '1' : '0'); } catch (error) {}
            });
        })();
        window.addEventListener('notify', event => {
            const payload = Array.isArray(event.detail) ? event.detail[0] : event.detail;
            const toast = document.getElementById('app-toast');
            if (!toast || !payload?.message) return;
            toast.textContent = payload.message;
            toast.hidden = false;
            toast.classList.remove('opacity-0', 'translate-y-2');
            window.clearTimeout(window.__cbtToastTimer);
            window.__cbtToastTimer = window.setTimeout(() => {
                toast.classList.add('opacity-0', 'translate-y-2');
                window.setTimeout(() => { toast.hidden = true; }, 250);
            }, 3200);
        });
    </script>
</body>
</html>
