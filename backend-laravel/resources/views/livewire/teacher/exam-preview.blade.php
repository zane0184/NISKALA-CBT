<div class="space-y-6">
    <div class="bg-white border border-cardBorder rounded-2xl p-6 shadow-sm flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <p class="text-[10px] font-bold tracking-[0.2em] uppercase text-indigo-600">Preview Snapshot Ujian</p>
            <h1 class="text-2xl font-bold text-navy-900 mt-1">{{ $exam->title }}</h1>
            <p class="text-xs text-textSecondary mt-2">Menampilkan salinan soal yang tersimpan pada snapshot ujian, bukan versi terbaru dari Bank Soal.</p>
        </div>
        <a href="{{ route('teacher.exams.index') }}" class="inline-flex items-center justify-center rounded-xl border border-cardBorder px-4 py-2.5 text-xs font-bold text-navy-900 hover:bg-gray-50">Kembali ke Daftar Ujian</a>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div class="bg-white border border-cardBorder rounded-xl p-4">
            <p class="text-[10px] uppercase font-bold tracking-wider text-textSecondary">Jumlah Soal Snapshot</p>
            <p class="text-2xl font-bold text-navy-900 mt-1">{{ $snapshots->count() }}</p>
        </div>
        <div class="bg-white border border-cardBorder rounded-xl p-4">
            <p class="text-[10px] uppercase font-bold tracking-wider text-textSecondary">Durasi</p>
            <p class="text-2xl font-bold text-navy-900 mt-1">{{ (int) ceil(((int) $exam->duration_seconds) / 60) }} menit</p>
        </div>
        <div class="bg-white border border-cardBorder rounded-xl p-4">
            <p class="text-[10px] uppercase font-bold tracking-wider text-textSecondary">Status Ujian</p>
            <p class="text-lg font-bold text-navy-900 mt-2">{{ $exam->status }}</p>
        </div>
    </div>

    @if($snapshots->isEmpty())
        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-6 text-sm text-amber-900">
            Belum ada soal yang tersimpan pada snapshot ujian ini. Periksa kembali pemilihan soal sebelum menerbitkan ujian.
        </div>
    @else
        @php
            $richContent = app(\App\Support\RichQuestionContent::class);
        @endphp
        <div class="space-y-4">
            @foreach($snapshots as $snapshot)
                @php
                    $stemHtml = $richContent->withTeacherImageUrls($snapshot->snapshot_stem ?? '', (string) $exam->id);
                    $inlineIds = $richContent->imageIds($snapshot->snapshot_stem ?? '');
                    $options = is_array($snapshot->snapshot_options) ? $snapshot->snapshot_options : [];
                    foreach ($options as $optionRow) {
                        $inlineIds = array_merge($inlineIds, $richContent->imageIds((string) data_get($optionRow, 'content', '')));
                    }
                    $inlineIds = array_values(array_unique($inlineIds));
                    $mediaRows = is_array($snapshot->snapshot_media) ? $snapshot->snapshot_media : [];
                @endphp

                <article class="bg-white border border-cardBorder rounded-2xl shadow-sm overflow-hidden">
                    <div class="px-5 py-4 border-b border-cardBorder bg-gray-50 flex items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700 font-bold">{{ $loop->iteration }}</span>
                            <div>
                                <h2 class="text-sm font-bold text-navy-900">Soal {{ $loop->iteration }}</h2>
                                <p class="text-[11px] text-textSecondary">{{ strtoupper((string) data_get($snapshot->metadata, 'question_type', 'MC')) }}</p>
                            </div>
                        </div>
                        <span class="text-xs font-bold text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-1.5">{{ number_format((float) $snapshot->points, 2, ',', '.') }} poin</span>
                    </div>

                    <div class="p-5 space-y-4">
                        <div class="prose prose-sm max-w-none text-navy-900 break-words">
                            {!! $stemHtml !!}
                        </div>

                        @foreach($mediaRows as $media)
                            @php
                                $mediaId = (string) data_get($media, 'id', '');
                            @endphp
                            @if($mediaId !== '' && !in_array($mediaId, $inlineIds, true))
                                @if(str_starts_with((string) data_get($media, 'mime_type', ''), 'image/'))
                                    <div class="rounded-xl border border-cardBorder p-3 bg-gray-50">
                                        <img src="{{ route('teacher.exams.media.show', ['exam' => $exam->id, 'media' => $mediaId]) }}" alt="Media soal" loading="lazy" class="max-h-96 max-w-full mx-auto object-contain rounded-lg">
                                    </div>
                                @else
                                    <a href="{{ route('teacher.exams.media.show', ['exam' => $exam->id, 'media' => $mediaId]) }}" target="_blank" rel="noopener noreferrer" class="inline-flex text-sm font-semibold text-indigo-700 underline">Buka lampiran soal</a>
                                @endif
                            @endif
                        @endforeach

                        @if(count($options) > 0)
                            <div class="space-y-2">
                                @foreach($options as $option)
                                    @php
                                        $optionContent = $richContent->withTeacherImageUrls(
                                            (string) data_get($option, 'content', ''),
                                            (string) $exam->id
                                        );
                                    @endphp
                                    <div class="flex gap-3 rounded-xl border border-cardBorder p-3 bg-white">
                                        <span class="font-bold text-sm text-navy-900 shrink-0">{{ data_get($option, 'option_key', chr(65 + $loop->index)) }}.</span>
                                        <div class="min-w-0 flex-1 text-sm text-navy-900">{!! $optionContent !!}</div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
