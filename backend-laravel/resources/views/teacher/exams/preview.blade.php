<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Preview Soal — {{ $exam->title }}</title>
    <style>
        :root{color-scheme:light;--ink:#172536;--muted:#64748b;--line:#e2e8f0;--surface:#fff;--canvas:#f4f7f6;--accent:#2563eb}
        *{box-sizing:border-box}body{margin:0;background:var(--canvas);color:var(--ink);font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
        .wrap{max-width:1050px;margin:0 auto;padding:28px 18px 48px}.panel,.question,.stat{background:var(--surface);border:1px solid var(--line);border-radius:16px;box-shadow:0 2px 8px #0f172a08}
        .panel{padding:24px}.top{display:flex;align-items:flex-start;justify-content:space-between;gap:18px}.eyebrow{font-size:11px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#2563eb}
        h1{font-size:26px;line-height:1.25;margin:7px 0 8px}.muted{color:var(--muted);font-size:14px;line-height:1.6}
        .back{display:inline-flex;text-decoration:none;color:#172536;border:1px solid var(--line);padding:10px 14px;border-radius:10px;font-size:13px;font-weight:700;white-space:nowrap}
        .stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:16px 0}.stat{padding:15px}.stat small{display:block;color:var(--muted);font-size:11px;font-weight:800;text-transform:uppercase}.stat strong{display:block;margin-top:5px;font-size:22px}
        .instruction{margin-top:18px;padding:14px;border-radius:12px;background:#f8fafc;border:1px solid var(--line);font-size:14px;white-space:pre-line}
        .stack{display:grid;gap:14px}.question{overflow:hidden}.qhead{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px;background:#f8fafc;border-bottom:1px solid var(--line)}
        .qnumber{display:flex;align-items:center;gap:12px;font-weight:800}.num{width:36px;height:36px;display:grid;place-items:center;border-radius:10px;background:#e0eaff;color:#1d4ed8}
        .points{font-size:12px;font-weight:800;color:#047857;background:#ecfdf5;border:1px solid #d1fae5;padding:6px 10px;border-radius:8px;white-space:nowrap}
        .qbody{padding:20px}.content{font-size:15px;line-height:1.75;overflow-wrap:anywhere}.content img{display:block;max-width:100%;height:auto;margin:14px auto;border-radius:10px}.content table{width:100%;border-collapse:collapse;margin:12px 0}.content td,.content th{border:1px solid #cbd5e1;padding:7px}
        .options{display:grid;gap:9px;margin-top:18px}.option{display:flex;gap:12px;padding:12px;border:1px solid var(--line);border-radius:11px;font-size:14px;line-height:1.6}.okey{font-weight:800;min-width:22px}
        .empty{padding:22px;border-radius:14px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:14px}.footer{text-align:center;color:var(--muted);font-size:12px;margin:22px 0 0}
        @media(max-width:640px){.wrap{padding:14px 10px 30px}.panel{padding:17px}.top{display:block}.back{margin-top:12px}h1{font-size:22px}.stats{grid-template-columns:1fr}.qbody{padding:15px}}
    </style>
</head>
<body>
<main class="wrap">
    <section class="panel">
        <div class="top">
            <div>
                <div class="eyebrow">Preview Soal Ujian</div>
                <h1>{{ $exam->title }}</h1>
                <div class="muted">Menampilkan salinan soal yang tersimpan pada snapshot ujian. Perubahan Bank Soal tidak mengubah snapshot ini.</div>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
                <a class="back" href="{{ route('teacher.exams.export.docx', ['exam' => $exam->id]) }}">Export Word (.docx)</a>
                <a class="back" href="{{ route('teacher.exams.index') }}">Kembali ke daftar ujian</a>
            </div>
        </div>
        @if($exam->instructions)
            <div class="instruction"><strong>Petunjuk Ujian</strong><br>{{ $exam->instructions }}</div>
        @endif
    </section>

    <section class="stats">
        <div class="stat"><small>Jumlah soal</small><strong>{{ $snapshots->count() }}</strong></div>
        <div class="stat"><small>Durasi</small><strong>{{ (int) ceil(((int) $exam->duration_seconds) / 60) }} menit</strong></div>
        <div class="stat"><small>Status</small><strong>{{ $exam->status }}</strong></div>
    </section>

    @if($snapshots->isEmpty())
        <div class="empty">Belum ada soal pada snapshot ujian ini. Periksa pemilihan soal sebelum menerbitkan ujian.</div>
    @else
        <section class="stack">
            @foreach($snapshots as $snapshot)
                @php
                    // Remove a leading option key only from the option body: the
                    // visible badge below remains the single source of the label.
                    $stripOptionPrefix = static function (string $text, string $key): string {
                        $label = preg_quote(trim($key), '/');
                        return preg_replace('/^\\s*'.$label.'\\s*[.)=:]\\s*/iu', '', $text, 1) ?? $text;
                    };
                    $stemSource = (string) ($snapshot->snapshot_stem ?? '');
                    $stemHtml = $richContent->withTeacherImageUrls($stemSource, (string) $exam->id);
                    $inlineIds = array_map('strtolower', $richContent->imageIds($stemSource));
                    $stemBlocks = app(\App\Services\Questions\DocxInlineContentRenderer::class)->render(
                        (array) data_get($snapshot->metadata, 'rich_content.inline_content_blocks', [])
                    );
                    foreach ($stemBlocks as $block) {
                        foreach ((array) data_get($block, 'runs', []) as $run) {
                            if (is_array($run) && ($run['type'] ?? null) === 'image' && is_string($run['media_id'] ?? null)) {
                                $inlineIds[] = strtolower($run['media_id']);
                            }
                        }
                    }
                    $options = is_array($snapshot->snapshot_options) ? $snapshot->snapshot_options : [];
                    $optionBlocksByIndex = [];
                    foreach ($options as $optionIndex => $optionRow) {
                        $inlineIds = array_merge($inlineIds, array_map('strtolower', $richContent->imageIds((string) data_get($optionRow, 'content', ''))));
                        $optionBlocksByIndex[$optionIndex] = app(\App\Services\Questions\DocxInlineContentRenderer::class)->render(
                            (array) data_get($optionRow, 'metadata.inline_content_blocks', [])
                        );
                        foreach ($optionBlocksByIndex[$optionIndex] as $block) {
                            foreach ((array) data_get($block, 'runs', []) as $run) {
                                if (is_array($run) && ($run['type'] ?? null) === 'image' && is_string($run['media_id'] ?? null)) {
                                    $inlineIds[] = strtolower($run['media_id']);
                                }
                            }
                        }
                    }
                    $inlineIds = array_values(array_unique(array_filter($inlineIds, fn ($id) => is_string($id) && $id !== '')));
                    $mediaRows = is_array($snapshot->snapshot_media) ? $snapshot->snapshot_media : [];
                @endphp
                <article class="question">
                    <header class="qhead">
                        <div class="qnumber"><span class="num">{{ $loop->iteration }}</span><span>Soal {{ $loop->iteration }}</span></div>
                        <span class="points">{{ number_format((float) $snapshot->points, 2, ',', '.') }} poin</span>
                    </header>
                    <div class="qbody">
                        <div class="content">
                            @if($stemBlocks !== [])
                                <x-questions.docx-render-blocks :blocks="$stemBlocks" media-route="teacher.exams.media.show" :media-route-parameters="['exam' => $exam->id]" :direction="data_get($snapshot->metadata, 'rich_content.text_direction', 'auto')" />
                            @else
                                {!! $stemHtml !!}
                            @endif
                        </div>
                        @foreach($mediaRows as $media)
                            @php
                                $mediaId = (string) data_get($media, 'id', '');
                            @endphp
                            @if($mediaId !== '' && !in_array(strtolower($mediaId), $inlineIds, true))
                                @if(str_starts_with((string) data_get($media, 'mime_type', ''), 'image/'))
                                    <div class="content"><img src="{{ route('teacher.exams.media.show', ['exam' => $exam->id, 'media' => $mediaId]) }}" alt="Lampiran soal" loading="lazy"></div>
                                @else
                                    <p><a href="{{ route('teacher.exams.media.show', ['exam' => $exam->id, 'media' => $mediaId]) }}" target="_blank" rel="noopener noreferrer">Buka lampiran soal</a></p>
                                @endif
                            @endif
                        @endforeach
                        @if(count($options) > 0)
                            <div class="options">
                                @foreach($options as $option)
                                    @php
                                        $optionSource = (string) data_get($option, 'content', '');
                                        $optionHtml = $richContent->withTeacherImageUrls($optionSource, (string) $exam->id);
                                        $optionBlocks = $optionBlocksByIndex[$loop->index] ?? [];
                                        $optionKey = (string) data_get($option, 'option_key', chr(65 + $loop->index));

                                        // Structured DOCX blocks: edit only the first text run.
                                        // Image runs, paragraph direction, tables and formulas stay intact.
                                        $prefixRemoved = false;
                                        foreach ($optionBlocks as &$optionBlock) {
                                            if ($prefixRemoved || !is_array($optionBlock) || ($optionBlock['type'] ?? null) !== 'paragraph') {
                                                continue;
                                            }
                                            foreach (($optionBlock['runs'] ?? []) as $runIndex => $optionRun) {
                                                if (!is_array($optionRun) || ($optionRun['type'] ?? null) !== 'text') {
                                                    continue;
                                                }
                                                $runText = (string) ($optionRun['text'] ?? '');
                                                if (trim($runText) === '') {
                                                    continue;
                                                }
                                                $cleanText = $stripOptionPrefix($runText, $optionKey);
                                                $optionBlock['runs'][$runIndex]['text'] = $cleanText;
                                                $prefixRemoved = $cleanText !== $runText;
                                                break;
                                            }
                                        }
                                        unset($optionBlock);

                                        // HTML fallback: preserve the original markup and remove the
                                        // prefix from its first text node only.
                                        if (!$prefixRemoved && $optionHtml !== '') {
                                            $previousLibxmlState = libxml_use_internal_errors(true);
                                            $optionDocument = new \\DOMDocument('1.0', 'UTF-8');
                                            $optionDocument->loadHTML('<?xml encoding="UTF-8"><div>'.$optionHtml.'</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
                                            $optionXPath = new \\DOMXPath($optionDocument);
                                            $firstTextNode = $optionXPath->query('//text()[normalize-space(.) != ""]')->item(0);
                                            if ($firstTextNode instanceof \\DOMText) {
                                                $firstTextNode->nodeValue = $stripOptionPrefix($firstTextNode->nodeValue, $optionKey);
                                            }
                                            $container = $optionXPath->query('//div')->item(0);
                                            if ($container instanceof \\DOMElement) {
                                                $optionHtml = '';
                                                foreach ($container->childNodes as $childNode) {
                                                    $optionHtml .= $optionDocument->saveHTML($childNode);
                                                }
                                            }
                                            libxml_clear_errors();
                                            libxml_use_internal_errors($previousLibxmlState);
                                        }
                                    @endphp
                                    <div class="option"><span class="okey">{{ $optionKey }}.</span><div class="content">
                                        @if($optionBlocks !== [])
                                            <x-questions.docx-render-blocks :blocks="$optionBlocks" media-route="teacher.exams.media.show" :media-route-parameters="['exam' => $exam->id]" />
                                        @else
                                            {!! $optionHtml !!}
                                        @endif
                                    </div></div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </section>
    @endif
    <p class="footer">Preview khusus Guru. Kunci jawaban tidak ditampilkan.</p>
</main>
</body>
</html>
