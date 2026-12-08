<div class="space-y-6">
    <section class="rounded-2xl border border-emerald-200 bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-xs font-extrabold text-emerald-900">{{ $scopeAssigned ? 'TUGAS MENGAWAS' : 'MONITORING UJIAN HARIAN' }}</span>
            <span class="text-xs font-semibold text-textSecondary">Akun Guru · {{ $scopeAssigned ? 'Penugasan dari Admin Madrasah' : 'Ujian harian yang dibuat oleh Anda' }}</span>
        </div>
        <h1 class="mt-3 text-2xl font-extrabold text-navy-900">{{ $scopeAssigned ? 'Tugas Mengawas (Ujian Serentak)' : 'Monitoring Ujian Harian' }}</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-textSecondary">{{ $scopeAssigned ? 'Daftar khusus ujian serentak yang ditugaskan oleh Admin Madrasah. Akses pengawasan mengikuti jendela waktu penugasan.' : 'Daftar ujian harian yang dibuat dan dikelola oleh Anda. Pilih ujian untuk membuka layar monitoring peserta.' }}</p>
        <div class="mt-5 grid gap-3 md:grid-cols-3">
            <div class="rounded-xl border border-cardBorder bg-contentBg p-4"><span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-100 font-extrabold text-emerald-800">1</span><h2 class="mt-3 text-sm font-bold text-navy-900">Cek Jadwal & Token</h2><p class="mt-1 text-xs leading-5 text-textSecondary">Pastikan jadwal dan masa tugas sesuai. Token mengikuti hak akses ujian dan tidak ditampilkan pada ringkasan monitoring saat ini.</p></div>
            <div class="rounded-xl border border-cardBorder bg-contentBg p-4"><span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-100 font-extrabold text-emerald-800">2</span><h2 class="mt-3 text-sm font-bold text-navy-900">Buka Layar Monitoring Peserta</h2><p class="mt-1 text-xs leading-5 text-textSecondary">Masuk ke layar pengawasan peserta ketika waktu tugas sudah dimulai.</p></div>
            <div class="rounded-xl border border-cardBorder bg-contentBg p-4"><span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-100 font-extrabold text-emerald-800">3</span><h2 class="mt-3 text-sm font-bold text-navy-900">Pantau Status & Kendala</h2><p class="mt-1 text-xs leading-5 text-textSecondary">Periksa progres, kesehatan sinkronisasi, dan log aktivitas. Eskalasikan kendala kontrol ke Admin/Guru pemilik ujian.</p></div>
        </div>
    </section>

    <section class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-cardBorder bg-white p-5"><p class="text-xs font-semibold text-textSecondary">{{ $scopeAssigned ? 'Ujian ditugaskan' : 'Ujian harian' }}</p><p class="mt-1 text-2xl font-extrabold text-navy-900">{{ $allExams->count() }}</p></div>
        <div class="rounded-xl border border-cardBorder bg-white p-5"><p class="text-xs font-semibold text-textSecondary">Peserta sedang mengerjakan</p><p class="mt-1 text-2xl font-extrabold text-emerald-700">{{ $inProgressAttempts }}</p></div>
        <div class="rounded-xl border border-cardBorder bg-white p-5"><p class="text-xs font-semibold text-textSecondary">Attempt selesai</p><p class="mt-1 text-2xl font-extrabold text-navy-900">{{ $submittedAttempts }}</p></div>
    </section>

    <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-lg font-extrabold text-navy-900">{{ $scopeAssigned ? 'Daftar Ruang Ujian' : 'Daftar Ujian Harian' }}</h2><p class="mt-1 text-sm text-textSecondary">{{ $scopeAssigned ? 'Prioritas ditampilkan: sedang berlangsung, akan datang, lalu selesai.' : 'Semua ujian harian yang Anda buat dan terbitkan.' }}</p></div><span class="rounded-full bg-contentBg px-3 py-1 text-xs font-bold text-textSecondary">{{ $scopeAssigned ? $assignments->count().' penugasan' : $dailyExams->count().' ujian' }}</span></div>
        @if (!$scopeAssigned)
            <div class="mt-5 space-y-4">
                @forelse ($dailyExams as $exam)
                    <article class="rounded-xl border border-cardBorder p-4 sm:p-5">
                        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            <div class="min-w-0 flex-1">
                                <h3 class="text-base font-extrabold text-navy-900">{{ $exam->title }}</h3>
                                <p class="mt-2 text-xs text-textSecondary">Jadwal: {{ $exam->start_at?->format('d/m/Y H:i') ?? 'Belum ditentukan' }} – {{ $exam->end_at?->format('d/m/Y H:i') ?? 'Belum ditentukan' }}</p>
                                <div class="mt-4 grid grid-cols-3 gap-2">
                                    <div class="rounded-lg bg-contentBg p-3"><p class="text-[10px] font-semibold text-textSecondary">Peserta</p><p class="mt-1 text-lg font-extrabold text-navy-900">{{ $exam->participant_total }}</p></div>
                                    <div class="rounded-lg bg-emerald-50 p-3"><p class="text-[10px] font-semibold text-emerald-800">Mengerjakan</p><p class="mt-1 text-lg font-extrabold text-emerald-800">{{ $exam->participant_in_progress }}</p></div>
                                    <div class="rounded-lg bg-indigo-50 p-3"><p class="text-[10px] font-semibold text-indigo-800">Selesai</p><p class="mt-1 text-lg font-extrabold text-indigo-800">{{ $exam->participant_submitted }}</p></div>
                                </div>
                            </div>
                            <a href="{{ route('exams.monitoring', ['exam' => $exam->id]) }}" class="inline-flex w-full items-center justify-center rounded-xl bg-navy-900 px-5 py-3 text-sm font-extrabold text-white hover:bg-navy-800 lg:w-auto">Buka Monitoring Peserta</a>
                        </div>
                    </article>
                @empty
                    <div class="rounded-xl border border-dashed border-cardBorder p-8 text-center"><h3 class="font-bold text-navy-900">Belum ada ujian harian yang diterbitkan</h3><p class="mt-2 text-sm text-textSecondary">Ujian harian yang Anda buat dan terbitkan akan muncul di halaman ini.</p></div>
                @endforelse
            </div>
        @else
            <div class="mt-5 space-y-4">
                @forelse ($assignments as $assignment)
                <article class="rounded-xl border border-cardBorder p-4 sm:p-5">
                    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-base font-extrabold text-navy-900">{{ $assignment->exam->title }}</h3>
                                @if ($assignment->operational_state === 'ongoing')
                                    <span class="rounded-full bg-emerald-100 px-3 py-1 text-[11px] font-extrabold text-emerald-800">SEDANG BERLANGSUNG</span>
                                @elseif ($assignment->operational_state === 'upcoming')
                                    <span class="rounded-full bg-amber-100 px-3 py-1 text-[11px] font-extrabold text-amber-900">MENUNGGU MULAI</span>
                                @else
                                    <span class="rounded-full bg-slate-100 px-3 py-1 text-[11px] font-extrabold text-slate-700">SELESAI</span>
                                @endif
                            </div>
                            <div class="mt-3 grid gap-2 text-xs text-textSecondary sm:grid-cols-2">
                                <p><strong class="text-navy-900">Jadwal ujian:</strong> {{ $assignment->exam->start_at?->format('d/m/Y H:i') ?? 'Belum ditentukan' }} – {{ $assignment->exam->end_at?->format('d/m/Y H:i') ?? 'Belum ditentukan' }}</p>
                                <p><strong class="text-navy-900">Masa tugas:</strong> {{ $assignment->starts_at?->format('d/m/Y H:i') ?? '-' }} – {{ $assignment->expires_at?->format('d/m/Y H:i') ?? '-' }}</p>
                            </div>
                            <div class="mt-4 grid grid-cols-3 gap-2">
                                <div class="rounded-lg bg-contentBg p-3"><p class="text-[10px] font-semibold text-textSecondary">Peserta</p><p class="mt-1 text-lg font-extrabold text-navy-900">{{ $assignment->participant_total }}</p></div>
                                <div class="rounded-lg bg-emerald-50 p-3"><p class="text-[10px] font-semibold text-emerald-800">Mengerjakan</p><p class="mt-1 text-lg font-extrabold text-emerald-800">{{ $assignment->participant_in_progress }}</p></div>
                                <div class="rounded-lg bg-indigo-50 p-3"><p class="text-[10px] font-semibold text-indigo-800">Selesai</p><p class="mt-1 text-lg font-extrabold text-indigo-800">{{ $assignment->participant_submitted }}</p></div>
                            </div>
                            <p class="mt-3 text-xs text-textSecondary">Kode token tidak disediakan oleh ringkasan API monitoring. Untuk pembagian token, hubungi Guru pemilik ujian/Admin Madrasah.</p>
                        </div>
                        <div class="shrink-0">
                            @if ($assignment->monitoring_available)
                                <a href="/exams/{{ $assignment->exam_id }}/monitoring" class="inline-flex w-full items-center justify-center rounded-xl bg-navy-900 px-5 py-3 text-sm font-extrabold text-white hover:bg-navy-800 lg:w-auto">Buka Layar Pengawasan Peserta</a>
                            @else
                                <span class="inline-flex w-full items-center justify-center rounded-xl border border-cardBorder bg-contentBg px-5 py-3 text-sm font-bold text-textSecondary lg:w-auto">Belum dapat dibuka</span>
                            @endif
                        </div>
                    </div>
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-cardBorder p-8 text-center"><h3 class="font-bold text-navy-900">Belum ada penugasan pengawasan</h3><p class="mt-2 text-sm text-textSecondary">Penugasan yang aktif, belum dicabut, atau telah selesai akan muncul di sini setelah Admin Madrasah menetapkannya.</p></div>
            @endforelse
            </div>
        @endif
    </section>
</div>
