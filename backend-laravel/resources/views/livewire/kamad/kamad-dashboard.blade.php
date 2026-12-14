<div class="space-y-6">
    <header class="flex flex-col gap-4 rounded-2xl border border-cardBorder bg-white p-6 shadow-sm md:flex-row md:items-center md:justify-between">
        <div>
            <div class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-bold text-indigo-700">
                <span class="h-2 w-2 rounded-full bg-indigo-600"></span>
                Portal {{ $portalTitle }}
            </div>
            <h1 class="mt-2 text-2xl font-bold text-navy-900">Dashboard Eksekutif</h1>
            <p class="mt-1 text-sm font-semibold text-indigo-700">Selamat datang, {{ $portalTitle }}</p>
            <p class="mt-1 text-sm text-textSecondary">Ringkasan kondisi akademik dan pelaksanaan asesmen madrasah secara read-only.</p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <nav aria-label="Navigasi {{ $portalTitle }}" class="flex items-center gap-2 text-sm font-semibold">
                <a href="{{ route('kamad.dashboard') }}" aria-current="page" class="rounded-lg bg-indigo-50 px-3 py-2 text-indigo-700">Ringkasan</a>
            </nav>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm font-semibold text-red-700 transition hover:bg-red-100">Logout</button>
            </form>
        </div>
    </header>

    <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5" aria-label="Ringkasan eksekutif">
        <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-textSecondary">Siswa Aktif</p>
            <p class="mt-2 text-3xl font-extrabold text-navy-900">{{ number_format($totalStudents) }}</p>
            <p class="mt-1 text-xs text-textSecondary">Profil siswa berstatus aktif dan akun aktif</p>
        </article>
        <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-textSecondary">Guru Aktif</p>
            <p class="mt-2 text-3xl font-extrabold text-navy-900">{{ number_format($totalTeachers) }}</p>
            <p class="mt-1 text-xs text-textSecondary">Profil guru dengan akun aktif</p>
        </article>
        <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-textSecondary">Ujian Berlangsung</p>
            <p class="mt-2 text-3xl font-extrabold text-indigo-700">{{ number_format($activeExams) }}</p>
            <p class="mt-1 text-xs text-textSecondary">Status terbit dan berada dalam jadwal</p>
        </article>
        <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-textSecondary">Kehadiran</p>
            <p class="mt-2 text-3xl font-extrabold text-emerald-700">{{ $attendanceRate === null ? '—' : number_format($attendanceRate, 1).'%' }}</p>
            <p class="mt-1 text-xs text-textSecondary">{{ number_format($attendancePresent) }} hadir dari {{ number_format($attendanceMarked) }} presensi tercatat</p>
        </article>
        <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-textSecondary">Rata-rata Hasil Ujian</p>
            <p class="mt-2 text-3xl font-extrabold text-purple-700">{{ $averageExamResult === null ? '—' : number_format($averageExamResult, 2) }}</p>
            <p class="mt-1 text-xs text-textSecondary">Persentase dari skor terkini yang tersedia</p>
        </article>
    </section>

    <section class="overflow-hidden rounded-2xl border border-cardBorder bg-white shadow-sm">
        <div class="border-b border-cardBorder bg-gray-50/70 p-5">
            <h2 class="text-lg font-bold text-navy-900">Ringkasan Pelaksanaan Ujian</h2>
            <p class="mt-1 text-xs text-textSecondary">Sepuluh ujian terbaru untuk pemantauan eksekutif. Tidak tersedia aksi perubahan data.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[640px] text-left text-sm">
                <thead class="border-b border-cardBorder bg-gray-50 text-xs font-bold uppercase tracking-wider text-textSecondary">
                    <tr>
                        <th class="p-4">Nama Ujian</th>
                        <th class="p-4">Mata Pelajaran</th>
                        <th class="p-4">Status</th>
                        <th class="p-4">Jadwal</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-cardBorder">
                    @forelse($exams as $exam)
                        <tr>
                            <td class="p-4 font-semibold text-navy-900">{{ $exam->title }}</td>
                            <td class="p-4 text-textSecondary">{{ $exam->subject?->name ?? '—' }}</td>
                            <td class="p-4">
                                <span class="rounded-full border px-2.5 py-1 text-xs font-bold {{ $exam->status === 'PUBLISHED' ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-gray-200 bg-gray-50 text-gray-700' }}">{{ $exam->status }}</span>
                            </td>
                            <td class="p-4 text-textSecondary">
                                {{ $exam->start_at?->format('d M Y H:i') ?? 'Belum dijadwalkan' }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-8 text-center text-sm text-textSecondary">Belum ada ujian terdaftar.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    <p class="text-center text-xs text-textSecondary">CBT Madrasah · Dashboard {{ $portalTitle }} · Mode Read-Only</p>
</div>
