<div class="student-classes-page" style="max-width:1180px;margin:0 auto;padding:1.25rem">
    <style>
        .classes-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;margin-bottom:1.25rem}
        .classes-eyebrow{color:#64748b;font-size:.78rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
        .classes-title{margin:.2rem 0;font-size:clamp(1.5rem,4vw,2rem);color:#14213d}
        .classes-subtitle{margin:0;color:#64748b}
        .classes-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,245px),1fr));gap:1rem}
        .subject-card,.exam-card,.discussion-card{background:#fff;border:1px solid #e2e8f0;border-radius:1rem;padding:1.1rem;box-shadow:0 8px 24px rgba(15,23,42,.045)}
        .subject-card{display:flex;flex-direction:column;gap:.8rem;color:inherit;text-decoration:none;min-height:190px}
        .subject-card:hover{border-color:#93c5fd;transform:translateY(-1px)}
        .subject-icon{display:grid;place-items:center;width:42px;height:42px;border-radius:13px;background:#eff6ff;color:#1d4ed8;font-size:1.2rem}
        .subject-card h3,.exam-card h3{margin:0;color:#172554;font-size:1.05rem}
        .subject-meta{color:#64748b;font-size:.88rem}
        .subject-counts{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:auto}
        .count-pill,.status-pill{display:inline-flex;align-items:center;border-radius:999px;padding:.28rem .62rem;font-size:.75rem;font-weight:700;background:#f1f5f9;color:#475569}
        .count-pill.active,.status-pill.active{background:#dcfce7;color:#166534}
        .count-pill.done,.status-pill.done{background:#e0e7ff;color:#3730a3}
        .classes-back{display:inline-flex;align-items:center;gap:.4rem;margin-bottom:1rem;color:#1d4ed8;text-decoration:none;font-weight:700}
        .exam-list{display:grid;gap:.85rem}
        .exam-card{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap}
        .exam-actions{display:flex;gap:.5rem;flex-wrap:wrap}
        .classes-button{display:inline-flex;justify-content:center;align-items:center;min-height:42px;padding:.65rem .9rem;border:0;border-radius:.7rem;background:#1d4ed8;color:#fff;text-decoration:none;font:inherit;font-weight:700;cursor:pointer}
        .classes-button.secondary{background:#e2e8f0;color:#1e293b}
        .classes-empty{padding:1.5rem;border:1px dashed #cbd5e1;border-radius:1rem;color:#64748b;text-align:center;background:#fff}
        .discussion-card{margin-top:1.2rem}
        .question-item{padding:1rem 0;border-bottom:1px solid #e2e8f0}
        .question-item:last-child{border-bottom:0}
        .question-stem{white-space:pre-wrap;line-height:1.8;color:#1e293b}
        .question-stem[dir="auto"]{unicode-bidi:plaintext}
        .answer-line{margin:.65rem 0 0;color:#334155}
        .answer-correct{color:#166534;font-weight:700}
        .answer-wrong{color:#b91c1c;font-weight:700}
        .option-list{display:grid;gap:.35rem;margin:.7rem 0}
        .option-line{padding:.5rem .65rem;border-radius:.55rem;background:#f8fafc;color:#475569}
        .option-line.correct{background:#dcfce7;color:#166534}
        .option-line.selected{outline:1px solid #60a5fa}
        @media(max-width:640px){.student-classes-page{padding:.9rem!important}.exam-card{align-items:flex-start}.exam-actions,.classes-button{width:100%}}
    </style>

    @if (!$selectedSubject)
        <header class="classes-heading">
            <div>
                <div class="classes-eyebrow">Portal Siswa</div>
                <h1 class="classes-title">Kelas Saya</h1>
                <p class="classes-subtitle">Mata pelajaran yang diikuti pada rombel aktif.</p>
            </div>
            <div class="subject-meta">
                @if ($rombels->isNotEmpty())
                    Rombel: {{ $rombels->pluck('name')->join(', ') }}
                @else
                    Belum ada rombel aktif.
                @endif
            </div>
        </header>

        @if ($subjects->isEmpty())
            <div class="classes-empty">Belum ada mata pelajaran aktif yang ditugaskan pada rombel Anda.</div>
        @else
            <div class="classes-grid">
                @foreach ($subjects as $row)
                    <a class="subject-card" href="{{ route('student.classes.show', ['subject' => $row['subject']->id]) }}">
                        <span class="subject-icon" aria-hidden="true">▦</span>
                        <div>
                            <h3>{{ $row['subject']->name }}</h3>
                            <div class="subject-meta">{{ $row['subject']->short_name ?: $row['subject']->code }}</div>
                        </div>
                        <div class="subject-meta">Guru: {{ $row['teachers']->isNotEmpty() ? $row['teachers']->join(', ') : 'Belum ditentukan' }}</div>
                        <div class="subject-counts">
                            <span class="count-pill active">{{ $row['active_count'] }} ujian aktif</span>
                            <span class="count-pill done">{{ $row['completed_count'] }} selesai</span>
                        </div>
                        <span style="color:#1d4ed8;font-weight:700">Buka mata pelajaran →</span>
                    </a>
                @endforeach
            </div>
        @endif
    @else
        <a class="classes-back" href="{{ route('student.classes.index') }}">← Kembali ke Kelas Saya</a>
        <header class="classes-heading">
            <div>
                <div class="classes-eyebrow">Mata Pelajaran</div>
                <h1 class="classes-title">{{ $selectedSubject['subject']->name }}</h1>
                <p class="classes-subtitle">Guru pengampu: {{ $selectedSubject['teachers']->isNotEmpty() ? $selectedSubject['teachers']->join(', ') : 'Belum ditentukan' }}</p>
            </div>
        </header>

        @if ($examRows->isEmpty())
            <div class="classes-empty">Belum ada ujian yang ditugaskan kepada Anda pada mata pelajaran ini.</div>
        @else
            <div class="exam-list">
                @foreach ($examRows as $row)
                    <article class="exam-card">
                        <div style="min-width:min(100%,260px);flex:1">
                            <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-bottom:.5rem">
                                <span class="status-pill {{ $row['is_ongoing'] ? 'active' : 'done' }}">{{ $row['is_ongoing'] ? 'Sedang Berlangsung' : ($row['is_finished'] ? 'Sudah Selesai' : 'Terjadwal') }}</span>
                                @if ($row['exam']->assessment?->assessment_type)
                                    <span class="status-pill">{{ str($row['exam']->assessment->assessment_type)->replace('_', ' ')->title() }}</span>
                                @endif
                            </div>
                            <h3>{{ $row['exam']->title }}</h3>
                            <div class="subject-meta">
                                {{ $row['exam']->start_at?->format('d M Y H:i') ?: 'Jadwal belum ditentukan' }}
                                @if ($row['exam']->end_at) – {{ $row['exam']->end_at->format('d M Y H:i') }} @endif
                            </div>
                        </div>
                        <div class="exam-actions">
                            @if ($row['is_ongoing'])
                                <a class="classes-button" href="{{ route('student.exams.show', ['exam' => $row['exam']->id]) }}">Masuk Ruang Ujian</a>
                            @elseif ($row['finished_attempt'] && $row['exam']->status === 'CLOSED' && $row['exam']->show_correct_answer)
                                <button type="button" class="classes-button" wire:click="openDiscussion('{{ $row['finished_attempt']->id }}')">Lihat Pembahasan &amp; Kunci Jawaban</button>
                            @elseif ($row['finished_attempt'])
                                <span class="status-pill">Pembahasan terkunci oleh guru</span>
                            @elseif ($row['is_scheduled'])
                                <span class="status-pill">Menunggu jadwal ujian</span>
                            @else
                                <span class="status-pill">Ujian telah berakhir</span>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif

        @if ($discussion)
            <section class="discussion-card" aria-live="polite">
                <div class="classes-heading" style="margin-bottom:.5rem">
                    <div>
                        <div class="classes-eyebrow">Evaluasi Pembelajaran</div>
                        <h2 class="classes-title" style="font-size:1.35rem">Pembahasan Soal</h2>
                    </div>
                    <button type="button" class="classes-button secondary" wire:click="closeDiscussion">Tutup</button>
                </div>
                @if (!$discussion['unlocked'])
                    <div class="classes-empty">{{ $discussion['message'] }}</div>
                @elseif (empty($discussion['items']))
                    <div class="classes-empty">Snapshot soal untuk attempt ini tidak tersedia.</div>
                @else
                    @foreach ($discussion['items'] as $item)
                        <article class="question-item">
                            <h3 style="margin:0 0 .6rem;color:#172554">Soal nomor {{ $item['sequence'] }}</h3>
                            <div class="question-stem" dir="auto">{{ $item['stem'] }}</div>
                            @if (!empty($item['options']))
                                <div class="option-list">
                                    @foreach ($item['options'] as $option)
                                        <div class="option-line {{ $option['correct'] ? 'correct' : '' }} {{ $option['selected'] ? 'selected' : '' }}">
                                            {{ $option['label'] }}
                                            @if ($option['correct']) <strong>— Kunci jawaban</strong> @endif
                                            @if ($option['selected']) <strong>— Jawaban Anda</strong> @endif
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                            <p class="answer-line"><strong>Jawaban Anda:</strong> {{ $item['student_answer'] }}</p>
                            <p class="answer-line"><strong>Kunci jawaban guru:</strong> <span class="answer-correct">{{ $item['correct_answer'] }}</span></p>
                            <p class="answer-line"><strong>Status:</strong>
                                <span class="{{ $item['status'] === 'Benar' ? 'answer-correct' : ($item['status'] === 'Salah' ? 'answer-wrong' : '') }}">{{ $item['status'] }}</span>
                            </p>
                        </article>
                    @endforeach
                @endif
            </section>
        @endif
    @endif
</div>
