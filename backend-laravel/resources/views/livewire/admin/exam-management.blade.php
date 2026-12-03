<div class="space-y-6">
    <!-- Header Card -->
    <div class="bg-white border border-cardBorder rounded-2xl p-6 shadow-sm flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
        <div>
            <h1 class="text-2xl font-bold text-navy-900">{{ auth()->user()->hasRole('GURU') ? 'Manajemen Pembuatan Ujian & Sesi' : 'Daftar Ujian Madrasah' }}</h1>
            <p class="text-xs text-textSecondary mt-1">{{ auth()->user()->hasRole('GURU') ? 'Buat, jadwalkan, terbitkan, dan kelola asesmen sesuai penugasan.' : 'Daftar jadwal ujian yang diterbitkan Guru. Admin hanya melihat informasi ringkas dan mengelola penugasan Guru pengawas.' }}</p>
        </div>
        @can('create', \App\Models\Exam::class)
            <button wire:click="openCreateModal" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2.5 rounded-xl transition text-xs flex items-center gap-2 shadow-sm">
                <span>+</span> Buat Ujian Baru
            </button>
        @endcan
    </div>

    @if (session()->has('message'))
        <div class="bg-emerald-50 border-l-4 border-emerald-600 text-emerald-800 p-4 rounded-xl shadow-sm text-sm">
            {{ session('message') }}
        </div>
    @endif

    @if (session()->has('error'))
        <div class="bg-red-50 border-l-4 border-red-600 text-red-800 p-4 rounded-xl shadow-sm text-sm">
            {{ session('error') }}
        </div>
    @endif
    @error('exam')
        <div class="bg-amber-50 border-l-4 border-amber-600 text-amber-900 p-4 rounded-xl shadow-sm text-sm">{{ $message }}</div>
    @enderror

    <!-- Filter Bar -->
    <div class="bg-white border border-cardBorder rounded-2xl p-4 shadow-sm flex flex-col md:flex-row gap-3">
        <input wire:model.live="search" type="text" placeholder="Cari judul ujian..." class="border border-cardBorder rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none flex-1">
        <select wire:model.live="statusFilter" class="border border-cardBorder rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none md:w-48">
            <option value="">Semua Status</option>
            <option value="DRAFT">Draf (Dapat Diubah)</option>
            <option value="PUBLISHED">Dikunci / Dijadwalkan</option>
            <option value="CLOSED">Selesai / Ditutup</option>
        </select>
    </div>

    <!-- Exam Cards List -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        @forelse($exams as $exam)
            <div class="bg-white border border-cardBorder rounded-2xl shadow-sm p-6 space-y-4 flex flex-col justify-between">
                <div>
                    <div class="flex justify-between items-start gap-2 border-b border-cardBorder pb-3 mb-3">
                        <div>
                            <span class="text-xs font-bold text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded-md border border-emerald-200">
                                {{ $exam->assessment->subject->name ?? 'Asesmen' }}
                            </span>
                            <h3 class="text-lg font-bold text-navy-900 mt-2">{{ $exam->title }}</h3>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="px-2.5 py-1 text-xs font-bold rounded-full
                                {{ $exam->status === 'PUBLISHED' ? 'bg-blue-50 text-blue-700 border border-blue-200' :
                                   ($exam->status === 'CLOSED' ? 'bg-gray-100 text-gray-700 border border-gray-200' : 'bg-amber-50 text-amber-700 border border-amber-200') }}">
                                {{ $exam->current_status }}
                            </span>
                            @can('update', $exam)
                                @if($exam->canBeEdited())
                                    <button wire:click="openEditModal('{{ $exam->id }}')" class="bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold py-1 px-2.5 rounded-lg shadow-sm">✎ Edit</button>
                                @endif
                            @endcan
                            @can('delete', $exam)
                                @if($exam->canBeEdited())
                                    <button type="button" wire:click="deleteExam('{{ $exam->id }}')"
                                        wire:confirm="Hapus ujian draf ini? Ujian yang sudah diterbitkan atau memiliki Attempt tidak dapat dihapus."
                                        wire:loading.attr="disabled"
                                        class="bg-red-600 hover:bg-red-700 text-white text-xs font-bold py-1 px-2.5 rounded-lg shadow-sm">Hapus</button>
                                @endif
                            @endcan
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2 text-xs text-textSecondary bg-contentBg p-3 rounded-xl border border-cardBorder">
                        @if(auth()->user()->hasRole('GURU'))
                            <div><span class="font-bold text-navy-900">Durasi:</span> {{ floor($exam->duration_seconds / 60) }} Menit</div>
                            <div><span class="font-bold text-navy-900">Batas Attempt:</span> {{ $exam->attempt_limit }}x</div>
                            <div><span class="font-bold text-navy-900">Jumlah Soal Snapshot:</span> <strong class="text-emerald-700">{{ $exam->snapshots->count() }} Soal</strong></div>
                            <div><span class="font-bold text-navy-900">Peserta Ditugaskan:</span> <strong class="text-indigo-700">{{ $exam->participants->count() }} Siswa</strong></div>
                            <div><span class="font-bold text-navy-900">Kelas/Rombel:</span> <strong class="text-indigo-700">{{ data_get($exam->assessment_context_snapshot, 'assignment.rombel_name', '-') }}</strong></div>
                        @endif
                        <div><span class="font-bold text-navy-900">Mulai (WIB):</span> {{ $exam->start_at ? $exam->start_at->format('d M Y, H:i') : '-' }}</div>
                        <div><span class="font-bold text-navy-900">Selesai (WIB):</span> {{ $exam->end_at ? $exam->end_at->format('d M H:i') : '-' }}</div>
                    </div>

                    @if(auth()->user()->hasRole('GURU') && $exam->require_token)
                        @if($exam->status === 'PUBLISHED' && $exam->locked_at)
                            <div class="mt-3 flex items-center justify-between bg-navy-900 text-white p-3 rounded-xl text-xs">
                                <span class="text-gray-300 font-medium">Token Masuk Ujian:</span>
                                <span class="font-mono font-bold text-emerald-400 text-sm tracking-widest">{{ $exam->token ?? '-' }}</span>
                                @can('generateToken', $exam)
                                    <button type="button" wire:click="generateToken('{{ $exam->id }}')"
                                        wire:confirm="Buat token baru? Token lama tidak akan berlaku lagi. Bagikan token baru kepada peserta setelah diperbarui."
                                        wire:loading.attr="disabled"
                                        class="text-[10px] text-emerald-300 hover:text-white underline font-bold disabled:opacity-50">
                                        Ganti Token
                                    </button>
                                @endcan
                            </div>
                        @else
                            <p class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">Token dibuat otomatis setelah ujian diterbitkan.</p>
                        @endif
                    @endif
                </div>

                <!-- Action Links -->
                <div class="pt-3 border-t border-cardBorder flex flex-wrap gap-2 text-xs">
                    @can('monitor', $exam)
                        <a href="{{ route('exams.monitoring', ['exam' => $exam->id]) }}" class="bg-navy-900 hover:bg-navy-800 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm">
                            🖥️ Live Monitoring
                        </a>
                    @endcan
                    @if(auth()->user()->hasExactRole('GURU'))
                        @if($exam->isLocked())
                            @can('viewExamResults', $exam)
                                <a href="{{ route('teacher.exams.results', ['exam' => $exam->id]) }}" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm">📊 Hasil & Finalisasi</a>
                                <a href="{{ route('teacher.exams.analytics', ['exam' => $exam->id]) }}" class="bg-blue-600 hover:bg-blue-700 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm">📈 Analisis</a>
                                <a href="{{ route('teacher.exams.export.pdf', ['exam' => $exam->id]) }}" class="bg-slate-700 hover:bg-slate-800 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm">PDF</a>
                                <a href="{{ route('teacher.exams.export.excel', ['exam' => $exam->id]) }}" class="bg-teal-700 hover:bg-teal-800 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm">Excel</a>
                            @endcan
                        @endif
                    @elseif(auth()->user()->hasExactRole('ADMIN_MADRASAH'))
                        @can('revokeProctor', $exam)
                            <a href="{{ route('admin.proctor-assignments') }}" class="bg-amber-600 hover:bg-amber-700 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm">Kelola Penugasan Pengawas</a>
                        @endcan
                    @endif
                    @can('lock', $exam)
                        @if(!$exam->isLocked())
                            @if($exam->snapshots->isNotEmpty() && $exam->assessment_context_snapshot)
                                <button type="button" wire:click="lockExam('{{ $exam->id }}')"
                                    wire:confirm="Terbitkan dan kunci ujian ini sekarang? Setelah diterbitkan, soal dan pengaturan ujian tidak dapat diedit. Token ujian akan aktif untuk dibagikan kepada peserta."
                                    wire:loading.attr="disabled"
                                    class="bg-amber-600 hover:bg-amber-700 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm ml-auto disabled:opacity-50">
                                    🔒 Terbitkan & Kunci Ujian
                                </button>
                            @else
                                <button type="button" disabled class="cursor-not-allowed rounded-xl bg-gray-200 px-3 py-2 font-bold text-gray-500 ml-auto">
                                    🔒 Terbitkan & Kunci Ujian
                                </button>
                                <p class="w-full text-right text-[11px] text-amber-700">Lengkapi jadwal ujian dan pastikan tersedia minimal satu soal PUBLISHED pada penugasan Guru.</p>
                            @endif
                        @endif
                    @endcan
                </div>
            </div>
        @empty
            <div class="col-span-2 bg-white border border-cardBorder rounded-2xl p-12 text-center text-textSecondary text-sm shadow-sm">
                Belum ada ujian yang dibuat.
            </div>
        @endforelse
    </div>

    <div class="p-4 bg-white border border-cardBorder rounded-2xl shadow-sm">
        {{ $exams->links() }}
    </div>

    <!-- Create / Edit Exam Modal -->
    @if($showModal)
        <style>
            .exam-create-overlay {
                position: fixed; inset: 0; z-index: 50; display: flex;
                align-items: center; justify-content: center; padding: 2vh 2vw;
                background: rgba(0,0,0,.62); backdrop-filter: blur(4px); overflow: hidden;
            }
            .exam-create-dialog {
                width: 96vw; max-width: 1500px; height: 90vh; max-height: 900px;
                min-height: 0; display: flex; flex-direction: column; overflow: hidden;
                background: #fff; border: 1px solid #e5e7eb; border-radius: 16px;
                padding: 20px; box-shadow: 0 25px 50px -12px rgba(0,0,0,.35);
            }
            .exam-create-header { flex: 0 0 auto; }
            .exam-create-form {
                display: flex; flex: 1 1 auto; flex-direction: column;
                min-height: 0; overflow: hidden; gap: 14px;
            }
            .exam-create-grid {
                display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
                gap: 20px; flex: 1 1 auto; min-height: 0; overflow: hidden;
            }
            .exam-create-pane {
                min-width: 0; min-height: 0; overflow-y: auto;
                overscroll-behavior: contain; padding: 2px 8px 8px 2px;
                display: flex; flex-direction: column; gap: 14px;
            }
            .exam-create-footer { flex: 0 0 auto; background: #fff; }
            @media (max-width: 800px) {
                .exam-create-overlay { padding: 8px; }
                .exam-create-dialog { width: 100%; height: 96vh; padding: 12px; }
                .exam-create-grid { grid-template-columns: minmax(0, 1fr); overflow-y: auto; }
                .exam-create-pane { overflow: visible; }
            }
        </style>
        <div class="exam-create-overlay">
            <div class="exam-create-dialog">
                <div class="flex justify-between items-center border-b border-cardBorder pb-3 mb-3 exam-create-header">
                    <h3 class="text-lg font-bold text-navy-900">
                        {{ $editingExamId ? 'Edit Ujian' : 'Buat Ujian Baru' }}
                    </h3>
                    <button wire:click="$set('showModal', false)" class="text-gray-400 hover:text-gray-600 font-bold text-lg">✕</button>
                </div>

                <form wire:submit.prevent="saveExam" class="exam-create-form">
                    <div class="exam-create-grid">
                        <section class="exam-create-pane">
                    <div>
                        <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Judul Ujian</label>
                        <input wire:model="title" type="text" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none" placeholder="Contoh: Asesmen Sumatif Akhir Semester Akidah Akhlak Kelas 5">
                        @error('title') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Nama Kegiatan</label>
                        <select wire:model.live="selectedActivityPreset"
                            class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                            <option value="">Pilih nama kegiatan...</option>
                            <option value="Asesmen Harian / Sumatif Lingkup Materi">Asesmen Harian / Sumatif Lingkup Materi</option>
                            <option value="Asesmen Sumatif Tengah Semester / ASTS">Asesmen Sumatif Tengah Semester / ASTS</option>
                            <option value="Asesmen Sumatif Akhir Semester / ASAS">Asesmen Sumatif Akhir Semester / ASAS</option>
                            <option value="Asesmen Sumatif Akhir Tahun / ASAT">Asesmen Sumatif Akhir Tahun / ASAT</option>
                            <option value="Asesmen Madrasah / AM">Asesmen Madrasah / AM</option>
                            @if(\\App\\Livewire\\Admin\\ExamManagement::isTkaEligibleGradeName($selectedAssignment?->rombel?->gradeLevel?->name))
                                <option value="Simulasi TKA">Simulasi TKA</option>
                                <option value="Uji Coba TKA">Uji Coba TKA</option>
                            @endif
                            <option value="__MANUAL__">Lainnya / Input Manual</option>
                        </select>
                        @if($selectedActivityPreset === '__MANUAL__')
                            <input wire:model.live="manualActivityName" type="text" maxlength="255"
                                class="w-full mt-2 border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none"
                                placeholder="Ketik nama kegiatan khusus">
                        @endif
                        @error('activityName') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        @error('selectedActivityPreset') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Tujuan Asesmen (opsional)</label>
                        <textarea wire:model="assessmentPurpose" rows="2" maxlength="5000"
                            class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none"
                            placeholder="Jelaskan tujuan dan kompetensi yang akan diukur melalui asesmen ini."></textarea>
                        @error('assessmentPurpose') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Mata Pelajaran</label>
                            <select wire:model.live="selectedAssignmentId" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                                <option value="">Pilih Mapel, Kelas, dan Rombel...</option>
                                @foreach($assignmentRows as $row)
                                    @php
                                        $assignmentOption = $row['assignment'];
                                        $optionSubject = $assignmentOption->subject;
                                        $optionRombel = $assignmentOption->rombel;
                                        $optionGrade = $optionRombel?->gradeLevel;
                                    @endphp
                                    <option value="{{ $assignmentOption->id }}">
                                        {{ $optionSubject?->name ?? 'Mapel' }} ({{ $optionSubject?->code ?? '-' }})
                                        · {{ $optionGrade?->name ?? 'Kelas belum ditentukan' }}
                                        · {{ $optionRombel?->name ?? 'Rombel belum ditentukan' }}
                                    </option>
                                @endforeach
                            </select>
                            @error('selectedAssignmentId') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Semester Aktif</label>
                            <select wire:model="selectedSemesterId" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                                <option value="">Pilih semester aktif...</option>
                                @if($activeSemester)
                                    <option value="{{ $activeSemester->id }}">{{ $activeSemester->term }}</option>
                                @endif
                            </select>
                            @error('selectedSemesterId') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Rombel Peserta (terikat otomatis)</label>
                            <div class="w-full rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-sm font-semibold text-emerald-950">
                                @if($selectedAssignment)
                                    {{ $selectedAssignment->rombel?->gradeLevel?->name ?? 'Kelas tidak tersedia' }}
                                    · {{ $selectedAssignment->rombel?->name ?? 'Rombel tidak tersedia' }}
                                @else
                                    Pilih penugasan mapel terlebih dahulu
                                @endif
                            </div>
                            <p class="text-[11px] text-textSecondary mt-1">Peserta ujian dan sumber soal wajib mengikuti satu penugasan Guru yang sama. Rombel tidak dapat diganti terpisah dari mapel dan kelas.</p>
                        </div>
                    </div>

                    <div class="rounded-xl border border-cardBorder bg-white p-3 space-y-3">
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <div>
                                <p class="text-xs font-bold text-navy-900">Soal yang Otomatis Masuk Ujian</p>
                                <p class="text-[11px] text-textSecondary mt-1">Semua soal PUBLISHED dan versi current dari penugasan, mapel, kelas, serta madrasah ini akan masuk snapshot saat jadwal disimpan.</p>
                            </div>
                            <span class="shrink-0 rounded-full bg-emerald-50 border border-emerald-200 px-3 py-1 text-xs font-bold text-emerald-800">
                                {{ $availableQuestionVersions?->count() ?? 0 }} soal ditemukan
                            </span>
                        </div>

                        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-3 text-xs text-emerald-900">
                            <p class="font-bold">{{ $availableQuestionVersions?->count() ?? 0 }} soal terbit dan versi terkini siap masuk snapshot.</p>
                            <p class="mt-1">Exam Builder mengambil seluruh soal PUBLISHED/current yang sesuai penugasan ini secara otomatis. Soal DRAFT atau yang masih perlu diperbaiki tidak disertakan.</p>
                        </div>

                        <p class="text-[11px] text-textSecondary">Urutan snapshot mengikuti urutan sumber Bank Soal/DOCX. Seluruh soal yang memenuhi syarat otomatis disertakan; perubahan hanya dapat terjadi selama ujian masih DRAFT dan belum memiliki riwayat Attempt, jawaban, atau skor.</p>
                    </div>


                        </section>
                        <section class="exam-create-pane">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Durasi (Menit)</label>
                            <input wire:model="durationMinutes" type="number" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                            @error('durationMinutes') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Batas Attempt (Percobaan)</label>
                            <input wire:model="attemptLimit" type="number" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Tanggal &amp; Waktu Mulai (WIB / Jakarta)</label>
                            <input wire:model="startAt" type="datetime-local" step="60" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                            <p class="text-[11px] text-textSecondary mt-1">Gunakan waktu Indonesia Barat (WIB, Asia/Jakarta).</p>
                            @error('startAt') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Tanggal &amp; Waktu Selesai (WIB / Jakarta)</label>
                            <input wire:model="endAt" type="datetime-local" step="60" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                            <p class="text-[11px] text-textSecondary mt-1">Gunakan waktu Indonesia Barat (WIB, Asia/Jakarta).</p>
                            @error('endAt') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div>
                            <p class="text-xs font-bold text-indigo-950">Preview Soal Terpublikasi</p>
                            @if($editingExamId && $previewQuestionCount > 0)
                                <p class="text-[11px] text-indigo-800 mt-1">{{ $previewQuestionCount }} soal PUBLISHED/current dari penugasan ini masuk ke snapshot ujian. Soal DRAFT atau dari penugasan lain tidak disertakan. Preview menampilkan snapshot terakhir yang tersimpan; simpan perubahan terlebih dahulu untuk memperbaruinya.</p>
                            @else
                                <p class="text-[11px] text-indigo-800 mt-1">Simpan jadwal sebagai DRAFT terlebih dahulu. Setelah soal hasil impor diterbitkan di Bank Soal, simpan ulang jadwal agar seluruh soal PUBLISHED/current yang sesuai otomatis masuk snapshot.</p>
                            @endif
                        </div>
                        @if($editingExamId && $previewQuestionCount > 0 && $canPreviewCurrentExam)
                            <a href="{{ route('teacher.exams.preview', ['exam' => $editingExamId]) }}" target="_blank" rel="noopener noreferrer"
                                class="inline-flex items-center justify-center bg-indigo-600 hover:bg-indigo-700 text-white font-bold py-2 px-3 rounded-xl transition shadow-sm text-xs whitespace-nowrap">
                                👁️ Preview Soal
                            </a>
                        @else
                            <button type="button" disabled aria-disabled="true"
                                class="inline-flex items-center justify-center bg-gray-200 text-gray-500 font-bold py-2 px-3 rounded-xl text-xs cursor-not-allowed whitespace-nowrap">
                                👁️ Preview Soal
                            </button>
                        @endif
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Petunjuk Ujian</label>
                        <textarea wire:model="instructions" rows="2" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none"></textarea>
                    </div>

                    <div class="space-y-2 bg-contentBg p-3 rounded-xl border border-cardBorder text-xs">
                        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-emerald-900">
                            <p class="font-bold">Token masuk wajib digunakan.</p>
                            <p class="mt-1 text-[11px]">Sistem membuat token otomatis saat Guru menerbitkan ujian. Token dapat dilihat sebelum jadwal dimulai.</p>
                        </div>
                        <label class="flex items-center gap-2 font-bold text-navy-900">
                            <input type="checkbox" wire:model="shuffleQuestions" class="rounded text-emerald-600 focus:ring-emerald-600">
                            Acak Urutan Soal
                        </label>
                        <label class="flex items-center gap-2 font-bold text-navy-900">
                            <input type="checkbox" wire:model="shuffleOptions" class="rounded text-emerald-600 focus:ring-emerald-600">
                            Acak Pilihan Jawaban
                        </label>
                    </div>

                        </section>
                    </div>
                    <div class="flex justify-end gap-3 pt-3 border-t border-cardBorder exam-create-footer">
                        <button type="button" wire:click="$set('showModal', false)" class="px-4 py-2 text-xs font-bold text-textSecondary rounded-xl bg-gray-100">Tutup</button>
                        @can('create', \App\Models\Exam::class)
                            <button type="submit" class="px-4 py-2 text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-xl shadow-md">
                                {{ $editingExamId ? 'Simpan Perubahan Jadwal & Soal' : 'Simpan Jadwal Ujian' }}
                            </button>
                        @endcan
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
