<div class="space-y-6">
    <div class="bg-white border border-cardBorder rounded-2xl p-6 shadow-sm">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
            <div>
                <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Administrasi CBT · Pemulihan</p>
                <h1 class="text-2xl font-bold text-navy-900 mt-1">Reset Attempt / Login Ujian Siswa</h1>
                <p class="text-sm text-textSecondary mt-2">Pilih kelas, rombel, nama siswa, dan ujian untuk mereset attempt yang terkunci atau bermasalah.</p>
            </div>
            <a href="/admin/dashboard" class="px-4 py-2 rounded-xl border border-cardBorder text-sm font-semibold">Kembali ke Dashboard</a>
        </div>
    </div>

    <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-sm text-amber-900 space-y-1">
        <p class="font-bold">Perhatian sebelum menekan tombol reset</p>
        <p>Reset akan mengakhiri attempt lama, mencabut lease perangkat dan menaikkan fencing generation. Siswa akan mendapat kesempatan memulai ulang dari awal sesuai jadwal dan batas attempt ujian.</p>
        <p>Jawaban pada attempt lama tidak akan dipindahkan ke attempt baru. Riwayat attempt dan nilai lama tetap tersimpan sebagai histori, tetapi pointer nilai aktif pada attempt yang direset akan dilepas.</p>
        <p>Fitur ini bukan reset password dan bukan pemindahan sesi untuk melanjutkan jawaban lama.</p>
    </div>

    @if (session()->has('message'))
        <div class="bg-emerald-50 border-l-4 border-emerald-600 text-emerald-800 p-4 rounded-xl text-sm">{{ session('message') }}</div>
    @endif

    <section class="bg-white border border-cardBorder rounded-2xl p-5 md:p-6 shadow-sm space-y-5">
        <h2 class="text-lg font-bold text-navy-900">1. Tentukan siswa</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-xs font-bold mb-1">Kelas / Tingkat</label>
                <select wire:model.live="gradeLevelId" class="w-full border border-cardBorder rounded-xl px-3 py-3 text-sm">
                    <option value="">Pilih kelas</option>
                    @foreach($gradeLevels as $grade)
                        <option value="{{ $grade->id }}">{{ $grade->name }}{{ $grade->level ? ' · Tingkat '.$grade->level : '' }}</option>
                    @endforeach
                </select>
                @error('gradeLevelId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="block text-xs font-bold mb-1">Rombongan Belajar (Rombel)</label>
                <select wire:model.live="rombelId" @disabled(!$gradeLevelId) class="w-full border border-cardBorder rounded-xl px-3 py-3 text-sm disabled:bg-gray-100">
                    <option value="">Pilih rombel</option>
                    @foreach($rombels as $rombel)
                        <option value="{{ $rombel->id }}">{{ $rombel->name }} · {{ $rombel->academicYear?->name ?? 'Tahun ajaran' }}</option>
                    @endforeach
                </select>
                @error('rombelId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="md:col-span-2">
                <label class="block text-xs font-bold mb-1">Nama Siswa</label>
                <select wire:model.live="studentProfileId" @disabled(!$rombelId) class="w-full border border-cardBorder rounded-xl px-3 py-3 text-sm disabled:bg-gray-100">
                    <option value="">Pilih nama siswa</option>
                    @foreach($students as $student)
                        <option value="{{ $student->id }}">{{ $student->full_name }}{{ $student->nis ? ' · NIS '.$student->nis : '' }}</option>
                    @endforeach
                </select>
                @error('studentProfileId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                @if($rombelId && $students->isEmpty())
                    <p class="text-xs text-amber-700 mt-1">Tidak ditemukan siswa aktif pada rombel ini.</p>
                @endif
            </div>
        </div>
    </section>

    <section class="bg-white border border-cardBorder rounded-2xl p-5 md:p-6 shadow-sm space-y-4">
        <h2 class="text-lg font-bold text-navy-900">2. Pilih ujian dan attempt</h2>
        <div>
            <label class="block text-xs font-bold mb-1">Ujian</label>
            <select wire:model.live="examId" @disabled(!$studentProfileId) class="w-full border border-cardBorder rounded-xl px-3 py-3 text-sm disabled:bg-gray-100">
                <option value="">Pilih ujian</option>
                @foreach($exams as $exam)
                    <option value="{{ $exam->id }}">{{ $exam->title }} · {{ $exam->start_at?->format('d/m/Y H:i') }}</option>
                @endforeach
            </select>
            @error('examId')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>

        @if($studentProfileId && $examId)
            <div class="overflow-x-auto border border-cardBorder rounded-xl">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-xs uppercase text-textSecondary">
                        <tr><th class="px-4 py-3 text-left">Pilih</th><th class="px-4 py-3 text-left">Attempt</th><th class="px-4 py-3 text-left">Status</th><th class="px-4 py-3 text-left">Mulai</th><th class="px-4 py-3 text-left">Berakhir</th></tr>
                    </thead>
                    <tbody class="divide-y divide-cardBorder">
                        @forelse($attempts as $attempt)
                            <tr>
                                <td class="px-4 py-3"><input type="radio" wire:model.live="attemptId" value="{{ $attempt->id }}" aria-label="Pilih attempt {{ $attempt->attempt_number }}"></td>
                                <td class="px-4 py-3 font-semibold">#{{ $attempt->attempt_number }}</td>
                                <td class="px-4 py-3">{{ $attempt->status }}</td>
                                <td class="px-4 py-3 text-xs">{{ $attempt->started_at?->format('d/m/Y H:i:s') ?? '—' }}</td>
                                <td class="px-4 py-3 text-xs">{{ $attempt->submitted_at?->format('d/m/Y H:i:s') ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-8 text-center text-textSecondary">Siswa ini belum memiliki attempt pada ujian yang dipilih.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @error('attemptId')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
        @endif
    </section>

    <section class="bg-white border border-red-200 rounded-2xl p-5 md:p-6 shadow-sm space-y-4">
        <h2 class="text-lg font-bold text-navy-900">3. Konfirmasi reset</h2>
        <div>
            <label class="block text-xs font-bold mb-1">Alasan reset (wajib dicatat di audit log)</label>
            <textarea wire:model="reason" rows="3" maxlength="500" class="w-full border border-cardBorder rounded-xl px-3 py-3 text-sm" placeholder="Contoh: Perangkat siswa rusak dan sesi ujian lama tidak dapat dipulihkan."></textarea>
            @error('reason')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>
        <div class="flex flex-col sm:flex-row gap-3 sm:justify-between sm:items-center">
            <button type="button" wire:click="resetFilters" class="px-4 py-3 rounded-xl border border-cardBorder text-sm font-semibold">Bersihkan pilihan</button>
            <button type="button" wire:click="resetSelectedAttempt" wire:confirm="PERHATIAN: attempt ini akan direset dan siswa harus memulai ujian dari awal. Lanjutkan?" @disabled(!$attemptId) class="px-5 py-3 rounded-xl bg-red-700 hover:bg-red-800 disabled:bg-gray-300 text-white text-sm font-bold">
                Reset Attempt Siswa
            </button>
        </div>
    </section>
</div>
