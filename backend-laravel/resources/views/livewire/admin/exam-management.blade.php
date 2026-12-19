<div class="exam-management-component-root">
<div class="space-y-6">
    <div class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div>
            @if($pageMode === 'results')
                <h1 class="text-2xl font-bold text-navy-900">Penilaian &amp; Hasil Ujian</h1>
                <p class="mt-1 text-sm text-textSecondary">Pilih jadwal ujian untuk melihat rekap nilai siswa, koreksi esai, dan ketercapaian CP/TP.</p>
            @elseif($pageMode === 'analytics')
                <h1 class="text-2xl font-bold text-navy-900">Analisis Butir Soal &amp; Ekspor Laporan</h1>
                <p class="mt-1 text-sm text-textSecondary">Pilih ujian untuk meninjau analisis tingkat kesukaran/daya pembeda soal serta mengunduh laporan PDF &amp; Excel resmi.</p>
            @else
                <h1 class="text-2xl font-bold text-navy-900">Jadwal Ujian</h1>
                <p class="mt-1 text-sm text-textSecondary">Kelola asesmen dan pantau pelaksanaan ujian kelas.</p>
            @endif
        </div>
        @if($pageMode === 'schedule')
            @can('create', App\Models\Exam::class)
                <button wire:click="openCreateModal" class="rounded-xl bg-emerald-600 px-5 py-3 text-sm font-bold text-white">+ Buat Jadwal Ujian</button>
            @endcan
        @endif
    </div>
    <div class="rounded-2xl border border-cardBorder bg-white p-4 space-y-4">
        @if($pageMode === 'schedule')
            <div class="flex flex-wrap gap-2">
                @foreach(['ALL'=>'Semua','DRAFT'=>'Draft','PUBLISHED'=>'Terjadwal','ONGOING'=>'Berlangsung','COMPLETED'=>'Selesai','CANCELLED'=>'Dibatalkan'] as $key=>$label)
                    <button wire:click="$set('activeStatusTab','{{ $key }}')" class="rounded-full border px-4 py-2 text-xs font-bold {{ $activeStatusTab === $key ? 'border-emerald-600 bg-emerald-50 text-emerald-800' : 'border-cardBorder text-textSecondary' }}">{{ $label }} <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5">{{ $statusCounts[$key] ?? 0 }}</span></button>
                @endforeach
            </div>
        @else
            <p class="text-sm font-semibold text-textSecondary">{{ $pageMode === 'results' ? 'Daftar ujian terbit dan selesai' : 'Daftar ujian yang telah selesai' }}</p>
        @endif
        <input wire:model.live.debounce.300ms="search" type="search" placeholder="Cari nama ujian atau mata pelajaran..." class="w-full rounded-xl border border-cardBorder px-4 py-3 text-sm">
    </div>
    @if (session()->has('message'))<div class="rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('message') }}</div>@endif
    @if (session()->has('error'))<div class="rounded-xl bg-red-50 p-4 text-sm text-red-800">{{ session('error') }}</div>@endif
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        @forelse($exams as $exam)
            @php($cardStatus = $exam->card_status)
            @php($totalParticipants = $exam->participants->count())
            @php($finishedAttempts = $exam->attempts->whereIn('status', ['SUBMITTED','COMPLETED','FINALIZED'])->count())
            @php($statusClass = ['DRAFT'=>'bg-amber-50 text-amber-800','PUBLISHED'=>'bg-blue-50 text-blue-800','ONGOING'=>'bg-emerald-50 text-emerald-800','COMPLETED'=>'bg-gray-100 text-gray-700','CANCELLED'=>'bg-rose-50 text-rose-800'][$cardStatus] ?? 'bg-gray-100 text-gray-700')
            <article wire:key="exam-card-{{ $exam->id }}" class="flex flex-col justify-between rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
                <div class="space-y-4">
                    <div class="flex items-start justify-between gap-3"><div><span class="text-xs font-semibold text-emerald-700">{{ $exam->assessment->subject->name ?? 'Asesmen' }} · {{ data_get($exam->assessment_context_snapshot, 'assignment.rombel_name', 'Rombel') }}</span><h2 class="mt-2 text-lg font-bold text-navy-900">{{ $exam->title }}</h2><span class="mt-2 inline-flex rounded-full border px-2.5 py-1 text-[10px] font-bold {{ $exam->delivery_mode === 'ONLINE' ? 'border-indigo-200 bg-indigo-50 text-indigo-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800' }}">{{ $exam->delivery_mode === 'ONLINE' ? 'Full Online' : 'Semi-Online' }}</span></div><span class="shrink-0 rounded-full px-3 py-1 text-xs font-bold {{ $statusClass }}">{{ $cardStatus }}</span></div>
                    <div class="grid grid-cols-2 gap-3 rounded-xl bg-contentBg p-3 text-xs text-textSecondary">
                        <div><b class="block text-navy-900">Tanggal</b>{{ $exam->start_at?->format('d M Y') ?? '-' }}</div>
                        <div><b class="block text-navy-900">Waktu (WIB)</b>{{ $exam->start_at?->format('H:i') ?? '-' }}–{{ $exam->end_at?->format('H:i') ?? '-' }} · {{ (int) floor($exam->duration_seconds/60) }} menit</div>
                        <div><b class="block text-navy-900">Soal</b>{{ $exam->snapshots->count() }}</div>
                        <div><b class="block text-navy-900">Peserta</b>{{ $totalParticipants }} siswa</div>
                        @if($pageMode !== 'schedule')
                            <div><b class="block text-navy-900">Peserta selesai</b>{{ $finishedAttempts }} / {{ $totalParticipants }}</div>
                        @endif
                    </div>
                    @if($pageMode !== 'schedule' || $cardStatus === 'ONGOING' || $cardStatus === 'COMPLETED')
                        <div class="space-y-1"><div class="flex justify-between text-xs"><span>{{ $cardStatus === 'ONGOING' ? 'Progres pengerjaan' : 'Penyelesaian' }}</span><b>{{ $totalParticipants ? round(($finishedAttempts/$totalParticipants)*100) : 0 }}%</b></div><div class="h-2 overflow-hidden rounded-full bg-gray-100"><div class="h-full rounded-full bg-emerald-600" style="width: {{ $totalParticipants ? min(100, ($finishedAttempts/$totalParticipants)*100) : 0 }}%"></div></div></div>
                    @endif
                </div>
                <div class="mt-5 flex flex-wrap gap-2 border-t border-cardBorder pt-4 text-xs">
                    @if($pageMode === 'results')
                        @can('viewExamResults', $exam)
                            <a href="{{ route('teacher.exams.results',['exam'=>$exam->id]) }}" class="rounded-lg bg-emerald-600 px-3 py-2 font-bold text-white">Lihat Hasil</a>
                            <button wire:click="openParticipantsModal('{{ $exam->id }}')" class="rounded-lg border border-slate-400 bg-white px-3 py-2 font-semibold text-slate-900 hover:bg-slate-100">Detail Peserta</button>
                        @endcan
                    @elseif($pageMode === 'analytics')
                        @can('viewExamResults', $exam)
                            <a href="{{ route('teacher.exams.analytics',['exam'=>$exam->id]) }}" class="rounded-lg bg-blue-600 px-3 py-2 font-bold text-white">Analisis Soal</a>
                            <a href="{{ route('teacher.exams.export.excel',['exam'=>$exam->id]) }}" class="rounded-lg bg-teal-700 px-3 py-2 font-bold text-white">Rekap Excel (.xlsx)</a>
                            <a href="{{ route('teacher.exams.export.pdf',['exam'=>$exam->id]) }}" class="rounded-lg bg-slate-700 px-3 py-2 font-bold text-white">Rekap PDF</a>
                            <button wire:click="openDetailModal('{{ $exam->id }}')" class="rounded-lg border border-slate-400 bg-white px-3 py-2 font-semibold text-slate-900 hover:bg-slate-100">Ringkasan Ujian</button>
                        @endcan
                    @elseif($cardStatus === 'DRAFT')
                        @can('update', $exam)<button wire:click="openEditModal('{{ $exam->id }}')" class="rounded-lg bg-blue-600 px-3 py-2 font-bold text-white">Edit</button>@endcan
                        @can('delete', $exam)<button wire:click="deleteExam('{{ $exam->id }}')" wire:confirm="Hapus jadwal ujian DRAFT ini? Tindakan ini hanya mengarsipkan jadwal tanpa menghapus arsip penilaian." wire:loading.attr="disabled" wire:target="deleteExam" class="rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 font-bold text-rose-700 hover:bg-rose-100">Hapus</button>@endcan
                        @if($exam->snapshots->isNotEmpty())<a href="{{ route('teacher.exams.preview',['exam'=>$exam->id]) }}" class="rounded-lg bg-indigo-600 px-3 py-2 font-bold text-white">Soal</a>@endif
                        <button wire:click="openParticipantsModal('{{ $exam->id }}')" class="rounded-lg border border-slate-400 bg-white px-3 py-2 font-semibold text-slate-900 hover:bg-slate-100">Peserta</button>
                        @can('lock', $exam)<button wire:click="lockExam('{{ $exam->id }}')" wire:confirm="Publikasikan dan kunci ujian ini?" class="rounded-lg bg-emerald-600 px-3 py-2 font-bold text-white">Publikasikan</button>@endcan
                    @elseif($cardStatus === 'PUBLISHED')
                        <button wire:click="openDetailModal('{{ $exam->id }}')" class="rounded-lg border border-slate-400 bg-white px-3 py-2 font-semibold text-slate-900 hover:bg-slate-100">Detail</button>
                        <a href="{{ route('teacher.exams.preview',['exam'=>$exam->id]) }}" class="rounded-lg bg-indigo-600 px-3 py-2 font-bold text-white">Soal</a>
                        <button wire:click="openParticipantsModal('{{ $exam->id }}')" class="rounded-lg border px-3 py-2">Peserta</button>
                        <button wire:click="openRescheduleModal('{{ $exam->id }}')" class="rounded-lg bg-blue-600 px-3 py-2 font-bold text-white">Jadwalkan Ulang</button>
                        <button wire:click="confirmStopExam('{{ $exam->id }}')" wire:confirm="Batalkan ujian yang belum memiliki pengerjaan?" class="rounded-lg bg-rose-600 px-3 py-2 font-bold text-white">Batalkan Ujian</button>
                    @elseif($cardStatus === 'ONGOING')
                        @can('monitor', $exam)<a href="{{ route('exams.monitoring',['exam'=>$exam->id]) }}" class="rounded-lg bg-navy-900 px-3 py-2 font-bold text-white">Monitor Peserta</a>@endcan
                        <button wire:click="openDetailModal('{{ $exam->id }}')" class="rounded-lg border px-3 py-2">Detail</button>
                        <button wire:click="confirmStopExam('{{ $exam->id }}')" wire:confirm="Hentikan ujian yang sedang berlangsung?" class="rounded-lg bg-rose-600 px-3 py-2 font-bold text-white">Hentikan Ujian</button>
                    @elseif($cardStatus === 'COMPLETED')
                        @can('viewExamResults', $exam)
                            <a href="{{ route('teacher.exams.results',['exam'=>$exam->id]) }}" class="rounded-lg bg-emerald-600 px-3 py-2 font-bold text-white">Lihat Hasil</a>
                            <a href="{{ route('teacher.exams.analytics',['exam'=>$exam->id]) }}" class="rounded-lg bg-blue-600 px-3 py-2 font-bold text-white">Analisis Soal</a>
                            <a href="{{ route('teacher.exams.export.excel',['exam'=>$exam->id]) }}" class="rounded-lg bg-teal-700 px-3 py-2 font-bold text-white">Rekap Excel</a>
                            <a href="{{ route('teacher.exams.export.pdf',['exam'=>$exam->id]) }}" class="rounded-lg bg-slate-700 px-3 py-2 font-bold text-white">Rekap PDF</a>
                        @endcan
                        <button wire:click="openDetailModal('{{ $exam->id }}')" class="rounded-lg border px-3 py-2">Detail</button>
                    @else
                        <button wire:click="openDetailModal('{{ $exam->id }}')" class="rounded-lg border px-3 py-2">Detail</button>
                    @endif
                </div>
            </article>
        @empty
            <div class="col-span-full rounded-2xl border border-cardBorder bg-white p-12 text-center text-sm text-textSecondary">Tidak ada jadwal ujian yang sesuai filter.</div>
        @endforelse
    </div>
    <div class="rounded-xl border border-cardBorder bg-white p-4">{{ $exams->links() }}</div>

    @if($detailExam)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"><section class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 text-slate-900">
            <div class="flex justify-between"><h2 class="text-lg font-bold">Detail Ujian</h2><button wire:click="closeDetailModal" class="font-bold text-slate-900 hover:text-slate-600" aria-label="Tutup">✕</button></div>
            <h3 class="mt-4 font-bold">{{ $detailExam->title }}</h3><p class="text-sm">{{ $detailExam->assessment->subject->name ?? '-' }} · {{ $detailExam->current_status }}</p>
            <dl class="mt-4 grid grid-cols-2 gap-3 text-sm"><div>Mulai: {{ $detailExam->start_at?->format('d-m-Y H:i') }}</div><div>Selesai: {{ $detailExam->end_at?->format('d-m-Y H:i') }}</div><div>Durasi: {{ floor($detailExam->duration_seconds/60) }} menit</div><div>Token: {{ $detailExam->token ?? '-' }}</div><div>Acak soal: {{ $detailExam->shuffle_questions ? 'Ya':'Tidak' }}</div><div>Acak opsi: {{ $detailExam->shuffle_options ? 'Ya':'Tidak' }}</div><div>Snapshot: {{ $detailExam->snapshots->count() }} soal</div><div>Locked: {{ $detailExam->locked_at ? 'Ya':'Tidak' }}</div></dl>
            <button wire:click="closeDetailModal" class="mt-5 rounded-lg border px-4 py-2">Tutup</button>
        </section></div>
    @endif
    @if($participantsExam)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"><section class="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-white p-6 text-slate-900">
            <div class="flex justify-between"><h2 class="text-lg font-bold">Peserta Ujian</h2><button wire:click="closeParticipantsModal" class="font-bold text-slate-900 hover:text-slate-600" aria-label="Tutup">✕</button></div>
            <p class="mt-2 text-sm">{{ $participantsExam->title }} · {{ $participantsExam->participants->count() }} peserta</p>
            @if(in_array($participantsExam->status, ['DRAFT', 'PUBLISHED'], true))
                <button type="button" wire:click="syncParticipants('{{ $participantsExam->id }}')" wire:loading.attr="disabled" wire:target="syncParticipants"
                    class="mt-3 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-bold text-white disabled:opacity-50">
                    <span wire:loading.remove wire:target="syncParticipants">Sinkronkan Roster Peserta</span>
                    <span wire:loading wire:target="syncParticipants">Menyinkronkan...</span>
                </button>
                <p class="mt-1 text-xs text-textSecondary">Peserta baru dari rombel aktif akan ditambahkan. Peserta dan riwayat yang sudah ada tidak dihapus.</p>
            @endif
            <ul class="mt-4 divide-y">@foreach($participantsExam->participants as $participant)<li class="py-2 text-sm text-slate-900">{{ $participant->user?->name ?? $participant->user_id }} <span class="float-right text-xs text-textSecondary">{{ $participant->status }}</span></li>@endforeach</ul>
            <button wire:click="closeParticipantsModal" class="mt-5 rounded-lg border px-4 py-2">Tutup</button>
        </section></div>
    @endif

    @if($pendingStopExamId)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <section class="w-full max-w-md rounded-2xl bg-white p-6">
                <h2 class="text-lg font-bold">{{ $stopMode === 'complete' ? 'Hentikan Ujian' : 'Batalkan Ujian' }}</h2>
                <p class="mt-2 text-sm text-textSecondary">{{ $stopMode === 'complete' ? 'Ujian akan ditutup sekarang. Attempt yang sedang berjalan tidak dihapus dan riwayat jawaban tetap dipertahankan.' : 'Pembatalan hanya dapat dilakukan jika belum ada attempt siswa.' }}</p>
                <div class="mt-5 flex justify-end gap-2">
                    <button wire:click="$set('pendingStopExamId', null)" class="rounded-lg border px-4 py-2">Kembali</button>
                    <button wire:click="stopExam('{{ $stopMode }}')" wire:loading.attr="disabled" class="rounded-lg bg-rose-600 px-4 py-2 font-bold text-white">Konfirmasi</button>
                </div>
            </section>
        </div>
    @endif
    @if($rescheduleExam)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"><section class="w-full max-w-lg rounded-2xl bg-white p-6 text-slate-900">
            <h2 class="text-lg font-bold">Jadwalkan Ulang</h2>
            <label class="mt-3 block text-xs font-bold">Mulai</label><input type="datetime-local" wire:model="rescheduleStartAt" class="w-full rounded-lg border p-2">
            <label class="mt-3 block text-xs font-bold">Selesai</label><input type="datetime-local" wire:model="rescheduleEndAt" class="w-full rounded-lg border p-2">
            <label class="mt-3 block text-xs font-bold">Durasi (menit)</label><input type="number" min="1" max="600" wire:model="rescheduleDurationMinutes" class="w-full rounded-lg border p-2">
            @error('rescheduleStartAt')<p class="text-xs text-red-600">{{ $message }}</p>@enderror @error('rescheduleEndAt')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            <div class="mt-5 flex justify-end gap-2"><button wire:click="$set('rescheduleExamId',null)" class="rounded-lg border border-slate-400 bg-white px-4 py-2 font-semibold text-slate-900 hover:bg-slate-100">Batal</button><button wire:click="saveReschedule" class="rounded-lg bg-emerald-600 px-4 py-2 font-bold text-white">Simpan Jadwal</button></div>
        </section></div>
    @endif

    <!-- Create / Edit Exam Modal -->
        <style>
            .exam-create-overlay {
                position: fixed; inset: 0; z-index: 50; display: flex;
                align-items: center; justify-content: center; padding: 2vh 2vw;
                background: rgba(0,0,0,.62); backdrop-filter: blur(4px); overflow: hidden;
            }
            .exam-create-dialog {
                color: #0f172a;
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
        <div class="exam-create-overlay" style="{{ $showModal ? '' : 'display:none' }}">
            <div class="exam-create-dialog">
                <div class="flex justify-between items-center border-b border-cardBorder pb-3 mb-3 exam-create-header">
                    <h3 class="text-lg font-bold text-navy-900">
                        {{ $editingExamId ? 'Edit Ujian' : 'Buat Ujian Baru' }}
                    </h3>
                    <button wire:click="$set('showModal', false)" class="text-slate-900 hover:text-slate-600 font-bold text-lg" aria-label="Tutup">✕</button>
                </div>

                <form wire:submit.prevent="saveExam" class="exam-create-form">
                    <div class="exam-create-grid">
                        <section class="exam-create-pane">
                    <div>
                        <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Judul Ujian</label>
                        <input wire:model="title" type="text" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none" placeholder="Contoh: Asesmen Sumatif Akhir Semester Akidah Akhlak Kelas 5">
                        @error('title') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                    </div>

                    <div class="rounded-xl border border-indigo-200 bg-indigo-50/50 p-3 space-y-2">
                        <label class="block text-xs font-bold text-navy-900 uppercase">Mode Pelaksanaan Ujian</label>
                        @if($isSchoolWide)
                            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm font-bold text-amber-900">
                                {{ $deliveryMode === 'ONLINE' ? 'Full Online (PJJ / Jarak Jauh)' : 'Semi-Online (Ruang Kelas / Mode Pesawat)' }}
                                <p class="mt-1 text-[11px] font-normal">Mode ditentukan oleh kebijakan Admin Madrasah untuk Ujian Serentak</p>
                            </div>
                        @else
                            <select wire:model.live="deliveryMode" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                                <option value="SEMI_ONLINE">Semi-Online (Ruang Kelas / Mode Pesawat)</option>
                                <option value="ONLINE">Full Online (PJJ / Jarak Jauh)</option>
                            </select>
                            @if($deliveryMode === 'ONLINE')
                                <p class="text-[11px] text-indigo-900">Untuk ujian dari rumah; koneksi internet tetap aktif, wajib kamera depan, tanpa peringatan Mode Pesawat.</p>
                            @else
                                <p class="text-[11px] text-emerald-900">Direkomendasikan untuk ujian di kelas; paket soal diunduh ke perangkat siswa, ada peringatan Mode Pesawat, tanpa kamera.</p>
                            @endif
                        @endif
                        @error('deliveryMode') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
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
                            @if(\App\Livewire\Admin\ExamManagement::isTkaEligibleGradeName($selectedAssignment?->rombel?->gradeLevel?->name))
                                <option value="Simulasi TKA">Simulasi TKA</option>
                                <option value="Uji Coba TKA">Uji Coba TKA</option>
                                <option value="Try Out TKA">Try Out TKA</option>
                            @endif
                            <option value="Try Out AM">Try Out AM</option>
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
                                @foreach(($assignmentRows ?? []) as $row)
                                    @php($assignmentOption = data_get($row, 'assignment') ?? null)
                                    @if($assignmentOption)
                                        <option value="{{ $assignmentOption->id }}">
                                            {{ $assignmentOption->subject?->name ?? 'Mapel' }} ({{ $assignmentOption->subject?->code ?? '-' }})
                                            · {{ $assignmentOption->rombel?->gradeLevel?->name ?? 'Kelas belum ditentukan' }}
                                            · {{ $assignmentOption->rombel?->name ?? 'Rombel belum ditentukan' }}
                                        </option>
                                    @endif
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

                    <div class="rounded-xl border border-sky-200 bg-sky-50/60 p-3 space-y-3">
                        <div>
                            <p class="text-xs font-bold text-navy-900">CP, TP &amp; ATP (Otomatis — Opsional)</p>
                            <p class="text-[11px] text-textSecondary mt-1">Terisi otomatis sesuai Mapel &amp; Kelas. Silakan sesuaikan atau kosongkan bila tidak diperlukan.</p>
                        </div>

                        @if(($cpOptions ?? collect())->isNotEmpty() || ($outcomes ?? collect())->isNotEmpty())
                            @if(($cpOptions ?? collect())->isNotEmpty())
                                <div>
                                    <p class="mb-2 text-[11px] font-bold uppercase tracking-wide text-navy-800">Capaian Pembelajaran (CP)</p>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                        @foreach($cpOptions as $cp)
                                            <label wire:key="exam-cp-{{ $cp['id'] }}" class="flex items-start gap-2 rounded-lg border border-sky-100 bg-white px-3 py-2 text-xs">
                                                <input type="checkbox" wire:model="selectedCpIds" value="{{ $cp['id'] }}" class="mt-0.5 rounded text-emerald-600 focus:ring-emerald-600">
                                                <span><span class="font-semibold">{{ $cp['code'] }}</span> — {{ $cp['title'] }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            @if(($outcomes ?? collect())->isNotEmpty())
                                <div>
                                    <p class="mb-2 text-[11px] font-bold uppercase tracking-wide text-navy-800">Tujuan Pembelajaran (TP) &amp; Alur Tujuan Pembelajaran (ATP)</p>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                        @foreach($outcomes as $outcome)
                                            <label wire:key="exam-outcome-{{ $outcome['id'] }}" class="flex items-start gap-2 rounded-lg border border-sky-100 bg-white px-3 py-2 text-xs">
                                                <input type="checkbox" wire:model="selectedOutcomeIds" value="{{ $outcome['id'] }}" class="mt-0.5 rounded text-emerald-600 focus:ring-emerald-600">
                                                <span><span class="font-semibold">{{ $outcome['outcome_type'] }} · {{ $outcome['code'] }}</span> — {{ $outcome['title'] }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        @else
                            <p class="rounded-lg border border-sky-100 bg-white px-3 py-2 text-[11px] text-sky-900">Master CP/TP/ATP belum tersedia untuk penugasan ini. Jadwal ujian tetap dapat disimpan tanpa pemetaan kurikulum.</p>
                        @endif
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
                        @if(auth()->user()?->can('create', \App\Models\Exam::class))
                            <button type="submit" class="px-4 py-2 text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-xl shadow-md">
                                {{ $editingExamId ? 'Simpan Perubahan Jadwal & Soal' : 'Simpan Jadwal Ujian' }}
                            </button>
                        @endif
                    </div>
                </form>
            </div>
        </div>
</div>
</div>