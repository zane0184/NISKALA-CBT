<div class="student-grade-recap" style="max-width:1180px;margin:0 auto;padding:1.25rem 1rem 2rem">
    <style>
        .grade-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.85rem}
        .grade-panel{background:#fff;border:1px solid #e4e9f2;border-radius:1rem;padding:1rem;box-shadow:0 5px 18px rgba(16,27,53,.045)}
        .grade-muted{color:#64748b}.grade-value{font-size:1.7rem;font-weight:800;color:#14213d;line-height:1.2}
        .grade-section{margin-top:1.25rem}.grade-section h2{font-size:1.1rem;margin:0 0 .85rem;color:#17243d}
        .grade-filters{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.8rem}
        .grade-filters label{display:block;font-size:.82rem;font-weight:700;color:#475569;margin-bottom:.35rem}
        .grade-filters select{width:100%;min-height:44px;border:1px solid #cbd5e1;border-radius:.65rem;padding:.55rem;background:#fff;color:#17243d}
        .grade-progress{height:9px;background:#e8edf5;border-radius:99px;overflow:hidden;margin-top:.65rem}
        .grade-progress span{display:block;height:100%;background:#3b82f6;border-radius:99px}
        .grade-table{width:100%;border-collapse:collapse}.grade-table th,.grade-table td{text-align:left;padding:.8rem .7rem;border-bottom:1px solid #edf0f5;vertical-align:middle}
        .grade-table th{font-size:.78rem;color:#64748b;font-weight:700}.grade-table td{font-size:.9rem;color:#243149}
        .grade-button{display:inline-flex;align-items:center;justify-content:center;min-height:38px;padding:.5rem .8rem;border-radius:.6rem;background:#173b72;color:#fff;text-decoration:none;font-weight:700;font-size:.82rem}
        .grade-mobile-list{display:none}.grade-score{font-weight:800;color:#173b72}
        @media(max-width:760px){.grade-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.grade-filters{grid-template-columns:1fr}.grade-table-wrap{display:none}.grade-mobile-list{display:grid;gap:.7rem}.grade-value{font-size:1.45rem}}
    </style>

    <header style="margin-bottom:1rem">
        <p class="grade-muted" style="font-size:.8rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;margin:0 0 .35rem">Portal Siswa</p>
        <h1 style="font-size:clamp(1.45rem,3vw,2rem);font-weight:800;color:#14213d;margin:0">Rekap Nilai &amp; Analisis Hasil Belajar</h1>
        <p class="grade-muted" style="margin:.45rem 0 0">Pantau hasil ujian yang sudah dipublikasikan dan dinilai.</p>
    </header>

    <section class="grade-panel" aria-label="Filter rekap nilai">
        <div class="grade-filters">
            <div>
                <label for="grade-academic-year">Tahun Ajaran</label>
                <select id="grade-academic-year" wire:model.live="academicYearId">
                    <option value="">Semua tahun ajaran</option>
                    @foreach($academicYears as $year)
                        <option value="{{ $year->id }}">{{ $year->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="grade-semester">Semester</label>
                <select id="grade-semester" wire:model.live="semesterId">
                    <option value="">Semua semester</option>
                    @foreach($semesters as $semester)
                        <option value="{{ $semester->id }}">{{ $semester->term }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="grade-rombel">Rombel</label>
                <select id="grade-rombel" wire:model.live="rombelId">
                    <option value="">Semua rombel</option>
                    @foreach($rombels as $rombel)
                        <option value="{{ $rombel->id }}">{{ $rombel->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </section>

    <section class="grade-section" aria-label="Ringkasan nilai">
        <div class="grade-grid">
            <article class="grade-panel"><div class="grade-muted" style="font-size:.82rem">Total Ujian Dinilai</div><div class="grade-value" style="margin-top:.45rem">{{ $stats['total'] }}</div></article>
            <article class="grade-panel"><div class="grade-muted" style="font-size:.82rem">Rata-Rata Nilai</div><div class="grade-value" style="margin-top:.45rem">{{ $stats['average'] !== null ? number_format($stats['average'], 2, ',', '.') : '—' }}</div></article>
            <article class="grade-panel"><div class="grade-muted" style="font-size:.82rem">Nilai Tertinggi</div><div class="grade-value" style="margin-top:.45rem">{{ $stats['highest'] !== null ? number_format($stats['highest'], 2, ',', '.') : '—' }}</div></article>
            <article class="grade-panel"><div class="grade-muted" style="font-size:.82rem">Nilai Terendah</div><div class="grade-value" style="margin-top:.45rem">{{ $stats['lowest'] !== null ? number_format($stats['lowest'], 2, ',', '.') : '—' }}</div></article>
        </div>
    </section>

    <section class="grade-section">
        <h2>Analisis per Jenis Kegiatan Ujian</h2>
        <div class="grade-grid" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
            @forelse($activityStats as $activity)
                <article class="grade-panel">
                    <div style="display:flex;justify-content:space-between;gap:.5rem;align-items:center">
                        <strong style="color:#17243d">{{ $activity['label'] }}</strong>
                        <span class="grade-muted" style="font-size:.78rem">{{ $activity['total'] }} ujian</span>
                    </div>
                    <div class="grade-value" style="font-size:1.45rem;margin-top:.55rem">{{ number_format($activity['average'], 2, ',', '.') }}</div>
                    <div class="grade-progress" role="img" aria-label="Rata-rata {{ $activity['label'] }} {{ number_format($activity['average'], 2, ',', '.') }}"><span style="width:{{ max(0, min(100, $activity['average'])) }}%"></span></div>
                </article>
            @empty
                <div class="grade-panel grade-muted">Belum ada hasil ujian yang dapat dianalisis pada filter ini.</div>
            @endforelse
        </div>
    </section>

    <section class="grade-section">
        <h2>Rekap per Mata Pelajaran</h2>
        <div class="grade-grid" style="grid-template-columns:repeat(auto-fit,minmax(210px,1fr))">
            @forelse($subjectStats as $subject)
                <article class="grade-panel">
                    <strong style="color:#17243d">{{ $subject['name'] }}</strong>
                    <div class="grade-value" style="font-size:1.45rem;margin-top:.55rem">{{ number_format($subject['average'], 2, ',', '.') }}</div>
                    <div class="grade-muted" style="font-size:.8rem;margin-top:.25rem">Rata-rata dari {{ $subject['total'] }} ujian</div>
                </article>
            @empty
                <div class="grade-panel grade-muted">Belum ada rekap mata pelajaran.</div>
            @endforelse
        </div>
    </section>

    <section class="grade-section">
        <h2>Daftar Riwayat Nilai Ujian</h2>
        <div class="grade-panel grade-table-wrap" style="overflow-x:auto">
            <table class="grade-table">
                <thead><tr><th>Tanggal</th><th>Ujian</th><th>Mata Pelajaran</th><th>Jenis Kegiatan</th><th>Status Penilaian</th><th>Skor Akhir</th><th>Rincian</th></tr></thead>
                <tbody>
                    @forelse($gradeRows as $row)
                        <tr>
                            <td>{{ $row['date']?->timezone('Asia/Jakarta')->format('d M Y') ?? '—' }}</td>
                            <td>{{ $row['exam']->title }}</td>
                            <td>{{ $row['subject']->name }}</td>
                            <td>{{ $row['activity'] }}</td>
                            <td>{{ $row['grading_status'] === 'FINALIZED' ? 'Final' : 'Otomatis dinilai' }}</td>
                            <td class="grade-score">{{ number_format($row['score'], 2, ',', '.') }}</td>
                            <td><a class="grade-button" href="{{ route('student.results.show', $row['attempt']->id) }}">Lihat Rincian Hasil</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="grade-muted" style="text-align:center;padding:1.5rem">Belum ada nilai yang dipublikasikan dan dinilai final untuk filter ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="grade-mobile-list">
            @forelse($gradeRows as $row)
                <article class="grade-panel">
                    <div style="display:flex;justify-content:space-between;gap:.6rem;align-items:flex-start">
                        <div><strong style="color:#17243d">{{ $row['exam']->title }}</strong><div class="grade-muted" style="font-size:.8rem;margin-top:.2rem">{{ $row['subject']->name }} · {{ $row['activity'] }}</div></div>
                        <span class="grade-score">{{ number_format($row['score'], 2, ',', '.') }}</span>
                    </div>
                    <div class="grade-muted" style="font-size:.78rem;margin:.65rem 0">{{ $row['date']?->timezone('Asia/Jakarta')->format('d M Y') ?? '—' }} · {{ $row['grading_status'] === 'FINALIZED' ? 'Final' : 'Otomatis dinilai' }}</div>
                    <a class="grade-button" style="width:100%" href="{{ route('student.results.show', $row['attempt']->id) }}">Lihat Rincian Hasil</a>
                </article>
            @empty
                <div class="grade-panel grade-muted">Belum ada nilai yang dipublikasikan dan dinilai final untuk filter ini.</div>
            @endforelse
        </div>
    </section>
</div>
