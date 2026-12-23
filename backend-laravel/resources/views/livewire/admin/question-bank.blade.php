<div class="space-y-6">
    <style>
        .question-bank-stem-content {
            display: flex !important;
            flex-direction: column !important;
            align-items: flex-start !important;
            gap: .375rem !important;
            min-height: 0 !important;
            width: 100% !important;
        }
        .question-bank-stem-content,
        .question-bank-stem-content > * {
            direction: ltr !important;
            text-align: left !important;
            align-self: stretch !important;
            justify-content: flex-start !important;
            width: 100% !important;
        }
        .question-bank-stem-content p,
        .question-bank-stem-content div,
        .question-bank-stem-content span {
            direction: ltr !important;
            unicode-bidi: plaintext !important;
            float: none !important;
            text-align: left !important;
            align-self: stretch !important;
            justify-content: flex-start !important;
            width: 100% !important;
            max-width: 100% !important;
            margin: 0 !important;
            line-height: 1.45 !important;
            min-height: 0 !important;
        }
        .question-bank-stem-content table,
        .question-bank-stem-content tr,
        .question-bank-stem-content td,
        .question-bank-stem-content p,
        .question-bank-stem-content div,
        .question-bank-stem-content span,
        .question-bank-source-preview table,
        .question-bank-source-preview tr,
        .question-bank-source-preview td,
        .question-bank-source-preview p,
        .question-bank-source-preview div,
        .question-bank-source-preview span {
            display: block !important;
            width: 100% !important;
            float: none !important;
            text-align: left !important;
        }
        .question-bank-stem-content img {
            display: block !important;
            float: none !important;
            max-width: 100% !important;
            max-height: 200px !important;
            min-height: 0 !important;
            width: auto !important;
            height: auto !important;
            object-fit: contain !important;
            margin: .25rem 0 !important;
            border-radius: .5rem !important;
        }
        .question-bank-option-content img {
            display: block; max-width: 100%; max-height: 150px; width: auto; height: auto;
            object-fit: contain; margin: .5rem 0; border-radius: .5rem;
        }
    </style>
    <!-- Header Card -->
    <div class="bg-white border border-cardBorder rounded-2xl p-6 shadow-sm flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
        <div>
            <h1 class="text-2xl font-bold text-navy-900">Bank Soal & Modul Asesmen</h1>
            <p class="text-xs text-textSecondary mt-1">Kelola butir soal pilihan ganda, pilihan ganda kompleks, benar/salah, menjodohkan, dan uraian/esai</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" wire:click="openBulkCopyModal" class="inline-flex items-center gap-2 rounded-xl border border-violet-200 bg-violet-50 px-4 py-2.5 text-xs font-bold text-violet-800 transition hover:bg-violet-100">
                <span aria-hidden="true">⧉</span> Salin Mapel Soal
            </button>
            <a href="/guru/bank-soal/import-docx" class="inline-flex items-center gap-2 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-2.5 text-xs font-bold text-indigo-800 transition hover:bg-indigo-100">
                <span aria-hidden="true">⇧</span> Import Soal Word (.docx)
            </a>
            <a href="{{ route('teacher.questions.import-docx.repair') }}" class="inline-flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs font-bold text-amber-900 transition hover:bg-amber-100">
                Antrean Perbaikan DOCX
            </a>
            @can('create', \App\Models\Question::class)
                <button wire:click="openCreateModal" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2.5 rounded-xl transition text-xs flex items-center gap-2 shadow-sm">
                    <span>+</span> Buat Soal Baru
                </button>
            @endcan
        </div>
    </div>

    @if (session()->has('message'))
        <div class="bg-emerald-50 border-l-4 border-emerald-600 text-emerald-800 p-4 rounded-xl shadow-sm text-sm">
            {{ session('message') }}
        </div>
    @endif

    @if (session()->has('warning'))
        <div role="alert" class="bg-amber-50 border-l-4 border-amber-500 text-amber-900 p-4 rounded-xl shadow-sm text-sm">
            {{ session('warning') }}
        </div>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-3"><p class="text-[11px] text-indigo-800">Total soal DOCX</p><p class="text-xl font-extrabold text-indigo-950">{{ $docxImportCounts['total'] }}</p></div>
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-3"><p class="text-[11px] text-emerald-800">Siap / sudah terbit</p><p class="text-xl font-extrabold text-emerald-950">{{ $docxImportCounts['ready'] }}</p></div>
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3"><p class="text-[11px] text-amber-800">Perlu diperbaiki</p><p class="text-xl font-extrabold text-amber-950">{{ $docxImportCounts['repair'] }}</p></div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3"><p class="text-[11px] text-slate-600">Masih DRAFT</p><p class="text-xl font-extrabold text-slate-900">{{ $docxImportCounts['draft'] }}</p></div>
    </div>

    <!-- Filter Header -->
    <div class="bg-white border border-cardBorder rounded-2xl p-4 shadow-sm flex flex-col md:flex-row gap-3">
        <input wire:model.live="search" type="text" placeholder="Cari kode atau isi soal..." class="border border-cardBorder rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none flex-1">
        <select wire:model.live="assignmentFilter" aria-label="Filter penugasan mata pelajaran, kelas, dan rombel" class="border border-cardBorder rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none md:w-80">
            <option value="">Semua Penugasan</option>
            @foreach($assignmentRows as $row)
                @php
                    $assignment = $row['assignment'];
                @endphp
                <option value="{{ $assignment->id }}">
                    {{ $assignment->subject?->name ?? 'Mapel' }} · {{ $assignment->rombel?->gradeLevel?->name ?? 'Kelas -' }} · {{ $assignment->rombel?->name ?? 'Rombel -' }}
                </option>
            @endforeach
        </select>
        <select wire:model.live="statusFilter" class="border border-cardBorder rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none md:w-44">
            <option value="">Semua Status</option>
            <option value="DRAFT">Draf</option>
            <option value="PUBLISHED">Publikasi</option>
            <option value="NEEDS_REPAIR">Perlu diperbaiki</option>
        </select>
    </div>

    <!-- Question Cards List -->
    <div class="space-y-4">
        @forelse($questions as $questionIndex => $q)
            <div wire:key="question-card-{{ $q->id }}-{{ $q->updated_at?->timestamp ?? 0 }}" class="bg-white border border-cardBorder rounded-2xl shadow-sm p-6 space-y-4">
                <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-2 border-b border-cardBorder pb-3">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="bg-indigo-700 text-white font-mono font-bold text-xs px-3 py-1 rounded-lg">Soal {{ (($q->currentVersion?->metadata['import_source'] ?? null) === 'DOCX' && (int) ($q->currentVersion?->metadata['source_question_number'] ?? 0) > 0) ? (int) $q->currentVersion->metadata['source_question_number'] : ((int) $questions->firstItem() + $questionIndex) }}</span>
                        <span class="bg-navy-900 text-white font-mono font-bold text-xs px-3 py-1 rounded-lg">{{ $q->question_code }}</span>
                        <span class="text-xs font-bold text-textSecondary uppercase bg-gray-100 px-2.5 py-1 rounded-md border border-cardBorder">
                            {{ $q->currentVersion->question_type ?? 'MC' }}
                        </span>
                        <span class="text-xs font-bold text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded-md border border-emerald-200">
                            {{ $q->subject->name ?? '-' }}
                        </span>
                        @if($q->currentVersion)
                            @foreach($q->currentVersion->curriculumMappings->unique('multi_learning_outcome_id') as $mapping)
                                <span class="text-xs font-bold text-indigo-700 bg-indigo-50 px-2 py-0.5 rounded-md border border-indigo-200" title="CP resmi">
                                    CP: {{ $mapping->learningOutcome?->code ?? 'CP' }}
                                </span>
                            @endforeach
                            @foreach($q->currentVersion->tenantOutcomeMappings->unique('tenant_learning_outcome_id') as $mapping)
                                <span class="text-xs font-bold text-amber-700 bg-amber-50 px-2 py-0.5 rounded-md border border-amber-200" title="Tujuan Pembelajaran">
                                    {{ $mapping->mapping_role }}: {{ $mapping->learningOutcome?->code ?? '-' }}
                                </span>
                            @endforeach
                            @foreach($q->currentVersion->structureMappings->unique('multi_curriculum_structure_id') as $mapping)
                                <span class="text-xs font-bold text-rose-700 bg-rose-50 px-2 py-0.5 rounded-md border border-rose-200" title="Integrasi KBC/PM/Profil Lulusan">
                                    {{ $mapping->mapping_role }}
                                </span>
                            @endforeach
                        @endif
                    </div>

                    <div class="flex items-center gap-2">
                        <span class="px-2.5 py-1 text-xs font-bold rounded-full
                            {{ $q->status === 'PUBLISHED' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-amber-50 text-amber-700 border border-amber-200' }}">
                            {{ $q->status }}
                        </span>
                        @can('update', $q)
                            @if($q->status === 'DRAFT')
                                @can('publish', $q)
                                    <button type="button" wire:click="publishQuestion('{{ $q->id }}')" class="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold py-1 px-2.5 rounded-lg shadow-sm">
                                        Publikasikan
                                    </button>
                                @endcan
                            @endif
                            <button type="button" wire:click="openEditModal('{{ $q->id }}')" class="bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold py-1 px-2.5 rounded-lg shadow-sm flex items-center gap-1">
                                ✎ Edit
                            </button>
                            <button type="button" wire:click="confirmDeleteQuestion('{{ $q->id }}')" class="bg-red-600 hover:bg-red-700 text-white text-xs font-bold py-1 px-2.5 rounded-lg shadow-sm flex items-center gap-1">
                                ✕ Arsipkan
                            </button>
                        @endcan
                    </div>
                </div>

                @if($q->currentVersion)
                    @if(data_get($q->currentVersion->metadata, 'docx_import.state') === 'NEEDS_REPAIR')
                        <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900">
                            <strong>Perlu diperbaiki sebelum diterbitkan</strong>
                            @if(data_get($q->currentVersion->metadata, 'docx_import.repair_reasons', []))
                                <ul class="mt-1 list-disc pl-5">@foreach(data_get($q->currentVersion->metadata, 'docx_import.repair_reasons', []) as $reason)<li>{{ $reason }}</li>@endforeach</ul>
                            @endif
                            <p class="mt-1">Edit soal ini untuk memperbaiki record yang sama; jangan impor ulang dokumen.</p>
                        </div>
                    @endif
                    @if(($q->currentVersion->metadata['import_source'] ?? null) === 'DOCX' && !empty($q->currentVersion->metadata['source_section']))
                        <p class="text-[11px] text-textSecondary">Bagian sumber: {{ $q->currentVersion->metadata['source_section'] }}</p>
                    @endif
                    @php
                        $stemInlineBlocks = app(\App\Services\Questions\DocxInlineContentRenderer::class)->render(
                            (array) data_get($q->currentVersion->metadata, 'rich_content.inline_content_blocks', [])
                        );
                        $optionTextsForStem = $q->currentVersion->options->pluck('content')->all();
                        $normalizedOptionTextsForStem = collect($optionTextsForStem)->map(function ($optionText) {
                            $optionText = html_entity_decode(strip_tags((string) $optionText), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            $optionText = preg_replace('/^\\s*[A-E]\\s*[.)=:]\\s*/iu', '', $optionText) ?? $optionText;
                            $optionText = preg_replace('/[\\s\\p{Z}]+/u', ' ', trim($optionText)) ?? trim($optionText);
                            return trim(mb_strtolower($optionText), " \\t\\n\\r\\0\\x0B.,;:");
                        })->filter()->values()->all();
                        $stemTextParts = collect($stemInlineBlocks)
                            ->map(fn ($block) => collect($block['runs'] ?? [])
                                ->where('type', 'text')
                                ->pluck('text')
                                ->implode(''))
                            ->map(fn ($text) => trim((string) $text))
                            ->filter();
                        $stemTextParts = $stemTextParts->reject(function ($text) use ($normalizedOptionTextsForStem) {
                            $normalizedText = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            $normalizedText = preg_replace('/^\\s*[A-E]\\s*[.)=:]\\s*/iu', '', $normalizedText) ?? $normalizedText;
                            $normalizedText = preg_replace('/[\\s\\p{Z}]+/u', ' ', trim($normalizedText)) ?? trim($normalizedText);
                            return in_array(trim(mb_strtolower($normalizedText), " \\t\\n\\r\\0\\x0B.,;:"), $normalizedOptionTextsForStem, true);
                        });
                        $displayStemText = $stemTextParts->implode("\n");
                        if (trim($displayStemText) === '') {
                            $plainStemMarkup = preg_replace('/<[^>]+>/u', ' ', (string) $q->currentVersion->stem) ?? (string) $q->currentVersion->stem;
                            $displayStemText = html_entity_decode(strip_tags($plainStemMarkup), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        }
                        $displayStemText = preg_replace('/^\\s*SOAL\\s+\\d+\\.?\\s*(?:\\[[^\\]]+\\]|\\([^)]*\\))?\\s*/iu', '', $displayStemText) ?? $displayStemText;
                        $displayStemText = preg_replace('/\\s*KUNCI\\s*:\\s*.*$/iu', '', $displayStemText) ?? $displayStemText;
                        $displayStemText = preg_replace('/[ \\t\\p{Z}]+/u', ' ', trim($displayStemText)) ?? trim($displayStemText);

                        $stemImageIds = collect($stemInlineBlocks)
                            ->flatMap(fn ($block) => collect($block['runs'] ?? [])->where('type', 'image')->pluck('media_id'));
                        if (preg_match_all('/data-media-id\\s*=\\s*"[0-9a-f-]{36}"/iu', (string) $q->currentVersion->stem, $stemImageMatches)) {
                            $stemImageIds = $stemImageIds->merge(array_map(fn ($match) => trim(substr($match, strpos($match, '"') + 1), '"'), $stemImageMatches[0]));
                        }
                        $stemImageIds = $stemImageIds->filter()->map(fn ($id) => (string) $id)->unique()->values();

                        $optionMediaIds = collect();
                        foreach ($q->currentVersion->options as $questionOption) {
                            $optionMediaIds = $optionMediaIds->merge(
                                collect(data_get($questionOption->metadata, 'media_asset_ids', []))
                                    ->filter()->map(fn ($id) => (string) $id)
                            );
                            $optionMediaIds = $optionMediaIds->merge(
                                collect(data_get($questionOption->metadata, 'inline_content_blocks', []))
                                    ->flatMap(fn ($block) => collect($block['inline_media'] ?? [])->pluck('media_asset_id'))
                                    ->filter()->map(fn ($id) => (string) $id)
                            );
                        }
                        $optionMediaIds = $optionMediaIds->unique()->values();
                        $collectQuestionMediaIds = function ($value) use (&$collectQuestionMediaIds): array {
                            if (is_string($value)) {
                                return [$value];
                            }
                            if (!is_array($value)) {
                                return [];
                            }
                            $ids = [];
                            foreach ($value as $key => $item) {
                                if (in_array((string) $key, ['media_asset_id', 'media_id', 'id'], true) && is_string($item)) {
                                    $ids[] = $item;
                                } elseif (is_array($item)) {
                                    $ids = array_merge($ids, $collectQuestionMediaIds($item));
                                } elseif (is_string($item) && is_numeric($key)) {
                                    $ids[] = $item;
                                }
                            }
                            return $ids;
                        };
                        $questionMediaIds = collect([
                            data_get($q->currentVersion->metadata, 'media_asset_ids', []),
                            data_get($q->currentVersion->metadata, 'media_assets', []),
                            data_get($q->currentVersion->metadata, 'stimulus_media', []),
                            data_get($q->currentVersion->metadata, 'docx_blocks', []),
                            data_get($q->currentVersion->metadata, 'rich_content.media_assets', []),
                            data_get($q->currentVersion->metadata, 'rich_content.stimulus_media', []),
                            data_get($q->currentVersion->metadata, 'rich_content.docx_blocks', []),
                            data_get($q->currentVersion->metadata, 'rich_content.inline_content_blocks', []),
                        ])->flatMap(fn ($value) => $collectQuestionMediaIds($value))
                            ->filter(fn ($id) => is_string($id) && $id !== '')
                            ->unique()
                            ->values();
                        $standaloneQuestionMedia = $q->currentVersion->media->filter(
                            fn ($media) => in_array($media->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true)
                                && !$optionMediaIds->contains((string) $media->id)
                                && !$stemImageIds->contains((string) $media->id)
                                && !str_contains((string) $q->currentVersion->stem, (string) $media->id)
                                && ($questionMediaIds->isEmpty() || $questionMediaIds->contains((string) $media->id))
                        );
                    @endphp
                    <div dir="ltr" class="question-bank-stem-content prose prose-sm max-w-none text-navy-900 rounded-xl border border-slate-200 bg-slate-50/70 p-4 flex flex-col items-start text-left gap-2" style="display: flex !important; flex-direction: column !important; align-items: flex-start !important; text-align: left !important; gap: .5rem !important; width: 100% !important;">
                        @if($stemInlineBlocks !== [])
                            @foreach($stemInlineBlocks as $stemBlock)
                                @php
                                    $stemBlockRuns = array_values($stemBlock['runs'] ?? []);
                                    $stemBlockText = collect($stemBlockRuns)
                                        ->where('type', 'text')
                                        ->pluck('text')
                                        ->implode('');
                                    $normalizedBlockText = html_entity_decode(strip_tags($stemBlockText), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                                    $normalizedBlockText = preg_replace('/^\\s*[A-E]\\s*[.)=:]\\s*/iu', '', $normalizedBlockText) ?? $normalizedBlockText;
                                    $normalizedBlockText = preg_replace('/[\\s\\p{Z}]+/u', ' ', trim($normalizedBlockText)) ?? trim($normalizedBlockText);
                                    $skipStemBlock = in_array(trim(mb_strtolower($normalizedBlockText), " \\t\\n\\r\\0\\x0B.,;:"), $normalizedOptionTextsForStem, true);
                                    $hasStemBlockContent = collect($stemBlockRuns)->contains(fn ($run) => ($run['type'] ?? null) === 'image'
                                        || (($run['type'] ?? null) === 'text' && trim((string) ($run['text'] ?? '')) !== '')
                                        || ($run['type'] ?? null) === 'break');
                                    $hasSeenStemText = false;
                                    foreach ($stemBlockRuns as &$stemRun) {
                                        if (($stemRun['type'] ?? null) !== 'text') {
                                            continue;
                                        }
                                        $runText = (string) ($stemRun['text'] ?? '');
                                        if (!$hasSeenStemText) {
                                            $runText = preg_replace('/^\\s*SOAL\\s+\\d+\\.?\\s*(?:\\[[^\\]]+\\]|\\([^)]*\\))?\\s*/iu', '', $runText) ?? $runText;
                                            $hasSeenStemText = true;
                                        }
                                        $runText = preg_replace('/\\s*KUNCI\\s*:\\s*.*$/iu', '', $runText) ?? $runText;
                                        $stemRun['text'] = $runText;
                                    }
                                    unset($stemRun);
                                @endphp
                                @if(!$skipStemBlock && $hasStemBlockContent)
                                    <div class="w-full flex flex-col items-start text-left gap-1">
                                        @foreach($stemBlockRuns as $stemRun)
                                            @if(($stemRun['type'] ?? null) === 'image')
                                                <img src="{{ route('teacher.questions.media.show', ['media' => $stemRun['media_id']]) }}" alt="Gambar soal" loading="lazy" style="display: block; max-width: 100%; max-height: 220px; width: auto; height: auto; object-fit: contain; border-radius: .5rem; margin: .25rem 0;">
                                            @elseif(($stemRun['type'] ?? null) === 'text' && trim((string) ($stemRun['text'] ?? '')) !== '')
                                                <span class="question-bank-stem-text w-full" style="text-align: left !important;">{{ $stemRun['text'] }}</span>
                                            @elseif(($stemRun['type'] ?? null) === 'break')
                                                <br>
                                            @endif
                                        @endforeach
                                    </div>
                                @endif
                            @endforeach
                        @else
                            @if($displayStemText !== '')
                                <p class="question-bank-stem-text whitespace-pre-wrap" style="white-space: pre-wrap; text-align: left !important; width: 100% !important; margin: 0 !important;">{{ $displayStemText }}</p>
                            @endif
                            @foreach($stemImageIds as $mediaId)
                                <img src="{{ route('teacher.questions.media.show', ['media' => $mediaId]) }}" alt="Gambar soal" loading="lazy" style="display: block; max-width: 100%; max-height: 220px; width: auto; height: auto; object-fit: contain; border-radius: .5rem; margin: .25rem 0;">
                            @endforeach
                        @endif
                        @foreach($standaloneQuestionMedia as $media)
                            <img src="{{ route('teacher.questions.media.show', ['media' => $media->id]) }}" alt="Gambar soal" loading="lazy" style="display: block; max-width: 100%; max-height: 220px; width: auto; height: auto; object-fit: contain; border-radius: .5rem; margin: .25rem 0;">
                        @endforeach
                    </div>
                    @if(!empty($q->currentVersion->metadata['rich_content']['blocked_features']))
                        <div class="space-y-2 rounded-xl border border-rose-300 bg-rose-50 p-3">
                            <p class="text-xs leading-5 text-rose-900">Media atau fitur DOCX berikut belum berhasil dipulihkan secara aman. Soal tetap DRAFT dan tidak dapat diterbitkan maupun dibuka blokirnya hanya dengan pengakuan peninjauan.</p>
                            <p class="text-xs font-semibold text-rose-900">{{ implode(', ', $q->currentVersion->metadata['rich_content']['blocked_features']) }}</p>
                        </div>
                    @elseif(($q->currentVersion->metadata['rich_content']['requires_manual_review'] ?? false) === true)
                        <div class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-3">
                            <p class="text-xs leading-5 text-amber-900">Konten DOCX memuat rumus atau tabel kompleks. Periksa pratinjau sumber dan tampilan soal. Penerbitan dikunci sampai Guru mencatat peninjauan.</p>
                            <button type="button" wire:click="acknowledgeImportedRichContentReview('{{ $q->id }}')" wire:loading.attr="disabled" class="rounded-lg bg-amber-700 px-3 py-2 text-xs font-bold text-white hover:bg-amber-800 disabled:opacity-50">Saya sudah memeriksa konten DOCX</button>
                        </div>
                    @elseif(!empty($q->currentVersion->metadata['rich_content']['reviewed_at']))
                        <p class="rounded-lg border border-emerald-200 bg-emerald-50 p-2 text-xs text-emerald-800">Konten DOCX kompleks telah ditinjau Guru pada {{ $q->currentVersion->metadata['rich_content']['reviewed_at'] }}.</p>
                    @endif

                    @if(!empty($q->currentVersion->metadata['rich_content']['preview_runs']))
                        <details class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <summary class="cursor-pointer text-xs font-bold text-slate-700">Pratinjau format sumber DOCX</summary>
                            <div class="question-bank-source-preview mt-3 space-y-2 rounded-lg bg-white p-3">
                                @foreach($q->currentVersion->metadata['rich_content']['preview_runs'] as $paragraph)
                                    <p dir="{{ in_array($paragraph['direction'] ?? 'auto', ['rtl', 'ltr'], true) ? $paragraph['direction'] : 'auto' }}" class="whitespace-pre-wrap text-sm leading-7 text-slate-800">
                                        @foreach($paragraph['runs'] ?? [] as $run)
                                            <span class="{{ (!empty($run['bold']) ? 'font-bold ' : '') . (!empty($run['italic']) ? 'italic ' : '') . (!empty($run['underline']) ? 'underline' : '') }}">{{ $run['text'] ?? '' }}</span>
                                        @endforeach
                                    </p>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    @if(!empty($q->currentVersion->metadata['rich_content']['table_structure']))
                        <details class="rounded-xl border border-indigo-200 bg-indigo-50/40 p-3">
                            <summary class="cursor-pointer text-xs font-bold text-indigo-800">Struktur tabel Word bersarang</summary>
                            <div class="mt-3 space-y-3 overflow-x-auto rounded-lg bg-white p-3">
                                @foreach(collect($q->currentVersion->metadata['rich_content']['table_structure'])->groupBy('table_index') as $tableIndex => $tableEntries)
                                    <div>
                                        <p class="mb-1 text-[11px] font-bold text-slate-500">Tabel {{ $tableIndex }}</p>
                                        @include('components.question-table-structure', ['rows' => $tableEntries->sortBy('row_index')->pluck('row')->all()])
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    @if($q->currentVersion->explanation)
                        <div class="text-xs bg-amber-50/80 border border-amber-200 p-3 rounded-xl text-amber-900">
                            <span class="font-bold block mb-0.5">Pedoman Penskoran / Rubrik:</span>
                            {!! nl2br(e($q->currentVersion->explanation)) !!}
                        </div>
                    @endif

                    @if(!empty($q->currentVersion->metadata['shared_stimulus']['content']))
                        <div class="rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs text-slate-700">
                            <span class="mb-1 block font-bold text-blue-800">Stimulus bersama · {{ $q->currentVersion->metadata['shared_stimulus']['source_group_key'] ?? 'Kelompok' }}</span>
                            {!! nl2br(e($q->currentVersion->metadata['shared_stimulus']['content'])) !!}
                        </div>
                    @endif

                    @if(($q->currentVersion->question_type ?? '') === 'TRUE_FALSE_GROUP')
                        <div class="space-y-2 rounded-xl border border-indigo-200 bg-indigo-50/50 p-3">
                            <span class="block text-xs font-bold text-indigo-900">Benar / Salah · 3 Pernyataan</span>
                            @foreach(($q->currentVersion->metadata['statement_items'] ?? []) as $statement)
                                <div class="flex items-start justify-between gap-3 text-xs">
                                    <span class="text-slate-700">{{ $statement['text'] ?? '' }}</span>
                                    <strong class="shrink-0 text-indigo-800">{{ is_bool($statement['is_true'] ?? null) ? ($statement['is_true'] ? 'BENAR' : 'SALAH') : 'BELUM DIISI' }}</strong>
                                </div>
                            @endforeach
                            <p class="text-[10px] text-indigo-700">Skor proporsional: sepertiga poin untuk setiap pernyataan benar.</p>
                        </div>
                    @endif

                    @if($q->currentVersion->options && $q->currentVersion->options->count() > 0)
                        @if(($q->currentVersion->question_type ?? '') === 'MATCHING')
                            <div class="space-y-1.5 pt-1">
                                <span class="text-xs font-bold text-emerald-900 block">Pasangan Menjodohkan:</span>
                                @php
                                    $leftOpts = $q->currentVersion->options->filter(fn($o) => !empty($o->option_key) && empty($o->matching_key));
                                    $rightOpts = $q->currentVersion->options->filter(fn($o) => !empty($o->matching_key))->keyBy('matching_key');
                                @endphp
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                                    @foreach($leftOpts as $left)
                                        @php $right = $rightOpts->get($left->option_key); @endphp
                                        <div class="p-2.5 rounded-xl border border-emerald-200 bg-emerald-50/50 text-xs flex items-center justify-between gap-2">
                                            <span class="font-bold text-navy-900">{{ $left->content }}</span>
                                            <span class="text-emerald-600 font-bold">↔</span>
                                            <span class="font-bold text-emerald-900 bg-white px-2 py-0.5 rounded border border-emerald-300">{{ $right ? $right->content : '-' }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @else
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-2 pt-1">
                                @foreach($q->currentVersion->options as $opt)
                                    <div class="p-2.5 rounded-xl border text-xs flex items-start gap-2
                                        {{ $opt->is_correct ? 'bg-emerald-50/80 border-emerald-300 font-bold text-emerald-900' : 'bg-gray-50 border-cardBorder text-navy-900' }}">
                                        <span class="w-6 h-6 rounded-lg font-mono font-bold flex items-center justify-center shrink-0 self-start mt-1
                                            {{ $opt->is_correct ? 'bg-emerald-600 text-white' : 'bg-gray-200 text-textSecondary' }}">
                                            {{ $opt->key ?: '-' }}
                                        </span>
                                        <div class="question-bank-option-content min-w-0 flex-1 space-y-2">
                                            @php
                                                $optionInlineBlocks = app(\App\Services\Questions\DocxInlineContentRenderer::class)->render(
                                                    (array) data_get($opt->metadata, 'inline_content_blocks', [])
                                                );
                                            $hasSeenOptionText = false;
                                            foreach ($optionInlineBlocks as &$optionBlock) {
                                                foreach (($optionBlock['runs'] ?? []) as &$optionRun) {
                                                    if (($optionRun['type'] ?? null) !== 'text') {
                                                        continue;
                                                    }
                                                    if (!$hasSeenOptionText && trim((string) ($optionRun['text'] ?? '')) !== '') {
                                                        $optionRun['text'] = preg_replace('/^\\s*[A-Ea-e]\\s*[.)=:]\\s*/u', '', (string) ($optionRun['text'] ?? ''));
                                                        $hasSeenOptionText = true;
                                                    }
                                                }
                                                unset($optionRun);
                                            }
                                            unset($optionBlock);
                                            $cleanOptionText = html_entity_decode(strip_tags((string) ($opt->option_text ?? $opt->content ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                                            $cleanOptionText = preg_replace('/^\\s*[A-Ea-e]\\s*[.)=:]\\s*/u', '', $cleanOptionText) ?? $cleanOptionText;
                                            @endphp
                                            @if($optionInlineBlocks !== [])
                                                <x-questions.docx-render-blocks :blocks="$optionInlineBlocks" media-route="teacher.questions.media.show" :direction="preg_match('/[\x{0590}-\x{08FF}]/u', (string) $opt->option_text) === 1 ? 'rtl' : 'auto'" />
                                            @else
                                                <div dir="{{ preg_match('/[\x{0590}-\x{08FF}]/u', (string) $opt->option_text) === 1 ? 'rtl' : 'auto' }}" class="whitespace-pre-wrap break-words">{{ $cleanOptionText }}</div>
                                                @php
                                                    $optionMediaIds = array_values(array_filter((array) data_get($opt->metadata, 'media_asset_ids', []), fn ($id) => is_string($id) && $id !== ''));
                                                    $optionMedia = $q->currentVersion->media->whereIn('id', $optionMediaIds)->filter(fn ($media) => in_array($media->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true));
                                                @endphp
                                                @foreach($optionMedia as $media)
                                                    <img src="{{ route('teacher.questions.media.show', ['media' => $media->id]) }}" alt="Gambar pilihan {{ $opt->key }}" loading="lazy" class="max-h-40 max-w-full rounded-lg border border-slate-200 bg-white object-contain">
                                                @endforeach
                                            @endif
                                        </div>
                                        @if($opt->is_correct)
                                            <span class="ml-auto text-emerald-600 text-xs font-bold">✓ Kunci</span>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    @endif
                @endif
            </div>
        @empty
            <div class="bg-white border border-cardBorder rounded-2xl p-12 text-center text-textSecondary text-sm shadow-sm">
                Belum ada butir soal di dalam bank soal.
            </div>
        @endforelse
    </div>

    <div class="p-4 bg-white border border-cardBorder rounded-2xl shadow-sm">
        {{ $questions->links() }}
    </div>

    <!-- Create / Edit Question Modal -->
    @if($showModal)
        <div wire:key="question-editor-modal-{{ $editingQuestionId ?: 'new' }}" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/60 p-3 backdrop-blur-sm sm:items-center sm:p-4">
            <div class="my-0 flex max-h-[calc(100vh-1.5rem)] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-cardBorder bg-white shadow-2xl sm:my-4 sm:max-h-[calc(100vh-2rem)]">
                <div class="flex shrink-0 items-center justify-between border-b border-cardBorder bg-white px-5 py-4 sm:px-7">
                    <h3 class="text-lg font-bold text-navy-900">
                        {{ $editingQuestionId ? 'Edit Soal' : 'Buat Soal Baru' }}
                    </h3>
                    <button wire:click="$set('showModal', false)" class="text-gray-400 hover:text-gray-600 font-bold text-lg">✕</button>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 py-5 sm:px-7">
                <form wire:submit.prevent="saveQuestion" class="space-y-4">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Kode Soal</label>
                            <input wire:model="questionCode" type="text" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none" placeholder="Contoh: SOAL-AKD-01">
                            @error('questionCode') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Penugasan Mengajar</label>
                            <select wire:model.live="selectedAssignmentId" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                                <option value="">Pilih penugasan...</option>
                                @foreach($assignmentRows as $row)
                                    <option value="{{ $row['assignment']->id }}">{{ $row['assignment']->subject?->name }} · {{ $row['assignment']->rombel?->name }} · {{ $row['assignment']->semester?->name }}</option>
                                @endforeach
                            </select>
                            @error('selectedAssignmentId') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                            <p class="mt-1 text-[11px] text-textSecondary">Mata pelajaran: {{ $selectedAssignment?->subject?->name ?? 'Pilih penugasan terlebih dahulu' }}</p>
                            @error('selectedSubjectId') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <section class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/50 p-4">
                        <div>
                            <h4 class="text-sm font-semibold text-navy-900">Pemetaan CP / TP (Opsional)</h4>
                            <p class="mt-1 text-xs text-slate-600">Pilihan mengikuti penugasan mengajar dan hanya menampilkan CP serta TP/ATP resmi yang dapat diterima saat disimpan. Soal tetap dapat disimpan tanpa pemetaan.</p>
                        </div>
                        @if(!$selectedAssignment)
                            <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">Pilih penugasan mengajar untuk memuat pilihan CP dan TP/ATP.</p>
                        @elseif($cpOptions->isEmpty())
                            <p class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-600">Master CP/TP/ATP yang terverifikasi dan sesuai penugasan belum tersedia. Soal tetap dapat disimpan tanpa pemetaan.</p>
                        @else
                            @unless($canManageCurriculum)
                                <p class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">Opsi kurikulum resmi ditampilkan untuk referensi. Mengubah atau menyimpan pemetaan memerlukan permission curriculum.manage.</p>
                            @endunless
                            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                                <div class="relative">
                                    <label class="block text-xs font-semibold text-slate-700" for="question-cp-dropdown">CP</label>
                                    <details data-testid="cp-dropdown" class="group relative mt-1">
                                        <summary id="question-cp-dropdown" class="flex cursor-pointer list-none items-center justify-between rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-xs text-slate-700 shadow-sm hover:border-indigo-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                            <span>{{ count($selectedCpIds) > 0 ? count($selectedCpIds).' CP dipilih' : 'Pilih Capaian Pembelajaran' }}</span>
                                            <span aria-hidden="true" class="ml-2 text-slate-400">▾</span>
                                        </summary>
                                        <div class="absolute left-0 right-0 z-30 mt-1 max-h-56 space-y-1 overflow-y-auto rounded-lg border border-slate-200 bg-white p-2 shadow-xl">
                                            @foreach($cpOptions as $cpOption)
                                                <label class="flex cursor-pointer items-start gap-2 rounded-md px-2 py-2 text-xs text-slate-700 hover:bg-indigo-50">
                                                    <input data-testid="cp-option-{{ $cpOption['id'] }}" type="checkbox" wire:model.live="selectedCpIds" value="{{ $cpOption['id'] }}" @disabled(!$canManageCurriculum) @checked(in_array((string) $cpOption['id'], array_map('strval', $selectedCpIds), true)) class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                                    <span>{{ $cpOption['label'] }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </details>
                                    <p class="mt-1 text-[11px] font-normal text-slate-500">Pilih satu atau beberapa CP.</p>
                                    @error('selectedCpIds') <span class="mt-1 block text-xs font-semibold text-red-600">{{ $message }}</span> @enderror
                                </div>
                                <div class="relative">
                                    <label class="block text-xs font-semibold text-slate-700" for="question-tp-dropdown">TP / ATP</label>
                                    @if($selectedCpIds === [] && $canManageCurriculum)
                                        <p class="mt-1 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5 text-xs text-slate-500">Pilih CP terlebih dahulu untuk melihat TP/ATP.</p>
                                    @elseif($outcomes->isEmpty())
                                        <p class="mt-1 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-800">Belum ada TP/ATP terpublikasi dan terverifikasi untuk CP terpilih.</p>
                                    @else
                                        <details data-testid="tp-dropdown" class="group relative mt-1">
                                            <summary id="question-tp-dropdown" class="flex cursor-pointer list-none items-center justify-between rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-xs text-slate-700 shadow-sm hover:border-indigo-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                                <span>{{ count($selectedOutcomeIds) > 0 ? count($selectedOutcomeIds).' TP/ATP dipilih' : 'Pilih Tujuan Pembelajaran' }}</span>
                                                <span aria-hidden="true" class="ml-2 text-slate-400">▾</span>
                                            </summary>
                                            <div class="absolute left-0 right-0 z-30 mt-1 max-h-56 space-y-1 overflow-y-auto rounded-lg border border-slate-200 bg-white p-2 shadow-xl">
                                                @foreach($outcomes as $outcomeOption)
                                                    <label class="flex cursor-pointer items-start gap-2 rounded-md px-2 py-2 text-xs text-slate-700 hover:bg-indigo-50">
                                                        <input data-testid="tp-option-{{ $outcomeOption['id'] }}" type="checkbox" wire:model.live="selectedOutcomeIds" value="{{ $outcomeOption['id'] }}" @disabled(!$canManageCurriculum) @checked(in_array((string) $outcomeOption['id'], array_map('strval', $selectedOutcomeIds), true)) class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                                        <span>{{ $outcomeOption['label'] }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </details>
                                    @endif
                                    <p class="mt-1 text-[11px] font-normal text-slate-500">Pilihan TP/ATP dibatasi pada CP yang dipilih.</p>
                                    @error('selectedOutcomeIds') <span class="mt-1 block text-xs font-semibold text-red-600">{{ $message }}</span> @enderror
                                </div>
                            </div>
                            @if($selectedCpIds === [] || $selectedOutcomeIds === [])
                                <p class="text-[11px] text-amber-800">Pemetaan harus lengkap: pilih CP dan TP/ATP sekaligus, atau kosongkan keduanya.</p>
                            @else
                                <p class="text-[11px] text-emerald-800">Pilihan akan diperiksa kembali sesuai kurikulum penugasan saat disimpan.</p>
                            @endif
                        @endif
                    </section>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Tipe Soal</label>
                            <select wire:model.live="questionType" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                                <option value="MULTIPLE_CHOICE">Pilihan Ganda (MC)</option>
                                <option value="MULTIPLE_RESPONSE">Pilihan Ganda Kompleks (PG Kompleks)</option>
                                <option value="TRUE_FALSE">Benar / Salah</option>
                                <option value="TRUE_FALSE_GROUP">Benar / Salah — 3 Pernyataan</option>
                                <option value="MATCHING">Menjodohkan (Matching)</option>
                                <option value="SHORT_ANSWER">Isian Singkat (dinilai otomatis)</option>
                                <option value="ESSAY">Uraian / Esai</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Poin Default</label>
                            <input wire:model="defaultPoints" type="number" min="0.01" step="0.01" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                            @if((float) $defaultPoints <= 0)
                                <span class="mt-1 block text-xs font-semibold text-amber-700">Bobot belum ditetapkan. Isi sebelum menyimpan atau menerbitkan.</span>
                            @endif
                        </div>
                    </div>

                    <div class="space-y-2">
                        <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Isi / Pertanyaan (Stem) — Editor Visual, Arab & Harakat</label>
                        @php($safeStem = app(\App\Support\RichQuestionContent::class)->withTeacherImageUrls($stem))
                        <div class="overflow-hidden rounded-xl border border-cardBorder bg-white" data-question-editor
                             data-upload-url="{{ $editingQuestionId && $editingQuestionVersionId && $editingQuestionVersionStatus === 'DRAFT' ? route('teacher.questions.media.store', ['question' => $editingQuestionId, 'version' => $editingQuestionVersionId]) : '' }}">
                            <div class="flex flex-wrap items-center gap-1.5 w-full border-b border-cardBorder bg-slate-50 p-2" role="toolbar" aria-label="Toolbar pemformatan soal">
                                <button type="button" data-editor-command="bold" title="Tebal" class="rounded-lg border border-cardBorder bg-white px-3 py-2 text-sm font-black text-slate-900">B</button>
                                <button type="button" data-editor-command="italic" title="Miring" class="rounded-lg border border-cardBorder bg-white px-3 py-2 text-sm italic text-slate-900">I</button>
                                <button type="button" data-editor-command="underline" title="Garis bawah" class="rounded-lg border border-cardBorder bg-white px-3 py-2 text-sm underline text-slate-900">U</button>
                                <button type="button" data-editor-command="strikeThrough" title="Coret" class="rounded-lg border border-cardBorder bg-white px-3 py-2 text-sm line-through text-slate-900">S</button>
                                <span class="mx-1 h-7 border-l border-slate-300"></span>
                                <button type="button" data-editor-command="justifyLeft" title="Rata kiri" class="rounded-lg border border-cardBorder bg-white px-2.5 py-2 text-xs text-slate-900">Rata kiri</button>
                                <button type="button" data-editor-command="justifyCenter" title="Rata tengah" class="rounded-lg border border-cardBorder bg-white px-2.5 py-2 text-xs text-slate-900">Tengah</button>
                                <button type="button" data-editor-command="justifyRight" title="Rata kanan" class="rounded-lg border border-cardBorder bg-white px-2.5 py-2 text-xs text-slate-900">Rata kanan</button>
                                <button type="button" data-editor-command="insertUnorderedList" title="Daftar bullet" class="rounded-lg border border-cardBorder bg-white px-2.5 py-2 text-xs text-slate-900">• Daftar</button>
                                <button type="button" data-editor-command="insertOrderedList" title="Daftar nomor" class="rounded-lg border border-cardBorder bg-white px-2.5 py-2 text-xs text-slate-900">1. Daftar</button>
                                <button type="button" data-editor-direction="rtl" class="rounded-lg border border-cardBorder bg-white px-2.5 py-2 text-xs font-semibold text-slate-900">RTL Arab</button>
                                <button type="button" data-math-open="stem" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-2 text-xs font-extrabold text-indigo-800" title="Buka editor dan palet rumus matematika">fx Rumus</button>
                                <span class="mx-1 h-7 border-l border-slate-300"></span>
                                <button type="button" data-editor-insert-table class="rounded-lg border border-cardBorder bg-white px-2.5 py-2 text-xs text-slate-900">▦ Tabel 2×2</button>
                                <button type="button" data-editor-insert-image {{ $editingQuestionId && $editingQuestionVersionId && $editingQuestionVersionStatus === 'DRAFT' ? '' : 'disabled' }} class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-2 text-xs font-bold text-indigo-800 disabled:cursor-not-allowed disabled:opacity-40">▧ Insert Gambar</button>
                                <input type="file" data-editor-image-input accept="image/jpeg,image/png,image/webp" class="hidden">
                            </div>
                            <section data-math-panel style="display: none;" aria-hidden="true" class="fixed inset-0 z-[70] flex items-center justify-center overflow-y-auto bg-slate-950/60 p-3 backdrop-blur-sm sm:p-5" role="dialog" aria-modal="true" aria-labelledby="question-math-title">
                                <div class="mx-auto max-h-[85vh] w-full max-w-xl overflow-y-auto rounded-2xl border border-indigo-200 bg-white p-4 shadow-2xl sm:p-5">
                                <div class="sticky top-0 z-10 flex flex-wrap items-center justify-between gap-2 border-b border-indigo-100 bg-white pb-3">
                                    <div>
                                        <h3 id="question-math-title" class="text-sm font-bold text-indigo-950">Editor & Palet Rumus Matematika</h3>
                                        <p class="text-[11px] text-indigo-800">Pilih simbol atau template, lalu sisipkan ke pertanyaan maupun opsi jawaban.</p>
                                    </div>
                                    <button type="button" data-math-close class="rounded-lg border border-indigo-200 bg-white px-3 py-1.5 text-xs font-semibold text-indigo-800">Tutup</button>
                                </div>
                                <div data-math-tabs class="flex flex-wrap gap-1" role="tablist" aria-label="Kategori rumus"></div>
                                <div data-math-palette class="grid grid-cols-6 gap-1.5 sm:grid-cols-8"></div>
                                <div class="grid gap-2 md:grid-cols-2">
                                    <div>
                                        <label class="mb-1 block text-xs font-semibold text-navy-900" for="question-math-input">Formula / LaTeX khusus</label>
                                        <input id="question-math-input" data-math-input type="text" spellcheck="false" placeholder="Contoh: \\frac{a+b}{c} atau x^{2}+y_{1}" class="w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm">
                                    </div>
                                    <div>
                                        <span class="mb-1 block text-xs font-semibold text-navy-900">Live Preview</span>
                                        <div data-math-preview aria-live="polite" class="flex min-h-10 items-center rounded-lg border border-indigo-200 bg-white px-3 py-2 text-base text-navy-900">Pratinjau rumus akan tampil di sini.</div>
                                    </div>
                                </div>
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="text-[11px] text-textSecondary">Rumus disisipkan sebagai konten aman yang tetap terbaca pada pratinjau dan layar ujian.</p>
                                    <button type="button" data-math-insert class="rounded-lg bg-indigo-700 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-800">Sisipkan ke Soal / Jawaban</button>
                                </div>
                                </div>
                            </section>
                            <div data-editor-content contenteditable="true" dir="auto" spellcheck="true"
                                 class="min-h-[190px] max-h-[520px] overflow-y-auto px-4 py-3 text-sm leading-7 text-slate-800 focus:outline-none [&_img]:my-3 [&_img]:max-h-72 [&_img]:max-w-full [&_img]:rounded-lg [&_img]:object-contain [&_table]:my-3 [&_table]:w-full [&_table]:border-collapse [&_td]:border [&_td]:border-slate-300 [&_td]:p-2"
                                 aria-label="Editor isi pertanyaan">{!! $safeStem !== '' ? $safeStem : '<p>Tuliskan butir soal di sini...</p>' !!}</div>
                            <textarea wire:model="stem" data-editor-stem-sync class="hidden" aria-hidden="true" tabindex="-1"></textarea>
                            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-cardBorder bg-slate-50 px-3 py-2">
                                <span data-editor-status class="text-[11px] text-slate-500">Pemformatan dasar, tabel, Arab/RTL, dan gambar inline.</span>
                                <span class="text-[11px] text-slate-400">Maks. gambar 10 MB · JPG/PNG/WebP</span>
                            </div>
                        </div>
                        @if(!$editingQuestionId || !$editingQuestionVersionId || $editingQuestionVersionStatus !== 'DRAFT')
                            <p class="text-xs text-amber-700">Untuk menyisipkan gambar, simpan soal sebagai Draf terlebih dahulu, lalu buka Edit pada soal tersebut. Gambar hanya dapat dipasang pada versi Draf.</p>
                        @endif
                        @error('stem') <span class="text-red-500 text-xs block mt-1">{{ $message }}</span> @enderror
                    </div>

                    <!-- Dynamic Options Form -->
                    @if($questionType === 'MULTIPLE_CHOICE')
                        <div class="space-y-2 bg-contentBg p-4 rounded-xl border border-cardBorder">
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Pilihan Jawaban & Kunci Single</label>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                                <div>
                                    <span class="text-[10px] font-bold text-textSecondary uppercase">Opsi A</span>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionA" wire:model="optionA" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionA" title="Sisipkan rumus pada Opsi A" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                    @error('optionA') <span class="text-red-500 text-xs block mt-0.5">{{ $message }}</span> @enderror
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold text-textSecondary uppercase">Opsi B</span>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionB" wire:model="optionB" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionB" title="Sisipkan rumus pada Opsi B" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                    @error('optionB') <span class="text-red-500 text-xs block mt-0.5">{{ $message }}</span> @enderror
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold text-textSecondary uppercase">Opsi C (Opsional)</span>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionC" wire:model="optionC" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionC" title="Sisipkan rumus pada Opsi C" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold text-textSecondary uppercase">Opsi D (Opsional)</span>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionD" wire:model="optionD" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionD" title="Sisipkan rumus pada Opsi D" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                </div>
                            </div>

                            <div class="pt-2">
                                <label class="block text-xs font-bold text-emerald-800 uppercase mb-1">Kunci Jawaban Benar</label>
                                <select wire:model="correctOption" class="w-36 border border-cardBorder rounded-lg px-3 py-1.5 text-sm font-bold text-emerald-900 bg-white">
                                    <option value="">Pilih kunci jawaban...</option>
                                <option value="A">Opsi A</option>
                                    <option value="B">Opsi B</option>
                                    <option value="C">Opsi C</option>
                                    <option value="D">Opsi D</option>
                                </select>
                            </div>
                        </div>
                    @elseif($questionType === 'MULTIPLE_RESPONSE')
                        <div class="space-y-3 bg-indigo-50/50 p-4 rounded-xl border border-indigo-200">
                            <div class="flex justify-between items-center">
                                <label class="block text-xs font-bold text-indigo-900 uppercase">Pilihan Jawaban & Kunci Berganda (Multiple Correct)</label>
                                <span class="text-[11px] text-indigo-700 font-medium">Centang semua opsi yang merupakan jawaban benar</span>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div class="bg-white p-3 rounded-xl border border-cardBorder space-y-1">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-bold text-navy-900">Opsi A</span>
                                        <label class="flex items-center gap-1.5 cursor-pointer text-xs font-bold text-indigo-700">
                                            <input type="checkbox" wire:model.live="correctOptions" value="A" class="rounded text-indigo-600 focus:ring-indigo-500">
                                            Benar
                                        </label>
                                    </div>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionA" wire:model="optionA" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionA" title="Sisipkan rumus pada Opsi A" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                    @error('optionA') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
                                </div>

                                <div class="bg-white p-3 rounded-xl border border-cardBorder space-y-1">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-bold text-navy-900">Opsi B</span>
                                        <label class="flex items-center gap-1.5 cursor-pointer text-xs font-bold text-indigo-700">
                                            <input type="checkbox" wire:model.live="correctOptions" value="B" class="rounded text-indigo-600 focus:ring-indigo-500">
                                            Benar
                                        </label>
                                    </div>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionB" wire:model="optionB" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionB" title="Sisipkan rumus pada Opsi B" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                    @error('optionB') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
                                </div>

                                <div class="bg-white p-3 rounded-xl border border-cardBorder space-y-1">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-bold text-navy-900">Opsi C (Opsional)</span>
                                        <label class="flex items-center gap-1.5 cursor-pointer text-xs font-bold text-indigo-700">
                                            <input type="checkbox" wire:model.live="correctOptions" value="C" class="rounded text-indigo-600 focus:ring-indigo-500">
                                            Benar
                                        </label>
                                    </div>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionC" wire:model="optionC" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionC" title="Sisipkan rumus pada Opsi C" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                </div>

                                <div class="bg-white p-3 rounded-xl border border-cardBorder space-y-1">
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-bold text-navy-900">Opsi D (Opsional)</span>
                                        <label class="flex items-center gap-1.5 cursor-pointer text-xs font-bold text-indigo-700">
                                            <input type="checkbox" wire:model.live="correctOptions" value="D" class="rounded text-indigo-600 focus:ring-indigo-500">
                                            Benar
                                        </label>
                                    </div>
                                    <div class="flex gap-1">
                                        <input dir="auto" data-math-input-target="optionD" wire:model="optionD" type="text" class="min-w-0 flex-1 border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        <button type="button" data-math-open="optionD" title="Sisipkan rumus pada Opsi D" class="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 text-xs font-extrabold text-indigo-800">fx</button>
                                    </div>
                                </div>
                            </div>
                            @error('correctOptions') <span class="text-red-500 text-xs block font-bold mt-1">{{ $message }}</span> @enderror
                        </div>
                    @elseif($questionType === 'MATCHING')
                        <div class="space-y-3 bg-emerald-50/50 p-4 rounded-xl border border-emerald-200">
                            <div class="flex justify-between items-center">
                                <label class="block text-xs font-bold text-emerald-900 uppercase">Pasangan Menjodohkan (Premis ↔ Jawaban)</label>
                                <button type="button" wire:click="addMatchingPair" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs px-3 py-1 rounded-lg transition shadow-sm">
                                    + Tambah Pasangan
                                </button>
                            </div>

                            <div class="space-y-2">
                                @foreach($matchingPairs as $idx => $pair)
                                    <div class="flex flex-col md:flex-row items-center gap-2 bg-white p-3 rounded-xl border border-cardBorder shadow-sm">
                                        <span class="w-7 h-7 rounded-lg bg-emerald-100 text-emerald-800 font-bold text-xs flex items-center justify-center shrink-0">
                                            #{{ $idx + 1 }}
                                        </span>
                                        <div class="flex-1 w-full">
                                            <span class="text-[10px] font-bold text-textSecondary uppercase block mb-0.5">Premis / Pertanyaan (Kiri)</span>
                                            <input dir="auto" wire:model="matchingPairs.{{ $idx }}.left" type="text" placeholder="Contoh: Ibu Kota Indonesia" class="w-full border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        </div>
                                        <span class="text-gray-400 font-bold hidden md:inline">↔</span>
                                        <div class="flex-1 w-full">
                                            <span class="text-[10px] font-bold text-textSecondary uppercase block mb-0.5">Pasangan Jawaban (Kanan)</span>
                                            <input dir="auto" wire:model="matchingPairs.{{ $idx }}.right" type="text" placeholder="Contoh: Jakarta" class="w-full border border-cardBorder rounded-lg px-3 py-1.5 text-sm">
                                        </div>
                                        @if(count($matchingPairs) > 2)
                                            <button type="button" wire:click="removeMatchingPair({{ $idx }})" class="text-red-500 hover:text-red-700 text-sm font-bold p-1 shrink-0" title="Hapus Pasangan">
                                                ✕
                                            </button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            @error('matchingPairs') <span class="text-red-500 text-xs block font-bold mt-1">{{ $message }}</span> @enderror
                        </div>
                    @elseif($questionType === 'TRUE_FALSE')
                        <div class="space-y-2 bg-emerald-50/50 p-4 rounded-xl border border-emerald-200">
                            <label class="block text-xs font-bold text-emerald-900 uppercase mb-1">Kunci Jawaban Benar / Salah</label>
                            <p class="text-xs text-emerald-700 mb-2">Pilihan jawaban otomatis disediakan: <strong>BENAR (Opsi A)</strong> dan <strong>SALAH (Opsi B)</strong>.</p>
                            <div class="flex items-center gap-4">
                                <label class="flex items-center gap-2 cursor-pointer bg-white px-4 py-2 rounded-xl border border-cardBorder">
                                    <input type="radio" wire:model="correctOption" value="A" class="text-emerald-600 focus:ring-emerald-500">
                                    <span class="text-xs font-bold text-navy-900">BENAR (Opsi A)</span>
                                </label>
                                <label class="flex items-center gap-2 cursor-pointer bg-white px-4 py-2 rounded-xl border border-cardBorder">
                                    <input type="radio" wire:model="correctOption" value="B" class="text-emerald-600 focus:ring-emerald-500">
                                    <span class="text-xs font-bold text-navy-900">SALAH (Opsi B)</span>
                                </label>
                            </div>
                        </div>
                    @elseif($questionType === 'TRUE_FALSE_GROUP')
                        <div class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/50 p-4">
                            <div>
                                <label class="block text-xs font-bold uppercase text-indigo-900">Tiga Pernyataan Benar / Salah</label>
                                <p class="mt-1 text-xs leading-5 text-indigo-700">Setiap pernyataan memiliki kunci Benar atau Salah. Nilai diberikan proporsional per pernyataan (1/3 dari poin maksimal).</p>
                            </div>
                            @foreach($groupStatements as $idx => $statement)
                                <div class="grid gap-3 rounded-xl border border-indigo-100 bg-white p-3 md:grid-cols-[1fr_auto] md:items-center">
                                    <div>
                                        <label class="mb-1 block text-[10px] font-bold uppercase text-slate-500">Pernyataan {{ $idx + 1 }}</label>
                                        <input type="hidden" wire:model="groupStatements.{{ $idx }}.id">
                                        <textarea dir="auto" wire:model="groupStatements.{{ $idx }}.text" rows="2" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm text-slate-800 focus:border-indigo-500 focus:outline-none"></textarea>
                                        @error('groupStatements.'.$idx.'.text') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-[10px] font-bold uppercase text-slate-500">Kunci jawaban</label>
                                        <select wire:model="groupStatements.{{ $idx }}.is_true" class="rounded-lg border border-cardBorder bg-white px-3 py-2 text-xs font-semibold text-slate-700">
                                            <option value="">Pilih Benar / Salah</option>
                                            <option value="1">Benar</option>
                                            <option value="0">Salah</option>
                                        </select>
                                    </div>
                                </div>
                            @endforeach
                            @error('groupStatements') <span class="block text-xs font-semibold text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @elseif($questionType === 'SHORT_ANSWER')
                        <div class="space-y-2 rounded-xl border border-emerald-200 bg-emerald-50/50 p-4">
                            <label class="block text-xs font-bold uppercase text-emerald-900">Kunci Jawaban Isian Singkat</label>
                            <p class="text-xs leading-5 text-emerald-800">Masukkan satu atau beberapa variasi jawaban yang diterima, masing-masing pada baris terpisah. Pencocokan tidak membedakan huruf besar/kecil dan mengabaikan spasi berlebih.</p>
                            <textarea dir="auto" wire:model="acceptedAnswers" rows="3" maxlength="10000" class="w-full rounded-xl border border-cardBorder px-3.5 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-600" placeholder="Contoh: Jakarta&#10;DKI Jakarta"></textarea>
                            @error('acceptedAnswers') <span class="block text-xs font-semibold text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @elseif($questionType === 'ESSAY')
                        <div class="space-y-2 bg-amber-50/50 p-4 rounded-xl border border-amber-200">
                            <label class="block text-xs font-bold text-amber-900 uppercase mb-1">Pedoman Penskoran / Rubrik Jawaban Uraian</label>
                            <textarea dir="auto" wire:model="explanation" rows="3" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-amber-600 focus:outline-none" placeholder="Tuliskan pedoman penskoran atau kriteria jawaban benar untuk korektor..."></textarea>
                            @error('explanation') <span class="block text-xs font-semibold text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    <!-- Explanation/Pembahasan General -->
                    @if(!in_array($questionType, ['ESSAY', 'SHORT_ANSWER'], true))
                        <div>
                            <label class="block text-xs font-bold text-navy-900 uppercase mb-1">Pembahasan Soal (Opsional)</label>
                            <textarea dir="auto" wire:model="explanation" rows="2" class="w-full border border-cardBorder rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none" placeholder="Penjelasan / alasan kunci jawaban..."></textarea>
                        </div>
                    @endif

                    <div class="flex justify-end gap-3 pt-2 border-t border-cardBorder">
                        <button type="button" wire:click="$set('showModal', false)" class="px-4 py-2 text-xs font-bold text-textSecondary rounded-xl bg-gray-100">Batal</button>
                        <button type="submit" class="px-4 py-2 text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-xl shadow-md">
                            {{ $editingQuestionId ? 'Perbarui Soal' : 'Simpan Soal' }}
                        </button>
                    </div>
                </form>

                @if($editingQuestionId && $editingQuestionVersionId)
                    <section class="mt-5 rounded-xl border border-cardBorder bg-slate-50 p-4 space-y-3">
                        <div>
                            <h4 class="text-sm font-bold text-navy-900">Media Soal</h4>
                            <p class="mt-1 text-xs text-textSecondary">File disimpan pada storage privat tenant dan dipasang ke versi draft ini. Versi terbit tidak dapat diubah.</p>
                        </div>

                        @if($editingQuestionVersionStatus === 'DRAFT')
                        <form action="{{ route('teacher.questions.media.store', ['question' => $editingQuestionId, 'version' => $editingQuestionVersionId]) }}" method="POST" enctype="multipart/form-data" class="grid grid-cols-1 md:grid-cols-4 gap-2 items-end">
                            @csrf
                            <div class="md:col-span-2">
                                <label class="block text-xs font-bold text-navy-900 mb-1">Pilih File</label>
                                <input type="file" name="file" required accept=".jpg,.jpeg,.png,.mp3,.mp4,.pdf" class="w-full rounded-lg border border-cardBorder bg-white px-2 py-2 text-xs">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-navy-900 mb-1">Peran Media</label>
                                <select name="role" required class="w-full rounded-lg border border-cardBorder bg-white px-2 py-2 text-xs">
                                    <option value="STEM">Ilustrasi soal</option>
                                    <option value="OPTION">Opsi jawaban</option>
                                    <option value="EXPLANATION">Pembahasan</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-navy-900 mb-1">Urutan</label>
                                <input type="number" name="sequence" min="0" max="10000" value="0" class="w-full rounded-lg border border-cardBorder bg-white px-2 py-2 text-xs">
                            </div>
                            <div class="md:col-span-4 flex justify-end">
                                <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-700">Unggah & Pasang Media</button>
                            </div>
                        </form>
                        @else
                            <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">Versi ini sudah terbit dan tidak dapat diubah. Simpan revisi soal terlebih dahulu untuk membuat versi draft sebelum memasang atau melepas media.</p>
                        @endif

                        @if($editingVersionMedia->isNotEmpty())
                            <div class="space-y-2">
                                <p class="text-xs font-bold text-navy-900">Media pada versi ini</p>
                                @foreach($editingVersionMedia as $media)
                                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 rounded-lg border border-cardBorder bg-white px-3 py-2">
                                        <div class="min-w-0">
                                            <p class="truncate text-xs font-semibold text-navy-900">{{ $media->original_name }}</p>
                                            <p class="text-[11px] text-textSecondary">{{ strtoupper($media->pivot->role) }} · {{ number_format($media->file_size / 1024, 1) }} KB · {{ $media->mime_type }}</p>
                                        </div>
                                        <div class="flex items-center gap-2 shrink-0">
                                            <a href="{{ route('teacher.questions.media.show', ['media' => $media->id]) }}" target="_blank" rel="noopener noreferrer" class="text-xs font-bold text-indigo-700 hover:underline">Lihat</a>
                                            @if($editingQuestionVersionStatus === 'DRAFT')
                                                <form action="{{ route('teacher.questions.media.detach', ['question' => $editingQuestionId, 'version' => $editingQuestionVersionId, 'media' => $media->id]) }}" method="POST">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="text-xs font-bold text-red-600 hover:underline">Lepas</button>
                                                </form>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="text-xs text-textSecondary">Belum ada media yang dipasang pada versi ini.</p>
                        @endif
                    </section>
                @endif
                </div>
            </div>
        </div>
    @endif

    {{-- <button type="button" wire:click="copyQuestion('{{ $q->id }}')">Legacy action marker only; not rendered.</button> --}}
    <!-- Bulk Copy Modal -->
    @if($showBulkCopyModal)
        <div wire:key="question-bulk-copy-modal" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto p-4 bg-black/60 backdrop-blur-sm">
            <div class="bg-white rounded-2xl shadow-2xl max-w-3xl w-full p-6 space-y-5 border border-cardBorder my-auto">
                <div><h3 class="text-lg font-bold text-navy-900">Salin Mapel Soal</h3><p class="mt-1 text-sm text-textSecondary">Salin seluruh paket soal dari penugasan historis atau aktif milik Anda ke satu rombel tujuan pada mapel dan tingkatan yang sama.</p></div>
                @error('copySourceAssignmentId') <p role="alert" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">{{ $message }}</p> @enderror
                @error('copyTargetAssignmentId') <p role="alert" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">{{ $message }}</p> @enderror
                <section class="space-y-3 rounded-xl border border-slate-200 p-4">
                    <div><h4 class="text-sm font-extrabold text-navy-900">SUMBER SOAL</h4><p class="text-xs text-textSecondary">Pilih periode dan penugasan historis/aktif yang memiliki soal.</p></div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="block space-y-1"><span class="text-xs font-bold text-navy-900">1. Tahun Ajaran</span><select wire:model.live="copySourceAcademicYearId" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm"><option value="">Pilih tahun ajaran</option>@foreach($copySourceOptions['years'] as $year)<option value="{{ $year->id }}">{{ $year->name }}{{ $year->is_active ? ' (Aktif)' : '' }}</option>@endforeach</select></label>
                        <label class="block space-y-1"><span class="text-xs font-bold text-navy-900">2. Semester</span><select wire:model.live="copySourceSemester" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm" @disabled($copySourceOptions['semesters']->isEmpty())><option value="">Pilih semester</option>@foreach($copySourceOptions['semesters'] as $semester)<option value="{{ $semester->id }}">{{ $semester->term }}</option>@endforeach</select></label>
                        <label class="block space-y-1"><span class="text-xs font-bold text-navy-900">3. Mata Pelajaran</span><select wire:model.live="copySourceSubjectId" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm" @disabled($copySourceOptions['subjects']->isEmpty())><option value="">Pilih mata pelajaran</option>@foreach($copySourceOptions['subjects'] as $subject)<option value="{{ $subject->id }}">{{ $subject->name }}</option>@endforeach</select></label>
                        <label class="block space-y-1"><span class="text-xs font-bold text-navy-900">4. Tingkatan Kelas</span><select wire:model.live="copySourceGradeLevel" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm" @disabled($copySourceOptions['grades']->isEmpty())><option value="">Pilih tingkatan kelas</option>@foreach($copySourceOptions['grades'] as $grade)<option value="{{ $grade->id }}">{{ $grade->name }}</option>@endforeach</select></label>
                        <label class="block space-y-1 sm:col-span-2"><span class="text-xs font-bold text-navy-900">5. Rombel Sumber</span><select wire:model.live="copySourceAssignmentId" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm" @disabled($copySourceOptions['assignments']->isEmpty())><option value="">Pilih rombel sumber</option>@foreach($copySourceOptions['assignments'] as $row)<option value="{{ $row['assignment']->id }}">{{ $row['assignment']->rombel?->name ?? $row['assignment']->rombel?->code ?? 'Rombel' }} — {{ $row['questions_count'] }} soal</option>@endforeach</select></label>
                    </div>
                </section>
                <section class="space-y-3 rounded-xl border border-violet-200 bg-violet-50/40 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2"><div><h4 class="text-sm font-extrabold text-navy-900">TUJUAN SALIN</h4><p class="text-xs text-textSecondary">Periode tujuan dikunci mengikuti periode aktif madrasah.</p></div><span class="rounded-full bg-violet-100 px-3 py-1 text-[11px] font-bold text-violet-900">Periode Aktif: {{ $copyActivePeriod['year']?->name ?? 'Belum ditetapkan' }} · {{ $copyActivePeriod['semester']?->term ?? 'Belum ditetapkan' }}</span></div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="block space-y-1"><span class="text-xs font-bold text-navy-900">1. Mata Pelajaran Tujuan</span><select wire:model="copyTargetSubjectId" disabled class="w-full rounded-lg border border-cardBorder bg-slate-100 px-3 py-2 text-sm"><option value="">Ikuti mata pelajaran sumber</option>@if($copyTargetSubjectId)<option value="{{ $copyTargetSubjectId }}">{{ $copySourceOptions['subjects']->firstWhere('id', $copyTargetSubjectId)?->name ?? 'Mata pelajaran sumber' }}</option>@endif</select></label>
                        <label class="block space-y-1"><span class="text-xs font-bold text-navy-900">2. Tingkatan Kelas Tujuan</span><select wire:model="copyTargetGradeLevel" disabled class="w-full rounded-lg border border-cardBorder bg-slate-100 px-3 py-2 text-sm"><option value="">Ikuti tingkatan sumber</option>@if($copyTargetGradeLevel)<option value="{{ $copyTargetGradeLevel }}">{{ $copySourceOptions['grades']->firstWhere('id', $copyTargetGradeLevel)?->name ?? 'Tingkatan kelas sumber' }}</option>@endif</select></label>
                        <label class="block space-y-1 sm:col-span-2"><span class="text-xs font-bold text-navy-900">3. Rombel Tujuan</span><select wire:model.live="copyTargetAssignmentId" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm" @disabled($copyTargetRows->isEmpty())><option value="">Pilih rombel tujuan</option>@foreach($copyTargetRows as $row)<option value="{{ $row['assignment']->id }}">{{ $row['assignment']->rombel?->name ?? $row['assignment']->rombel?->code ?? 'Rombel' }} ({{ $row['questions_count'] }} soal)</option>@endforeach</select></label>
                    </div>
                    @if(!$copyActivePeriod['year'] || !$copyActivePeriod['semester'])<div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">Periode aktif belum dapat diverifikasi secara tunggal. Hubungi Admin Madrasah sebelum menyalin soal.</div>
                    @elseif($copySourceAssignmentId && $copyTargetRows->isEmpty())<div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">Tidak ada rombel aktif lain yang Anda ampu pada mata pelajaran dan tingkatan kelas yang sama di periode aktif. Penyalinan tidak tersedia.</div>
                    @else<p class="text-xs text-textSecondary">Tujuan dibatasi pada penugasan aktif Anda dengan mata pelajaran dan tingkatan kelas yang sama, selain rombel sumber.</p>@endif
                </section>
                <label class="block space-y-1"><span class="text-xs font-bold text-navy-900">Filter Soal yang Disalin</span><select wire:model.live="bulkCopyFilter" class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm"><option value="ALL">Semua Soal</option><option value="PUBLISHED">Hanya Soal Terpublikasi / Published</option></select></label>
                <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-950">Jumlah soal sumber: <strong class="text-lg">{{ $bulkCopyCount }}</strong><p class="mt-1 text-xs text-indigo-800">Isi soal, opsi, kunci, bobot, media, dan metadata stimulus dipertahankan. Seluruh salinan disimpan sebagai DRAFT.</p></div>
                <div class="flex justify-end gap-2 border-t border-cardBorder pt-3"><button type="button" wire:click="$set('showBulkCopyModal', false)" class="rounded-lg bg-gray-100 px-4 py-2 text-xs font-bold text-textSecondary">Batal</button><button type="button" wire:click="confirmBulkCopy" wire:loading.attr="disabled" @disabled($copyTargetRows->isEmpty() || !$copyTargetAssignmentId || !$copySourceAssignmentId || !$copyActivePeriod['year'] || !$copyActivePeriod['semester']) class="rounded-lg bg-violet-600 px-4 py-2 text-xs font-bold text-white hover:bg-violet-700 disabled:cursor-not-allowed disabled:opacity-50">Salin Paket Soal</button></div>
            </div>
        </div>
    @endif

    <!-- Delete Confirmation Modal -->
    @if($showDeleteModal)
        <div wire:key="question-archive-modal-{{ $deletingQuestionId }}" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm">
            <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full p-6 space-y-4 border border-cardBorder">
                <h3 class="text-lg font-bold text-navy-900">Konfirmasi Hapus Soal</h3>
                <p class="text-sm text-textSecondary">
                    Apakah Anda yakin ingin menghapus soal dengan kode <strong class="text-navy-900 font-mono">{{ $deletingQuestionCode }}</strong>? Tindakan ini tidak dapat dibatalkan.
                </p>
                <div class="flex justify-end gap-3 pt-2 border-t border-cardBorder">
                    <button type="button" wire:click="$set('showDeleteModal', false)" class="px-4 py-2 text-xs font-bold text-textSecondary rounded-xl bg-gray-100">Batal</button>
                    <button type="button" wire:click="deleteQuestion" class="px-4 py-2 text-xs font-bold text-white bg-red-600 hover:bg-red-700 rounded-xl shadow-md">Ya, Hapus Soal</button>
                </div>
            </div>
        </div>
    @endif

@script
<script>
(() => {
    const host = $wire.$el;
    const currentEditor = () => host.querySelector('[data-question-editor]');
    const sync = (editor = currentEditor()) => {
        const surface = editor?.querySelector('[data-editor-content]');
        const syncField = editor?.querySelector('[data-editor-stem-sync]');
        if (!surface || !syncField) return;
        syncField.value = surface.innerHTML;
        syncField.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const setStatus = (message, bad = false, editor = currentEditor()) => {
        const status = editor?.querySelector('[data-editor-status]');
        if (!status) return;
        status.textContent = message;
        status.className = 'text-[11px] ' + (bad ? 'text-red-700' : 'text-slate-500');
    };

    const mathCategories = [
        { label: 'Dasar & Operasi', items: [
            ['+', '+'], ['−', '−'], ['×', '×'], ['÷', '÷'], ['±', '±'], ['∓', '∓'],
            ['=', '='], ['≠', '≠'], ['≈', '≈'], ['≡', '≡'], ['<', '<'], ['>', '>'],
            ['≤', '≤'], ['≥', '≥'], ['·', '·'], ['∗', '∗'], ['%', '%'], ['‰', '‰']
        ]},
        { label: 'Pecahan, Pangkat & Akar', items: [
            ['Pecahan a/b', '\\frac{a}{b}'], ['Campuran c a/b', 'c \\frac{a}{b}'],
            ['Pangkat x²', 'x^{2}'], ['Pangkat x³', 'x^{3}'], ['Pangkat xⁿ', 'x^{n}'],
            ['Indeks x₁', 'x_{1}'], ['Indeks xₙ', 'x_{n}'], ['Akar √x', '\\sqrt{x}'],
            ['Akar ke-n', '\\sqrt[n]{x}']
        ]},
        { label: 'Geometri & Trigonometri', items: [
            ['°', '°'], ['′', '′'], ['″', '″'], ['∠', '∠'], ['△', '△'], ['□', '□'],
            ['○', '○'], ['⊥', '⊥'], ['∥', '∥'], ['≅', '≅'], ['∼', '∼'], ['π', '\\pi'],
            ['θ', '\\theta'], ['α', '\\alpha'], ['β', '\\beta'], ['γ', '\\gamma'],
            ['Δ', '\\Delta'], ['sin', '\\sin'], ['cos', '\\cos'], ['tan', '\\tan']
        ]},
        { label: 'Kalkulus, Logaritma & Himpunan', items: [
            ['∑', '\\sum'], ['∏', '\\prod'], ['∫', '\\int'], ['∂', '\\partial'],
            ['∇', '\\nabla'], ['lim', '\\lim'], ['∞', '\\infty'], ['log', '\\log'],
            ['ln', '\\ln'], ['∈', '\\in'], ['∉', '\\notin'], ['⊂', '\\subset'],
            ['⊆', '\\subseteq'], ['∪', '\\cup'], ['∩', '\\cap'], ['∅', '\\emptyset'],
            ['∀', '\\forall'], ['∃', '\\exists'], ['⇒', '\\Rightarrow'], ['⇔', '\\Leftrightarrow']
        ]}
    ];
    const superscriptMap = {'0':'⁰','1':'¹','2':'²','3':'³','4':'⁴','5':'⁵','6':'⁶','7':'⁷','8':'⁸','9':'⁹','+':'⁺','-':'⁻','n':'ⁿ','i':'ⁱ'};
    const subscriptMap = {'0':'₀','1':'₁','2':'₂','3':'₃','4':'₄','5':'₅','6':'₆','7':'₇','8':'₈','9':'₉','+':'₊','-':'₋','=':'₌','n':'ₙ','i':'ᵢ'};
    const escapeMathText = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    const scriptText = (value, map) => [...String(value)].map(char => map[char] || char).join('');
    const readMathGroup = (source, start) => {
        if (source[start] !== '{') return { value: source[start] || '', end: Math.min(source.length, start + 1) };
        let depth = 1;
        let index = start + 1;
        while (index < source.length && depth > 0) {
            if (source[index] === '{') depth += 1;
            if (source[index] === '}') depth -= 1;
            index += 1;
        }
        return { value: source.slice(start + 1, depth === 0 ? index - 1 : index), end: index };
    };
    const mathCommandMap = {
        times:'×',cdot:'·',div:'÷',pm:'±',mp:'∓',neq:'≠',approx:'≈',equiv:'≡',
        le:'≤',leq:'≤',ge:'≥',geq:'≥',pi:'π',theta:'θ',alpha:'α',beta:'β',gamma:'γ',
        Delta:'Δ',angle:'∠',triangle:'△',perp:'⊥',parallel:'∥',cong:'≅',sim:'∼',
        sum:'∑',prod:'∏',int:'∫',partial:'∂',nabla:'∇',infty:'∞',in:'∈',notin:'∉',
        subset:'⊂',subseteq:'⊆',cup:'∪',cap:'∩',emptyset:'∅',forall:'∀',exists:'∃',
        Rightarrow:'⇒',Leftrightarrow:'⇔',degree:'°',prime:'′',log:'log',ln:'ln',
        lim:'lim',sin:'sin',cos:'cos',tan:'tan',left:'',right:''
    };
    const parseMath = source => {
        source = String(source || '').replace(/^\\$|\\$/g, '');
        let html = '';
        let plain = '';
        for (let index = 0; index < source.length;) {
            const char = source[index];
            if (char === '\\') {
                const commandMatch = source.slice(index + 1).match(/^[A-Za-z]+/);
                const command = commandMatch ? commandMatch[0] : source[index + 1];
                index += 1 + (command || '').length;
                if (command === 'frac') {
                    const numerator = readMathGroup(source, index);
                    const denominator = readMathGroup(source, numerator.end);
                    const top = parseMath(numerator.value);
                    const bottom = parseMath(denominator.value);
                    html += '<span><sup>' + top.html + '</sup>⁄<sub>' + bottom.html + '</sub></span>';
                    plain += top.plain + '⁄' + bottom.plain;
                    index = denominator.end;
                } else if (command === 'sqrt') {
                    let degree = '';
                    if (source[index] === '[') {
                        const end = source.indexOf(']', index + 1);
                        if (end >= 0) {
                            degree = source.slice(index + 1, end);
                            index = end + 1;
                        }
                    }
                    const radicand = readMathGroup(source, index);
                    const inside = parseMath(radicand.value);
                    html += (degree ? '<sup>' + escapeMathText(degree) + '</sup>' : '') + '√(' + inside.html + ')';
                    plain += (degree ? scriptText(degree, superscriptMap) : '') + '√(' + inside.plain + ')';
                    index = radicand.end;
                } else if (command === 'text') {
                    const group = readMathGroup(source, index);
                    const inside = parseMath(group.value);
                    html += inside.html;
                    plain += inside.plain;
                    index = group.end;
                } else {
                    const symbol = Object.prototype.hasOwnProperty.call(mathCommandMap, command) ? mathCommandMap[command] : command;
                    html += escapeMathText(symbol);
                    plain += symbol;
                }
                continue;
            }
            if (char === '^' || char === '_') {
                const group = readMathGroup(source, index + 1);
                const inside = parseMath(group.value);
                html += char === '^' ? '<sup>' + inside.html + '</sup>' : '<sub>' + inside.html + '</sub>';
                plain += scriptText(inside.plain, char === '^' ? superscriptMap : subscriptMap);
                index = group.end;
                continue;
            }
            if (char === '{') {
                const group = readMathGroup(source, index);
                const inside = parseMath(group.value);
                html += inside.html;
                plain += inside.plain;
                index = group.end;
                continue;
            }
            html += escapeMathText(char);
            plain += char;
            index += 1;
        }
        return { html, plain };
    };
    const renderMathPreview = () => {
        const panel = host.querySelector('[data-math-panel]');
        const input = panel?.querySelector('[data-math-input]');
        const preview = panel?.querySelector('[data-math-preview]');
        if (!input || !preview) return;
        const parsed = parseMath(input.value);
        preview.innerHTML = parsed.html || 'Pratinjau rumus akan tampil di sini.';
    };
    const renderMathCategory = categoryIndex => {
        const panel = host.querySelector('[data-math-panel]');
        const tabs = panel?.querySelector('[data-math-tabs]');
        const palette = panel?.querySelector('[data-math-palette]');
        if (!panel || !tabs || !palette) return;
        tabs.replaceChildren();
        mathCategories.forEach((category, index) => {
            const tab = document.createElement('button');
            tab.type = 'button';
            tab.dataset.mathTab = String(index);
            tab.textContent = category.label;
            tab.className = 'rounded-lg border px-3 py-1.5 text-[11px] font-semibold ' + (index === categoryIndex
                ? 'border-indigo-700 bg-indigo-700 text-white'
                : 'border-indigo-200 bg-white text-indigo-900');
            tabs.appendChild(tab);
        });
        palette.replaceChildren();
        (mathCategories[categoryIndex]?.items || []).forEach(item => {
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.mathValue = item[1];
            button.textContent = item[0];
            button.title = item[1];
            button.className = 'inline-flex h-9 items-center justify-center rounded-lg border border-indigo-200 bg-white px-2.5 text-sm font-medium text-navy-900 hover:bg-indigo-100';
            palette.appendChild(button);
        });
    };
    const initializeMathPanel = () => {
        const panel = currentEditor()?.querySelector('[data-math-panel]');
        if (panel && !panel.querySelector('[data-math-tab]')) renderMathCategory(0);
    };
    let activeMathTarget = null;
    let savedMathRange = null;
    let savedInputSelection = null;

    // One document-level delegation boundary survives Livewire v3 DOM morphs.
    if (host.dataset.questionBankEditorEventsBound !== '1') {
        host.dataset.questionBankEditorEventsBound = '1';

        document.addEventListener('mousedown', event => {
            if (!(event.target instanceof Element) || !host.contains(event.target)) return;
            if (event.target.closest('[data-math-open], [data-math-tab], [data-math-value], [data-math-insert], [data-math-close], [data-editor-command], [data-editor-direction], [data-editor-insert-table]')) {
                event.preventDefault();
            }
        });

        document.addEventListener('input', event => {
            if (!(event.target instanceof Element) || !host.contains(event.target)) return;
            if (event.target.matches('[data-math-input]')) renderMathPreview();
            if (event.target.matches('[data-editor-content]')) sync(event.target.closest('[data-question-editor]'));
        });

        document.addEventListener('click', event => {
            if (!(event.target instanceof Element) || !host.contains(event.target)) return;

            const trigger = event.target.closest('[data-math-open]');
            if (trigger) {
                activeMathTarget = trigger.dataset.mathOpen;
                savedMathRange = null;
                savedInputSelection = null;
                const surface = currentEditor()?.querySelector('[data-editor-content]');
                if (activeMathTarget === 'stem' && surface) {
                    const selection = window.getSelection();
                    if (selection && selection.rangeCount && surface.contains(selection.anchorNode)) {
                        savedMathRange = selection.getRangeAt(0).cloneRange();
                    }
                } else {
                    const targetInput = host.querySelector('[data-math-input-target="' + activeMathTarget + '"]');
                    if (!targetInput) return;
                    savedInputSelection = { start: targetInput.selectionStart, end: targetInput.selectionEnd };
                }
                const panel = currentEditor()?.querySelector('[data-math-panel]');
                const formulaInput = panel?.querySelector('[data-math-input]');
                if (!panel || !formulaInput) return;
                initializeMathPanel();
                formulaInput.value = '';
                renderMathPreview();
                panel.style.display = 'flex';
                panel.setAttribute('aria-hidden', 'false');
                formulaInput.focus();
                return;
            }

            const tab = event.target.closest('[data-math-tab]');
            if (tab) {
                renderMathCategory(Number(tab.dataset.mathTab));
                return;
            }

            const valueButton = event.target.closest('[data-math-value]');
            if (valueButton) {
                const formulaInput = currentEditor()?.querySelector('[data-math-input]');
                if (!formulaInput) return;
                const start = formulaInput.selectionStart ?? formulaInput.value.length;
                const end = formulaInput.selectionEnd ?? start;
                formulaInput.setRangeText(valueButton.dataset.mathValue || '', start, end, 'end');
                formulaInput.dispatchEvent(new Event('input', { bubbles: true }));
                formulaInput.focus();
                return;
            }

            if (event.target.closest('[data-math-close]')) {
                const panel = currentEditor()?.querySelector('[data-math-panel]');
                if (panel) {
                    panel.style.display = 'none';
                    panel.setAttribute('aria-hidden', 'true');
                }
                return;
            }

            if (event.target.closest('[data-math-insert]')) {
                const editor = currentEditor();
                const panel = editor?.querySelector('[data-math-panel]');
                const formulaInput = panel?.querySelector('[data-math-input]');
                if (!formulaInput || !activeMathTarget) return;
                const parsed = parseMath(formulaInput.value);
                if (activeMathTarget === 'stem') {
                    const surface = editor?.querySelector('[data-editor-content]');
                    if (!surface) return;
                    surface.focus();
                    const selection = window.getSelection();
                    const range = document.createRange();
                    if (savedMathRange && surface.contains(savedMathRange.commonAncestorContainer)) {
                        range.setStart(savedMathRange.startContainer, savedMathRange.startOffset);
                        range.setEnd(savedMathRange.endContainer, savedMathRange.endOffset);
                    } else {
                        range.selectNodeContents(surface);
                        range.collapse(false);
                    }
                    selection.removeAllRanges();
                    selection.addRange(range);
                    document.execCommand('insertHTML', false, parsed.html);
                    sync(editor);
                } else {
                    const targetInput = host.querySelector('[data-math-input-target="' + activeMathTarget + '"]');
                    if (!targetInput) return;
                    const start = savedInputSelection?.start ?? targetInput.value.length;
                    const end = savedInputSelection?.end ?? start;
                    targetInput.focus();
                    targetInput.setRangeText(parsed.plain, start, end, 'end');
                    targetInput.dispatchEvent(new Event('input', { bubbles: true }));
                }
                if (panel) {
                    panel.style.display = 'none';
                    panel.setAttribute('aria-hidden', 'true');
                }
                activeMathTarget = null;
                return;
            }

            const editor = currentEditor();
            if (!editor) return;
            const surface = editor.querySelector('[data-editor-content]');
            const commandButton = event.target.closest('[data-editor-command]');
            if (commandButton && editor.contains(commandButton) && surface) {
                surface.focus();
                document.execCommand(commandButton.dataset.editorCommand, false, null);
                sync(editor);
                return;
            }

            const directionButton = event.target.closest('[data-editor-direction]');
            if (directionButton && editor.contains(directionButton) && surface) {
                surface.focus();
                let rtlWrapper = surface.querySelector(':scope > [data-editor-rtl-wrapper]');
                if (!rtlWrapper) {
                    rtlWrapper = document.createElement('div');
                    rtlWrapper.dataset.editorRtlWrapper = '1';
                    while (surface.firstChild) rtlWrapper.appendChild(surface.firstChild);
                    surface.appendChild(rtlWrapper);
                }
                const nextDirection = rtlWrapper.getAttribute('dir') === 'rtl' ? 'ltr' : 'rtl';
                rtlWrapper.setAttribute('dir', nextDirection);
                rtlWrapper.style.direction = nextDirection;
                rtlWrapper.style.textAlign = nextDirection === 'rtl' ? 'right' : 'left';
                surface.setAttribute('dir', nextDirection);
                directionButton.setAttribute('aria-pressed', nextDirection === 'rtl' ? 'true' : 'false');
                directionButton.classList.toggle('border-indigo-700', nextDirection === 'rtl');
                directionButton.classList.toggle('bg-indigo-700', nextDirection === 'rtl');
                directionButton.classList.toggle('text-white', nextDirection === 'rtl');
                directionButton.classList.toggle('border-cardBorder', nextDirection !== 'rtl');
                directionButton.classList.toggle('bg-white', nextDirection !== 'rtl');
                directionButton.classList.toggle('text-slate-900', nextDirection !== 'rtl');
                editor.querySelector('[data-editor-command="justifyLeft"]')?.setAttribute('aria-pressed', nextDirection === 'ltr' ? 'true' : 'false');
                editor.querySelector('[data-editor-command="justifyRight"]')?.setAttribute('aria-pressed', nextDirection === 'rtl' ? 'true' : 'false');
                sync(editor);
                return;
            }

            const tableButton = event.target.closest('[data-editor-insert-table]');
            if (tableButton && editor.contains(tableButton) && surface) {
                surface.focus();
                document.execCommand('insertHTML', false,
                    '<table><tbody><tr><td>Isi sel</td><td>Isi sel</td></tr><tr><td>Isi sel</td><td>Isi sel</td></tr></tbody></table><p><br></p>');
                sync(editor);
                return;
            }

            const uploadButton = event.target.closest('[data-editor-insert-image]');
            if (uploadButton && editor.contains(uploadButton)) {
                editor.querySelector('[data-editor-image-input]')?.click();
            }
        });

        document.addEventListener('change', async event => {
            if (!(event.target instanceof Element) || !event.target.matches('[data-editor-image-input]') || !host.contains(event.target)) return;
            const imageInput = event.target;
            const editor = imageInput.closest('[data-question-editor]');
            const surface = editor?.querySelector('[data-editor-content]');
            const uploadButton = editor?.querySelector('[data-editor-insert-image]');
            const file = imageInput.files?.[0];
            const uploadUrl = editor?.dataset.uploadUrl;
            if (!file || !editor || !surface) return;
            if (!uploadUrl) {
                setStatus('Simpan soal sebagai Draf dan buka Edit sebelum memasukkan gambar.', true, editor);
                imageInput.value = '';
                return;
            }
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 10 * 1024 * 1024) {
                setStatus('Gunakan JPG, PNG, atau WebP maksimal 10 MB.', true, editor);
                imageInput.value = '';
                return;
            }

            const data = new FormData();
            data.append('file', file);
            data.append('role', 'STEM');
            data.append('sequence', '0');
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            setStatus('Mengunggah gambar dan memasangnya ke versi soal…', false, editor);
            if (uploadButton) uploadButton.disabled = true;
            try {
                const response = await fetch(uploadUrl, {
                    method: 'POST',
                    body: data,
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' }
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok || payload.success !== true || !payload.data?.id) {
                    throw new Error(payload.message || 'Upload gagal (' + response.status + ').');
                }
                surface.focus();
                const safeId = String(payload.data.id).replace(/[^0-9a-f-]/gi, '');
                document.execCommand('insertHTML', false,
                    '<img data-media-id="' + safeId + '" alt="' + String(file.name).replace(/[&<>"']/g, '') + '"><p><br></p>');
                sync(editor);
                setStatus('Gambar berhasil dipasang. Simpan/Perbarui Soal untuk menyimpan posisi gambar.', false, editor);
            } catch (error) {
                setStatus(error.message || 'Gambar gagal diunggah.', true, editor);
            } finally {
                if (uploadButton) uploadButton.disabled = false;
                imageInput.value = '';
            }
        });

        document.addEventListener('paste', event => {
            if (!(event.target instanceof Element) || !event.target.closest('[data-editor-content]') || !host.contains(event.target)) return;
            const editor = event.target.closest('[data-question-editor]');
            const imageInput = editor?.querySelector('[data-editor-image-input]');
            const item = [...(event.clipboardData?.items || [])].find(entry => entry.kind === 'file' && entry.type.startsWith('image/'));
            if (item && editor?.dataset.uploadUrl && imageInput) {
                event.preventDefault();
                const file = item.getAsFile();
                if (file) {
                    const transfer = new DataTransfer();
                    transfer.items.add(file);
                    imageInput.files = transfer.files;
                    imageInput.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
        });

        document.addEventListener('dragover', event => {
            if (event.target instanceof Element && event.target.closest('[data-editor-content]') && host.contains(event.target)) event.preventDefault();
        });

        document.addEventListener('drop', event => {
            if (!(event.target instanceof Element) || !event.target.closest('[data-editor-content]') || !host.contains(event.target)) return;
            const editor = event.target.closest('[data-question-editor]');
            const imageInput = editor?.querySelector('[data-editor-image-input]');
            const file = [...(event.dataTransfer?.files || [])].find(entry => entry.type.startsWith('image/'));
            if (!file || !editor?.dataset.uploadUrl || !imageInput) return;
            event.preventDefault();
            const transfer = new DataTransfer();
            transfer.items.add(file);
            imageInput.files = transfer.files;
            imageInput.dispatchEvent(new Event('change', { bubbles: true }));
        });

        document.addEventListener('submit', event => {
            if (event.target instanceof HTMLFormElement && host.contains(event.target) && event.target.querySelector('[data-editor-stem-sync]')) {
                sync(event.target.querySelector('[data-question-editor]'));
            }
        });
    }

})();
</script>
@endscript

</div>