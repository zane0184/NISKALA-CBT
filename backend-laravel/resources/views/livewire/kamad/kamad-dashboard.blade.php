<div class="mx-auto max-w-7xl space-y-6 p-4 md:p-8">
    <header class="flex flex-wrap items-center justify-between gap-4">
        <div><p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Portal {{ $portalTitle }}</p>
            <h1 class="mt-1 text-2xl font-extrabold text-navy-900">{{ $page === 'kamad.teachers' ? 'Supervisi Kinerja Guru' : ($page === 'kamad.reports' ? 'Arsip Laporan & Analisis Ujian' : 'Dashboard Utama') }}</h1>
            <p class="mt-1 text-sm text-textSecondary">Pemantauan read-only data evaluasi pada instalasi madrasah ini.</p></div>
        <form method="POST" action="{{ route('logout') }}">@csrf<button class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm font-semibold text-red-700">Logout</button></form>
    </header>

    @if($page === 'kamad.dashboard')
        <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5" aria-label="Ringkasan eksekutif">
            @foreach([['Siswa Aktif',$totalStudents],['Guru Aktif',$totalTeachers],['Ujian Berlangsung',$activeExams],['Kehadiran',$attendanceRate === null ? '—' : number_format($attendanceRate,1).'%'],['Rata-rata Hasil Ujian',$averageExamResult === null ? '—' : number_format($averageExamResult,2)]] as [$label,$value])
                <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase text-textSecondary">{{ $label }}</p><p class="mt-2 text-3xl font-extrabold text-navy-900">{{ is_numeric($value) ? number_format($value) : $value }}</p></article>
            @endforeach
        </section>
        <section class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
            <h2 class="text-lg font-bold text-navy-900">Kesiapan Evaluasi Guru</h2>
            <div class="mt-4 grid gap-4 sm:grid-cols-3">
                <div><p class="text-sm text-textSecondary">Guru dengan bank soal</p><p class="text-2xl font-bold">{{ $readiness['teachers_with_questions'] }}</p></div>
                <div><p class="text-sm text-textSecondary">Ujian terlaksana</p><p class="text-2xl font-bold">{{ $readiness['completed_exams'] }}</p></div>
                <div><p class="text-sm text-textSecondary">Ketuntasan rata-rata</p><p class="text-2xl font-bold">{{ $readiness['completion_rate'] === null ? '—' : $readiness['completion_rate'].'%' }}</p></div>
            </div>
            <div class="mt-5 flex flex-wrap gap-3"><a class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white" href="{{ route('kamad.teachers') }}">Supervisi Kinerja Guru</a><a class="rounded-lg border border-cardBorder px-4 py-2 text-sm font-bold" href="{{ route('kamad.reports') }}">Arsip Laporan Ujian</a></div>
        </section>
        <section class="rounded-2xl border border-cardBorder bg-white p-5"><h2 class="font-bold">Ringkasan Pelaksanaan Ujian</h2><div class="mt-3 divide-y">@forelse($exams as $exam)<div class="flex flex-wrap justify-between gap-2 py-3"><strong>{{ $exam->title }}</strong><span class="text-sm text-textSecondary">{{ $exam->subject?->name ?? '—' }} · {{ $exam->status }}</span></div>@empty<p class="py-4 text-sm text-textSecondary">Belum ada ujian.</p>@endforelse</div></section>

    @elseif($page === 'kamad.teachers')
        @if(session('supervision-status'))<p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('supervision-status') }}</p>@endif
        <section class="space-y-4">
            @forelse($teachers as $row)
                @php($teacher = $row['profile']) @php($metric = $row['metrics'])
                <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            @if($teacher->user?->avatar_url)<img src="{{ $teacher->user->avatar_url }}" alt="Foto {{ $teacher->user->name }}" class="h-12 w-12 rounded-full object-cover">@else<div class="flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 font-bold text-emerald-800">{{ mb_strtoupper(mb_substr($teacher->full_name ?: $teacher->user?->name ?: '?',0,1)) }}</div>@endif
                            <div><h2 class="font-bold text-navy-900">{{ $teacher->full_name ?: $teacher->user?->name }}</h2><p class="text-xs text-textSecondary">NIP/NUPTK: {{ $teacher->nip ?: $teacher->nuptk ?: '—' }} · {{ implode(', ', $metric['subjects']) ?: 'Mapel belum ditetapkan' }}</p></div>
                        </div>
                        <button wire:click="selectTeacher('{{ $teacher->user_id }}')" class="rounded-lg border border-emerald-700 px-3 py-2 text-sm font-bold text-emerald-800">Detail & Catatan</button>
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-3 text-sm md:grid-cols-4">
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Bank soal / CP-TP</p><p class="font-bold">{{ $metric['question_count'] }} paket/butir · {{ $metric['mapped_percent'] }}%</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Ujian selesai / aktif</p><p class="font-bold">{{ $metric['completed_exams'] }} / {{ $metric['active_exams'] }}</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Analisis butir</p><p class="font-bold">{{ $metric['analysis_available'] ? 'Tersedia' : 'Belum tersedia' }}</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Rata-rata / ketuntasan</p><p class="font-bold">{{ $metric['average_score'] ?? '—' }} / {{ $metric['completion_percent'] === null ? '—' : $metric['completion_percent'].'%' }}</p></div>
                    </div>
                </article>
            @empty <p class="rounded-xl bg-white p-6 text-sm text-textSecondary">Belum ada guru aktif.</p> @endforelse
        </section>
        @if($selectedTeacher)
            <section class="rounded-2xl border border-emerald-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between gap-3"><h2 class="text-lg font-bold">Riwayat Pembinaan — {{ $selectedTeacher->full_name ?: $selectedTeacher->user?->name }}</h2><button wire:click="$set('noteTeacherId','')" class="text-sm text-textSecondary">Tutup</button></div>
                <div class="mt-4 space-y-3">@forelse($selectedNotes as $entry)<article class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">{{ $entry['author_name'] ?? '—' }} · {{ $entry['author_role'] ?? '—' }} · {{ $entry['created_at'] ?? '—' }}</p><p class="mt-2 text-sm">{{ $entry['note'] ?? '' }}</p>@if(!empty($entry['follow_up']))<p class="mt-2 text-sm"><strong>Tindak lanjut:</strong> {{ $entry['follow_up'] }}</p>@endif</article>@empty<p class="text-sm text-textSecondary">Belum ada catatan pembinaan.</p>@endforelse</div>
                @if(auth()->user()->hasExactRole('KAMAD'))
                    <form wire:submit="saveSupervisionNote" class="mt-5 space-y-3"><label class="block text-sm font-semibold">Catatan Pembinaan<textarea wire:model="note" required maxlength="5000" rows="3" class="mt-1 w-full rounded-lg border border-cardBorder p-3"></textarea></label><label class="block text-sm font-semibold">Rencana Tindak Lanjut<textarea wire:model="followUp" maxlength="5000" rows="2" class="mt-1 w-full rounded-lg border border-cardBorder p-3"></textarea></label><button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">Simpan Catatan</button></form>
                @endif
            </section>
        @endif

    @else
        <section class="rounded-2xl border border-cardBorder bg-white p-5">
            <h2 class="font-bold">Filter Arsip Ujian</h2>
            <div class="mt-3 grid gap-3 md:grid-cols-3"><input wire:model.live="teacherFilter" placeholder="ID pengguna guru" class="rounded-lg border p-2"><input wire:model.live="subjectFilter" placeholder="ID mata pelajaran" class="rounded-lg border p-2"><select wire:model.live="statusFilter" class="rounded-lg border p-2"><option value="">Semua status</option>@foreach(['DRAFT','PUBLISHED','CLOSED','CANCELLED','ARCHIVED'] as $status)<option value="{{ $status }}">{{ $status }}</option>@endforeach</select></div>
        </section>
        <section class="overflow-x-auto rounded-2xl border border-cardBorder bg-white">
            <table class="w-full min-w-[760px] text-left text-sm"><thead class="bg-gray-50 text-xs uppercase text-textSecondary"><tr><th class="p-4">Ujian</th><th class="p-4">Guru</th><th class="p-4">Mapel</th><th class="p-4">Status</th><th class="p-4">Laporan</th></tr></thead><tbody class="divide-y">
                @forelse($exams as $exam)<tr><td class="p-4 font-semibold">{{ $exam->title }}</td><td class="p-4">{{ $exam->assessment?->teacherSubjectAssignment?->teacher?->full_name ?: '—' }}</td><td class="p-4">{{ $exam->assessment?->subject?->name ?: '—' }}</td><td class="p-4">{{ $exam->status }}</td><td class="p-4"><div class="flex flex-wrap gap-2">@if(in_array($exam->status,['PUBLISHED','CLOSED']) && $exam->locked_at)<a class="text-emerald-700 underline" href="{{ route('kamad.exams.export.pdf',$exam) }}">Rekap PDF</a><a class="text-emerald-700 underline" href="{{ route('kamad.exams.summary.pdf',$exam) }}">Ringkasan PDF</a><a class="text-emerald-700 underline" href="{{ route('kamad.exams.analysis.pdf',$exam) }}">Analisis Butir (PDF)</a>@if($exam->participants->isNotEmpty())<a class="text-emerald-700 underline" href="{{ route('kamad.exams.minutes.pdf',$exam) }}">Berita Acara (PDF)</a>@endif@else<span class="text-textSecondary">Belum terkunci/terbit</span>@endif</div></td></tr>
                @empty<tr><td colspan="5" class="p-8 text-center text-textSecondary">Tidak ada ujian sesuai filter.</td></tr>@endforelse
            </tbody></table>
            <p class="p-4 text-xs text-textSecondary">PDF berita acara memuat QR verifikasi TTE Kepala Madrasah dan Pengawas/Proktor. Akses Kamad/Pengawas dibatasi pada ujian terkunci di instalasi madrasah yang sama.</p>
        </section>
    @endif
    <p class="text-center text-xs text-textSecondary">CBT Madrasah · {{ $portalTitle }} · Akses read-only untuk data ujian</p>
</div>
