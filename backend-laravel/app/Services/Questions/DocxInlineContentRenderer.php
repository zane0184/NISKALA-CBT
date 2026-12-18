<?php

namespace App\Services\Questions;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;

/**
 * Converts the deliberately small, safe DOCX paragraph subset into a structured
 * render model. Raw OOXML is never returned to the browser.
 */
final class DocxInlineContentRenderer
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const C = 'http://schemas.openxmlformats.org/drawingml/2006/chart';
    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const V = 'urn:schemas-microsoft-com:vml';
    private const M = 'http://schemas.openxmlformats.org/officeDocument/2006/math';

    /** @return array<int, array<string, mixed>> */
    public function render(array $sourceBlocks): array
    {
        $rendered = [];
        foreach ($sourceBlocks as $sourceBlock) {
            if (!is_array($sourceBlock) || !in_array(($sourceBlock['type'] ?? null), ['DOCX_PARAGRAPH', 'DOCX_TABLE', 'DOCX_CHART', 'DOCX_DIAGRAM', 'DOCX_MATH'], true)) {
                continue;
            }
            $xml = (string) ($sourceBlock['source_xml'] ?? '');
            if ($xml === '' || strlen($xml) > 256 * 1024) {
                continue;
            }
            if (preg_match('/<(?:[A-Za-z0-9_]+:)?tbl\\b/i', $xml) === 1) {
                $tableBlock = $this->renderTable($xml);
                if ($tableBlock !== null) { $rendered[] = $tableBlock; continue; }
            }
            $block = $this->renderParagraph($xml, $sourceBlock['inline_media'] ?? []);
            if ($block !== null) {
                $rendered[] = $block;
            } elseif (in_array($sourceBlock['type'] ?? null, ['DOCX_CHART', 'DOCX_DIAGRAM', 'DOCX_MATH'], true)) {
                $label = ($sourceBlock['type'] ?? null) === 'DOCX_MATH' ? '[Rumus]' : '[Diagram/chart]';
                $previous = libxml_use_internal_errors(true);
                try {
                    $fallbackDocument = new DOMDocument('1.0', 'UTF-8');
                    $fallbackXml = '<root xmlns:w="'.self::W.'" xmlns:a="'.self::A.'" xmlns:c="'.self::C.'" xmlns:r="'.self::R.'" xmlns:m="'.self::M.'" xmlns:mathml="http://www.w3.org/1998/Math/MathML">'.$xml.'</root>';
                    $text = $fallbackDocument->loadXML($fallbackXml, LIBXML_NONET | LIBXML_NOBLANKS)
                        ? trim(preg_replace('/\\s+/u', ' ', $fallbackDocument->documentElement?->textContent ?? '') ?? '')
                        : '';
                    $rendered[] = ['type' => 'paragraph', 'dir' => 'auto', 'runs' => [['type' => 'text', 'text' => $label.' '.($text !== '' ? $text : 'konten tersimpan; representasi visual tidak tersedia')]]];
                } finally {
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                }
            }
        }
        return $rendered;
    }

    private function renderTable(string $xml): ?array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) throw new RuntimeException('Deklarasi XML tidak diizinkan pada konten soal.');
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            if (!$document->loadXML('<root xmlns:w="'.self::W.'" xmlns:a="'.self::A.'" xmlns:c="'.self::C.'" xmlns:r="'.self::R.'" xmlns:v="'.self::V.'" xmlns:m="'.self::M.'" xmlns:mathml="http://www.w3.org/1998/Math/MathML">'.$xml.'</root>', LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) return null;
            $xpath = new DOMXPath($document); $xpath->registerNamespace('w', self::W);
            $table = $xpath->query('/root/w:tbl')->item(0);
            if (!$table instanceof DOMElement) return null;
            $rows = [];
            foreach ($xpath->query('./w:tr', $table) as $row) {
                $cells = [];
                foreach ($xpath->query('./w:tc', $row) as $cell) $cells[] = trim(preg_replace('/\\s+/u', ' ', $cell->textContent) ?? $cell->textContent);
                if ($cells !== []) $rows[] = implode(' | ', $cells);
            }
            return ['type' => 'paragraph', 'dir' => 'auto', 'runs' => [['type' => 'text', 'text' => "Tabel:\n".($rows === [] ? '[Isi tabel tidak dapat dibaca]' : implode("\n", $rows))]]];
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }

    private function renderParagraph(string $xml, array $inlineMedia): ?array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('Deklarasi XML tidak diizinkan pada konten soal.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<root xmlns:w="' . self::W . '" xmlns:a="' . self::A . '" xmlns:c="' . self::C . '" xmlns:r="' . self::R . '" xmlns:v="' . self::V . '" xmlns:m="' . self::M . '" xmlns:mathml="http://www.w3.org/1998/Math/MathML">' . $xml . '</root>';
            if (!$document->loadXML($wrapped, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw new RuntimeException('Paragraf DOCX tidak dapat dibaca.');
            }
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', self::W);
            $xpath->registerNamespace('a', self::A);
            $xpath->registerNamespace('c', self::C);
            $xpath->registerNamespace('r', self::R);
            $xpath->registerNamespace('v', self::V);
            $paragraph = $xpath->query('/root/w:p')->item(0);
            if (!$paragraph instanceof DOMElement) {
                return null;
            }
            $mediaMap = [];
            foreach ($inlineMedia as $entry) {
                if (!is_array($entry)) continue;
                $rid = (string) ($entry['relationship_id'] ?? '');
                $id = strtolower((string) ($entry['media_asset_id'] ?? ''));
                if ($rid !== '' && preg_match('/^[0-9a-f-]{36}$/', $id)) $mediaMap[$rid] = $id;
            }
            $runs = [];
            $this->walk($paragraph, $xpath, $mediaMap, $runs, []);
            $properties = $xpath->query('./w:pPr', $paragraph)->item(0);
            $bidi = $properties instanceof DOMElement ? $xpath->query('./w:bidi', $properties)->item(0) : null;
            $bidiValue = $bidi instanceof DOMElement ? strtolower((string) $bidi->getAttributeNS(self::W, 'val')) : null;
            $hasWordRtl = $bidi instanceof DOMElement && in_array($bidiValue, ['', '1', 'true', 'on', 'yes'], true);
            // Word files often omit w:bidi even when the paragraph contains Arabic.
            // Mirror the parser's Unicode fallback so imported Arabic renders RTL.
            $hasRtlScript = preg_match('/[\\x{0590}-\\x{08FF}]/u', $paragraph->textContent) === 1;
            $direction = ($hasWordRtl || $hasRtlScript) ? 'rtl' : 'auto';
            $alignment = null;
            $jc = $properties instanceof DOMElement ? $xpath->query('./w:jc', $properties)->item(0) : null;
            if ($jc instanceof DOMElement) {
                $value = strtolower((string) $jc->getAttributeNS(self::W, 'val'));
                $alignment = match ($value) {
                    'left' => 'left', 'right' => 'right', 'center' => 'center',
                    'both', 'justify', 'distribute', 'thai-distribute' => 'justify',
                    default => null,
                };
            }
            $block = ['type' => 'paragraph', 'dir' => $direction, 'runs' => $runs];
            if ($alignment !== null) $block['align'] = $alignment;
            return $block;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function walk(DOMNode $node, DOMXPath $xpath, array $mediaMap, array &$runs, array $format): void
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            if ($child->namespaceURI === self::W && $child->localName === 'rPr') continue;
            if ($child->namespaceURI === self::W && $child->localName === 't') {
                $runFormat = $format;
                if (!isset($runFormat['dir']) && preg_match('/[\\x{0590}-\\x{08FF}]/u', $child->textContent) === 1) $runFormat['dir'] = 'rtl';
                $this->appendText($runs, $child->textContent, $runFormat);
                continue;
            }
            if ($child->namespaceURI === self::W && $child->localName === 'tab') {
                $this->appendText($runs, "\t", $format);
                continue;
            }
            if ($child->namespaceURI === self::W && $child->localName === 'br') {
                $runs[] = ['type' => 'break'];
                continue;
            }
            if (in_array($child->localName, ['oMath', 'math'], true) && (str_contains((string) $child->namespaceURI, 'math') || str_contains((string) $child->namespaceURI, 'officeDocument'))) {
                $formula = trim(preg_replace('/\\s+/u', ' ', $child->textContent) ?? $child->textContent);
                if ($formula !== '') $this->appendText($runs, '[Rumus] '.$formula, $format);
                continue;
            }
            if (($child->namespaceURI === self::W && in_array($child->localName, ['drawing', 'pict'], true))) {
                $relationshipId = null;
                $attribute = $xpath->query('.//a:blip/@r:embed | .//a:blip/@r:link | .//v:imagedata/@r:id | .//c:chart/@r:id', $child)->item(0);
                if ($attribute) $relationshipId = (string) $attribute->nodeValue;
                $mediaId = $relationshipId !== null ? ($mediaMap[$relationshipId] ?? null) : null;
                if ($mediaId !== null) $runs[] = ['type' => 'image', 'media_id' => $mediaId, 'alt' => 'Ilustrasi soal'];
                else {
                    $diagramText = trim(implode(' ', array_map(static fn ($node): string => trim((string) $node->nodeValue), iterator_to_array($xpath->query('.//a:t | .//c:v', $child)))));
                    $this->appendText($runs, $diagramText !== '' ? '[Diagram/chart] '.$diagramText : '[Diagram/chart tersimpan; pratinjau grafis tidak tersedia]', $format);
                }
                continue;
            }
            $nextFormat = $format;
            if ($child->namespaceURI === self::W && $child->localName === 'r') {
                $rPr = $xpath->query('./w:rPr', $child)->item(0);
                if ($rPr instanceof DOMElement) {
                    $nextFormat['bold'] = $xpath->query('./w:b[not(@w:val="0")]', $rPr)->length > 0 || $xpath->query('./w:bCs[not(@w:val="0")]', $rPr)->length > 0;
                    $nextFormat['italic'] = $xpath->query('./w:i[not(@w:val="0")]', $rPr)->length > 0 || $xpath->query('./w:iCs[not(@w:val="0")]', $rPr)->length > 0;
                    $nextFormat['underline'] = $xpath->query('./w:u[not(@w:val="none")]', $rPr)->length > 0;
                    $rtl = $xpath->query('./w:rtl', $rPr)->item(0);
                    if ($rtl instanceof DOMElement) {
                        $rtlValue = strtolower((string) $rtl->getAttributeNS(self::W, 'val'));
                        if (in_array($rtlValue, ['0', 'false', 'off', 'no'], true)) {
                            $nextFormat['dir'] = 'ltr';
                        } elseif (in_array($rtlValue, ['', '1', 'true', 'on', 'yes'], true)) {
                            $nextFormat['dir'] = 'rtl';
                        }
                    }
                    $language = $xpath->query('./w:lang', $rPr)->item(0);
                    if ($language instanceof DOMElement) {
                        $languageValue = (string) ($language->getAttributeNS(self::W, 'val') ?: $language->getAttributeNS(self::W, 'bidi'));
                        if (preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/D', $languageValue) === 1) $nextFormat['lang'] = $languageValue;
                    }
                }
            }
            $this->walk($child, $xpath, $mediaMap, $runs, $nextFormat);
        }
    }

    private function appendText(array &$runs, string $text, array $format): void
    {
        if ($text === '') return;
        $run = ['type' => 'text', 'text' => $text];
        foreach (['bold', 'italic', 'underline'] as $key) if (!empty($format[$key])) $run[$key] = true;
        if (in_array($format['dir'] ?? null, ['rtl', 'ltr'], true)) $run['dir'] = $format['dir'];
        if (isset($format['lang']) && preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/D', (string) $format['lang']) === 1) $run['lang'] = $format['lang'];
        $lastIndex = array_key_last($runs);
        if ($lastIndex !== null && ($runs[$lastIndex]['type'] ?? null) === 'text') {
            $same = true;
            foreach (['bold', 'italic', 'underline', 'dir', 'lang'] as $key) {
                if (($runs[$lastIndex][$key] ?? null) !== ($run[$key] ?? null)) $same = false;
            }
            if ($same) { $runs[$lastIndex]['text'] .= $text; return; }
        }
        $runs[] = $run;
    }
}
