<div class="mx-auto max-w-7xl space-y-6 p-4 md:p-8">
    @php($isPengawasPortal = str_starts_with($page, 'pengawas.'))
    <header class="flex flex-wrap items-center justify-between gap-4">
        <div><p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Portal {{ $portalTitle }}</p>
            <h1 class="mt-1 text-2xl font-extrabold text-navy-900">{{ $page === 'kamad.teachers' || $page === 'pengawas.teachers' ? 'Rapor Kinerja Guru' : (in_array($page, ['kamad.reports', 'pengawas.reports'], true) ? 'Bukti Fisik & Laporan' : 'Dashboard Supervisi & Kesiapan PKKM') }}</h1>
            <p class="mt-1 text-sm text-textSecondary">@if($page === 'kamad.teachers')Penilaian PKG dan catatan pembinaan dapat diisi, disunting, lalu disimpan pada halaman ini.@elseif($page === 'pengawas.teachers')Pemantauan kinerja guru, pencatatan supervisi, dan verifikasi PKG pada periode terpilih.@elseif(in_array($page, ['kamad.reports', 'pengawas.reports'], true))Arsip bukti fisik dan laporan evaluasi pada instalasi madrasah ini.@else Ringkasan kesiapan dan pemantauan evaluasi madrasah.@endif</p></div>
    </header>

    @if($kamadIdentity)
        <section class="rounded-xl border {{ $kamadIdentity['is_valid'] ? 'border-cardBorder bg-white' : 'border-amber-300 bg-amber-50' }} p-4" aria-label="Identitas Kepala Madrasah">
            <h2 class="font-bold text-navy-900">Identitas Kepala Madrasah</h2>
            @if($kamadIdentity['is_valid'])
                <p class="mt-2 text-sm">{{ $kamadIdentity['name'] !== '' ? $kamadIdentity['name'] : 'Nama belum diisi' }} · {{ $kamadIdentity['employment_status'] }}</p>
                <p class="text-sm text-textSecondary">{{ $kamadIdentity['employment_status'] === 'ASN' ? 'NIP: '.$kamadIdentity['nip'] : 'NIP: Tidak dipersyaratkan untuk Non-ASN' }}</p>
            @else
                <p role="alert" class="mt-2 text-sm text-amber-800">Identitas Kamad belum valid. Status kepegawaian harus ASN atau Non-ASN; Kamad berstatus ASN wajib memiliki NIP 18 digit. Perbarui profil sebelum identitas digunakan pada dokumen resmi.</p>
            @endif
        </section>
    @endif

    @if(in_array($page, ['kamad.teachers', 'pengawas.teachers', 'kamad.reports', 'pengawas.reports'], true))
        <section class="rounded-xl border border-cardBorder bg-white p-4">
            <label class="block text-sm font-semibold text-navy-900">Tahun Ajaran / Periode Akademik
                <select wire:model.live="selectedAcademicYearId" class="mt-2 w-full rounded-lg border border-cardBorder p-3 md:max-w-md">
                    <option value="">Semua periode akademik</option>
                    @foreach($academicYears as $academicYear)
                        <option value="{{ $academicYear->id }}">{{ $academicYear->name }}{{ $academicYear->is_active ? ' (Aktif)' : '' }}</option>
                    @endforeach
                </select>
            </label>
        </section>
    @endif

    @if(in_array($page, ['kamad.dashboard', 'pengawas.dashboard'], true))
        <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5" aria-label="Ringkasan eksekutif">
            @foreach([['Siswa Aktif',$totalStudents],['Guru Aktif',$totalTeachers],['Ujian Berlangsung',$activeExams],['Kehadiran',$attendanceRate === null ? '—' : number_format($attendanceRate,1).'%'],['Rata-rata Hasil Ujian',$averageExamResult === null ? '—' : number_format($averageExamResult,2)]] as [$label,$value])
                <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase text-textSecondary">{{ $label }}</p><p class="mt-2 text-3xl font-extrabold text-navy-900">{{ is_numeric($value) ? number_format($value) : $value }}</p></article>
            @endforeach
        </section>
        <section class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
            <h2 class="text-lg font-bold text-navy-900">Indikator Kesiapan Bukti Fisik PKKM</h2>
            <div class="mt-4 grid gap-4 sm:grid-cols-3">
                <div><p class="text-sm text-textSecondary">Guru dengan bank soal terpetakan CP/TP/ATP</p><p class="text-2xl font-bold">{{ $readiness['mapped_teacher_count'] }} / {{ $totalTeachers }} ({{ $readiness['mapped_teacher_percent'] }}%)</p></div>
                <div><p class="text-sm text-textSecondary">Ujian terlaksana · berita acara terkunci</p><p class="text-2xl font-bold">{{ $readiness['completed_exams'] }} · {{ $readiness['minutes_available'] }}</p></div>
                <div><p class="text-sm text-textSecondary">Analisis butir · ketuntasan siswa</p><p class="text-lg font-bold">{{ $readiness['analysis_available'] ? 'Tersedia' : 'Belum tersedia' }} · {{ $readiness['completion_rate'] === null ? '—' : $readiness['completion_rate'].'%' }}</p></div>
            </div>
            <div class="mt-5 flex flex-wrap gap-3"><a class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white" href="{{ route($isPengawasPortal ? 'pengawas.teachers' : 'kamad.teachers') }}">Rapor Kinerja Guru</a><a class="rounded-lg border border-cardBorder px-4 py-2 text-sm font-bold" href="{{ route($isPengawasPortal ? 'pengawas.reports' : 'kamad.reports') }}">Bukti Fisik & Laporan</a></div>
        </section>
        @if($isPengawasPortal)
            <section class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
                <h2 class="text-lg font-bold text-navy-900">Catatan Supervisi Pengawas Terbaru</h2>
                <div class="mt-3 divide-y">
                    @forelse($recentSupervisionNotes as $entry)
                        <article class="py-3"><p class="text-xs text-textSecondary">{{ $entry['teacher_name'] ?? 'Guru' }} · {{ $entry['author_name'] ?? 'Pengawas' }} · {{ $entry['created_at'] ?? '—' }}</p><p class="mt-1 text-sm">{{ $entry['note'] ?? '' }}</p>@if(!empty($entry['follow_up']))<p class="mt-1 text-xs text-textSecondary">Tindak lanjut: {{ $entry['follow_up'] }}</p>@endif</article>
                    @empty
                        <p class="py-4 text-sm text-textSecondary">Belum ada catatan supervisi pengawas.</p>
                    @endforelse
                </div>
                <div class="mt-4 flex flex-wrap gap-3"><a class="text-sm font-bold text-emerald-700 underline" href="{{ route('pengawas.teachers') }}">Buka Rapor Kinerja Guru</a><a class="text-sm font-bold text-emerald-700 underline" href="{{ route('pengawas.reports') }}">Buka Bukti Fisik & Laporan</a></div>
            </section>
        @endif
        <section class="rounded-2xl border border-cardBorder bg-white p-5"><h2 class="font-bold">Ringkasan Pelaksanaan Ujian</h2><div class="mt-3 divide-y">@forelse($exams as $exam)<div class="flex flex-wrap justify-between gap-2 py-3"><strong>{{ $exam->title }}</strong><span class="text-sm text-textSecondary">{{ $exam->subject?->name ?? '—' }} · {{ $exam->status }}</span></div>@empty<p class="py-4 text-sm text-textSecondary">Belum ada ujian.</p>@endforelse</div></section>

    @elseif(in_array($page, ['kamad.teachers', 'pengawas.teachers'], true))
        @if(session('supervision-status'))<p role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('supervision-status') }}</p>@endif
        @if($isPengawasPortal)
            <section class="rounded-xl border border-cardBorder bg-white p-4 space-y-3">
                <h2 class="font-bold">Filter Rapor PKG</h2>
                <div class="grid gap-3 md:grid-cols-3">
                    <input wire:model.live.debounce.300ms="teacherSearch" class="rounded-lg border p-2" placeholder="Cari nama / NIP guru">
                    <select wire:model.live="teacherSubjectFilter" class="rounded-lg border p-2"><option value="">Semua mata pelajaran</option>@foreach($subjectOptions as $subject)<option value="{{ $subject->name }}">{{ $subject->name }}</option>@endforeach</select>
                    <select wire:model.live="performanceFilter" class="rounded-lg border p-2"><option value="">Semua predikat</option>@foreach(['Amat Baik','Baik','Cukup','Perlu Pembinaan'] as $predicate)<option value="{{ $predicate }}">{{ $predicate }}</option>@endforeach</select>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('pengawas.teachers.performance.pdf', ['search' => $teacherSearch ?: null, 'subject' => $teacherSubjectFilter ?: null, 'performance' => $performanceFilter ?: null, 'academic_year_id' => $selectedAcademicYearId ?: null]) }}" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">Unduh Rekap Rapor Kinerja Seluruh Guru (PDF)</a>
                    <a href="{{ route('pengawas.teachers.performance.excel', ['search' => $teacherSearch ?: null, 'subject' => $teacherSubjectFilter ?: null, 'performance' => $performanceFilter ?: null, 'academic_year_id' => $selectedAcademicYearId ?: null]) }}" class="rounded-lg border border-emerald-700 px-4 py-2 text-sm font-bold text-emerald-800">Ekspor Kinerja CBT (.xlsx)</a>
                </div>
            </section>
        @endif
        <section class="space-y-4">
            @forelse($teachers as $row)
                @php($teacher = $row['profile']) @php($metric = $row['metrics'])
                <article wire:key="teacher-{{ $teacher->user_id }}" class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            @if($teacher->user?->avatar_url)<img src="{{ $teacher->user->avatar_url }}" alt="Foto {{ $teacher->user->name }}" class="h-12 w-12 rounded-full object-cover">@else<div class="flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 font-bold text-emerald-800">{{ mb_strtoupper(mb_substr($teacher->full_name ?: $teacher->user?->name ?: '?',0,1)) }}</div>@endif
                            <div><h2 class="font-bold text-navy-900">{{ $teacher->full_name ?: $teacher->user?->name }}</h2><p class="text-xs text-textSecondary">NIP/NUPTK: {{ $teacher->nip ?: $teacher->nuptk ?: '—' }} · {{ implode(', ', $metric['subjects']) ?: 'Mapel belum ditetapkan' }}</p></div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if($metric['verification_status'] === 'Terverifikasi Pengawas')
                                <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800">Terverifikasi Pengawas</span>
                            @elseif($metric['pkg_assessment'])
                                <span class="rounded-full bg-sky-100 px-3 py-1 text-xs font-bold text-sky-800">Sudah Dinilai Kamad</span>
                            @else
                                <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800">Belum Dinilai PKG</span>
                            @endif
                            <button wire:click="selectTeacher('{{ $teacher->user_id }}')" class="rounded-lg border border-emerald-700 px-3 py-2 text-sm font-bold text-emerald-800">{{ $isPengawasPortal ? 'Detail & Catatan' : 'Nilai PKG & Pembinaan' }}</button>
                        </div>
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-3 text-sm md:grid-cols-4">
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Bank soal / CP-TP</p><p class="font-bold">{{ $metric['question_count'] }} paket/butir · {{ $metric['mapped_percent'] }}%</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Ujian selesai / aktif</p><p class="font-bold">{{ $metric['completed_exams'] }} / {{ $metric['active_exams'] }}</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Analisis butir</p><p class="font-bold">{{ $metric['analysis_available'] ? 'Tersedia' : 'Belum tersedia' }}</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Rata-rata / ketuntasan</p><p class="font-bold">{{ $metric['average_score'] ?? '—' }} / {{ $metric['completion_percent'] === null ? '—' : $metric['completion_percent'].'%' }}</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Predikat Kinerja</p><p class="font-bold">{{ $metric['predicate'] }} · {{ $metric['performance_score'] }}%</p></div>
                        <div class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">Catatan Pembinaan Kamad</p><p class="font-bold">{{ collect($metric['notes'])->where('author_role', 'KAMAD')->count() }} catatan</p></div>
                    </div>
                    @if($metric['pkg_assessment'])
                        <div class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm">
                            <h3 class="font-bold text-emerald-900">Hasil PKG dari Kepala Madrasah</h3>
                            <div class="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                <p>Perencanaan &amp; Pemetaan CP/TP: <strong>{{ $metric['pkg_assessment']['pedagogical'] }}/4</strong></p>
                                <p>Kedisiplinan &amp; Ketertiban Evaluasi: <strong>{{ $metric['pkg_assessment']['personality'] }}/4</strong></p>
                                <p>Komunikasi &amp; Umpan Balik Hasil Belajar: <strong>{{ $metric['pkg_assessment']['social'] }}/4</strong></p>
                                <p>Kualitas Konstruksi Butir Soal &amp; PKB: <strong>{{ $metric['pkg_assessment']['professional'] }}/4</strong></p>
                                <p>4 Indikator Otomatis Bukti Digital CBT: <strong>{{ $metric['pkg_assessment']['competency_7_automatic'] }}/100</strong></p>
                                <p>Nilai Akhir: <strong>{{ $metric['pkg_assessment']['final_score'] }}/100 · {{ $metric['pkg_assessment']['predicate'] }}</strong></p>
                            </div>
                            <p class="mt-2">Skor Observasi Perangkat Asesmen oleh Kamad: {{ $metric['pkg_assessment']['observed_score'] }}/100.</p><p>Nilai akhir = 50% skor observasi + 50% rata-rata empat indikator otomatis CBT: pemetaan CP/TP, keterlaksanaan ujian, ketersediaan analisis butir, dan persentase ketuntasan siswa.</p><p>Prioritas PKB Kamad: {{ $metric['pkg_assessment']['priority_pkb'] ?: '—' }}</p>
                            <p>Catatan Pembinaan: {{ $metric['pkg_assessment']['kamad_coaching_note'] ?: '—' }}</p>
                            @if($isPengawasPortal)
                                <p class="mt-2 font-semibold text-emerald-900">Status: {{ $metric['verification_status'] }}</p>
                                @if($metric['verification_status'] === 'Terverifikasi Pengawas')
                                    <p class="text-xs text-emerald-900">Diverifikasi oleh {{ $metric['verified_by'] ?: 'Pengawas' }} · {{ $metric['verified_at'] ?: '—' }}</p>
                                @else
                                    <p class="text-xs text-textSecondary">Penilaian ini menunggu verifikasi Pengawas.</p>
                                @endif
                            @endif
                        </div>
                    @endif
                </article>
            @empty <p class="rounded-xl bg-white p-6 text-sm text-textSecondary">Belum ada guru aktif.</p> @endforelse
        </section>
        @if($selectedTeacher)
            <section wire:key="supervision-history-{{ $selectedTeacher->user_id }}-{{ $selectedAcademicYearId ?: 'all' }}" class="rounded-2xl border border-emerald-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between gap-3"><h2 class="text-lg font-bold">Riwayat Pembinaan — {{ $selectedTeacher->full_name ?: $selectedTeacher->user?->name }}</h2><button type="button" wire:click="closeTeacherDetails" class="text-sm text-textSecondary">Tutup</button></div>
                <div class="mt-4 space-y-3">@forelse($selectedNotes as $entry)<article class="rounded-lg bg-gray-50 p-3"><p class="text-xs text-textSecondary">{{ $entry['author_name'] ?? '—' }} · {{ $entry['author_role'] ?? '—' }} · {{ $entry['created_at'] ?? '—' }}</p><p class="mt-2 text-sm">{{ $entry['note'] ?? '' }}</p>@if(!empty($entry['follow_up']))<p class="mt-2 text-sm"><strong>Tindak lanjut:</strong> {{ $entry['follow_up'] }}</p>@endif</article>@empty<p class="text-sm text-textSecondary">Belum ada catatan pembinaan.</p>@endforelse</div>
                @if(auth()->user()->hasExactlyOneOfRoles(['KAMAD']) && !$isPengawasPortal)
                    <form wire:submit="savePkgAssessment" wire:key="pkg-assessment-{{ $selectedTeacher->user_id }}-{{ $selectedAcademicYearId ?: 'all' }}" class="mt-5 space-y-3 rounded-xl border border-emerald-200 p-4">
                        <h3 class="font-bold">Form Penilaian Kinerja Guru (PKG) Berbasis CBT — Kamad</h3>
                        <p class="text-xs text-textSecondary">Skor observasi 1–4 pada empat ranah PKG CBT. Nilai akhir menggabungkan Skor Observasi Perangkat Asesmen oleh Kamad dan 4 Indikator Otomatis Bukti Digital CBT (pemetaan CP/TP, keterlaksanaan ujian, ketersediaan analisis butir, dan persentase ketuntasan siswa), masing-masing berbobot 50%.</p>
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            @foreach([['Perencanaan & Pemetaan CP/TP','pkgPedagogical'],['Kedisiplinan & Ketertiban Evaluasi','pkgPersonality'],['Komunikasi & Umpan Balik Hasil Belajar','pkgSocial'],['Kualitas Konstruksi Butir Soal & PKB','pkgProfessional']] as [$label,$field])
                                <label class="text-sm font-semibold">{{ $label }}<select wire:model="{{ $field }}" class="mt-1 w-full rounded-lg border p-2"><option value="1">1 — Perlu bimbingan intensif</option><option value="2">2 — Mulai berkembang</option><option value="3">3 — Sesuai harapan</option><option value="4">4 — Sangat baik / menjadi teladan</option></select></label>
                            @endforeach
                        </div>
                        <div><label class="block text-sm font-semibold">Prioritas Pengembangan Keprofesian Berkelanjutan (PKB)<textarea wire:model="pkgPriority" rows="2" maxlength="2000" class="mt-1 w-full rounded-lg border p-3" placeholder="Pilih saran cepat atau tulis prioritas PKB secara mandiri..."></textarea></label><div class="mt-2 flex flex-wrap gap-2"><button type="button" wire:click="insertKamadTextPreset('pkgPriority', 'pemetaan')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Penguatan pemetaan CP/TP</button><button type="button" wire:click="insertKamadTextPreset('pkgPriority', 'analisis')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Analisis butir</button><button type="button" wire:click="insertKamadTextPreset('pkgPriority', 'digital')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Asesmen digital</button></div></div>
                        <div><label class="block text-sm font-semibold">Catatan Pembinaan Kamad<textarea wire:model="pkgCoachingNote" rows="2" maxlength="5000" class="mt-1 w-full rounded-lg border p-3" placeholder="Pilih saran cepat atau tulis catatan pembinaan..."></textarea></label><div class="mt-2 flex flex-wrap gap-2"><button type="button" wire:click="insertKamadTextPreset('pkgCoachingNote', 'apresiasi')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Apresiasi praktik baik</button><button type="button" wire:click="insertKamadTextPreset('pkgCoachingNote', 'perencanaan')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Penguatan perencanaan</button><button type="button" wire:click="insertKamadTextPreset('pkgCoachingNote', 'refleksi')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Refleksi pembelajaran</button></div></div>
                        <button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">Simpan Penilaian PKG</button>
                    </form>
                @endif
                @if(auth()->user()->hasExactlyOneOfRoles(['KAMAD', 'PENGAWAS_MADRASAH']))
                    <form wire:submit="saveSupervisionNote" class="mt-5 space-y-3">@if($isPengawasPortal)<label class="block text-sm font-semibold">Status Supervisi<select wire:model="supervisionStatus" class="mt-1 w-full rounded-lg border border-cardBorder p-3"><option value="Perlu Pembinaan">Perlu Pembinaan (catatan supervisi umum)</option><option value="Memenuhi Standar">Memenuhi Standar</option><option value="Tindak Lanjut PKB">Tindak Lanjut PKB</option><option value="Terverifikasi Pengawas" @disabled(!$selectedPkgEntry)>Terverifikasi Pengawas (verifikasi PKG)</option></select></label>@if(!$selectedPkgEntry)<p class="text-xs text-amber-700">Verifikasi PKG belum tersedia karena Kamad belum menyimpan penilaian pada periode yang dipilih. Catatan supervisi umum tetap dapat disimpan.</p>@endif @error('supervisionStatus')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                        <div class="grid gap-3 md:grid-cols-2">
                            <div class="rounded-lg border border-cardBorder p-3"><label class="block text-sm font-semibold">Preset rekomendasi CBT<select wire:model="supervisionDraftPreset" class="mt-1 w-full rounded-lg border border-cardBorder p-2"><option value="otomatis">Otomatis berdasarkan indikator</option><option value="pemetaan">Pemetaan CP/TP/ATP</option><option value="ujian">Pelaksanaan ujian</option><option value="analisis">Analisis butir</option><option value="ketuntasan">Ketuntasan siswa</option><option value="capaian">Penguatan capaian CBT</option></select></label><button type="button" wire:click="insertSupervisionDraft" class="mt-2 rounded-lg border border-emerald-700 px-3 py-2 text-sm font-semibold text-emerald-800">Sisipkan draf rekomendasi</button></div>
                            <div class="rounded-lg border border-cardBorder p-3"><label class="block text-sm font-semibold">Preset tindak lanjut CBT<select wire:model="followUpDraftPreset" class="mt-1 w-full rounded-lg border border-cardBorder p-2"><option value="otomatis">Otomatis berdasarkan indikator</option><option value="pemetaan">Pemetaan CP/TP/ATP</option><option value="ujian">Pelaksanaan ujian</option><option value="analisis">Analisis butir</option><option value="ketuntasan">Ketuntasan siswa</option><option value="capaian">Penguatan capaian CBT</option></select></label><button type="button" wire:click="insertFollowUpDraft" class="mt-2 rounded-lg border border-emerald-700 px-3 py-2 text-sm font-semibold text-emerald-800">Sisipkan draf tindak lanjut</button></div>
                        </div>
                        @endif
                        <div><label class="block text-sm font-semibold">{{ $isPengawasPortal ? 'Catatan / Rekomendasi Supervisi Pengawas' : 'Catatan Pembinaan' }}<textarea wire:model="note" required maxlength="5000" rows="3" class="mt-1 w-full rounded-lg border border-cardBorder p-3" placeholder="Tulis catatan secara mandiri..."></textarea></label>@if(!$isPengawasPortal)<div class="mt-2 flex flex-wrap gap-2"><button type="button" wire:click="insertKamadTextPreset('note', 'apresiasi')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Apresiasi</button><button type="button" wire:click="insertKamadTextPreset('note', 'evaluasi')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Hasil evaluasi</button><button type="button" wire:click="insertKamadTextPreset('note', 'pendampingan')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Pendampingan</button></div>@endif</div>
                        <div><label class="block text-sm font-semibold">Rencana Tindak Lanjut<textarea wire:model="followUp" maxlength="5000" rows="2" class="mt-1 w-full rounded-lg border borderCardBorder p-3" placeholder="Tulis rencana tindak lanjut secara mandiri..."></textarea></label>@if(!$isPengawasPortal)<div class="mt-2 flex flex-wrap gap-2"><button type="button" wire:click="insertKamadTextPreset('followUp', 'monitoring')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Monitoring Kamad</button><button type="button" wire:click="insertKamadTextPreset('followUp', 'pengembangan')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Pengembangan kompetensi</button><button type="button" wire:click="insertKamadTextPreset('followUp', 'evaluasi')" class="rounded-full border border-emerald-700 px-3 py-1 text-xs font-semibold text-emerald-800">Evaluasi berikutnya</button></div>@endif</div><button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">{{ $isPengawasPortal ? 'Simpan Rekomendasi Pengawas' : 'Simpan Catatan' }}</button></form>
                @endif
            </section>
        @endif

    @else
        @if($isPengawasPortal)
            <section class="rounded-2xl border border-cardBorder bg-white p-5">
                <h2 class="font-bold text-lg">Checklist Kesiapan Bukti Fisik PKKM & 8 SNP</h2>
                <div class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    @foreach($readiness['pkkm_components'] as $component)
                        <article class="rounded-lg bg-gray-50 p-3"><strong>{{ $loop->iteration }}. {{ $component['name'] }}</strong><p class="mt-1 text-2xl font-bold">{{ $component['value'] === null ? 'Perlu input' : number_format($component['value'], 1).'%' }}</p><p class="text-sm text-textSecondary">{{ $component['detail'] }}</p></article>
                    @endforeach
                </div>
                <div class="mt-4 grid gap-3 md:grid-cols-2">
                    <div class="rounded-lg bg-gray-50 p-3"><strong>1. Standar Isi & Perangkat</strong><p class="text-sm">Bank soal terpetakan CP/TP/ATP: {{ $readiness['mapped_teacher_count'] }} / {{ $totalTeachers }} guru ({{ $readiness['mapped_teacher_percent'] }}%).</p></div>
                    <div class="rounded-lg bg-gray-50 p-3"><strong>2. Standar Proses & Pelaksanaan</strong><p class="text-sm">Ujian terlaksana: {{ $readiness['completed_exams'] }} · Berita acara terkunci: {{ $readiness['minutes_available'] }}.</p></div>
                    <div class="rounded-lg bg-gray-50 p-3"><strong>3. Standar Instrumen Penilaian</strong><p class="text-sm">Analisis butir: {{ $readiness['instrument_analysis'] ? 'Tersedia' : 'Belum tersedia' }}.</p></div>
                    <div class="rounded-lg bg-gray-50 p-3"><strong>4. Standar Hasil & Tindak Lanjut</strong><p class="text-sm">Ketuntasan nilai: {{ $readiness['completion_rate'] === null ? 'Belum tersedia' : $readiness['completion_rate'].'%' }} · Remedial/pengayaan ditinjau.</p></div>
                </div>
                @if(session('warning'))<p role="status" class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">{{ session('warning') }}</p>@endif
                <a href="{{ route('pengawas.reports.bundle-zip', ['teacher_id' => $teacherFilter ?: null, 'subject' => $subjectFilter ?: null, 'status' => $statusFilter ?: null, 'search' => $teacherSearch ?: null, 'academic_year_id' => $selectedAcademicYearId ?: null]) }}" class="mt-4 inline-flex rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">Unduh Bundel Bukti Fisik PKKM (ZIP)</a>
            </section>
        @endif
        <section class="rounded-2xl border border-cardBorder bg-white p-5">
            <h2 class="font-bold">Filter Arsip Ujian</h2>
            <div class="mt-3 grid gap-3 md:grid-cols-3"><select wire:model.live="teacherFilter" class="rounded-lg border p-2"><option value="">Semua guru</option>@foreach($teacherOptions as $option)<option value="{{ $option->user_id }}">{{ $option->full_name ?: $option->user?->name }}</option>@endforeach</select><select wire:model.live="subjectFilter" class="rounded-lg border p-2"><option value="">Semua mata pelajaran</option>@foreach($subjectOptions as $subject)<option value="{{ $subject->id }}">{{ $subject->name }}</option>@endforeach</select><select wire:model.live="statusFilter" class="rounded-lg border p-2"><option value="">Semua status</option>@foreach(['DRAFT','PUBLISHED','CLOSED','CANCELLED','ARCHIVED'] as $status)<option value="{{ $status }}">{{ $status }}</option>@endforeach</select></div>
        </section>
        <section class="overflow-x-auto rounded-2xl border border-cardBorder bg-white">
            <table class="w-full min-w-[760px] text-left text-sm"><thead class="bg-gray-50 text-xs uppercase text-textSecondary"><tr><th class="p-4">Ujian</th><th class="p-4">Guru</th><th class="p-4">Mapel</th><th class="p-4">Status</th><th class="p-4">Laporan</th></tr></thead><tbody class="divide-y">
                @forelse($exams as $exam)<tr><td class="p-4 font-semibold">{{ $exam->title }}</td><td class="p-4">{{ $exam->assessment?->teacherSubjectAssignment?->teacher?->full_name ?: '—' }}</td><td class="p-4">{{ $exam->assessment?->subject?->name ?: '—' }}</td><td class="p-4">{{ $exam->status }}</td><td class="p-4"><div class="flex flex-wrap gap-2">@if(in_array($exam->status,['PUBLISHED','CLOSED']) && $exam->locked_at)<a class="text-emerald-700 underline" href="{{ route('kamad.exams.export.pdf',$exam) }}">Rekap PDF</a><a class="text-emerald-700 underline" href="{{ route('kamad.exams.summary.pdf',$exam) }}">Ringkasan PDF</a><a class="text-emerald-700 underline" href="{{ route('kamad.exams.analysis.pdf',$exam) }}">Analisis Butir (PDF)</a>@if($exam->participants->isNotEmpty())<a class="text-emerald-700 underline" href="{{ route('kamad.exams.minutes.pdf',$exam) }}">Berita Acara (PDF)</a>@endif@else<span class="text-textSecondary">Belum terkunci/terbit</span>@endif</div></td></tr>
                @empty<tr><td colspan="5" class="p-8 text-center text-textSecondary">Tidak ada ujian sesuai filter.</td></tr>@endforelse
            </tbody></table>
            <p class="p-4 text-xs text-textSecondary">PDF berita acara memuat QR verifikasi TTE Kepala Madrasah dan Pengawas/Proktor. Akses Kamad/Pengawas dibatasi pada ujian terkunci di instalasi madrasah yang sama.</p>
        </section>
    @endif
    <p class="text-center text-xs text-textSecondary">CBT Madrasah · {{ $portalTitle }} · Peninjauan bukti fisik dan catatan supervisi</p>
</div>
