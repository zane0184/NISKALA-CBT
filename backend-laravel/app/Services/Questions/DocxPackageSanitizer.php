<?php

namespace App\Services\Questions;

use DOMDocument;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Creates a sanitized temporary OOXML copy for passive question parsing.
 * Never executes macros, ActiveX, OLE, external links, or embedded packages.
 */
class DocxPackageSanitizer
{
    private const MAX_ENTRIES = 500;
    private const MAX_TOTAL_BYTES = 30 * 1024 * 1024;
    private const MAX_PART_BYTES = 20 * 1024 * 1024;
    private const MAX_CHART_WORKBOOK_BYTES = 5 * 1024 * 1024;

    public function sanitize(string $sourcePath): array
    {
        $source = new ZipArchive();
        if ($source->open($sourcePath) !== true) {
            throw ValidationException::withMessages(['docx' => 'Paket DOCX tidak dapat dibuka untuk pemeriksaan keamanan.']);
        }

        $warnings = [];
        $parts = [];
        $removedParts = [];
        $totalBytes = 0;

        try {
            if ($source->numFiles < 3 || $source->numFiles > self::MAX_ENTRIES) {
                throw ValidationException::withMessages(['docx' => 'Jumlah bagian DOCX tidak wajar.']);
            }

            // First pass: validate names/sizes and identify parts that must never be passed downstream.
            for ($i = 0; $i < $source->numFiles; $i++) {
                $stat = $source->statIndex($i);
                if (!is_array($stat)) {
                    throw ValidationException::withMessages(['docx' => 'Struktur ZIP DOCX tidak dapat diverifikasi.']);
                }
                $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
                $size = (int) ($stat['size'] ?? 0);
                $compressed = (int) ($stat['comp_size'] ?? 0);
                $totalBytes += $size;
                if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')
                    || preg_match('#(^|/)\.\.?(/|$)#', $name) === 1
                    || $size > self::MAX_PART_BYTES || $totalBytes > self::MAX_TOTAL_BYTES
                    || ($size > 0 && ($compressed < 1 || $size / $compressed > 100))) {
                    throw ValidationException::withMessages(['docx' => 'Paket DOCX memiliki struktur, ukuran, atau rasio kompresi yang tidak aman.']);
                }

                $lower = strtolower($name);
                $isChartWorkbook = str_starts_with($lower, 'word/embeddings/')
                    && str_ends_with($lower, '.xlsx')
                    && $this->isReferencedChartWorkbook($source, $name);
                $activePart = str_starts_with($lower, 'word/activex/')
                    || str_contains($lower, 'vbaproject')
                    || preg_match('~(^|/)(?:oleobject|package)[^/]*\.bin$~i', $lower) === 1;
                $unsupportedEmbedding = str_starts_with($lower, 'word/embeddings/') && !$isChartWorkbook;
                if ($isChartWorkbook && $size > self::MAX_CHART_WORKBOOK_BYTES) {
                    $unsupportedEmbedding = true;
                }
                if ($activePart || $unsupportedEmbedding) {
                    $removedParts[$name] = true;
                    $warnings[] = $activePart
                        ? 'Konten aktif/OLE (macro, ActiveX, atau objek biner) dihapus dari salinan import.'
                        : 'Objek tertanam yang tidak didukung dihapus dari salinan import.';
                    continue;
                }

                $contents = $source->getFromIndex($i);
                if (!is_string($contents)) {
                    throw ValidationException::withMessages(['docx' => 'Bagian DOCX gagal dibaca.']);
                }
                $parts[$name] = $contents;
            }
        } finally {
            $source->close();
        }

        // Second pass: remove unsafe/external relationships and dangling references.
        foreach ($parts as $name => &$contents) {
            $lower = strtolower($name);
            if (str_ends_with($lower, '.rels')) {
                $contents = $this->sanitizeRelationships($contents, $name, $removedParts, $warnings);
            } elseif (str_ends_with($lower, '.xml')) {
                $contents = $this->sanitizeXmlPart($contents, $name, $removedParts, $warnings);
            }
        }
        unset($contents);

        if (isset($parts['[Content_Types].xml'])) {
            $parts['[Content_Types].xml'] = $this->sanitizeContentTypes($parts['[Content_Types].xml'], $removedParts);
        }

        foreach (array_keys($removedParts) as $removed) {
            unset($parts[$removed]);
        }

        foreach (['[Content_Types].xml', '_rels/.rels', 'word/document.xml'] as $required) {
            if (!isset($parts[$required])) {
                throw ValidationException::withMessages(['docx' => 'Dokumen tidak memiliki bagian OOXML wajib setelah sanitasi.']);
            }
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'cbt-docx-safe-');
        if ($temporaryPath === false) {
            throw ValidationException::withMessages(['docx' => 'Ruang sementara untuk sanitasi DOCX tidak tersedia.']);
        }

        $output = new ZipArchive();
        if ($output->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($temporaryPath);
            throw ValidationException::withMessages(['docx' => 'Salinan DOCX aman gagal dibuat.']);
        }
        try {
            foreach ($parts as $name => $contents) {
                if (!$output->addFromString($name, $contents)) {
                    throw ValidationException::withMessages(['docx' => 'Salinan DOCX aman gagal ditulis.']);
                }
            }
        } finally {
            $output->close();
        }

        return ['path' => $temporaryPath, 'warnings' => array_values(array_unique($warnings))];
    }

    private function sanitizeRelationships(string $xml, string $relationshipPath, array $removedParts, array &$warnings): string
    {
        $document = $this->loadXml($xml, 'Relasi DOCX');
        $xpath = new \DOMXPath($document);
        foreach (iterator_to_array($xpath->query('//*[local-name()="Relationship"]')) as $relationship) {
            $external = strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0;
            $target = trim($relationship->getAttribute('Target'));
            $resolved = $external ? null : $this->resolveRelationshipTarget($relationshipPath, $target);
            $type = strtolower($relationship->getAttribute('Type'));
            $remove = $external || ($resolved !== null && isset($removedParts[$resolved]));
            if ($remove) {
                $relationship->parentNode?->removeChild($relationship);
                $warnings[] = $external
                    ? 'Relasi eksternal dilepas dari salinan; server tidak mengakses URL atau file luar.'
                    : 'Relasi ke objek yang dibuang dilepas dari salinan DOCX.';
            }
            // No external target is ever dereferenced, including hyperlinks.
        }
        return $document->saveXML() ?: $xml;
    }

    private function sanitizeXmlPart(string $xml, string $partName, array $removedParts, array &$warnings): string
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw ValidationException::withMessages(['docx' => 'Deklarasi DTD/ENTITY ditolak pada bagian DOCX.']);
        }
        $document = $this->loadXml($xml, 'Konten XML DOCX');
        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//*[local-name()="altChunk" or local-name()="object" or local-name()="OLEObject" or local-name()="control"]');
        $removed = 0;
        foreach (iterator_to_array($nodes) as $node) {
            $node->parentNode?->removeChild($node);
            $removed++;
        }
        if ($removed > 0) {
            $warnings[] = 'Elemen OLE/ActiveX/altChunk dihapus dari salinan dokumen.';
        }
        return $document->saveXML() ?: $xml;
    }

    private function sanitizeContentTypes(string $xml, array $removedParts): string
    {
        $document = $this->loadXml($xml, 'Content Types DOCX');
        $xpath = new \DOMXPath($document);
        foreach (iterator_to_array($xpath->query('//*[local-name()="Override"]')) as $node) {
            $part = ltrim(str_replace('\\', '/', $node->getAttribute('PartName')), '/');
            $type = strtolower($node->getAttribute('ContentType'));
            if (isset($removedParts[$part]) || str_contains($type, 'macroenabled') || str_contains($type, 'vbaproject')) {
                $node->parentNode?->removeChild($node);
            }
        }
        foreach (iterator_to_array($xpath->query('//*[local-name()="Default"]')) as $node) {
            $extension = strtolower($node->getAttribute('Extension'));
            $type = strtolower($node->getAttribute('ContentType'));
            if (($extension === 'bin' && (str_contains($type, 'vba') || str_contains($type, 'ole')))
                || str_contains($type, 'macroenabled')) {
                $node->parentNode?->removeChild($node);
            }
        }
        return $document->saveXML() ?: $xml;
    }

    private function loadXml(string $xml, string $label): DOMDocument
    {
        if (strlen($xml) > self::MAX_PART_BYTES || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw ValidationException::withMessages(['docx' => $label . ' mengandung deklarasi atau ukuran yang tidak aman.']);
        }
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
            throw ValidationException::withMessages(['docx' => $label . ' tidak dapat dibaca.']);
        }
        return $document;
    }

    private function resolveRelationshipTarget(string $relationshipPath, string $target): ?string
    {
        $target = str_replace('\\', '/', trim($target));
        if ($target === '' || str_contains($target, "\0") || str_starts_with($target, '/')
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1) {
            return null;
        }
        $sourceDirectory = preg_replace('~/_rels/[^/]+\.rels$~i', '', $relationshipPath) ?? '';
        $segments = array_merge(explode('/', $sourceDirectory), explode('/', $target));
        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') {
                if ($normalized === []) return null;
                array_pop($normalized);
                continue;
            }
            $normalized[] = $segment;
        }
        return implode('/', $normalized);
    }

    private function isReferencedChartWorkbook(ZipArchive $zip, string $embeddedPath): bool
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = is_array($stat) ? str_replace('\\', '/', (string) ($stat['name'] ?? '')) : '';
            if (!str_starts_with($name, 'word/charts/_rels/') || !str_ends_with(strtolower($name), '.xml.rels')) continue;
            $xml = $zip->getFromIndex($i);
            if (!is_string($xml) || strlen($xml) > 1024 * 1024) continue;
            $document = $this->loadXml($xml, 'Relasi grafik Word');
            $xpath = new \DOMXPath($document);
            foreach ($xpath->query('//*[local-name()="Relationship"]') as $relationship) {
                if (strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0
                    || !str_ends_with(strtolower($relationship->getAttribute('Type')), '/package')) continue;
                if ($this->resolveRelationshipTarget($name, $relationship->getAttribute('Target')) === $embeddedPath) return true;
            }
        }
        return false;
    }
}
