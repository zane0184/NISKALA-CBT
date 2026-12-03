<?php

namespace App\Support;

final class RichQuestionContent
{
    /**
     * Keep only the small semantic HTML subset emitted by the question editor.
     * Images are references to private tenant media assets, never arbitrary URLs.
     */
    public function sanitize(?string $html): string
    {
        $html = (string) $html;
        $html = preg_replace('~<(script|style|iframe|object|embed|svg|math|form|input|video|audio)[^>]*>.*?</\1\s*>~is', '', $html) ?? '';
        $html = preg_replace('~<(script|style|iframe|object|embed|svg|math|form|input|video|audio)\b[^>]*/?>~is', '', $html) ?? '';

        $allowed = '<p><br><strong><b><em><i><u><s><ul><ol><li><blockquote><h2><h3><sub><sup><span><div><table><thead><tbody><tr><td><th><img>';
        $html = strip_tags($html, $allowed);

        $html = preg_replace_callback('~<([a-z0-9]+)\b([^>]*)>~i', function (array $match): string {
            $tag = strtolower($match[1]);
            $attrs = $match[2];

            if ($tag === 'img') {
                if (!preg_match('~\bdata-media-id\s*=\s*["\']([0-9a-f-]{36})["\']~i', $attrs, $idMatch)) {
                    return '';
                }

                $id = strtolower($idMatch[1]);
                $alt = '';
                if (preg_match('~\balt\s*=\s*["\']([^"\']{0,200})["\']~i', $attrs, $altMatch)) {
                    $alt = htmlspecialchars($altMatch[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }

                return '<img data-media-id="' . $id . '" alt="' . $alt . '">';
            }

            if (in_array($tag, ['p', 'div', 'span', 'h2', 'h3'], true)) {
                $safeAttributes = '';
                if (preg_match('~\bdir\s*=\s*["\'](ltr|rtl|auto)["\']~i', $attrs, $dirMatch)) {
                    $safeAttributes .= ' dir="' . strtolower($dirMatch[1]) . '"';
                }
                $alignment = null;
                if (preg_match('~\bstyle\s*=\s*["\'][^"\']*text-align\s*:\s*(left|center|right)[^"\']*["\']~i', $attrs, $alignMatch)) {
                    $alignment = strtolower($alignMatch[1]);
                } elseif (preg_match('~\balign\s*=\s*["\'](left|center|right)["\']~i', $attrs, $alignMatch)) {
                    $alignment = strtolower($alignMatch[1]);
                }
                if ($alignment !== null) {
                    $safeAttributes .= ' align="' . $alignment . '"';
                }
                return '<' . $tag . $safeAttributes . '>';
            }

            return '<' . $tag . '>';
        }, $html) ?? '';

        // Remove malformed image tags that did not pass the UUID allowlist.
        $html = preg_replace_callback('~<img\\b[^>]*>~i', function (array $match): string {
            return preg_match('~\\bdata-media-id="[0-9a-f-]{36}"~i', $match[0]) ? $match[0] : '';
        }, $html) ?? '';
        return trim($html);
    }

    public function withTeacherImageUrls(?string $html, ?string $examId = null): string
    {
        $safe = $this->sanitize($html);

        return preg_replace_callback('~<img data-media-id="([0-9a-f-]{36})" alt="([^"]*)">~i', function (array $match) use ($examId): string {
            $mediaId = strtolower($match[1]);
            $url = $examId !== null
                ? route('teacher.exams.media.show', ['exam' => $examId, 'media' => $mediaId])
                : route('teacher.questions.media.show', ['media' => $mediaId]);

            return '<img src="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '" data-media-id="' . $mediaId . '" alt="' . $match[2] . '">';
        }, $safe) ?? '';
    }

    /** Extract UUIDs of inline image references for ownership checks. */
    public function imageIds(string $html): array
    {
        preg_match_all('~\bdata-media-id\s*=\s*["\']([0-9a-f-]{36})["\']~i', $html, $matches);
        return array_values(array_unique(array_map('strtolower', $matches[1] ?? [])));
    }
}
