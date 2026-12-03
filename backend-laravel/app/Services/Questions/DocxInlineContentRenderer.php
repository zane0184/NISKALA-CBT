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
    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const V = 'urn:schemas-microsoft-com:vml';

    /** @return array<int, array<string, mixed>> */
    public function render(array $sourceBlocks): array
    {
        $rendered = [];
        foreach ($sourceBlocks as $sourceBlock) {
            if (!is_array($sourceBlock) || ($sourceBlock['type'] ?? null) !== 'DOCX_PARAGRAPH') {
                continue;
            }
            $xml = (string) ($sourceBlock['source_xml'] ?? '');
            if ($xml === '' || strlen($xml) > 256 * 1024) {
                continue;
            }
            $block = $this->renderParagraph($xml, $sourceBlock['inline_media'] ?? []);
            if ($block !== null) {
                $rendered[] = $block;
            }
        }
        return $rendered;
    }

    private function renderParagraph(string $xml, array $inlineMedia): ?array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('Deklarasi XML tidak diizinkan pada konten soal.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<root xmlns:w="' . self::W . '" xmlns:a="' . self::A . '" xmlns:r="' . self::R . '" xmlns:v="' . self::V . '">' . $xml . '</root>';
            if (!$document->loadXML($wrapped, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw new RuntimeException('Paragraf DOCX tidak dapat dibaca.');
            }
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', self::W);
            $xpath->registerNamespace('a', self::A);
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
            $hasWordRtl = $properties instanceof DOMElement
                && $xpath->query('./w:bidi[not(@w:val="0") and not(@w:val="false")]', $properties)->length > 0;
            // Word files often omit w:bidi even when the paragraph contains Arabic.
            // Mirror the parser's Unicode fallback so imported Arabic renders RTL.
            $hasRtlScript = preg_match('/[\x{0590}-\x{08FF}]/u', $paragraph->textContent) === 1;
            $direction = ($hasWordRtl || $hasRtlScript) ? 'rtl' : 'auto';
            return ['type' => 'paragraph', 'dir' => $direction, 'runs' => $runs];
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
                $this->appendText($runs, $child->textContent, $format);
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
            if (($child->namespaceURI === self::W && in_array($child->localName, ['drawing', 'pict'], true))) {
                $relationshipId = null;
                $attribute = $xpath->query('.//a:blip/@r:embed | .//a:blip/@r:link | .//v:imagedata/@r:id', $child)->item(0);
                if ($attribute) $relationshipId = (string) $attribute->nodeValue;
                $mediaId = $relationshipId !== null ? ($mediaMap[$relationshipId] ?? null) : null;
                if ($mediaId !== null) $runs[] = ['type' => 'image', 'media_id' => $mediaId, 'alt' => 'Ilustrasi soal'];
                continue;
            }
            $nextFormat = $format;
            if ($child->namespaceURI === self::W && $child->localName === 'r') {
                $rPr = $xpath->query('./w:rPr', $child)->item(0);
                if ($rPr instanceof DOMElement) {
                    $nextFormat['bold'] = $xpath->query('./w:b[not(@w:val="0")]', $rPr)->length > 0 || $xpath->query('./w:bCs[not(@w:val="0")]', $rPr)->length > 0;
                    $nextFormat['italic'] = $xpath->query('./w:i[not(@w:val="0")]', $rPr)->length > 0 || $xpath->query('./w:iCs[not(@w:val="0")]', $rPr)->length > 0;
                    $nextFormat['underline'] = $xpath->query('./w:u[not(@w:val="none")]', $rPr)->length > 0;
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
        $lastIndex = array_key_last($runs);
        if ($lastIndex !== null && ($runs[$lastIndex]['type'] ?? null) === 'text') {
            $same = true;
            foreach (['bold', 'italic', 'underline'] as $key) {
                if (!empty($runs[$lastIndex][$key]) !== !empty($run[$key])) $same = false;
            }
            if ($same) { $runs[$lastIndex]['text'] .= $text; return; }
        }
        $runs[] = $run;
    }
}
