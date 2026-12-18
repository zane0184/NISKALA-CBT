@props(['blocks' => [], 'optionTexts' => [], 'mediaRoute' => 'teacher.questions.media.show', 'mediaRouteParameters' => [], 'direction' => 'auto'])
<div dir="ltr" class="docx-render-blocks break-words [overflow-wrap:anywhere]" style="direction: {{ in_array($direction, ['rtl', 'ltr'], true) ? $direction : 'auto' }} !important; unicode-bidi: plaintext; text-align: {{ $direction === 'rtl' ? 'right' : 'left' }} !important; align-self: stretch !important; justify-content: flex-start !important; width: 100% !important; display: flex !important; flex-direction: column !important; gap: .375rem !important; min-height: 0 !important;">
    <style>
        .docx-render-blocks { text-align: left !important; }
        .docx-render-blocks > p,
        .docx-render-blocks > div,
        .docx-render-blocks p,
        .docx-render-blocks div,
        .docx-render-blocks span {
            unicode-bidi: plaintext !important;
            text-align: start !important;
            align-self: stretch !important;
            justify-content: flex-start !important;
            width: 100% !important;
            max-width: 100% !important;
            margin: 0 !important;
            line-height: 1.45 !important;
            min-height: 0 !important;
        }
        .docx-render-blocks > p:empty { display: none !important; }
        .docx-render-blocks img { display: block !important; float: none !important; margin: .25rem 0 !important; max-height: 180px !important; width: auto !important; }
    </style>
    @php
        $normalizedOptionTexts = array_values(array_unique(array_filter(array_map(function ($optionText) {
            $optionText = html_entity_decode(strip_tags((string) $optionText), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $optionText = preg_replace('/^\\s*[A-E]\\s*[.)=:]\\s*/iu', '', $optionText) ?? $optionText;
            $optionText = preg_replace('/[\\s\\p{Z}]+/u', ' ', trim($optionText)) ?? trim($optionText);
            return trim(mb_strtolower($optionText), " \\t\\n\\r\\0\\x0B.,;:");
        }, $optionTexts))));
        foreach ($blocks as &$candidateBlock) {
            if (!is_array($candidateBlock) || ($candidateBlock['type'] ?? null) !== 'paragraph') {
                continue;
            }
            $candidateText = implode('', array_map(
                fn ($run): string => is_array($run) && ($run['type'] ?? null) === 'text' ? (string) ($run['text'] ?? '') : '',
                $candidateBlock['runs'] ?? []
            ));
            $candidateText = preg_replace('/^\\s*[A-E]\\s*[.)=:]\\s*/iu', '', $candidateText) ?? $candidateText;
            $candidateText = preg_replace('/[\\s\\p{Z}]+/u', ' ', trim($candidateText)) ?? trim($candidateText);
            $candidateText = trim(mb_strtolower($candidateText), " \\t\\n\\r\\0\\x0B.,;:");
            if ($candidateText !== '' && in_array($candidateText, $normalizedOptionTexts, true)) {
                $candidateBlock['runs'] = array_values(array_filter(
                    $candidateBlock['runs'] ?? [],
                    fn ($run): bool => !is_array($run) || ($run['type'] ?? null) !== 'text'
                ));
            }
        }
        unset($candidateBlock);
        $hasSeenQuestionText = false;
        $blocks = array_values(array_filter($blocks, function ($block) {
            if (!is_array($block) || ($block['type'] ?? null) !== 'paragraph') {
                return false;
            }
            foreach (($block['runs'] ?? []) as $run) {
                if (is_array($run) && (($run['type'] ?? null) === 'image'
                    || (($run['type'] ?? null) === 'text' && trim((string) ($run['text'] ?? '')) !== ''))) {
                    return true;
                }
            }
            return false;
        }));
    @endphp
    @foreach($blocks as $block)
        @if(is_array($block) && ($block['type'] ?? null) === 'paragraph')
            @php
                $runs = is_array($block['runs'] ?? null) ? $block['runs'] : [];
                $normalizedRuns = [];
                foreach ($runs as $candidateRun) {
                    if (!is_array($candidateRun)) {
                        continue;
                    }
                    if (($candidateRun['type'] ?? null) === 'text') {
                        $candidateRun['text'] = preg_replace('/\\R{2,}/u', "\n", (string) ($candidateRun['text'] ?? '')) ?? (string) ($candidateRun['text'] ?? '');
                        if (trim($candidateRun['text']) === '') {
                            continue;
                        }
                    }
                    if (($candidateRun['type'] ?? null) === 'break'
                        && (($normalizedRuns[array_key_last($normalizedRuns)]['type'] ?? null) === 'break')) {
                        continue;
                    }
                    $normalizedRuns[] = $candidateRun;
                }
                $runs = $normalizedRuns;
                $blockDirection = in_array($block['dir'] ?? null, ['rtl', 'ltr'], true)
                    ? $block['dir']
                    : (in_array($direction, ['rtl', 'ltr'], true) ? $direction : 'ltr');
            @endphp
            <p class="whitespace-pre-wrap leading-relaxed" dir="{{ $blockDirection }}" style="direction: {{ $blockDirection }} !important; unicode-bidi: plaintext; text-align: {{ $blockDirection === 'rtl' ? 'right' : 'left' }} !important; align-self: stretch !important; justify-content: flex-start !important; width: 100% !important; margin: 0 !important;">
                @foreach($runs as $run)
                    @if(is_array($run) && ($run['type'] ?? null) === 'text')
                        @php
                            $runText = (string) ($run['text'] ?? '');
                            if (!$hasSeenQuestionText && trim($runText) !== '') {
                                $runText = preg_replace('/^\\s*(?:SOAL\\s*\\d+\\s*[\\.\\):\\-]?\\s*)?[\\(\\[]\\s*(?:PG|PGK|B\\s*\\/\\s*S|BS|ISIAN|URAIAN|MENJODOHKAN)[^\\)\\]]*[\\)\\]]\\s*/iu', '', $runText);
                                $hasSeenQuestionText = true;
                            }
                            $runText = preg_replace('/\\s*KUNCI\\s*:\\s*.*$/iu', '', $runText);
                        @endphp
                        @php($runDirection = in_array($run['dir'] ?? null, ['rtl', 'ltr'], true) ? $run['dir'] : null)
                        @php($runLanguage = isset($run['lang']) && preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/D', (string) $run['lang']) === 1 ? $run['lang'] : null)
                        @if(!empty($run['bold']))<strong>@endif
                        @if(!empty($run['italic']))<em>@endif
                        @if(!empty($run['underline']))<u>@endif
                        <span dir="{{ $runDirection ?? $blockDirection }}" style="unicode-bidi: plaintext; direction: {{ $runDirection ?? $blockDirection }} !important; text-align: {{ ($runDirection ?? $blockDirection) === 'rtl' ? 'right' : 'left' }} !important;" @if($runLanguage) lang="{{ $runLanguage }}" @endif>{{ $runText }}</span>
                        @if(!empty($run['underline']))</u>@endif
                        @if(!empty($run['italic']))</em>@endif
                        @if(!empty($run['bold']))</strong>@endif
                    @elseif(is_array($run) && ($run['type'] ?? null) === 'break')
                        <br>
                    @elseif(is_array($run) && ($run['type'] ?? null) === 'image')
                        @php($mediaId = strtolower((string) ($run['media_id'] ?? '')))
                        @if(preg_match('/^[0-9a-f-]{36}$/', $mediaId) === 1)
                            <img src="{{ route($mediaRoute, $mediaRouteParameters + ['media' => $mediaId]) }}" alt="{{ (string) ($run['alt'] ?? 'Ilustrasi soal') }}" loading="lazy" decoding="async" class="my-2 inline-block h-auto max-h-80 max-w-full rounded-lg object-contain align-middle">
                        @endif
                    @endif
                @endforeach
            </p>
        @endif
    @endforeach
</div>
