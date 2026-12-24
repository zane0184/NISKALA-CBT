<div data-docx-import-root class="min-h-screen space-y-6 bg-slate-50/70 p-1">
    <div class="flex flex-col gap-4 rounded-3xl border border-slate-200 bg-white p-6 shadow-sm md:flex-row md:items-center md:justify-between">
        <div>
            <div class="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.16em] text-indigo-600">
                <a href="/guru/bank-soal" class="hover:text-indigo-800">Bank Soal</a>
                <span class="text-slate-300">/</span>
                <span>Import Microsoft Word</span>
            </div>



            <h1 class="text-2xl font-extrabold tracking-tight text-slate-900 md:text-3xl">Import Soal dari Word</h1>
            <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Unggah dokumen .docx, periksa setiap soal, tentukan apakah langsung diterbitkan atau disimpan sebagai DRAFT, lalu proses semuanya dalam satu batch.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" wire:click="downloadTemplate" wire:loading.attr="disabled" class="inline-flex items-center gap-2 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-2.5 text-sm font-bold text-indigo-800 transition hover:bg-indigo-100">
                <span aria-hidden="true">↓</span> Unduh Template Word
            </button>
            <a href="/guru/bank-soal" class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">Kembali ke Bank Soal</a>
        </div>
    </div>

    @if (isset($importSuccessMessage) && filled($importSuccessMessage))
        <div role="status" aria-live="polite" class="rounded-2xl border border-emerald-200 bg-emerald-50 px-5 py-4 text-sm font-semibold text-emerald-800">
            <span class="font-extrabold">Berhasil.</span> {{ $importSuccessMessage }}
        </div>
    @endif

    @if (isset($importErrorMessage) && filled($importErrorMessage))
        <div role="alert" aria-live="assertive" class="rounded-2xl border border-rose-200 bg-rose-50 px-5 py-4 text-sm font-semibold text-rose-800">
            <span class="font-extrabold">Belum berhasil.</span> {{ $importErrorMessage }}
        </div>
    @endif

    @error('docx')
        <div role="alert" class="rounded-2xl border border-rose-200 bg-rose-50 px-5 py-4 text-sm text-rose-800">{{ $message }}</div>
    @enderror

    @error('curriculumMapping')
        <div role="alert" class="rounded-2xl border border-rose-200 bg-rose-50 px-5 py-4 text-sm text-rose-800">{{ $message }}</div>
    @enderror

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(320px,0.85fr)]">
        <section class="space-y-5 rounded-3xl border border-slate-200 bg-white p-6 shadow-sm">
            <div>
                <div class="mb-1 text-xs font-bold uppercase tracking-wider text-indigo-600">Langkah 1</div>
                <h2 class="text-lg font-bold text-slate-900">Pilih dokumen dan penugasan</h2>
                <p class="mt-1 text-sm text-slate-500">Unggah dokumen Word .docx maksimal 10 MB. Penugasan dapat dipilih setelah preview dibaca.</p>
            </div>

            <div>
                <label for="docx-assignment" class="mb-2 block text-sm font-semibold text-slate-700">Penugasan mengajar</label>
                <select id="docx-assignment" wire:model.live="selectedAssignmentId" class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-800 outline-none transition focus:border-indigo-500 focus:ring-4 focus:ring-indigo-100">
                    <option value="">Pilih penugasan aktif</option>
                    @foreach($assignmentRows as $row)
                        <option value="{{ $row['assignment']->id }}">{{ $row['assignment']->subject?->name }} · {{ $row['assignment']->rombel?->name }} · {{ $row['assignment']->semester?->name }}</option>
                    @endforeach
                </select>
                @error('selectedAssignmentId') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="docx-file" class="mb-2 block text-sm font-semibold text-slate-700">Dokumen soal (.docx)</label>
                <div class="rounded-2xl border-2 border-dashed border-indigo-200 bg-indigo-50/40 p-5 transition hover:border-indigo-400">
                    <input id="docx-file" type="file" wire:model="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" class="block w-full text-sm text-slate-700 file:mr-4 file:rounded-lg file:border-0 file:bg-indigo-600 file:px-4 file:py-2.5 file:text-sm file:font-bold file:text-white hover:file:bg-indigo-700">
                    <p class="mt-3 text-xs leading-5 text-slate-500">Dokumen boleh berisi soal dengan 2–5 pilihan per soal, termasuk pilihan tanpa label A/B/C/D, tanpa kunci jawaban atau bobot nilai. Penomoran otomatis Word pada soal, opsi, pernyataan, dan kunci dibaca mengikuti definisi daftar serta levelnya. Kunci bernomor maupun daftar kunci berurutan dapat dibaca; daftar tanpa nomor hanya diterapkan jika jumlahnya sama dengan jumlah soal. Guru tetap perlu memeriksa kunci dan gambar pada preview sebelum menyimpan.</p>
                </div>
                @error('file') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                <div wire:loading wire:target="file" class="mt-2 text-xs font-semibold text-indigo-700">Mengunggah dokumen…</div>
            </div>

            <button type="button" wire:click="preview" wire:loading.attr="disabled" class="w-full rounded-xl bg-indigo-600 px-5 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-indigo-700 disabled:cursor-wait disabled:opacity-60">
                Buat Preview & Validasi Dokumen
            </button>
        </section>

        <aside class="space-y-4 rounded-3xl border border-slate-200 bg-white p-6 shadow-sm">
            <div>
                <div class="mb-1 text-xs font-bold uppercase tracking-wider text-indigo-600">Langkah 2</div>
                <h2 class="text-lg font-bold text-slate-900">Ruang lingkup CBT</h2>
                <p class="mt-1 text-sm leading-5 text-slate-600">Soal yang diimpor langsung ditautkan ke Kelas & Mata Pelajaran aktif pada penugasan Anda. Penautan tersebut mencakup rombel, tahun ajaran, dan semester.</p>
            </div>

            @if($selectedAssignment)
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm">
                    <p class="font-bold text-slate-800">{{ $selectedAssignment->subject?->name ?? '-' }}</p>
                    <p class="mt-1 text-xs text-slate-600">Rombel: {{ $selectedAssignment->rombel?->name ?? '-' }}</p>
                    <p class="mt-1 text-xs text-slate-600">Tahun ajaran: {{ $selectedAssignment->academicYear?->name ?? '-' }} · Semester: {{ $selectedAssignment->semester?->term ?? '-' }}</p>
                </div>
            @else
                <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">Pilih penugasan aktif Guru terlebih dahulu. Import tetap wajib terikat pada penugasan mapel dan rombel.</p>
            @endif

                        @if(count($questions) > 0)
                <div class="hidden lg:grid grid-cols-2 gap-2" data-student-preview-actions>
                    <button type="button" wire:click="openStudentPreviewModal('mobile')" class="inline-flex items-center justify-center rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm font-extrabold text-indigo-800 transition hover:bg-indigo-100">Preview Tampilan Mobile</button>
                    <button type="button" wire:click="openStudentPreviewModal('desktop')" class="inline-flex items-center justify-center rounded-xl bg-indigo-600 px-4 py-3 text-sm font-extrabold text-white transition hover:bg-indigo-700">Preview Tampilan Desktop</button>
                </div>
            @endif
        </aside>
    </div>



    @if($showStudentPreviewModal && count($questions) > 0)
        @php($activeStudentQuestion = $questions[$previewActiveIndex] ?? $questions[0])
        <div class="fixed inset-0 z-50 flex flex-col overflow-y-auto bg-slate-950/90 p-2 sm:p-4" data-student-preview-shell role="dialog" aria-modal="true" aria-label="Simulasi Tampilan Ujian Siswa" data-student-preview-modal @keydown.escape.window="$wire.closeStudentPreviewModal()">
            <header class="mx-auto flex w-full max-w-7xl flex-wrap items-center justify-between gap-3 rounded-2xl bg-white px-4 py-3 shadow-lg">
                <div class="min-w-0"><h2 class="text-base font-extrabold text-slate-900">Simulasi Tampilan Ujian Siswa</h2><p class="text-xs text-slate-500">Soal {{ $previewActiveIndex + 1 }} dari {{ count($questions) }}</p></div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" wire:click="setStudentPreviewDevice('mobile')" aria-pressed="{{ $studentPreviewDevice === 'mobile' ? 'true' : 'false' }}" class="rounded-lg px-3 py-2 text-xs font-bold {{ $studentPreviewDevice === 'mobile' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700' }}">Tampilan Mobile (HP)</button>
                    <button type="button" wire:click="setStudentPreviewDevice('desktop')" aria-pressed="{{ $studentPreviewDevice === 'desktop' ? 'true' : 'false' }}" class="rounded-lg px-3 py-2 text-xs font-bold {{ $studentPreviewDevice === 'desktop' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700' }}">Tampilan Desktop (PC)</button>
                    <button type="button" data-student-preview-fullscreen aria-pressed="false" class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-bold text-indigo-800 hover:bg-indigo-100" title="Masuk atau keluar layar penuh">
                        <svg data-fullscreen-icon xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M16 3h3a2 2 0 0 1 2 2v3"/><path d="M8 21H5a2 2 0 0 1-2-2v-3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/></svg>
                        <span data-fullscreen-label>Layar Penuh</span>
                    </button>
                    <button type="button" data-student-preview-close wire:click="closeStudentPreviewModal" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">Tutup Preview <span class="text-slate-400">(Esc)</span></button>
                </div>
            </header>
            <div class="flex min-h-0 flex-1 items-center justify-center overflow-auto py-3" data-student-preview-stage>
                <div class="{{ $studentPreviewDevice === 'mobile' ? 'relative flex max-w-full flex-col overflow-hidden rounded-[32px] border-[6px] border-slate-800 bg-slate-50 shadow-2xl' : 'flex h-[85vh] w-full max-w-7xl flex-col overflow-hidden rounded-2xl border border-slate-300 bg-slate-100 shadow-2xl' }}" style="{{ $studentPreviewDevice === 'mobile' ? 'width: 340px; min-width: 320px; max-width: 92vw; height: min(740px, calc(100vh - 115px)); max-height: calc(100vh - 115px);' : '' }}" data-preview-device="{{ $studentPreviewDevice }}">
                    <div class="student-topbar flex min-h-[48px] shrink-0 items-center justify-between gap-2 bg-slate-900 px-3 py-2 text-white">
                        <div class="min-w-0">
                            <p class="text-[9px] font-bold uppercase tracking-[0.18em] text-slate-300">CBT Madrasah</p>
                            <p class="truncate text-sm font-extrabold">{{ $selectedAssignment?->subject?->name ?? 'Ujian CBT' }} · {{ $selectedAssignment?->rombel?->name ?? 'Simulasi Siswa' }}</p>
                        </div>
                        <span class="shrink-0 rounded-lg border border-white/30 px-2 py-1 text-[10px] font-bold text-slate-100">Daftar Ujian</span>
                    </div>

                    <div class="flex min-h-0 flex-1 flex-col">
                        <div class="sticky top-0 z-10 flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white p-2 shadow-sm sm:px-3">
                            <div>
                                <p class="text-[10px] text-slate-500">Sisa waktu</p>
                                <p class="text-xl font-black tabular-nums text-slate-900">45:00</p>
                            </div>
                            <div class="flex min-w-0 flex-wrap items-center justify-end gap-2">
                                <div class="flex items-center gap-1" id="exam-font-controls" role="group" aria-label="Ukuran huruf soal">
                                    <button type="button" wire:click="setStudentPreviewFontScale('sm')" aria-pressed="{{ $studentPreviewFontScale === 'sm' ? 'true' : 'false' }}" class="{{ $studentPreviewFontScale === 'sm' ? 'border-indigo-700 bg-indigo-700 text-white' : 'border-slate-300 bg-white text-slate-700' }} min-h-8 min-w-8 rounded-lg border px-2 text-xs font-extrabold" style="transition: background-color 150ms, color 150ms;">A-</button>
                                    <button type="button" wire:click="setStudentPreviewFontScale('base')" aria-pressed="{{ $studentPreviewFontScale === 'base' ? 'true' : 'false' }}" class="{{ $studentPreviewFontScale === 'base' ? 'border-indigo-700 bg-indigo-700 text-white' : 'border-slate-300 bg-white text-slate-700' }} min-h-9 min-w-9 rounded-lg border px-2 text-xs font-extrabold" style="transition: background-color 150ms, color 150ms;">A</button>
                                    <button type="button" wire:click="setStudentPreviewFontScale('lg')" aria-pressed="{{ $studentPreviewFontScale === 'lg' ? 'true' : 'false' }}" class="{{ $studentPreviewFontScale === 'lg' ? 'border-indigo-700 bg-indigo-700 text-white' : 'border-slate-300 bg-white text-slate-700' }} min-h-9 min-w-9 rounded-lg border px-2 text-xs font-extrabold" style="transition: background-color 150ms, color 150ms;">A+</button>
                                </div>
                                <div class="text-right">
                                    <span class="inline-flex rounded-full border border-blue-200 bg-blue-50 px-2 py-1 text-[10px] font-bold text-blue-800">Mode Preview</span>
                                    <p class="text-[10px] tabular-nums text-slate-500">{{ $previewActiveIndex + 1 }} dari {{ count($questions) }} soal</p>
                                </div>
                            </div>
                        </div>

                        @if($studentPreviewDevice === 'desktop')
                            <div class="exam-workspace grid min-h-0 flex-1 grid-cols-12 items-start gap-4 overflow-y-auto p-5">
                                <div class="col-span-8 min-w-0">
                                    <article class="question-card min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}">
                                        <div class="mb-4 flex items-center justify-between gap-2">
                                            <span class="text-sm font-semibold text-blue-700">Soal {{ $previewActiveIndex + 1 }} dari {{ count($questions) }}</span>
                                            <span class="shrink-0 text-xs text-slate-500">{{ $activeStudentQuestion['default_points'] ?? 1 }} poin</span>
                                        </div>
                                        @if(!empty($activeStudentQuestion['preview_stem_media']))
                                            <div id="question-media" class="mb-5 space-y-3">
                                                @foreach($activeStudentQuestion['preview_stem_media'] as $media)
                                                    @if(str_starts_with((string) ($media['mime_type'] ?? 'image/'), 'image/'))
                                                        <img src="{{ $media['url'] }}" alt="Ilustrasi soal {{ $previewActiveIndex + 1 }}" loading="lazy" class="my-3 block max-h-96 max-w-full rounded-xl border border-slate-200 object-contain">
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif
                                        @if(filled(data_get($activeStudentQuestion, 'stimulus.content')))
                                            <div id="question-stimulus" class="mb-5 rounded-xl border border-blue-200 bg-blue-50 p-4 text-base leading-relaxed text-slate-800">
                                                <p class="mb-1 text-xs font-extrabold uppercase tracking-wide text-blue-800">Stimulus Bacaan</p>
                                                <div class="whitespace-pre-line" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}">{{ data_get($activeStudentQuestion, 'stimulus.content') }}</div>
                                            </div>
                                        @endif
                                        <div id="question-stem" dir="auto" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}" class="mb-3 whitespace-pre-wrap leading-relaxed text-slate-900">{{ $activeStudentQuestion['stem'] ?? 'Teks soal belum diisi.' }}</div>
                                        <div id="question-math" class="mb-4 flex flex-wrap items-center gap-4 overflow-x-auto text-xl">
                                            @foreach(data_get($activeStudentQuestion, 'metadata.rich_content.mathml_fragments', []) as $formula)
                                                <span>{{ $formula['fallback_text'] ?? '' }}</span>
                                            @endforeach
                                        </div>
                                        <div id="question-tables" class="mb-6 space-y-3 overflow-x-auto">
                                            @if(($activeStudentQuestion['question_type'] ?? '') === 'TRUE_FALSE_GROUP')
                                                <table class="w-full border-collapse text-sm">
                                                    <thead><tr class="bg-slate-100"><th class="border border-slate-200 p-3 text-left">Pernyataan</th><th class="border border-slate-200 p-3">Benar</th><th class="border border-slate-200 p-3">Salah</th></tr></thead>
                                                    <tbody>
                                                        @foreach($activeStudentQuestion['statements'] ?? [] as $statementIndex => $statement)
                                                            <tr>
                                                                <td class="border border-slate-200 p-3" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}">{{ $statement['text'] ?? '' }}</td>
                                                                <td class="border border-slate-200 p-3 text-center"><input type="radio" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.statements.{{ $statementIndex }}" value="true" aria-label="Benar untuk pernyataan {{ $statementIndex + 1 }}"></td>
                                                                <td class="border border-slate-200 p-3 text-center"><input type="radio" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.statements.{{ $statementIndex }}" value="false" aria-label="Salah untuk pernyataan {{ $statementIndex + 1 }}"></td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            @endif
                                        </div>
                                        <div id="question-input" class="grid gap-3">
                                            @if(in_array($activeStudentQuestion['question_type'] ?? '', ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true))
                                                @foreach($activeStudentQuestion['options'] ?? [] as $optionIndex => $option)
                                                    <label class="exam-answer-option flex min-h-[52px] cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-white p-3 text-sm text-slate-700 transition hover:bg-slate-50">
                                                        @if(($activeStudentQuestion['question_type'] ?? '') === 'MULTIPLE_RESPONSE')
                                                            <input type="checkbox" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.options.{{ $optionIndex }}" value="{{ $option['option_key'] ?? $optionIndex }}" class="h-5 w-5 shrink-0">
                                                        @else
                                                            <input type="radio" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.selected_option" value="{{ $option['option_key'] ?? $optionIndex }}" name="student-preview-answer-{{ $previewActiveIndex }}" class="h-5 w-5 shrink-0">
                                                        @endif
                                                        <span class="min-w-0 flex-1" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}"><strong>{{ $option['option_key'] ?? '' }}.</strong> <x-questions.docx-option-content :content="$option['content'] ?? ''" /></span>
                                                    </label>
                                                    @foreach($option['preview_media'] ?? [] as $optionMedia)
                                                        @if(str_starts_with((string) ($optionMedia['mime_type'] ?? 'image/'), 'image/'))
                                                            <img src="{{ $optionMedia['url'] }}" alt="Gambar pilihan {{ $option['option_key'] ?? '' }}" loading="lazy" class="ml-8 block max-h-64 max-w-full rounded-lg object-contain">
                                                        @endif
                                                    @endforeach
                                                @endforeach
                                            @elseif(in_array($activeStudentQuestion['question_type'] ?? '', ['SHORT_ANSWER', 'ESSAY'], true))
                                                <textarea wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.text" rows="{{ ($activeStudentQuestion['question_type'] ?? '') === 'ESSAY' ? 8 : 3 }}" class="w-full rounded-xl border border-slate-300 p-4 text-sm" placeholder="Ketik jawaban Anda…"></textarea>
                                            @elseif(($activeStudentQuestion['question_type'] ?? '') === 'MATCHING')
                                                @foreach($activeStudentQuestion['matching_pairs'] ?? [] as $pairIndex => $pair)
                                                    <div class="grid grid-cols-2 gap-3 rounded-xl border border-slate-200 p-3 text-sm"><span>{{ $pair['left'] ?? '' }}</span><span>{{ $pair['right'] ?? '' }}</span></div>
                                                @endforeach
                                            @endif
                                        </div>
                                    </article>
                                </div>
                                <aside class="col-span-4 min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" aria-label="Navigasi Nomor Soal">
                                    <div class="flex items-center justify-between gap-2"><h3 class="font-bold text-slate-900">Navigasi Soal</h3><span class="text-xs text-slate-500">{{ count($questions) }} soal</span></div>
                                    <button type="button" wire:click="toggleStudentPreviewFlag" aria-pressed="{{ in_array($previewActiveIndex, $studentPreviewFlaggedQuestions, true) ? 'true' : 'false' }}" class="my-3 w-full rounded-xl border border-amber-400 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-900">Ragu-Ragu</button>
                                    <div class="mt-3 grid grid-cols-5 gap-2">
                                        @foreach($questions as $questionIndex => $navigationQuestion)
                                            <button type="button" wire:click="showQuestionInStudentPreview({{ $questionIndex }})" aria-label="Buka soal {{ $loop->iteration }}" aria-current="{{ $previewActiveIndex === $questionIndex ? 'step' : 'false' }}" class="flex min-h-11 items-center justify-center rounded-lg border px-2 py-2 text-sm font-semibold {{ $previewActiveIndex === $questionIndex ? 'border-blue-500 bg-blue-50 text-blue-800 ring-2 ring-blue-600' : (in_array($questionIndex, $studentPreviewFlaggedQuestions, true) ? 'border-amber-500 bg-amber-50 text-amber-900' : (!empty($studentPreviewAnswers[$questionIndex] ?? []) ? 'border-emerald-500 bg-emerald-50 text-emerald-800' : 'border-slate-300 bg-white text-slate-700')) }}">{{ $loop->iteration }}</button>
                                        @endforeach
                                    </div>
                                    <div class="mt-4 space-y-1 border-t border-slate-100 pt-3 text-xs text-slate-600">
                                        <p><span class="mr-1 inline-block h-2.5 w-2.5 rounded border border-blue-500 bg-blue-50"></span>Nomor aktif</p>
                                        <p><span class="mr-1 inline-block h-2.5 w-2.5 rounded border border-amber-500 bg-amber-50"></span>Ragu-ragu</p>
                                        <p><span class="mr-1 inline-block h-2.5 w-2.5 rounded border border-emerald-500 bg-emerald-50"></span>Sudah dijawab</p>
                                    </div>
                                </aside>
                                <div class="col-span-8 grid grid-cols-2 gap-3">
                                    <button type="button" wire:click="showQuestionInStudentPreview({{ max(0, $previewActiveIndex - 1) }})" @disabled($previewActiveIndex <= 0) class="min-h-12 rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-bold text-slate-700 disabled:opacity-40">Sebelumnya</button>
                                    <button type="button" wire:click="showQuestionInStudentPreview({{ min(count($questions) - 1, $previewActiveIndex + 1) }})" @disabled($previewActiveIndex >= count($questions) - 1) class="min-h-12 rounded-xl bg-blue-700 px-4 py-3 text-sm font-bold text-white disabled:opacity-40">Berikutnya</button>
                                </div>
                            </div>
                        @else
                            <div class="relative flex min-h-0 flex-1 flex-col overflow-hidden">
                                <div class="min-h-0 flex-1 overflow-y-auto p-3 pb-28">
                                    <article class="question-card space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}">
                                        <div class="mb-4 flex items-center justify-between gap-2"><span class="text-sm font-semibold text-blue-700">Soal {{ $previewActiveIndex + 1 }} dari {{ count($questions) }}</span><span class="text-xs text-slate-500">{{ $activeStudentQuestion['default_points'] ?? 1 }} poin</span></div>
                                        @if(!empty($activeStudentQuestion['preview_stem_media']))
                                            <div id="question-media" class="mb-5 space-y-3">
                                                @foreach($activeStudentQuestion['preview_stem_media'] as $media)
                                                    @if(str_starts_with((string) ($media['mime_type'] ?? 'image/'), 'image/'))
                                                        <img src="{{ $media['url'] }}" alt="Ilustrasi soal {{ $previewActiveIndex + 1 }}" loading="lazy" class="my-3 block max-h-96 max-w-full rounded-xl border border-slate-200 object-contain">
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif
                                        @if(filled(data_get($activeStudentQuestion, 'stimulus.content')))
                                            <div id="question-stimulus" class="mb-5 rounded-xl border border-blue-200 bg-blue-50 p-4 text-base leading-relaxed text-slate-800"><p class="mb-1 text-xs font-extrabold uppercase tracking-wide text-blue-800">Stimulus Bacaan</p><div class="whitespace-pre-line" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}">{{ data_get($activeStudentQuestion, 'stimulus.content') }}</div></div>
                                        @endif
                                        <div id="question-stem" dir="auto" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}" class="mb-3 whitespace-pre-wrap leading-relaxed text-slate-900">{{ $activeStudentQuestion['stem'] ?? 'Teks soal belum diisi.' }}</div>
                                        <div id="question-math" class="mb-4 flex flex-wrap items-center gap-4 overflow-x-auto text-xl">@foreach(data_get($activeStudentQuestion, 'metadata.rich_content.mathml_fragments', []) as $formula)<span>{{ $formula['fallback_text'] ?? '' }}</span>@endforeach</div>
                                        <div id="question-tables" class="mb-6 space-y-3 overflow-x-auto">
                                            @if(($activeStudentQuestion['question_type'] ?? '') === 'TRUE_FALSE_GROUP')
                                                <table class="w-full border-collapse text-sm"><thead><tr class="bg-slate-100"><th class="border border-slate-200 p-3 text-left">Pernyataan</th><th class="border border-slate-200 p-3">Benar</th><th class="border border-slate-200 p-3">Salah</th></tr></thead><tbody>
                                                    @foreach($activeStudentQuestion['statements'] ?? [] as $statementIndex => $statement)
                                                        <tr><td class="border border-slate-200 p-3" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}">{{ $statement['text'] ?? '' }}</td><td class="border border-slate-200 p-3 text-center"><input type="radio" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.statements.{{ $statementIndex }}" value="true" aria-label="Benar"></td><td class="border border-slate-200 p-3 text-center"><input type="radio" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.statements.{{ $statementIndex }}" value="false" aria-label="Salah"></td></tr>
                                                    @endforeach
                                                </tbody></table>
                                            @endif
                                        </div>
                                        <div id="question-input" class="grid gap-3">
                                            @if(in_array($activeStudentQuestion['question_type'] ?? '', ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true))
                                                @foreach($activeStudentQuestion['options'] ?? [] as $optionIndex => $option)
                                                    <label class="exam-answer-option flex min-h-[52px] cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-white p-3 text-sm text-slate-700">
                                                        @if(($activeStudentQuestion['question_type'] ?? '') === 'MULTIPLE_RESPONSE')
                                                            <input type="checkbox" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.options.{{ $optionIndex }}" value="{{ $option['option_key'] ?? $optionIndex }}" class="h-5 w-5 shrink-0">
                                                        @else
                                                            <input type="radio" wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.selected_option" value="{{ $option['option_key'] ?? $optionIndex }}" name="student-preview-answer-{{ $previewActiveIndex }}" class="h-5 w-5 shrink-0">
                                                        @endif
                                                        <span class="min-w-0 flex-1" style="font-size:{{ $studentPreviewFontScale === 'sm' ? '14px' : ($studentPreviewFontScale === 'lg' ? '19px' : '16px') }}"><strong>{{ $option['option_key'] ?? '' }}.</strong> <x-questions.docx-option-content :content="$option['content'] ?? ''" /></span>
                                                    </label>
                                                    @foreach($option['preview_media'] ?? [] as $optionMedia)
                                                        @if(str_starts_with((string) ($optionMedia['mime_type'] ?? 'image/'), 'image/'))
                                                            <img src="{{ $optionMedia['url'] }}" alt="Gambar pilihan {{ $option['option_key'] ?? '' }}" loading="lazy" class="ml-7 block max-h-32 max-w-full rounded-lg object-contain">
                                                        @endif
                                                    @endforeach
                                                @endforeach
                                            @elseif(in_array($activeStudentQuestion['question_type'] ?? '', ['SHORT_ANSWER', 'ESSAY'], true))
                                                <textarea wire:model.live="studentPreviewAnswers.{{ $previewActiveIndex }}.text" rows="{{ ($activeStudentQuestion['question_type'] ?? '') === 'ESSAY' ? 8 : 3 }}" class="w-full rounded-xl border border-slate-300 p-4 text-sm" placeholder="Ketik jawaban Anda…"></textarea>
                                            @elseif(($activeStudentQuestion['question_type'] ?? '') === 'MATCHING')
                                                @foreach($activeStudentQuestion['matching_pairs'] ?? [] as $pairIndex => $pair)
                                                    <div class="grid grid-cols-2 gap-3 rounded-xl border border-slate-200 p-3 text-sm"><span>{{ $pair['left'] ?? '' }}</span><span>{{ $pair['right'] ?? '' }}</span></div>
                                                @endforeach
                                            @endif
                                        </div>
                                    </article>
                                </div>
                                <div class="absolute inset-x-0 bottom-14 z-20 grid grid-cols-2 gap-2 border-t border-slate-200 bg-white p-2 shadow-lg">
                                    <button type="button" wire:click="showQuestionInStudentPreview({{ max(0, $previewActiveIndex - 1) }})" @disabled($previewActiveIndex <= 0) class="min-h-10 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 disabled:opacity-40">Sebelumnya</button>
                                    <button type="button" wire:click="showQuestionInStudentPreview({{ min(count($questions) - 1, $previewActiveIndex + 1) }})" @disabled($previewActiveIndex >= count($questions) - 1) class="min-h-10 rounded-xl bg-blue-700 px-3 py-2 text-xs font-bold text-white disabled:opacity-40">Berikutnya</button>
                                </div>
                                <details class="relative z-30 shrink-0 px-3 pb-2" aria-label="Navigasi Nomor Soal" data-mobile-question-navigation>
                                    <summary class="flex min-h-10 cursor-pointer list-none items-center justify-center rounded-full border border-slate-700 bg-slate-900 px-4 py-2 text-xs font-bold text-white shadow-lg" data-mobile-question-navigation-trigger>Nomor soal &amp; navigasi</summary>
                                    <div class="absolute bottom-full left-3 right-3 z-40 mb-2 overflow-y-auto rounded-2xl border border-slate-200 bg-white p-3 shadow-2xl" style="max-height: min(55vh, 360px); overflow-y: auto;" data-mobile-question-navigation-panel>
                                        <div class="mb-3 flex items-center justify-between gap-2"><h3 class="font-bold text-slate-900">Daftar Nomor Soal</h3><button type="button" x-on:click="$el.closest('details').open = false" aria-label="Tutup daftar nomor soal" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-lg font-bold text-slate-500 hover:bg-slate-100">×</button></div>
                                        <button type="button" wire:click="toggleStudentPreviewFlag" aria-pressed="{{ in_array($previewActiveIndex, $studentPreviewFlaggedQuestions, true) ? 'true' : 'false' }}" class="mb-3 w-full rounded-xl border border-amber-400 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-900">Ragu-Ragu</button>
                                        <div class="grid grid-cols-5 gap-2">
                                            @foreach($questions as $questionIndex => $navigationQuestion)
                                                <button type="button" wire:click="showQuestionInStudentPreview({{ $questionIndex }})" aria-label="Buka soal {{ $loop->iteration }}" aria-current="{{ $previewActiveIndex === $questionIndex ? 'step' : 'false' }}" class="flex min-h-11 items-center justify-center rounded-lg border px-2 py-2 text-sm font-semibold {{ $previewActiveIndex === $questionIndex ? 'border-blue-500 bg-blue-50 text-blue-800 ring-2 ring-blue-600' : (in_array($questionIndex, $studentPreviewFlaggedQuestions, true) ? 'border-amber-500 bg-amber-50 text-amber-900' : (!empty($studentPreviewAnswers[$questionIndex] ?? []) ? 'border-emerald-500 bg-emerald-50 text-emerald-800' : 'border-slate-300 bg-white text-slate-700')) }}">{{ $loop->iteration }}</button>
                                            @endforeach
                                        </div>
                                        <div class="mt-4 space-y-1 border-t border-slate-100 pt-3 text-xs text-slate-600">
                                            <p><span class="mr-1 inline-block h-2.5 w-2.5 rounded border border-blue-500 bg-blue-50"></span>Nomor aktif</p>
                                            <p><span class="mr-1 inline-block h-2.5 w-2.5 rounded border border-amber-500 bg-amber-50"></span>Ragu-ragu</p>
                                            <p><span class="mr-1 inline-block h-2.5 w-2.5 rounded border border-emerald-500 bg-emerald-50"></span>Sudah dijawab</p>
                                        </div>
                                    </div>
                                </details>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif
    @if(filled($batchCacheWarning))
        <div role="alert" aria-live="assertive" class="rounded-2xl border border-amber-300 bg-amber-50 px-5 py-4 text-sm font-semibold text-amber-900">
            {{ $batchCacheWarning }}
        </div>
    @endif

    @if($hasPreview)
        <section class="space-y-5">
            <div class="flex flex-col gap-4 rounded-3xl border border-slate-200 bg-white p-6 shadow-sm md:flex-row md:items-center md:justify-between">
                <div>
                    <div class="mb-1 text-xs font-bold uppercase tracking-wider text-indigo-600">Langkah 3</div>
                    <h2 class="text-xl font-extrabold text-slate-900">Preview hasil pembacaan</h2>
                    <p class="mt-1 text-sm text-slate-500">Periksa isi soal, pilihan, stimulus, kunci jawaban, dan bobot nilai di sini sebelum disimpan atau diterbitkan.</p>
                </div>
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div class="rounded-xl bg-slate-50 px-4 py-3"><div class="text-[11px] font-semibold uppercase text-slate-500">Total</div><div class="text-2xl font-extrabold text-slate-900">{{ $summary['total'] ?? 0 }}</div></div>
                    <div class="rounded-xl bg-emerald-50 px-4 py-3"><div class="text-[11px] font-semibold uppercase text-emerald-700">Valid awal</div><div class="text-2xl font-extrabold text-emerald-800">{{ $summary['valid'] ?? 0 }}</div></div>
                    <button type="button" data-docx-review-next @disabled(($summary['invalid'] ?? 0) < 1) class="rounded-xl bg-rose-50 px-4 py-3 text-left transition hover:bg-rose-100 focus:outline-none focus:ring-2 focus:ring-rose-500 disabled:cursor-not-allowed disabled:opacity-60" aria-label="Lompat ke soal Perlu Cek berikutnya">
                        <div class="text-[11px] font-semibold uppercase text-rose-700">Perlu cek · klik untuk lompat</div>
                        <div class="text-2xl font-extrabold text-rose-800">{{ $summary['invalid'] ?? 0 }}</div>
                    </button>
                    <div class="rounded-xl bg-slate-100 px-4 py-3"><div class="text-[11px] font-semibold uppercase text-slate-600">Dikecualikan</div><div class="text-2xl font-extrabold text-slate-800">{{ $summary['excluded'] ?? 0 }}</div></div>
                </div>
            </div>

            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs leading-5 text-amber-900">
                Import DOCX memindahkan isi soal, gambar, pilihan, pernyataan, dan stimulus. Jika kunci jawaban sumber terdeteksi dengan jelas, sistem menandainya sebagai saran. Guru wajib memeriksa dan mengonfirmasi setiap kunci sebelum publikasi.
            </div>

            @if($requiresSectionSplit)
                <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-900">
                    <label for="docx-section" class="block font-bold">Bagian mata pelajaran yang akan diimpor</label>
                    <select id="docx-section" wire:model.live="selectedSection" class="mt-2 w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm text-slate-800">
                        <option value="">Pilih bagian dokumen</option>
                        @foreach($sections as $section)
                            <option value="{{ $section['title'] }}">{{ $section['title'] }} — {{ $section['count'] }} soal</option>
                        @endforeach
                    </select>
                    @error('selectedSection') <p class="mt-1 text-xs text-rose-700">{{ $message }}</p> @enderror
                    <p class="mt-2 text-xs leading-5">Setiap bagian diimpor ke penugasan Guru yang sesuai. Pilih bagian, lalu pilih penugasan dan pemetaan kurikulum. Soal dari bagian lain tidak akan ikut diimpor.</p>
                </div>
            @endif

            @foreach($questions as $index => $question)
                @if(!$requiresSectionSplit || (($question['source_section'] ?? null) === $selectedSection))
                @php($reviewReasons = $question['review_reasons'] ?? $question['errors'] ?? [])
                @php($needsReview = ($question['review_status'] ?? (!empty($reviewReasons) ? 'needs_review' : 'valid')) === 'needs_review')
                <button type="button" wire:click="showQuestionInStudentPreview({{ $index }})" class="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-800">Pratinjau di Kanan</button>
                <article id="docx-preview-item-{{ $index }}" data-review-status="{{ $needsReview ? 'needs_review' : 'valid' }}" wire:key="docx-question-{{ $index }}" class="space-y-4 rounded-3xl border-2 p-5 shadow-sm md:p-6 {{ $needsReview ? 'border-rose-500 bg-rose-50/40 shadow-sm' : 'border-emerald-200 bg-white' }}">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b pb-4 {{ $needsReview ? 'border-rose-200 bg-rose-50 -mx-5 -mt-5 px-5 pt-5 rounded-t-3xl' : 'border-emerald-100' }}">
                        <div class="flex items-center gap-3">
                            <span class="flex h-9 w-9 items-center justify-center rounded-xl text-sm font-extrabold {{ $needsReview ? 'bg-rose-600 text-white' : 'bg-emerald-600 text-white' }}">{{ $index + 1 }}</span>
                            <div>
                                <div class="mb-1 flex flex-wrap items-center gap-2">
                                    <span class="rounded-full px-2.5 py-1 text-[11px] font-extrabold {{ $needsReview ? 'bg-rose-600 text-white' : 'bg-emerald-100 text-emerald-800' }}">{{ $needsReview ? 'Perlu Cek' : 'Valid Awal' }}</span>
                                    @if($needsReview && count($reviewReasons) > 0)
                                        <span class="text-xs font-semibold text-rose-800">{{ implode(' ', $reviewReasons) }}</span>
                                    @endif
                                </div>
                                <h3 class="font-bold text-slate-900">Nomor sumber {{ $question['source_number'] }}</h3>
                                @if(!empty($question['source_section']))
                                    <p class="mt-0.5 text-[11px] text-slate-500">Bagian sumber: {{ $question['source_section'] }}</p>
                                @endif
                                <select wire:change="updateQuestionField({{ $index }}, 'question_type', $event.target.value)" aria-label="Jenis soal nomor sumber {{ $question['source_number'] }}" class="mt-1 rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs font-semibold text-slate-700">
                                    <option value="MULTIPLE_CHOICE" {{ ($question['question_type'] ?? '') === 'MULTIPLE_CHOICE' ? 'selected' : '' }}>Pilihan Ganda (PG)</option>
                                    <option value="MULTIPLE_RESPONSE" {{ ($question['question_type'] ?? '') === 'MULTIPLE_RESPONSE' ? 'selected' : '' }}>Pilihan Ganda Kompleks (PGK)</option>
                                    <option value="TRUE_FALSE" {{ ($question['question_type'] ?? '') === 'TRUE_FALSE' ? 'selected' : '' }}>Benar/Salah tunggal</option>
                                    <option value="TRUE_FALSE_GROUP" {{ ($question['question_type'] ?? '') === 'TRUE_FALSE_GROUP' ? 'selected' : '' }}>Benar/Salah 3 pernyataan</option>
                                    <option value="MATCHING" {{ ($question['question_type'] ?? '') === 'MATCHING' ? 'selected' : '' }}>Menjodohkan</option>
                                    <option value="SHORT_ANSWER" {{ ($question['question_type'] ?? '') === 'SHORT_ANSWER' ? 'selected' : '' }}>Isian singkat</option>
                                    <option value="ESSAY" {{ ($question['question_type'] ?? '') === 'ESSAY' ? 'selected' : '' }}>Uraian / Esai (penilaian manual)</option>
                                </select>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <label class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700">
                                <input type="checkbox" wire:change="updateQuestionField({{ $index }}, 'included', $event.target.checked)" @checked(!empty($question['included'])) aria-label="Sertakan soal nomor sumber {{ $question['source_number'] }} dalam penyimpanan" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                <span>Simpan soal ini</span>
                            </label>
                            <label class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700">
                                <input type="checkbox" wire:change="updateQuestionField({{ $index }}, 'publish_on_import', $event.target.checked)" @checked(!empty($question['publish_on_import'])) aria-label="Terbitkan soal nomor sumber {{ $question['source_number'] }} bila valid" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                <span>Terbitkan jika valid</span>
                            </label>
                        </div>
                        <p class="text-[11px] text-slate-500">Soal valid otomatis dipilih. Soal Perlu Cek tidak dipilih; Guru dapat mengubah pilihan. Soal yang disertakan tetapi belum valid hanya dapat disimpan sebagai DRAFT.</p>
                    </div>

                    <div class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/60 px-4 py-3">
                        <div class="grid gap-3 md:grid-cols-2">
                            <label class="block text-xs font-semibold text-slate-700">CP
                                <select wire:model.live="mappingCpSelections.{{ $index }}" class="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs">
                                    <option value="">Pilih CP</option>
                                    @if($curriculumCpOptions !== [])
                                        <optgroup label="CP resmi terverifikasi">
                                            @foreach($curriculumCpOptions as $cpOption)
                                                <option value="{{ $cpOption['id'] }}" @selected((string) ($mappingCpSelections[$index] ?? '') === (string) $cpOption['id'])>{{ $cpOption['label'] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                    @if($curriculumCpDraftOptions !== [])
                                        <optgroup label="CP lokal madrasah (di luar registry terverifikasi)">
                                            @foreach($curriculumCpDraftOptions as $cpOption)
                                                <option value="{{ $cpOption['id'] }}" @selected((string) ($mappingCpSelections[$index] ?? '') === (string) $cpOption['id'])>{{ $cpOption['label'] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                </select>
                            </label>
                            <label class="block text-xs font-semibold text-slate-700">TP/ATP
                                <select wire:model.live="mappingOutcomeSelections.{{ $index }}" class="mt-1 h-10 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs">
                                    <option value="">Pilih TP/ATP</option>
                                    @if($curriculumOutcomeOptions !== [])
                                        <optgroup label="TP/ATP resmi atau penugasan tervalidasi">
                                            @foreach($curriculumOutcomeOptions as $outcomeOption)
                                                <option value="{{ $outcomeOption['id'] }}" @selected((string) ($mappingOutcomeSelections[$index] ?? '') === (string) $outcomeOption['id'])>{{ $outcomeOption['label'] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                    @if($curriculumOutcomeDraftOptions !== [])
                                        <optgroup label="TP/ATP lokal madrasah (di luar registry terverifikasi)">
                                            @foreach($curriculumOutcomeDraftOptions as $outcomeOption)
                                                <option value="{{ $outcomeOption['id'] }}" @selected((string) ($mappingOutcomeSelections[$index] ?? '') === (string) $outcomeOption['id'])>{{ $outcomeOption['label'] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                </select>
                            </label>
                        </div>
                        @if(empty($curriculumCpOptions))
                            @if(!empty($curriculumCpDraftOptions))
                                <p class="text-[11px] text-amber-700">CP lokal tersedia untuk penugasan ini. CP/TP/ATP lokal yang terhubung dan valid dapat disimpan sebagai MAPPED; pilihan yang tidak lengkap atau tidak sesuai cakupan tetap PENDING_TEACHER.</p>
                            @else
                                <p class="text-[11px] text-slate-500">Belum ada CP lokal yang cocok dengan tenant, mapel, dan fase penugasan aktif. Soal tetap dapat disimpan tanpa pemetaan.</p>
                            @endif
                        @elseif(filled($mappingCpSelections[$index] ?? ''))
                            @php($selectedCpOutcomeCount = collect($curriculumOutcomeOptions)->concat($curriculumOutcomeDraftOptions)->filter(fn ($row) => (string) ($row['parent_cp_id'] ?? '') === (string) $mappingCpSelections[$index])->count())
                            @if($selectedCpOutcomeCount === 0)
                                <p class="text-[11px] text-amber-700">CP terpilih tersedia, tetapi belum ada TP/ATP lokal yang terhubung dengan CP ini untuk penugasan, mapel, dan fase aktif. Pemetaan tetap PENDING_TEACHER sampai Guru memilih pasangan lokal yang valid.</p>
                            @else
                                <p class="text-[11px] text-slate-500">{{ $selectedCpOutcomeCount }} kandidat TP/ATP lokal terhubung dengan CP terpilih. Satu kandidat akan dipilih otomatis; jika lebih dari satu, Guru menentukan pilihan. Pasangan yang tidak valid tetap PENDING_TEACHER.</p>
                            @endif
                        @elseif(empty($curriculumOutcomeOptions) && empty($curriculumOutcomeDraftOptions))
                            <p class="text-[11px] text-slate-500">CP tersedia, tetapi belum ada record TP/ATP lokal yang cocok dengan tenant, mapel, fase, dan relasi CP/parent penugasan aktif.</p>
                        @else
                            <p class="text-[11px] text-slate-500">Pilih CP untuk melihat kandidat TP/ATP yang terhubung. Label menampilkan asal data dan status publikasinya.</p>
                        @endif
                    </div>

                    <div>
                        <label class="mb-2 block text-xs font-bold uppercase tracking-wide text-slate-500">Area soal · teks dan gambar</label>
                        <div class="overflow-hidden rounded-xl border border-slate-300 bg-white focus-within:border-indigo-500 focus-within:ring-4 focus-within:ring-indigo-100">
                            <textarea dir="{{ ($question['text_direction'] ?? 'auto') === 'rtl' ? 'rtl' : 'auto' }}" wire:change="updateQuestionField({{ $index }}, 'stem', $event.target.value)" rows="3" class="w-full resize-y border-0 bg-transparent px-4 py-3 text-sm leading-6 text-slate-900 placeholder:text-slate-400 outline-none focus:ring-0">{{ $question['stem'] ?? '' }}</textarea>

                            @if(($question['stem_media_count'] ?? 0) > 0)
                                @if(!empty($question['preview_stem_media']))
                                    <div class="space-y-3 border-t border-slate-100 px-4 py-3">
                                        @foreach($question['preview_stem_media'] as $previewImage)
                                            <figure class="flex justify-center">
                                                <img src="{{ $previewImage['url'] }}" alt="Ilustrasi soal {{ $question['source_number'] ?? $index + 1 }}" loading="lazy" class="max-h-96 max-w-full rounded-lg object-contain">
                                            </figure>
                                        @endforeach
                                        <p class="text-center text-[11px] text-slate-500">Gambar merupakan bagian dari isi pertanyaan.</p>
                                    </div>
                                @else
                                    <p class="border-t border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800">Gambar isi soal terdeteksi, tetapi preview sementara tidak tersedia. Jangan lanjutkan impor sebelum memastikan gambar sumber dapat dibaca.</p>
                                @endif
                            @endif
                        </div>
                    </div>

                    @if(($question['math_count'] ?? 0) > 0 || ($question['nested_table_count'] ?? 0) > 0)
                        <div class="space-y-1 rounded-xl border border-sky-200 bg-sky-50 p-3 text-xs leading-5 text-sky-900">
                            @if(($question['math_count'] ?? 0) > 0)
                                <p><strong>{{ $question['math_count'] }} rumus Word</strong> terdeteksi. Rumus yang didukung dikonversi ke MathML untuk tampilan ujian; sumber OMML tetap disimpan dan seluruh rumus wajib ditinjau Guru.</p>
                                @foreach(($question['mathml_fragments'] ?? []) as $formulaIndex => $formula)
                                    <p class="rounded-lg bg-white/70 p-2">Rumus {{ $formulaIndex + 1 }}: {{ $formula['fallback_text'] ?? 'Tidak ada teks fallback' }} · {{ ($formula['supported'] ?? false) ? 'MathML tersedia' : 'Ada struktur yang belum didukung otomatis' }}</p>
                                @endforeach
                            @endif
                            @if(($question['nested_table_count'] ?? 0) > 0)
                                <p><strong>Tabel bersarang</strong> terdeteksi. Struktur OOXML baris/sel disimpan; tampilan ringkas di bawah meratakan teks sel untuk pemeriksaan.</p>
                            @endif
                        </div>
                    @endif

                    @if(!empty($question['rich_paragraphs']))
                        <details class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <summary class="cursor-pointer text-xs font-bold text-slate-700">Pratinjau format asli Word (tebal, miring, garis bawah, Arab/RTL)</summary>
                            <div class="mt-3 space-y-2 rounded-lg bg-white p-3">
                                @foreach($question['rich_paragraphs'] as $paragraph)
                                    <p dir="{{ in_array($paragraph['direction'] ?? 'auto', ['rtl', 'ltr'], true) ? $paragraph['direction'] : 'auto' }}" class="whitespace-pre-wrap text-sm leading-7 text-slate-800">
                                        @foreach($paragraph['runs'] ?? [] as $run)
                                            <span class="{{ (!empty($run['bold']) ? 'font-bold ' : '') . (!empty($run['italic']) ? 'italic ' : '') . (!empty($run['underline']) ? 'underline' : '') }}">{{ $run['text'] ?? '' }}</span>
                                        @endforeach
                                    </p>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-slate-500">Tingkat kesulitan</label>
                            <select wire:change="updateQuestionField({{ $index }}, 'difficulty', $event.target.value)" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-indigo-500 focus:outline-none">
                                <option value="EASY">Mudah</option>
                                <option value="MEDIUM">Sedang</option>
                                <option value="HARD">Sulit</option>
                            </select>
                        </div>
                    </div>

                    @if(!empty($question['stimulus']['content']))
                        <div class="rounded-xl border border-blue-200 bg-blue-50 p-4">
                            <div class="mb-1 text-xs font-bold uppercase text-blue-700">Stimulus bersama · {{ $question['stimulus']['id'] }}</div>
                            <textarea dir="auto" wire:change="updateQuestionField({{ $index }}, 'stimulus.content', $event.target.value)" rows="3" class="w-full rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm leading-6 text-slate-700 focus:border-blue-500 focus:outline-none">{{ $question['stimulus']['content'] }}</textarea>
                        </div>
                    @endif

                    @if(!empty($question['table_rows']))
                        <details class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <summary class="cursor-pointer text-xs font-bold text-slate-700">Struktur tabel Word terdeteksi ({{ count($question['table_rows']) }} baris)</summary>
                            <div class="mt-3 space-y-2">
                                @foreach($question['table_rows'] as $tableRow)
                                    <div class="grid gap-2 rounded-lg border border-slate-200 bg-white p-2" style="grid-template-columns: repeat({{ max(1, count($tableRow)) }}, minmax(0, 1fr));">
                                        @foreach($tableRow as $cell)
                                            <div dir="auto" class="break-words text-xs text-slate-700">{{ $cell !== '' ? $cell : '—' }}</div>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    @if(!empty($question['table_structure']))
                        <details class="rounded-xl border border-indigo-200 bg-indigo-50/40 p-3">
                            <summary class="cursor-pointer text-xs font-bold text-indigo-800">Pratinjau tabel Word bersarang ({{ $question['nested_table_count'] ?? 0 }} tabel)</summary>
                            <div class="mt-3 space-y-3 overflow-x-auto rounded-lg bg-white p-3">
                                @foreach(collect($question['table_structure'])->groupBy('table_index') as $tableIndex => $tableEntries)
                                    <div>
                                        <p class="mb-1 text-[11px] font-bold text-slate-500">Tabel {{ $tableIndex }}</p>
                                        @include('components.question-table-structure', ['rows' => $tableEntries->sortBy('row_index')->pluck('row')->all()])
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    @php($sourceAnswerKey = $question['source_answer_key'] ?? ['status' => 'NOT_FOUND'])
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5">
                        <div class="font-bold text-slate-700">Kunci jawaban pada dokumen sumber</div>
                        @if(($sourceAnswerKey['status'] ?? 'NOT_FOUND') === 'APPLIED_AUTOMATICALLY')
                            <p class="mt-1 text-emerald-800">Kunci <strong>{{ $sourceAnswerKey['text'] }}</strong> terdeteksi jelas dan diterapkan otomatis.</p>
                        @elseif(($sourceAnswerKey['status'] ?? 'NOT_FOUND') === 'DETECTED_NEEDS_TEACHER_CONFIRMATION')
                            <p class="mt-1 text-emerald-800">Terdeteksi: <strong>{{ $sourceAnswerKey['text'] }}</strong>, tetapi belum dapat diterapkan otomatis. Periksa pilihan dan tandai jawaban benar secara manual.</p>
                        @elseif(($sourceAnswerKey['status'] ?? '') === 'DETECTED_OPTION_NOT_FOUND')
                            <p class="mt-1 text-amber-800">Kunci sumber <strong>{{ $sourceAnswerKey['text'] }}</strong> tidak cocok dengan pilihan jawaban yang tersedia. Periksa soal ini secara manual.</p>
                        @elseif(($sourceAnswerKey['status'] ?? '') === 'AMBIGUOUS')
                            <p class="mt-1 text-amber-800">{{ $sourceAnswerKey['warning'] ?? 'Kunci jawaban ambigu dan tidak dipilih otomatis.' }}</p>
                        @else
                            <p class="mt-1 text-slate-500">Tidak ditemukan kunci bernomor yang dapat dikenali.</p>
                        @endif
                    </div>

                    @if(in_array($question['question_type'], ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true))
                        <div class="space-y-2">
                            <div class="text-xs font-bold uppercase tracking-wide text-slate-500">Pilihan jawaban</div>
                            @if(($question['option_media_count'] ?? 0) > 0)
                                <p class="mt-1 text-xs text-sky-700">{{ $question['option_media_count'] }} gambar terpasang pada pilihan jawaban dan ditampilkan di bawah label opsinya.</p>
                            @endif
                            @foreach($question['options'] as $optionIndex => $option)
                                <div class="grid gap-2 rounded-xl border border-slate-200 p-3 sm:grid-cols-[auto_1fr_auto] sm:items-center">
                                    <span class="text-sm font-extrabold text-slate-600">{{ $option['option_key'] }}.</span>
                                    <div class="min-w-0 space-y-2">
                                        @if(preg_match('/^[^:|]+:\\s*.+\\s+\\|\\s+[^:|]+:\\s*.+$/u', trim((string) ($option['content'] ?? ''))))
                                            <details class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                                <summary class="cursor-pointer text-xs font-semibold text-slate-600">Edit teks sumber opsi</summary>
                                                <input dir="auto" type="text" value="{{ $option['content'] ?? '' }}" wire:change="updateQuestionField({{ $index }}, 'options.{{ $optionIndex }}.content', $event.target.value)" placeholder="Isi pilihan jawaban" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none">
                                            </details>
                                        @else
                                            <input dir="auto" type="text" value="{{ $option['content'] ?? '' }}" wire:change="updateQuestionField({{ $index }}, 'options.{{ $optionIndex }}.content', $event.target.value)" placeholder="{{ !empty($option['preview_media']) ? 'Pilihan berupa gambar' : 'Isi pilihan jawaban' }}" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none">
                                        @endif
                                        @if(preg_match('/^[^:|]+:\s*.+\s+\|\s+[^:|]+:\s*.+$/u', trim((string) ($option['content'] ?? ''))))
                                            <x-questions.docx-option-content :content="$option['content'] ?? ''" />
                                        @endif
                                        @foreach(($option['preview_media'] ?? []) as $optionPreviewImage)
                                            <img src="{{ $optionPreviewImage['url'] }}" alt="Gambar pilihan {{ $option['option_key'] }}" class="max-h-64 max-w-full rounded-lg border border-slate-200 object-contain">
                                        @endforeach
                                    </div>
                                    <label class="inline-flex items-center gap-2 text-xs font-semibold text-emerald-700">
                                        @if($question['question_type'] === 'MULTIPLE_RESPONSE')
                                            <input type="checkbox" value="1" {{ !empty($option['is_correct']) ? 'checked' : '' }} wire:change="updateQuestionField({{ $index }}, 'options.{{ $optionIndex }}.is_correct', $event.target.checked)" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                        @else
                                            <input type="radio" name="correct-{{ $index }}" value="1" {{ !empty($option['is_correct']) ? 'checked' : '' }} wire:change="updateQuestionField({{ $index }}, 'options.{{ $optionIndex }}.is_correct', $event.target.checked)" class="border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                        @endif
                                        Jawaban benar
                                    </label>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($question['question_type'] === 'MATCHING')
                        <div class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/40 p-4">
                            <div class="text-xs font-bold uppercase tracking-wide text-indigo-800">Pasangan premis dan target</div>
                            @foreach(($question['matching_pairs'] ?? []) as $pairIndex => $pair)
                                <div class="grid gap-2 md:grid-cols-2">
                                    <label class="text-xs font-semibold text-slate-700">Premis {{ $pairIndex + 1 }}
                                        <input type="text" value="{{ $pair['left'] ?? '' }}" wire:change="updateQuestionField({{ $index }}, 'matching_pairs.{{ $pairIndex }}.left', $event.target.value)" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">
                                    </label>
                                    <label class="text-xs font-semibold text-slate-700">Pasangan {{ $pairIndex + 1 }}
                                        <input type="text" value="{{ $pair['right'] ?? '' }}" wire:change="updateQuestionField({{ $index }}, 'matching_pairs.{{ $pairIndex }}.right', $event.target.value)" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">
                                    </label>
                                </div>
                            @endforeach
                            @if(count($question['matching_pairs'] ?? []) < 2)
                                <p class="text-xs text-amber-800">Tabel DOCX harus memuat minimal dua baris pasangan. Lengkapi struktur melalui editor Bank Soal sebelum publikasi.</p>
                            @endif
                            <label class="flex items-center gap-2 text-xs font-semibold text-emerald-800">
                                <input type="checkbox" {{ !empty($question['answer_key_confirmed']) ? 'checked' : '' }} wire:change="updateQuestionField({{ $index }}, 'answer_key_confirmed', $event.target.checked)" class="rounded border-slate-300">
                                Pasangan jawaban sudah diperiksa Guru.
                            </label>
                        </div>
                    @endif

                    @if($question['question_type'] === 'SHORT_ANSWER')
                        <div class="rounded-xl border border-indigo-200 bg-indigo-50/40 p-4">
                            <label class="block text-xs font-bold text-indigo-900">Variasi kunci jawaban isian singkat (satu jawaban per baris)</label>
                            <textarea rows="3" wire:change="updateQuestionField({{ $index }}, 'accepted_answers', $event.target.value)" class="mt-2 w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm" placeholder="Contoh: Jakarta&#10;DKI Jakarta">{{ implode("\n", $question['accepted_answers'] ?? []) }}</textarea>
                            <label class="mt-3 flex items-center gap-2 text-xs font-semibold text-emerald-800">
                                <input type="checkbox" {{ !empty($question['answer_key_confirmed']) ? 'checked' : '' }} wire:change="updateQuestionField({{ $index }}, 'answer_key_confirmed', $event.target.checked)" class="rounded border-slate-300">
                                Kunci jawaban sudah diperiksa Guru.
                            </label>
                        </div>
                    @endif

                    @if($question['question_type'] === 'ESSAY')
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3">
                            <label class="mb-1 block text-xs font-bold text-amber-900">Pedoman penskoran / rubrik uraian (wajib untuk publikasi)</label>
                            <textarea wire:change="updateQuestionField({{ $index }}, 'explanation', $event.target.value)" rows="3" class="w-full rounded-lg border border-amber-200 bg-white px-3 py-2 text-sm text-slate-800" placeholder="Tuliskan kriteria jawaban dan pembagian skor"></textarea>
                        </div>
                    @endif

                    @if($question['question_type'] === 'ESSAY')
                        <label class="flex items-start gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5 text-slate-700">
                            <input type="checkbox" wire:change="updateQuestionField({{ $index }}, 'answer_key_confirmed', $event.target.value)" class="mt-0.5 rounded border-slate-300">
                            <span>Rubrik uraian sudah diperiksa.</span>
                        </label>
                    @endif

                    @if($question['question_type'] === 'TRUE_FALSE_GROUP')
                        <div class="space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="text-xs font-bold uppercase tracking-wide text-slate-500">Tiga pernyataan</div>
                                @if(count($question['statements']) < 3)
                                    <button type="button" wire:click="addGroupedStatement({{ $index }})" class="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-800">+ Tambah pernyataan</button>
                                @endif
                            </div>
                            @foreach($question['statements'] as $statementIndex => $statement)
                                <div wire:key="docx-statement-{{ $index }}-{{ $statementIndex }}" class="grid gap-3 rounded-xl border border-slate-200 p-3 md:grid-cols-[1fr_auto] md:items-center">
                                    <div>
                                        <div class="mb-1 text-xs font-bold text-slate-500">Pernyataan {{ $statementIndex + 1 }}</div>
                                        <input dir="auto" type="text" value="{{ $statement['text'] ?? '' }}" wire:change="updateQuestionField({{ $index }}, 'statements.{{ $statementIndex }}.text', $event.target.value)" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none">
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <select wire:change="updateQuestionField({{ $index }}, 'statements.{{ $statementIndex }}.is_true', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700">
                                            <option value="">Pilih kunci</option>
                                            <option value="1" @selected((string) ($statement['is_true'] ?? '') === '1')>Benar</option>
                                            <option value="0" @selected((string) ($statement['is_true'] ?? '') === '0')>Salah</option>
                                        </select>
                                        @if(count($question['statements']) > 3)
                                            <button type="button" wire:click="removeGroupedStatement({{ $index }}, {{ $statementIndex }})" class="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-2 text-xs font-bold text-rose-700">Hapus</button>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if(!empty($question['errors']))
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3">
                            <p class="mb-1 text-xs font-bold text-amber-900">Perlu ditinjau dari hasil pembacaan awal</p>
                            <ul class="list-disc space-y-1 pl-5 text-xs text-amber-800">@foreach($question['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                        </div>
                    @endif
                    @if(!empty($question['warnings']))
                        <div class="rounded-xl border border-sky-200 bg-sky-50 p-3 text-xs text-sky-800">{{ implode(' ', $question['warnings']) }}</div>
                    @endif
                    <div class="text-[11px] text-slate-400">Sumber: {{ $question['source_locator']['kind'] ?? 'dokumen' }} · blok {{ $question['source_locator']['sequence'] ?? '-' }}</div>
                </article>
                @endif
            @endforeach

            @if(count($excludedContent) > 0)
                <details class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <summary class="cursor-pointer text-sm font-bold text-slate-700">Konten yang tidak diimpor ({{ count($excludedContent) }})</summary>
                    <div class="mt-3 space-y-2">
                        @foreach($excludedContent as $excluded)
                            <div class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600">{{ $excluded['text'] }} <span class="text-slate-400">— {{ $excluded['reason'] }}</span></div>
                        @endforeach
                    </div>
                </details>
            @endif

            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-900">
                <strong>Syarat penyimpanan DRAFT:</strong> sistem memvalidasi ulang jenis soal, teks, opsi/pernyataan, dan data sumber dari hasil parser server. Status “Perlu ditinjau” dari pembacaan awal tidak otomatis menggagalkan penyimpanan DRAFT: jika struktur soal lolos validasi, soal dapat disimpan dengan alasan peninjauan tercatat dan publikasi tetap dikunci sampai Guru menyelesaikan peninjauan. Pemetaan CP dan TP/ATP dapat dilengkapi melalui editor Bank Soal setelah penyimpanan, tetapi wajib valid sebelum publikasi. Jika pemetaan sudah dipilih saat import, sistem akan memvalidasinya; bila belum valid, soal tetap disimpan sebagai DRAFT dengan status pemetaan tertunda. Gambar dengan relasi rusak atau format yang tidak didukung tetap ditolak.
            </div>

            @php($sectionRows = collect($questions)->filter(fn ($row) => !$requiresSectionSplit || (($row['source_section'] ?? null) === $selectedSection)))
            @php($selectedQuestionRows = $sectionRows->filter(fn ($row) => !empty($row['included'])))
            @php($publishRows = $selectedQuestionRows->filter(fn ($row) => ($row['import_action'] ?? 'PUBLISH') === 'PUBLISH'))
            @php($draftRows = $selectedQuestionRows->filter(fn ($row) => ($row['import_action'] ?? 'PUBLISH') === 'DRAFT'))
            @php($repairRows = $sectionRows->filter(fn ($row) => ($row['source_answer_key']['status'] ?? 'NOT_FOUND') !== 'APPLIED_AUTOMATICALLY' && ($row['question_type'] ?? '') !== 'ESSAY'))
                        <div class="rounded-3xl border border-indigo-100 bg-indigo-50/60 p-5">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-bold text-slate-900">Langkah 4 · Periksa ringkasan tindakan</p>
                        <p class="mt-1 text-xs leading-5 text-slate-600">Hanya soal yang dicentang pada “Simpan soal ini” yang akan diimpor. Soal valid otomatis dicentang; soal Perlu Cek tidak dipilih sampai Guru memutuskan menyertakannya. Soal terpilih yang belum valid hanya dapat disimpan sebagai DRAFT.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="rounded-xl bg-white px-3 py-2 text-xs font-extrabold text-emerald-800">{{ $publishRows->count() }} Publikasikan</div>
                        <div class="rounded-xl bg-white px-3 py-2 text-xs font-extrabold text-amber-800">{{ $draftRows->count() }} DRAFT</div>
                        <div class="rounded-xl bg-white px-3 py-2 text-xs font-extrabold text-amber-800">{{ $repairRows->count() }} perlu diperiksa</div>

                    </div>
                </div>
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                    <button type="button" wire:click="importQuestions" wire:target="importQuestions" wire:loading.attr="disabled" @if(!$selectedAssignmentId || ($publishRows->isEmpty() && $draftRows->isEmpty()) || ($requiresSectionSplit && !$selectedSection)) disabled @endif class="inline-flex flex-1 items-center justify-center rounded-xl bg-emerald-600 px-5 py-3 text-sm font-extrabold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-50">
                        <span wire:loading.remove wire:target="importQuestions">Simpan Semua Soal</span>
                        <span wire:loading wire:target="importQuestions">Memvalidasi dan menyimpan batch…</span>
                    </button>
                </div>
                @error('docx')
                    <div role="alert" aria-live="assertive" class="mb-3 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-800">
                        Publikasi belum berhasil: {{ $message }}
                    </div>
                @enderror
                <p class="mt-3 text-xs leading-5 text-slate-600">Soal Publikasikan harus lolos validasi Bank Soal, termasuk kunci/rubrik, peninjauan konten, dan bobot total 100 poin pada seluruh soal yang disimpan, termasuk DRAFT. CP/TP/ATP tidak dipersyaratkan untuk CBT tahun berjalan. Soal DRAFT tetap disimpan dan tidak masuk ujian sebelum diterbitkan. Jika satu publikasi gagal, seluruh batch dibatalkan agar tidak setengah tersimpan.</p>
            </div>
        </section>
    @endif
</div>

<script>
(() => {
    if (window.__niskalaDocxSessionKeepAlive) return;
    window.__niskalaDocxSessionKeepAlive = true;
    let refreshing = false;
    let nextReviewIndex = 0;

    const syncStudentPreviewFullscreen = () => {
        const modal = document.querySelector('[data-student-preview-shell]');
        if (!modal) return;
        const active = document.fullscreenElement === document.documentElement;
        const header = modal.querySelector('header');
        const stage = modal.querySelector('[data-student-preview-stage]');
        const button = modal.querySelector('[data-student-preview-fullscreen]');
        modal.classList.toggle('h-screen', active);
        modal.classList.toggle('rounded-none', active);
        modal.classList.toggle('max-w-none', active);
        modal.classList.toggle('p-0', active);
        modal.classList.toggle('p-2', !active);
        modal.classList.toggle('sm:p-4', !active);
        header?.classList.toggle('max-w-7xl', !active);
        header?.classList.toggle('max-w-none', active);
        header?.classList.toggle('rounded-2xl', !active);
        header?.classList.toggle('rounded-none', active);
        stage?.classList.toggle('py-3', !active);
        stage?.classList.toggle('py-0', active);
        if (button) {
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
            const label = button.querySelector('[data-fullscreen-label]');
            if (label) label.textContent = active ? 'Keluar Layar Penuh' : 'Layar Penuh';
            const icon = button.querySelector('[data-fullscreen-icon]');
            if (icon) {
                icon.innerHTML = active
                    ? '<path d="M8 3v3a2 2 0 0 1-2 2H3"/><path d="M21 8h-3a2 2 0 0 1-2-2V3"/><path d="M3 16h3a2 2 0 0 1 2 2v3"/><path d="M16 21v-3a2 2 0 0 1 2-2h3"/>'
                    : '<path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M16 3h3a2 2 0 0 1 2 2v3"/><path d="M8 21H5a2 2 0 0 1-2-2v-3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/>';
            }
        }
    };

    document.addEventListener('click', async (event) => {
        const fullscreenButton = event.target.closest('[data-student-preview-fullscreen]');
        if (!fullscreenButton) return;
        try {
            if (!document.fullscreenElement) {
                await document.documentElement.requestFullscreen();
            } else {
                await document.exitFullscreen();
            }
        } catch (_) {
            // Fullscreen can be denied by browser policy; leave the preview unchanged.
        }
    });

    const exitStudentPreviewFullscreen = () => {
        if (!document.fullscreenElement) return;
        try {
            Promise.resolve(document.exitFullscreen()).catch(() => {
                // The browser may reject fullscreen exit; closing the preview must still proceed.
            });
        } catch (_) {
            // Ignore synchronous browser errors so Livewire can still close the preview.
        }
    };

    // Capture before Livewire's wire:click handler so fullscreen exit starts first.
    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-student-preview-close]')) {
            exitStudentPreviewFullscreen();
        }
    }, true);

    // The Escape shortcut closes the same modal and must leave fullscreen as well.
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && document.querySelector('[data-student-preview-shell]')) {
            exitStudentPreviewFullscreen();
        }
    }, true);

    document.addEventListener('fullscreenchange', syncStudentPreviewFullscreen);

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-docx-review-next]');
        if (!trigger || trigger.disabled) return;

        const cards = Array.from(document.querySelectorAll('[data-review-status="needs_review"]'));
        if (cards.length === 0) return;
        const target = cards[nextReviewIndex % cards.length];
        nextReviewIndex = (nextReviewIndex + 1) % cards.length;
        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
        target.setAttribute('tabindex', '-1');
        target.focus({ preventScroll: true });
    });

    const refreshCsrf = async () => {
        const root = document.querySelector('[data-docx-import-root][wire\\:id]');
        const componentId = root?.getAttribute('wire:id');
        if (!componentId || !window.Livewire || refreshing) return;

        refreshing = true;
        try {
            const token = await window.Livewire.find(componentId).call('refreshCsrfToken');
            if (typeof token === 'string' && token !== '') {
                document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
            }
        } catch (_) {
            // A transient keep-alive failure must never interrupt the DOCX review.
        } finally {
            refreshing = false;
        }
    };

    window.setInterval(refreshCsrf, 4 * 60 * 1000);
})();
</script>
