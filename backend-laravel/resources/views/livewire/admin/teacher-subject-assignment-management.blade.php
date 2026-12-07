<div class="space-y-6">
    <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
        @if($isTeacher)
            <h1 class="text-2xl font-bold text-navy-900">Kelas Saya</h1>
            <p class="mt-1 text-sm text-textSecondary">Pilih sendiri mata pelajaran dan rombel yang Anda ampu. Sistem memvalidasi data akademik operasional dan mencatat setiap penugasan.</p>
        @else
            <h1 class="text-2xl font-bold text-navy-900">Monitoring Kelas & Pengampu</h1>
            <p class="mt-1 text-sm text-textSecondary">Pantau kelas dan penugasan yang dibuat Guru melalui akun masing-masing.</p>
        @endif
    </section>

    @if($isTeacher)
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            <p class="font-semibold">Aturan pembuatan kelas</p>
            <p class="mt-1">Pilih satu rombel dan satu atau beberapa mata pelajaran yang benar-benar Anda ampu. Pemetaan kurikulum sementara ditangguhkan dan tidak menjadi syarat penugasan CBT. Tidak diperlukan persetujuan Admin.</p>
        </section>
    @else
        <section class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900">
            <p class="font-semibold">Monitoring Admin</p>
            <p class="mt-1">Guru membuat sendiri kelas dan memilih mapel–rombel. Admin mengelola data induk akademik serta memantau hasil penetapan Guru dari halaman ini.</p>
        </section>
    @endif

    @if (session()->has('message'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('message') }}</div>
    @endif
    @error('assignment')
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{{ $message }}</div>
    @enderror

    <section class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
        <div>
            <h2 class="text-lg font-bold text-navy-900">{{ $isTeacher ? 'Buat Kelas Saya' : 'Buat Penugasan Guru' }}</h2>
            <p class="mt-1 text-sm text-textSecondary">Pilih tahun ajaran, rombel, semester, dan satu atau beberapa mata pelajaran. Tahun ajaran pada rombel harus sama dengan semester.</p>
        </div>
        <form wire:submit.prevent="createBulkAssignments" class="mt-5 space-y-5">
            @unless($isTeacher)
                <div>
                    <label for="teacher-profile" class="mb-1 block text-sm font-semibold text-navy-900">Guru</label>
                    <select id="teacher-profile" wire:model="selectedTeacherProfileId" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                        <option value="">Pilih Guru</option>
                        @foreach($teachers as $teacher)
                            <option value="{{ $teacher->id }}">{{ $teacher->full_name }}</option>
                        @endforeach
                    </select>
                    @error('selectedTeacherProfileId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            @endunless

            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <div>
                    <label for="academic-year" class="mb-1 block text-sm font-semibold text-navy-900">Tahun Ajaran</label>
                    <select id="academic-year" wire:model.live="selectedAcademicYearId" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                        <option value="">Pilih Tahun Ajaran</option>
                        @foreach($academicYears as $year)
                            <option value="{{ $year->id }}">{{ $year->name }}{{ $year->is_active ? ' (Aktif)' : '' }}</option>
                        @endforeach
                    </select>
                    @error('selectedAcademicYearId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="rombel" class="mb-1 block text-sm font-semibold text-navy-900">Rombel</label>
                    <select id="rombel" wire:model.live="selectedRombelId" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                        <option value="">Pilih Rombel</option>
                        @foreach($rombels as $rombel)
                            <option value="{{ $rombel->id }}">{{ $rombel->name }} · {{ $rombel->gradeLevel?->name ?? 'Kelas belum tersedia' }} · {{ $rombel->academicYear?->name ?? 'Tahun ajaran belum tersedia' }}</option>
                        @endforeach
                    </select>
                    @error('selectedRombelId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    @if($rombels->isEmpty())
                        <p class="mt-1 text-xs text-amber-700">Belum ada rombel aktif pada tahun ajaran ini.</p>
                    @endif
                </div>
                <div>
                    <label for="semester" class="mb-1 block text-sm font-semibold text-navy-900">Semester</label>
                    <select id="semester" wire:model="selectedSemesterId" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                        <option value="">Pilih Semester</option>
                        @foreach($semesters as $semester)
                            <option value="{{ $semester->id }}">{{ $semester->term === 'GANJIL' ? 'Ganjil' : ($semester->term === 'GENAP' ? 'Genap' : $semester->term) }} · {{ $semester->academicYear?->name ?? '' }}</option>
                        @endforeach
                    </select>
                    @error('selectedSemesterId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <fieldset>
                <legend class="mb-2 text-sm font-semibold text-navy-900">Mata Pelajaran</legend>
                <div class="grid gap-2 rounded-xl border border-cardBorder p-3 sm:grid-cols-2 lg:grid-cols-3">
                    @forelse($subjects as $subject)
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-2 text-sm text-slate-800 hover:bg-slate-50">
                            <input type="checkbox" wire:model="selectedSubjectIds" value="{{ $subject->id }}" class="rounded border-cardBorder text-emerald-700 focus:ring-emerald-600">
                            <span class="font-semibold text-slate-800">{{ $subject->name }}</span>
                        </label>
                    @empty
                        <p class="text-sm text-slate-700">Belum ada mata pelajaran aktif.</p>
                    @endforelse
                </div>
                @error('selectedSubjectIds') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                @error('selectedSubjectIds.*') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </fieldset>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="starts-at" class="mb-1 block text-sm font-semibold text-navy-900">Mulai Berlaku <span class="font-normal text-textSecondary">(opsional)</span></label>
                    <input id="starts-at" type="datetime-local" step="60" wire:model="startsAt" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                    @error('startsAt') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="ends-at" class="mb-1 block text-sm font-semibold text-navy-900">Berakhir Pada <span class="font-normal text-textSecondary">(opsional)</span></label>
                    <input id="ends-at" type="datetime-local" step="60" wire:model="endsAt" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                    @error('endsAt') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-cardBorder pt-4">
                <p class="text-xs text-textSecondary">{{ count($selectedSubjectIds) }} mata pelajaran dipilih</p>
                <button type="submit" wire:loading.attr="disabled" class="rounded-xl bg-emerald-700 px-5 py-3 text-sm font-bold text-white hover:bg-emerald-800 disabled:opacity-50">
                    Simpan Penugasan
                </button>
            </div>
        </form>
    </section>

    <section class="overflow-hidden rounded-2xl border border-cardBorder bg-white shadow-sm">
        <div class="border-b border-cardBorder p-5">
            <h2 class="text-lg font-bold text-navy-900">Riwayat penugasan Guru</h2>
            <p class="mt-1 text-xs text-textSecondary">Versi kurikulum pada penugasan menjadi snapshot; perubahan registry berikutnya tidak mengubah konteks penugasan lama.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-cardBorder text-sm">
                <thead class="bg-gray-50">
                    <tr>
                        @unless($isTeacher)<th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Guru</th>@endunless
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Mapel / Rombel</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Periode</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Versi kurikulum</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Status</th>
                        @if($isTeacher)<th class="px-4 py-3 text-right text-xs font-bold uppercase text-textSecondary">Aksi</th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-cardBorder">
                    @forelse($assignments as $assignment)
                        <tr>
                            @unless($isTeacher)<td class="px-4 py-3 font-semibold text-navy-900">{{ $assignment->teacher?->full_name }}</td>@endunless
                            <td class="px-4 py-3">
                                <p class="font-semibold text-navy-900">{{ $assignment->subject?->name }}</p>
                                <p class="text-xs text-textSecondary">{{ $assignment->rombel?->name }} · {{ $assignment->rombel?->gradeLevel?->name }}</p>
                            </td>
                            <td class="px-4 py-3 text-xs text-textSecondary">
                                {{ $assignment->academicYear?->name }} · Semester {{ $assignment->semester?->term === 'GANJIL' ? 'Ganjil' : ($assignment->semester?->term === 'GENAP' ? 'Genap' : '—') }}
                                <p>{{ $assignment->starts_at?->format('d/m/Y') }} – {{ $assignment->ends_at?->format('d/m/Y') }}</p>
                            </td>
                            <td class="px-4 py-3 text-xs text-textSecondary">
                                {{ $assignment->curriculumVersion?->version_code ?? 'Kurikulum ditangguhkan' }}
                                @if($assignment->curriculum_context_snapshot)
                                    <p>{{ $assignment->curriculum_context_snapshot['phase']['title'] ?? '-' }} · {{ $assignment->curriculum_context_snapshot['subject']['official_name'] ?? '-' }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded-full border px-2.5 py-1 text-xs font-semibold {{ $assignment->status === 'ACTIVE' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-gray-200 bg-gray-50 text-gray-700' }}">{{ $assignment->status }}</span>
                            </td>
                            @if($isTeacher)
                                <td class="px-4 py-3 text-right">
                                    <button type="button" wire:click="deleteAssignment('{{ $assignment->id }}')"
                                        wire:confirm="Hapus penugasan mapel dan rombel ini? Penugasan yang sudah dipakai asesmen, soal, impor, materi, atau histori CBT akan dilindungi dan tidak dapat dihapus."
                                        wire:loading.attr="disabled"
                                        class="rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-bold text-red-700 hover:bg-red-100">Hapus</button>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $isTeacher ? 5 : 5 }}" class="px-4 py-10 text-center text-sm text-textSecondary">
                            @if($isTeacher)
                                Belum ada kelas. Pilih rombel dan mata pelajaran yang Anda ampu di formulir di atas.
                            @else
                                Belum ada kelas yang dibuat Guru.
                            @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-cardBorder p-4">{{ $assignments->links() }}</div>
    </section>
    @unless($isTeacher)
        <p class="text-xs text-textSecondary">Halaman ini bersifat monitoring. Guru tetap menjadi pihak yang membuat kelas dan menentukan mata pelajaran yang diampu.</p>
    @endunless
</div>
