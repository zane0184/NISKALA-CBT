<div class="space-y-6">
    <div class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
            <div>
                <h1 class="text-xl font-bold text-navy-900">Antrean Perbaikan Import DOCX</h1>
                <p class="mt-1 text-sm text-textSecondary">Perbaiki satu soal tanpa mengimpor ulang seluruh dokumen. Sumber asli tetap disimpan sebagai bukti.</p>
            </div>
            <a href="{{ route('teacher.questions.index') }}" class="rounded-xl border border-cardBorder px-4 py-2 text-sm font-semibold">Kembali ke Bank Soal</a>
        </div>
    </div>

    @if (session()->has('message'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('message') }}</div>
    @endif

    @if (!$editingItemId)
        <div class="space-y-3">
            @forelse($items as $item)
                <article class="rounded-2xl border border-amber-200 bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="space-y-1">
                            <div class="text-xs font-semibold text-amber-800">Soal sumber #{{ $item['number'] ?: $item['sequence'] }} · {{ $item['type'] }}</div>
                            <div class="text-sm font-semibold text-navy-900">{{ \Illuminate\Support\Str::limit($item['stem'] ?: 'Teks soal belum terbaca', 180) }}</div>
                            <div class="text-xs text-textSecondary">Batch {{ $item['batch_id'] }} · Urutan {{ $item['sequence'] }}</div>
                        </div>
                        <button type="button" wire:click="editItem('{{ $item['id'] }}')" class="rounded-xl bg-indigo-700 px-4 py-2 text-sm font-bold text-white hover:bg-indigo-800">Perbaiki soal ini</button>
                    </div>
                    @if($item['reasons'] !== [])
                        <ul class="mt-3 list-disc space-y-1 pl-5 text-xs text-amber-900">
                            @foreach($item['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach
                        </ul>
                    @endif
                </article>
            @empty
                <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-8 text-center">
                    <p class="font-bold text-emerald-900">Tidak ada soal yang menunggu perbaikan.</p>
                    <p class="mt-1 text-sm text-emerald-800">Semua item DOCX yang tercatat sudah diproses atau tidak memerlukan perbaikan.</p>
                </div>
            @endforelse
        </div>
    @else
        <form wire:submit="saveRepair" class="space-y-5 rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
            <div>
                <h2 class="text-lg font-bold text-navy-900">Perbaiki butir soal</h2>
                <p class="mt-1 text-xs text-textSecondary">Setelah disimpan, soal dibuat sebagai DRAFT. Guru tetap memeriksa dan menerbitkannya melalui Bank Soal.</p>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <label class="block space-y-1 text-sm">
                    <span class="font-semibold">Jenis soal</span>
                    <select wire:model="form.question_type" class="w-full rounded-xl border border-cardBorder p-3">
                        <option value="MULTIPLE_CHOICE">Pilihan Ganda</option>
                        <option value="MULTIPLE_RESPONSE">Pilihan Ganda Kompleks</option>
                        <option value="TRUE_FALSE">Benar / Salah</option>
                        <option value="TRUE_FALSE_GROUP">Benar / Salah Kelompok</option>
                        <option value="MATCHING">Menjodohkan</option>
                        <option value="SHORT_ANSWER">Jawaban Singkat</option>
                        <option value="ESSAY">Uraian / Esai</option>
                    </select>
                    @error('form.question_type')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </label>
                <label class="block space-y-1 text-sm">
                    <span class="font-semibold">Tingkat kesulitan</span>
                    <select wire:model="form.difficulty" class="w-full rounded-xl border border-cardBorder p-3">
                        <option value="EASY">Mudah</option><option value="MEDIUM">Sedang</option><option value="HARD">Sulit</option>
                    </select>
                </label>
            </div>

            <label class="block space-y-1 text-sm">
                <span class="font-semibold">Teks soal</span>
                <textarea wire:model="form.stem" rows="5" class="w-full rounded-xl border border-cardBorder p-3"></textarea>
                @error('form.stem')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
            </label>

            @if(in_array($form['question_type'] ?? '', ['MULTIPLE_CHOICE','MULTIPLE_RESPONSE','TRUE_FALSE'], true))
                <div class="space-y-3">
                    <h3 class="font-bold text-sm">Opsi jawaban</h3>
                    @foreach(($form['options'] ?? []) as $index => $option)
                        <div class="grid gap-2 rounded-xl border border-cardBorder p-3 md:grid-cols-[70px_1fr_auto] md:items-center">
                            <select wire:model="form.options.{{ $index }}.option_key" class="rounded-lg border border-cardBorder p-2 text-sm">
                                <option value="A">A</option><option value="B">B</option><option value="C">C</option><option value="D">D</option>
                            </select>
                            <input wire:model="form.options.{{ $index }}.content" type="text" class="w-full rounded-lg border border-cardBorder p-2 text-sm" placeholder="Isi opsi">
                            <div class="flex items-center gap-3">
                                <label class="flex items-center gap-2 text-xs font-semibold">
                                    <input wire:model="form.options.{{ $index }}.is_correct" type="checkbox"> Kunci benar
                                </label>
                                <button type="button" wire:click="removeOption({{ $index }})" class="text-xs font-semibold text-red-700">Hapus</button>
                            </div>
                        </div>
                    @endforeach
                    <button type="button" wire:click="addOption" class="rounded-lg border border-indigo-200 px-3 py-2 text-xs font-semibold text-indigo-800">Tambah opsi</button>
                    @error('form.options')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    <label class="flex items-center gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-950">
                        <input wire:model="form.answer_key_confirmed" type="checkbox">
                        Saya sudah memastikan kunci jawaban di atas benar dan eksplisit.
                    </label>
                    @error('form.answer_key_confirmed')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </div>
            @endif

            @if(($form['question_type'] ?? '') === 'TRUE_FALSE_GROUP')
                <div class="space-y-3">
                    <h3 class="font-bold text-sm">Pernyataan Benar / Salah</h3>
                    @foreach(($form['statements'] ?? []) as $index => $statement)
                        <div class="grid gap-2 rounded-xl border border-cardBorder p-3 md:grid-cols-[1fr_160px]">
                            <textarea wire:model="form.statements.{{ $index }}.text" rows="2" class="rounded-lg border border-cardBorder p-2 text-sm"></textarea>
                            <div class="flex items-center gap-2">
                                <select wire:model="form.statements.{{ $index }}.is_true" class="min-w-0 flex-1 rounded-lg border border-cardBorder p-2 text-sm">
                                    <option value="">Pilih jawaban</option><option value="1">Benar</option><option value="0">Salah</option>
                                </select>
                                <button type="button" wire:click="removeStatement({{ $index }})" class="text-xs font-semibold text-red-700">Hapus</button>
                            </div>
                        </div>
                    @endforeach
                    <button type="button" wire:click="addStatement" class="rounded-lg border border-indigo-200 px-3 py-2 text-xs font-semibold text-indigo-800">Tambah pernyataan</button>
                    <label class="flex items-center gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-950">
                        <input wire:model="form.answer_key_confirmed" type="checkbox"> Saya sudah memastikan seluruh kunci pernyataan.
                    </label>
                </div>
            @endif

            @if(($form['question_type'] ?? '') === 'MATCHING')
                <div class="space-y-3">
                    <div>
                        <h3 class="font-bold text-sm">Pasangan menjodohkan</h3>
                        <p class="text-xs text-textSecondary">Isi pernyataan di kolom kiri dan pasangan jawaban yang benar di kolom kanan.</p>
                    </div>
                    @foreach(($form['matching_pairs'] ?? []) as $index => $pair)
                        <div class="grid gap-2 rounded-xl border border-cardBorder p-3 md:grid-cols-[90px_1fr_1fr_auto] md:items-start">
                            <label class="space-y-1 text-xs font-semibold">Kode
                                <input wire:model="form.matching_pairs.{{ $index }}.key" type="text" class="w-full rounded-lg border border-cardBorder p-2" maxlength="40">
                            </label>
                            <label class="space-y-1 text-xs font-semibold">Pernyataan
                                <textarea wire:model="form.matching_pairs.{{ $index }}.left" rows="2" class="w-full rounded-lg border border-cardBorder p-2 text-sm"></textarea>
                            </label>
                            <label class="space-y-1 text-xs font-semibold">Pasangan jawaban
                                <textarea wire:model="form.matching_pairs.{{ $index }}.right" rows="2" class="w-full rounded-lg border border-cardBorder p-2 text-sm"></textarea>
                            </label>
                            <button type="button" wire:click="removeMatchingPair({{ $index }})" class="text-xs font-semibold text-red-700">Hapus</button>
                        </div>
                    @endforeach
                    <button type="button" wire:click="addMatchingPair" class="rounded-lg border border-indigo-200 px-3 py-2 text-xs font-semibold text-indigo-800">Tambah pasangan</button>
                    @error('form.matching_pairs')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    @error('form.matching_pairs.*.left')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    @error('form.matching_pairs.*.right')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </div>
            @endif

            @if(($form['question_type'] ?? '') === 'SHORT_ANSWER')
                <div class="space-y-3">
                    <div>
                        <h3 class="font-bold text-sm">Variasi jawaban yang diterima</h3>
                        <p class="text-xs text-textSecondary">Masukkan setiap variasi sebagai satu jawaban. Periksa ejaan dan makna sebelum menyimpan.</p>
                    </div>
                    @foreach(($form['accepted_answers'] ?? []) as $index => $answer)
                        <div class="flex items-center gap-2">
                            <input wire:model="form.accepted_answers.{{ $index }}" type="text" class="w-full rounded-lg border border-cardBorder p-2 text-sm" placeholder="Variasi jawaban {{ $index + 1 }}">
                            <button type="button" wire:click="removeAcceptedAnswer({{ $index }})" class="shrink-0 text-xs font-semibold text-red-700">Hapus</button>
                        </div>
                    @endforeach
                    <button type="button" wire:click="addAcceptedAnswer" class="rounded-lg border border-indigo-200 px-3 py-2 text-xs font-semibold text-indigo-800">Tambah variasi jawaban</button>
                    @error('form.accepted_answers')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    @error('form.accepted_answers.*')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </div>
            @endif

            @if(($form['question_type'] ?? '') === 'ESSAY')
                <label class="block space-y-1 text-sm">
                    <span class="font-semibold">Pedoman penskoran / rubrik</span>
                    <textarea wire:model="form.explanation" rows="4" class="w-full rounded-xl border border-cardBorder p-3"></textarea>
                </label>
            @endif

            <div class="grid gap-4 md:grid-cols-2">
                <label class="block space-y-1 text-sm">
                    <span class="font-semibold">Poin dasar</span>
                    <input wire:model="form.default_points" type="number" min="0" max="1000" step="0.01" class="w-full rounded-xl border border-cardBorder p-3">
                </label>
                <div class="rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs text-blue-900">
                    Soal hasil perbaikan selalu disimpan sebagai DRAFT. Sistem tidak menerbitkan soal secara otomatis dari halaman perbaikan.
                </div>
            </div>

            @error('form')<div class="text-sm text-red-600">{{ $message }}</div>@enderror
            <div class="flex flex-wrap justify-end gap-2">
                <button type="button" wire:click="cancelEdit" class="rounded-xl border border-cardBorder px-4 py-2 text-sm font-semibold">Batal</button>
                <button type="submit" wire:loading.attr="disabled" class="rounded-xl bg-emerald-700 px-5 py-2 text-sm font-bold text-white disabled:opacity-50">Simpan sebagai DRAFT</button>
            </div>
        </form>
    @endif
</div>
