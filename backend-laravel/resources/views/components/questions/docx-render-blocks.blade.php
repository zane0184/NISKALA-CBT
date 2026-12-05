@props(['blocks' => [], 'mediaRoute' => 'teacher.questions.media.show', 'mediaRouteParameters' => [], 'direction' => 'auto'])
<div dir="{{ in_array($direction, ['ltr', 'rtl'], true) ? $direction : 'auto' }}" class="space-y-2 break-words [overflow-wrap:anywhere]">
    @foreach($blocks as $block)
        @if(is_array($block) && ($block['type'] ?? null) === 'paragraph')
            @php($alignment = in_array($block['align'] ?? null, ['left', 'right', 'center', 'justify'], true) ? $block['align'] : null)
            <p class="whitespace-pre-wrap leading-relaxed" dir="{{ in_array($block['dir'] ?? 'auto', ['ltr', 'rtl'], true) ? $block['dir'] : 'auto' }}" @if($alignment) style="text-align: {{ $alignment }}" @endif>
                @foreach(($block['runs'] ?? []) as $run)
                    @if(is_array($run) && ($run['type'] ?? null) === 'text')
                        @php($runDirection = in_array($run['dir'] ?? null, ['rtl', 'ltr'], true) ? $run['dir'] : null)
                        @php($runLanguage = isset($run['lang']) && preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/D', (string) $run['lang']) === 1 ? $run['lang'] : null)
                        @if(!empty($run['bold']))<strong>@endif
                        @if(!empty($run['italic']))<em>@endif
                        @if(!empty($run['underline']))<u>@endif
                        <span @if($runDirection) dir="{{ $runDirection }}" style="unicode-bidi: isolate;" @endif @if($runLanguage) lang="{{ $runLanguage }}" @endif>{{ (string) ($run['text'] ?? '') }}</span>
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
