<?php

namespace App\Services\Questions;

use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class DocxQuestionParser
{
    private const MAX_FILE_BYTES = 10 * 1024 * 1024;
    private const MAX_XML_BYTES = 20 * 1024 * 1024;
    private const MAX_QUESTIONS = 500;

    public function parse(string $path): array
    {
        $missingExtensions = [];
        foreach ([
            'zip' => class_exists(ZipArchive::class),
            'dom' => class_exists(DOMDocument::class),
            'fileinfo' => class_exists(\finfo::class),
            'mbstring' => function_exists('mb_strtoupper') && function_exists('mb_substr'),
            'image-functions' => function_exists('getimagesizefromstring'),
        ] as $extension => $available) {
            if (!$available) {
                $missingExtensions[] = $extension;
            }
        }
        if ($missingExtensions !== []) {
            throw ValidationException::withMessages([
                'docx' => 'Import DOCX membutuhkan ekstensi PHP aktif: ' . implode(', ', $missingExtensions) . '. Aktifkan pada PHP-FPM yang digunakan website lalu coba kembali.',
            ]);
        }

        if (!is_file($path) || filesize($path) < 1 || filesize($path) > self::MAX_FILE_BYTES) {
            throw ValidationException::withMessages(['docx' => 'File DOCX kosong atau melebihi batas 10 MB.']);
        }

        $sanitization = (new DocxPackageSanitizer())->sanitize($path);
        $safePath = $sanitization['path'];
        $zip = new ZipArchive();
        if ($zip->open($safePath) !== true) {
            @unlink($safePath);
            throw ValidationException::withMessages(['docx' => 'Salinan DOCX hasil sanitasi tidak dapat dibuka.']);
        }

        try {
            $xml = $this->validatePackage($zip);
            $relationships = $this->readDocumentRelationshipMap($zip);
            $numberingDefinitions = $this->readNumberingDefinitions($zip);
            $styleNumberingDefinitions = $this->readStyleNumberingDefinitions($zip);
            $blocks = $this->readOrderedBlocks($xml, $relationships, $zip, $numberingDefinitions, $styleNumberingDefinitions);
        } finally {
            $zip->close();
            @unlink($safePath);
        }

        return $this->buildQuestions($blocks, hash_file('sha256', $path), $sanitization['warnings']);
    }

    /**
     * Validate the OOXML package before parsing any document part.
     * No package entry is extracted to the filesystem.
     */
    private function validatePackage(ZipArchive $zip): string
    {
        if ($zip->numFiles < 3 || $zip->numFiles > 500) {
            throw ValidationException::withMessages(['docx' => 'Paket Word memiliki jumlah bagian yang tidak wajar.']);
        }

        $requiredEntries = ['[Content_Types].xml', '_rels/.rels', 'word/document.xml'];
        $foundEntries = [];
        $totalUncompressedBytes = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat)) {
                throw ValidationException::withMessages(['docx' => 'Struktur ZIP DOCX tidak dapat diverifikasi.']);
            }

            $name = (string) ($stat['name'] ?? '');
            $normalizedName = str_replace('\\', '/', $name);
            if ($name === ''
                || str_contains($name, "\0")
                || str_starts_with($normalizedName, '/')
                || preg_match('#(^|/)\.\.?(/|$)#', $normalizedName) === 1) {
                throw ValidationException::withMessages(['docx' => 'Paket Word mengandung nama bagian yang tidak aman.']);
            }

            $entrySize = (int) ($stat['size'] ?? 0);
            $compressedSize = (int) ($stat['comp_size'] ?? 0);
            $totalUncompressedBytes += $entrySize;
            if ($entrySize > self::MAX_XML_BYTES || $totalUncompressedBytes > 30 * 1024 * 1024) {
                throw ValidationException::withMessages(['docx' => 'Isi paket Word melebihi batas keamanan pemrosesan.']);
            }
            if ($entrySize > 0 && ($compressedSize < 1 || ($entrySize / $compressedSize) > 100)) {
                throw ValidationException::withMessages(['docx' => 'Rasio kompresi DOCX melebihi batas keamanan.']);
            }

            $lowerName = strtolower($normalizedName);
            // Active content remains prohibited. A narrowly-scoped XLSX workbook
            // used only as the data source of a native Word chart is allowed:
            // it is never extracted, opened, evaluated, or executed by this parser.
            if (str_starts_with($lowerName, 'word/activex/')
                || str_contains($lowerName, 'vbaproject')
                || preg_match('~oleobject[^/]*\.bin$~i', $lowerName) === 1) {
                throw ValidationException::withMessages(['docx' => 'DOCX dengan OLE aktif, ActiveX, atau macro tidak diizinkan.']);
            }
            if (str_starts_with($lowerName, 'word/embeddings/')
                && (!str_ends_with($lowerName, '.xlsx')
                    || !$this->isReferencedChartWorkbook($zip, $normalizedName))) {
                throw ValidationException::withMessages(['docx' => 'DOCX memiliki embedded object yang tidak didukung atau tidak aman.']);
            }

            $foundEntries[$normalizedName] = true;
            if (str_ends_with(strtolower($normalizedName), '.rels')) {
                $this->validateRelationships($zip, $index, $normalizedName);
            }
        }

        foreach ($requiredEntries as $requiredEntry) {
            if (!isset($foundEntries[$requiredEntry])) {
                throw ValidationException::withMessages(['docx' => 'Paket Word tidak memiliki struktur OOXML wajib.']);
            }
        }

        $contentTypes = $zip->getFromName('[Content_Types].xml');
        $documentXml = $zip->getFromName('word/document.xml');
        if (!is_string($contentTypes) || !is_string($documentXml)
            || strlen($contentTypes) > self::MAX_XML_BYTES
            || strlen($documentXml) > self::MAX_XML_BYTES) {
            throw ValidationException::withMessages(['docx' => 'Struktur dokumen Word tidak ditemukan atau terlalu besar.']);
        }

        $this->assertSafeXml($contentTypes);
        $this->assertSafeXml($documentXml);
        $hasEmbeddedWorkbook = false;
        foreach (array_keys($foundEntries) as $entryName) {
            if (str_starts_with(strtolower($entryName), 'word/embeddings/')) {
                $hasEmbeddedWorkbook = true;
                break;
            }
        }
        if ($hasEmbeddedWorkbook
            && stripos($contentTypes, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') === false) {
            throw ValidationException::withMessages(['docx' => 'Tipe konten workbook grafik DOCX tidak sesuai.']);
        }
        if (preg_match('/<(?:[A-Za-z0-9_]+:)?(?:altChunk|object|OLEObject|control)\b/i', $documentXml) === 1) {
            throw ValidationException::withMessages(['docx' => 'DOCX dengan konten aktif atau embedded object tidak diizinkan.']);
        }

        return $documentXml;
    }

    private function validateRelationships(ZipArchive $zip, int $index, string $relationshipPath): void
    {
        $xml = $zip->getFromIndex($index);
        if (!is_string($xml) || strlen($xml) > 1024 * 1024) {
            throw ValidationException::withMessages(['docx' => 'Bagian relasi DOCX tidak valid atau terlalu besar.']);
        }
        $this->assertSafeXml($xml);
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
            throw ValidationException::withMessages(['docx' => 'Bagian relasi DOCX tidak dapat dibaca.']);
        }
        $xpath = new \DOMXPath($document);
        foreach ($xpath->query('//*[local-name()="Relationship"]') as $relationship) {
            if (strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0) {
                throw ValidationException::withMessages(['docx' => 'Relasi eksternal dalam DOCX tidak diizinkan.']);
            }
            $type = strtolower(trim($relationship->getAttribute('Type')));
            if (str_ends_with($type, '/package')) {
                // Only chart -> embedded XLSX data workbooks are supported.
                if (!str_starts_with($relationshipPath, 'word/charts/_rels/')
                    || !str_ends_with(strtolower($relationshipPath), '.xml.rels')) {
                    throw ValidationException::withMessages(['docx' => 'Relasi embedded package di luar data grafik Word tidak diizinkan.']);
                }
                $target = trim($relationship->getAttribute('Target'));
                $resolved = $this->resolveRelationshipPartTarget($relationshipPath, $target);
                if ($resolved === null
                    || !preg_match('~^word/embeddings/[^/]+\.xlsx$~i', $resolved)
                    || $zip->locateName($resolved) === false) {
                    throw ValidationException::withMessages(['docx' => 'Sumber data grafik tertanam tidak valid.']);
                }
                $embeddedStat = $zip->statName($resolved);
                if (!is_array($embeddedStat)
                    || (int) ($embeddedStat['size'] ?? 0) > 5 * 1024 * 1024) {
                    throw ValidationException::withMessages(['docx' => 'Sumber data grafik tertanam melebihi batas keamanan.']);
                }
            }
        }
    }

    /**
     * Resolve a relationship target relative to its .rels source part.
     */
    private function resolveRelationshipPartTarget(string $relationshipPath, string $target): ?string
    {
        $target = str_replace('\\', '/', trim($target));
        if ($target === '' || str_contains($target, "\\0")
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1
            || str_starts_with($target, '/')) {
            return null;
        }

        $sourceDirectory = dirname(dirname($relationshipPath));
        $segments = array_merge(explode('/', $sourceDirectory), explode('/', $target));
        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($normalized === []) {
                    return null;
                }
                array_pop($normalized);
                continue;
            }
            $normalized[] = $segment;
        }
        return implode('/', $normalized);
    }

    /**
     * Embedded workbooks are allowed only when referenced by a chart relationship.
     */
    private function isReferencedChartWorkbook(ZipArchive $zip, string $embeddedPath): bool
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = is_array($stat) ? str_replace('\\', '/', (string) ($stat['name'] ?? '')) : '';
            if (!str_starts_with($name, 'word/charts/_rels/') || !str_ends_with(strtolower($name), '.xml.rels')) {
                continue;
            }
            $xml = $zip->getFromIndex($i);
            if (!is_string($xml) || strlen($xml) > 1024 * 1024) {
                continue;
            }
            $document = new DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                continue;
            }
            $xpath = new \DOMXPath($document);
            foreach ($xpath->query('//*[local-name()="Relationship"]') as $relationship) {
                if (!str_ends_with(strtolower($relationship->getAttribute('Type')), '/package')
                    || strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0) {
                    continue;
                }
                $resolved = $this->resolveRelationshipPartTarget($name, $relationship->getAttribute('Target'));
                if ($resolved === $embeddedPath) {
                    return true;
                }
            }
        }
        return false;
    }


    /**
     * Resolve internal document relationships without extracting package files.
     * External relationships are rejected by validateRelationships before this method.
     */
    private function readDocumentRelationshipMap(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('word/_rels/document.xml.rels');
        if (!is_string($xml)) {
            return [];
        }

        $this->assertSafeXml($xml);
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
            throw ValidationException::withMessages(['docx' => 'Relasi dokumen Word tidak dapat dibaca.']);
        }

        $xpath = new \DOMXPath($document);
        $relationships = [];
        foreach ($xpath->query('//*[local-name()="Relationship"]') as $relationship) {
            $id = trim($relationship->getAttribute('Id'));
            $target = trim($relationship->getAttribute('Target'));
            $type = trim($relationship->getAttribute('Type'));
            if ($id === '' || $target === '' || strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0) {
                continue;
            }

            $resolvedTarget = $this->resolveDocumentRelationshipTarget($target);
            $relationships[$id] = [
                'target' => $resolvedTarget,
                'type' => $type,
                'is_image' => str_ends_with(strtolower($type), '/image'),
                'is_chart' => str_ends_with(strtolower($type), '/chart'),
                'resolved' => $resolvedTarget !== null && $zip->locateName($resolvedTarget) !== false,
            ];
        }

        return $relationships;
    }

    private function resolveDocumentRelationshipTarget(string $target): ?string
    {
        $target = str_replace('\\', '/', trim($target));
        if ($target === '' || str_contains($target, "\0")
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1) {
            return null;
        }

        $segments = str_starts_with($target, '/')
            ? explode('/', ltrim($target, '/'))
            : array_merge(['word'], explode('/', $target));
        $normalized = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($normalized === []) {
                    return null;
                }
                array_pop($normalized);
                continue;
            }
            $normalized[] = $segment;
        }

        $path = implode('/', $normalized);
        return $path !== '' ? $path : null;
    }

    private function assertSafeXml(string $xml): void
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw ValidationException::withMessages(['docx' => 'Deklarasi DTD atau ENTITY dalam DOCX tidak diizinkan.']);
        }
    }

    private function readNumberingDefinitions(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('word/numbering.xml');
        if (!is_string($xml) || $xml === '') {
            return [];
        }
        if (strlen($xml) > 1024 * 1024) {
            throw ValidationException::withMessages(['docx' => 'Definisi penomoran Word terlalu besar.']);
        }
        $this->assertSafeXml($xml);
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
            throw ValidationException::withMessages(['docx' => 'Definisi penomoran Word tidak dapat dibaca.']);
        }

        // OOXML attributes are namespace-qualified (w:abstractNumId, w:ilvl,
        // w:val). DOMElement::getAttribute('abstractNumId') does not reliably
        // read these namespaced attributes, which previously left every
        // numbering definition unmapped and caused zero detected questions.
        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $xpath = new \DOMXPath($document);
        $abstract = [];

        foreach ($xpath->query('//*[local-name()="abstractNum"]') as $abstractNode) {
            if (!$abstractNode instanceof DOMElement) {
                continue;
            }
            $abstractId = $abstractNode->getAttributeNS($wordNs, 'abstractNumId');
            if ($abstractId === '') {
                continue;
            }

            foreach ($xpath->query('./*[local-name()="lvl"]', $abstractNode) as $levelNode) {
                if (!$levelNode instanceof DOMElement) {
                    continue;
                }
                $level = (int) $levelNode->getAttributeNS($wordNs, 'ilvl');
                $fmtNode = $xpath->query('./*[local-name()="numFmt"]', $levelNode)->item(0);
                $startNode = $xpath->query('./*[local-name()="start"]', $levelNode)->item(0);
                $suffixNode = $xpath->query('./*[local-name()="lvlText"]', $levelNode)->item(0);
                $format = $fmtNode instanceof DOMElement
                    ? $fmtNode->getAttributeNS($wordNs, 'val')
                    : '';
                $start = $startNode instanceof DOMElement
                    ? (int) $startNode->getAttributeNS($wordNs, 'val')
                    : 1;
                $suffix = $suffixNode instanceof DOMElement
                    ? preg_replace('/%[1-9]/', '', $suffixNode->getAttributeNS($wordNs, 'val'))
                    : '';

                $abstract[$abstractId][$level] = [
                    'format' => $format,
                    'start' => max(1, $start),
                    'suffix' => (string) $suffix,
                ];
            }
        }

        $definitions = [];
        foreach ($xpath->query('//*[local-name()="num"]') as $numNode) {
            if (!$numNode instanceof DOMElement) {
                continue;
            }
            $numId = $numNode->getAttributeNS($wordNs, 'numId');
            $abstractIdNode = $xpath->query('./*[local-name()="abstractNumId"]', $numNode)->item(0);
            $abstractId = $abstractIdNode instanceof DOMElement
                ? $abstractIdNode->getAttributeNS($wordNs, 'val')
                : '';

            if ($numId === '' || !isset($abstract[$abstractId])) {
                continue;
            }

            $definitions[$numId] = $abstract[$abstractId];
            $definitions[$numId]['_abstract_num_id'] = $abstractId;

            // Word may override individual levels or restart a list at a
            // different number in a concrete <w:num> instance.
            foreach ($xpath->query('./*[local-name()="lvlOverride"]', $numNode) as $overrideNode) {
                if (!$overrideNode instanceof DOMElement) {
                    continue;
                }
                $overrideLevel = (int) $overrideNode->getAttributeNS($wordNs, 'ilvl');
                $overrideStartNode = $xpath->query('./*[local-name()="startOverride"]', $overrideNode)->item(0);
                if ($overrideStartNode instanceof DOMElement) {
                    $definitions[$numId][$overrideLevel]['start'] = max(
                        1,
                        (int) $overrideStartNode->getAttributeNS($wordNs, 'val')
                    );
                }

                $overrideLevelNode = $xpath->query('./*[local-name()="lvl"]', $overrideNode)->item(0);
                if ($overrideLevelNode instanceof DOMElement) {
                    $fmtNode = $xpath->query('./*[local-name()="numFmt"]', $overrideLevelNode)->item(0);
                    $startNode = $xpath->query('./*[local-name()="start"]', $overrideLevelNode)->item(0);
                    if ($fmtNode instanceof DOMElement) {
                        $definitions[$numId][$overrideLevel]['format'] = $fmtNode->getAttributeNS($wordNs, 'val');
                    }
                    $suffixNode = $xpath->query('./*[local-name()="lvlText"]', $overrideLevelNode)->item(0);
                    if ($suffixNode instanceof DOMElement) {
                        $definitions[$numId][$overrideLevel]['suffix'] = preg_replace(
                            '/%[1-9]/',
                            '',
                            $suffixNode->getAttributeNS($wordNs, 'val')
                        );
                    }
                    if ($startNode instanceof DOMElement) {
                        $definitions[$numId][$overrideLevel]['start'] = max(
                            1,
                            (int) $startNode->getAttributeNS($wordNs, 'val')
                        );
                    }
                }
            }
        }

        return $definitions;
    }

    private function readStyleNumberingDefinitions(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('word/styles.xml');
        if (!is_string($xml) || $xml === '') {
            return [];
        }
        if (strlen($xml) > 1024 * 1024) {
            throw ValidationException::withMessages(['docx' => 'Definisi gaya Word terlalu besar.']);
        }
        $this->assertSafeXml($xml);
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
            throw ValidationException::withMessages(['docx' => 'Definisi gaya Word tidak dapat dibaca.']);
        }

        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $xpath = new \DOMXPath($document);
        $styles = [];
        foreach ($xpath->query('//*[local-name()="style"]') as $styleNode) {
            if (!$styleNode instanceof DOMElement || $styleNode->getAttributeNS($wordNs, 'type') !== 'paragraph') {
                continue;
            }
            $styleId = trim($styleNode->getAttributeNS($wordNs, 'styleId'));
            if ($styleId === '') {
                continue;
            }
            $basedOnNode = $xpath->query('./*[local-name()="basedOn"]', $styleNode)->item(0);
            $numIdNode = $xpath->query('./*[local-name()="pPr"]/*[local-name()="numPr"]/*[local-name()="numId"]', $styleNode)->item(0);
            $levelNode = $xpath->query('./*[local-name()="pPr"]/*[local-name()="numPr"]/*[local-name()="ilvl"]', $styleNode)->item(0);
            $styles[$styleId] = [
                'based_on' => $basedOnNode instanceof DOMElement ? trim($basedOnNode->getAttributeNS($wordNs, 'val')) : '',
                'num_id' => $numIdNode instanceof DOMElement ? trim($numIdNode->getAttributeNS($wordNs, 'val')) : '',
                'level' => $levelNode instanceof DOMElement ? (int) $levelNode->getAttributeNS($wordNs, 'val') : null,
            ];
        }
        return $styles;
    }

    private function paragraphAutomaticNumber(
        DOMElement $paragraph,
        \DOMXPath $xpath,
        array $definitions,
        array &$counters,
        array $styleDefinitions = []
    ): ?array {
        $directNumId = trim((string) ($xpath->query('./w:pPr/w:numPr/w:numId/@w:val', $paragraph)->item(0)?->nodeValue ?? ''));
        $directLevelNode = $xpath->query('./w:pPr/w:numPr/w:ilvl/@w:val', $paragraph)->item(0);
        $numId = $directNumId;
        $level = $directLevelNode !== null ? (int) $directLevelNode->nodeValue : 0;
        if ($numId === '') {
            $styleId = trim((string) ($xpath->query('./w:pPr/w:pStyle/@w:val', $paragraph)->item(0)?->nodeValue ?? ''));
            $visited = [];
            for ($depth = 0; $styleId !== '' && $depth < 32 && !isset($visited[$styleId]); $depth++) {
                $visited[$styleId] = true;
                $style = $styleDefinitions[$styleId] ?? null;
                if (!is_array($style)) {
                    break;
                }
                if (($style['num_id'] ?? '') !== '') {
                    $numId = (string) $style['num_id'];
                    if ($directLevelNode === null && isset($style['level'])) {
                        $level = (int) $style['level'];
                    }
                    break;
                }
                $styleId = (string) ($style['based_on'] ?? '');
            }
        }
        if ($numId === '' || !isset($definitions[$numId][$level])) {
            return null;
        }

        $definition = $definitions[$numId][$level];
        $format = (string) ($definition['format'] ?? '');
        if (!in_array($format, ['decimal', 'lowerLetter', 'upperLetter'], true)) {
            return null;
        }

        // Keep an independent counter per list level. Advancing a parent level
        // restarts its child levels, matching Word's multilevel numbering rules.
        $counterKey = $numId . ':' . $level;
        $counters[$counterKey] = ($counters[$counterKey] ?? ((int) ($definition['start'] ?? 1) - 1)) + 1;
        foreach (array_keys($counters) as $key) {
            if (str_starts_with((string) $key, $numId . ':')) {
                $childLevel = (int) substr((string) $key, strlen($numId) + 1);
                if ($childLevel > $level) {
                    unset($counters[$key]);
                }
            }
        }

        $number = $counters[$counterKey];
        $label = (string) $number;
        if ($format === 'lowerLetter' || $format === 'upperLetter') {
            $value = max(1, $number);
            $label = '';
            while ($value > 0) {
                $value--;
                $label = chr(97 + ($value % 26)) . $label;
                $value = intdiv($value, 26);
            }
            if ($format === 'upperLetter') {
                $label = strtoupper($label);
            }
        }

        return [
            'number' => $number,
            'label' => $label,
            'num_id' => $numId,
            'abstract_num_id' => (string) ($definitions[$numId]['_abstract_num_id'] ?? $numId),
            'level' => $level,
            'format' => $format,
            'parent_format' => (string) ($definitions[$numId][0]['format'] ?? ''),
            'suffix' => (string) ($definition['suffix'] ?? ''),
        ];
    }

    private function readOrderedBlocks(
        string $xml,
        array $relationships,
        ZipArchive $zip,
        array $numberingDefinitions = [],
        array $styleNumberingDefinitions = []
    ): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertSafeXml($xml);
            $document = new DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw ValidationException::withMessages(['docx' => 'XML dokumen Word tidak dapat dibaca.']);
            }
            $xpath = new \DOMXPath($document);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/officeDocument/2006/math');
            $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
            $xpath->registerNamespace('c', 'http://schemas.openxmlformats.org/drawingml/2006/chart');
            $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $xpath->registerNamespace('v', 'urn:schemas-microsoft-com:vml');
            $body = $xpath->query('/w:document/w:body')->item(0);
            if (!$body) {
                throw ValidationException::withMessages(['docx' => 'Bagian isi dokumen Word tidak ditemukan.']);
            }
            $blocks = [];
            $sequence = 0;
            $tableSequence = 0;
            $numberingCounters = [];
            foreach ($body->childNodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                if ($node->localName === 'p') {
                    $text = $this->paragraphText($node, $xpath);
                    $hasMedia = $xpath->query('.//w:drawing[.//a:blip or .//c:chart] | .//w:pict[.//v:imagedata]', $node)->length > 0;
                    $hasMath = $xpath->query('.//m:oMath | .//m:oMathPara', $node)->length > 0;
                    $sourceFragments = $this->extractSourceFragments($node, $xpath, $relationships, $zip);
                    $automaticNumber = $this->paragraphAutomaticNumber($node, $xpath, $numberingDefinitions, $numberingCounters, $styleNumberingDefinitions);
                    // Retain empty paragraphs carrying automatic numbering: Word may
                    // place a list label (a., b., ...) on its own paragraph and
                    // put the option text in the following paragraph.
                    if (trim($text) !== '' || $hasMedia || $hasMath || is_array($automaticNumber)) {
                        $blocks[] = [
                            'text' => $text,
                            'has_media' => $hasMedia,
                            'has_math' => $hasMath,
                            'text_direction' => $this->detectTextDirection($node, $xpath, $text),
                            'source_fragments' => $sourceFragments,
                            'automatic_number' => $automaticNumber,
                            'locator' => ['sequence' => ++$sequence, 'kind' => 'paragraph'],
                        ];
                    }
                    continue;
                }
                if ($node->localName === 'tbl') {
                    $tableIndex = ++$tableSequence;
                    $tableHasNestedTables = $xpath->query('.//w:tbl', $node)->length > 0;
                    foreach ($xpath->query('./w:tr', $node) as $rowIndex => $row) {
                        $cells = [];
                        $rowHasMedia = false;
                        $rowHasMath = false;
                        $rowSourceFragments = [];
                        $cellSourceFragments = [];
                        foreach ($xpath->query('./w:tc', $row) as $cellIndex => $cell) {
                            $paragraphTexts = [];
                            $cellFragments = [];
                            $cellParagraphIndex = 0;
                            foreach ($xpath->query('.//w:p', $cell) as $paragraph) {
                                $cellParagraphIndex++;
                                $cellText = $this->paragraphText($paragraph, $xpath);
                                $cellAutomaticNumber = $this->paragraphAutomaticNumber(
                                    $paragraph,
                                    $xpath,
                                    $numberingDefinitions,
                                    $numberingCounters,
                                    $styleNumberingDefinitions
                                );
                                if (trim($cellText) !== '' && is_array($cellAutomaticNumber)
                                    && in_array(($cellAutomaticNumber['format'] ?? null), ['lowerLetter', 'upperLetter'], true)) {
                                    $cellLabel = (string) ($cellAutomaticNumber['label'] ?? '');
                                    $cellSuffix = (string) ($cellAutomaticNumber['suffix'] ?? '.');
                                    if ($cellLabel !== '') {
                                        $cellText = $cellLabel . $cellSuffix . ' ' . $cellText;
                                    }
                                }
                                if (trim($cellText) !== '') {
                                    $paragraphTexts[] = $cellText;
                                }
                                $rowHasMedia = $rowHasMedia || $xpath->query('.//w:drawing[.//a:blip or .//c:chart] | .//w:pict[.//v:imagedata]', $paragraph)->length > 0;
                                $rowHasMath = $rowHasMath || $xpath->query('.//m:oMath | .//m:oMathPara', $paragraph)->length > 0;
                                $paragraphFragments = $this->extractSourceFragments($paragraph, $xpath, $relationships, $zip);
                                foreach ($paragraphFragments as &$paragraphFragment) {
                                    if (($paragraphFragment['kind'] ?? null) === 'IMAGE_REFERENCE') {
                                        $paragraphFragment['table_row_index'] = $rowIndex + 1;
                                        $paragraphFragment['table_cell_index'] = $cellIndex + 1;
                                        $paragraphFragment['table_paragraph_index'] = $cellParagraphIndex;
                                    }
                                }
                                unset($paragraphFragment);
                                $cellFragments = array_merge($cellFragments, $paragraphFragments);
                                $rowSourceFragments = array_merge($rowSourceFragments, $paragraphFragments);
                            }
                            $cells[] = trim(implode("\n", $paragraphTexts));
                            $cellSourceFragments[] = $cellFragments;
                        }
                        $rowText = implode(' | ', array_values(array_filter($cells, fn ($cell) => trim((string) $cell) !== '')));
                        $rowXml = $row->ownerDocument?->saveXML($row) ?: '';
                        if ($rowXml !== '') {
                            $rowFragment = [
                                'kind' => 'WORD_TABLE_ROW_OOXML',
                                'xml' => $rowXml,
                                'xml_sha256' => hash('sha256', $rowXml),
                                'has_nested_table' => $tableHasNestedTables,
                            ];
                            if ($tableHasNestedTables) {
                                $rowFragment['table_index'] = $tableIndex;
                                $rowFragment['row_index'] = $rowIndex + 1;
                                $rowFragment['structure'] = $this->extractNestedTableRowStructure($row, $xpath, 0);
                            }
                            $rowSourceFragments[] = $rowFragment;
                        }
                        if (trim($rowText) === '' && !$rowHasMedia && !$rowHasMath) {
                            continue;
                        }
                        $blocks[] = [
                            'text' => $rowText,
                            'cells' => $cells,
                            'cell_source_fragments' => $cellSourceFragments,
                            'has_media' => $rowHasMedia,
                            'has_math' => $rowHasMath,
                            'has_nested_table' => $tableHasNestedTables,
                            'text_direction' => $this->detectTextDirection($row, $xpath, $rowText),
                            'source_fragments' => $rowSourceFragments,
                            'locator' => [
                                'sequence' => ++$sequence,
                                'kind' => 'table-row',
                                'table' => $tableIndex,
                                'row' => $rowIndex + 1,
                                'cell_count' => count($cells),
                                'table_row_count' => $xpath->query('./w:tr', $node)->length,
                            ],
                        ];
                    }
                }
            }
            return $blocks;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }


    private function extractNestedTableRowStructure(DOMElement $row, \DOMXPath $xpath, int $depth): array
    {
        $cells = [];
        foreach ($xpath->query('./w:tc', $row) as $cell) {
            $content = [];
            foreach ($cell->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                if ($child->localName === 'p') {
                    $text = $this->paragraphText($child, $xpath);
                    if ($text !== '') {
                        $content[] = [
                            'type' => 'paragraph',
                            'text' => $text,
                            'direction' => $this->detectTextDirection($child, $xpath, $text),
                        ];
                    }
                } elseif ($child->localName === 'tbl') {
                    $content[] = [
                        'type' => 'table',
                        'rows' => $this->extractNestedTableRows($child, $xpath, $depth + 1),
                    ];
                } else {
                    $content = array_merge($content, $this->extractNestedCellContent($child, $xpath, $depth));
                }
            }
            $cells[] = ['content' => $content];
        }

        return ['cells' => $cells];
    }

    private function extractNestedTableRows(DOMElement $table, \DOMXPath $xpath, int $depth): array
    {
        if ($depth > 4) {
            return [[
                'cells' => [[
                    'content' => [[
                        'type' => 'paragraph',
                        'text' => '[Kedalaman tabel bersarang melebihi batas preview]',
                        'direction' => 'auto',
                    ]],
                ]],
            ]];
        }

        $rows = [];
        foreach ($xpath->query('./w:tr', $table) as $row) {
            $rows[] = $this->extractNestedTableRowStructure($row, $xpath, $depth);
        }

        return $rows;
    }

    private function extractNestedCellContent(DOMNode $node, \DOMXPath $xpath, int $depth): array
    {
        $content = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 'p') {
                $text = $this->paragraphText($child, $xpath);
                if ($text !== '') {
                    $content[] = [
                        'type' => 'paragraph',
                        'text' => $text,
                        'direction' => $this->detectTextDirection($child, $xpath, $text),
                    ];
                }
            } elseif ($child->localName === 'tbl') {
                $content[] = [
                    'type' => 'table',
                    'rows' => $this->extractNestedTableRows($child, $xpath, $depth + 1),
                ];
            } else {
                $content = array_merge($content, $this->extractNestedCellContent($child, $xpath, $depth));
            }
        }

        return $content;
    }

    private function extractSourceFragments(DOMElement $node, \DOMXPath $xpath, array $relationships, ZipArchive $zip): array
    {
        $fragments = [];
        $paragraphXml = $node->ownerDocument?->saveXML($node) ?: '';
        if ($paragraphXml !== '') {
            $fragments[] = [
                'kind' => 'WORD_PARAGRAPH_OOXML',
                'xml' => $paragraphXml,
                'xml_sha256' => hash('sha256', $paragraphXml),
            ];
        }

        foreach ($xpath->query('.//w:drawing[.//a:blip] | .//w:pict[.//v:imagedata]', $node) as $mediaNode) {
            $relationshipId = null;
            $relationshipAttributes = $xpath->query(
                './/a:blip/@r:embed | .//a:blip/@r:link | .//v:imagedata/@r:id',
                $mediaNode
            );
            if ($relationshipAttributes->length > 0) {
                $relationshipId = trim((string) $relationshipAttributes->item(0)->nodeValue);
            }

            $relationship = $relationshipId !== null ? ($relationships[$relationshipId] ?? null) : null;
            $target = (string) ($relationship['target'] ?? '');
            $relationshipResolved = (bool) (($relationship['is_image'] ?? false) && ($relationship['resolved'] ?? false));
            $imageBytes = $relationshipResolved && $target !== '' ? $zip->getFromName($target) : false;
            $imageMime = is_string($imageBytes) ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($imageBytes) : null;
            $imageInfo = is_string($imageBytes) ? @getimagesizefromstring($imageBytes) : false;
            $imageExtension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
            $mediaValid = is_string($imageBytes)
                && $imageBytes !== ''
                && strlen($imageBytes) <= 2 * 1024 * 1024
                && in_array($imageExtension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
                && in_array($imageMime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
                && match ($imageMime) {
                    'image/jpeg' => in_array($imageExtension, ['jpg', 'jpeg'], true),
                    'image/png' => $imageExtension === 'png',
                    'image/gif' => $imageExtension === 'gif',
                    'image/webp' => $imageExtension === 'webp',
                    default => false,
                }
                && is_array($imageInfo)
                && ($imageInfo['mime'] ?? null) === $imageMime
                && ((int) ($imageInfo[0] ?? 0) * (int) ($imageInfo[1] ?? 0)) <= 25000000;
            $fragmentXml = $mediaNode->ownerDocument?->saveXML($mediaNode) ?: '';
            $fragments[] = [
                'kind' => 'IMAGE_REFERENCE',
                'relationship_id' => $relationshipId,
                'relationship_resolved' => $relationshipResolved,
                'media_valid' => $mediaValid,
                'mime_type' => $imageMime,
                'target' => $target !== '' ? $target : null,
                'xml' => $fragmentXml,
                'xml_sha256' => hash('sha256', $fragmentXml),
            ];
        }

        foreach ($xpath->query('.//w:drawing[.//c:chart]', $node) as $chartDrawing) {
            $chartAttribute = $xpath->query('.//c:chart/@r:id', $chartDrawing)->item(0);
            $relationshipId = $chartAttribute ? trim((string) $chartAttribute->nodeValue) : '';
            $relationship = $relationshipId !== '' ? ($relationships[$relationshipId] ?? null) : null;
            $target = (string) ($relationship['target'] ?? '');
            $resolved = (bool) (($relationship['is_chart'] ?? false) && ($relationship['resolved'] ?? false));
            $chartXml = $resolved && $target !== '' ? $zip->getFromName($target) : false;
            $chartValid = is_string($chartXml) && $chartXml !== '' && strlen($chartXml) <= 2 * 1024 * 1024
                && preg_match('/<!DOCTYPE|<!ENTITY/i', $chartXml) !== 1;
            $chartDrawingXml = $chartDrawing->ownerDocument?->saveXML($chartDrawing) ?: '';
            $fragments[] = [
                'kind' => 'IMAGE_REFERENCE',
                'source_kind' => 'OOXML_CHART',
                'relationship_id' => $relationshipId,
                'relationship_resolved' => $resolved,
                'media_valid' => $chartValid,
                'mime_type' => 'image/png',
                'target' => $target !== '' ? $target : null,
                'xml' => $chartDrawingXml,
                'xml_sha256' => hash('sha256', $chartDrawingXml),
            ];
        }

        foreach ($xpath->query('.//m:oMath | .//m:oMathPara', $node) as $mathNode) {
            $fragmentXml = $mathNode->ownerDocument?->saveXML($mathNode) ?: '';
            $fragments[] = [
                'kind' => 'WORD_MATH_OMML',
                'xml' => $fragmentXml,
                'xml_sha256' => hash('sha256', $fragmentXml),
            ];
        }

        return $fragments;
    }

    private function paragraphText(DOMNode $paragraph, \DOMXPath $xpath): string
    {
        $nodes = $xpath->query(
            './/w:t[not(ancestor::w:del)] | .//m:t | .//w:tab[not(ancestor::w:del)] | .//w:br[not(ancestor::w:del)] | .//w:cr[not(ancestor::w:del)] | .//w:sym[not(ancestor::w:del)]',
            $paragraph
        );
        $parts = [];
        foreach ($nodes as $node) {
            if ($node->localName === 't') {
                $parts[] = $node->textContent;
            } elseif ($node->localName === 'tab') {
                $parts[] = "\t";
            } elseif ($node->localName === 'br' || $node->localName === 'cr') {
                $parts[] = "\n";
            } elseif ($node->localName === 'sym') {
                $char = strtoupper($node->getAttributeNS(
                    'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
                    'char'
                ));
                $parts[] = in_array($char, ['F0A8', 'F0A3', 'F0A7', 'F0FE'], true) ? '☐' : '□';
            }
        }
        return $this->normalizeText(implode('', $parts));
    }

    private function detectTextDirection(DOMNode $node, \DOMXPath $xpath, string $text): string
    {
        if ($xpath->query('.//w:bidi | .//w:rtl', $node)->length > 0
            || preg_match('/[\\x{0590}-\\x{08FF}]/u', $text) === 1) {
            return 'rtl';
        }

        return 'auto';
    }

    private function extractNestedTableStructures(array $fragments): array
    {
        $rows = array_values(array_filter(
            $fragments,
            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_TABLE_ROW_OOXML'
                && isset($fragment['structure'])
        ));

        return array_map(fn (array $fragment): array => [
            'table_index' => (int) ($fragment['table_index'] ?? 0),
            'row_index' => (int) ($fragment['row_index'] ?? 0),
            'row' => $fragment['structure'],
        ], $rows);
    }

    private function countNestedTables(array $fragments): int
    {
        $indexes = array_map(
            fn (array $fragment): int => (int) ($fragment['table_index'] ?? 0),
            array_filter(
                $fragments,
                fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_TABLE_ROW_OOXML'
                    && !empty($fragment['has_nested_table'])
            )
        );

        return count(array_unique(array_filter($indexes)));
    }

    private function buildMathMlFragments(array $fragments): array
    {
        $mathFragments = array_values(array_filter(
            $fragments,
            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_MATH_OMML'
        ));
        $converter = app(OmmlToMathMlConverter::class);

        return array_map(function (array $fragment) use ($converter): array {
            $converted = $converter->convert((string) ($fragment['xml'] ?? ''));

            return [
                'mathml' => $converted['mathml'],
                'fallback_text' => $converted['fallback_text'],
                'supported' => $converted['supported'],
                'unsupported_nodes' => $converted['unsupported_nodes'],
                'source_sha256' => (string) ($fragment['xml_sha256'] ?? ''),
            ];
        }, $mathFragments);
    }

    private function extractRichParagraphs(array $fragments): array
    {
        $paragraphs = [];
        $wordNamespace = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

        foreach ($fragments as $fragment) {
            if (($fragment['kind'] ?? null) !== 'WORD_PARAGRAPH_OOXML' || empty($fragment['xml'])) {
                continue;
            }

            $xml = (string) $fragment['xml'];
            $this->assertSafeXml($xml);

            // saveXML() on a paragraph child omits namespace declarations inherited
            // from w:document. Re-wrap the trusted fragment with the OOXML namespaces
            // it may use before parsing it as a standalone XML document.
            $wrappedXml = '<cbt-root'
                . ' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
                . ' xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"'
                . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
                . ' xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
                . ' xmlns:v="urn:schemas-microsoft-com:vml">'
                . $xml
                . '</cbt-root>';

            $document = new DOMDocument();
            $previousLibxmlState = libxml_use_internal_errors(true);
            try {
                $loaded = $document->loadXML($wrappedXml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previousLibxmlState);
            }
            if (!$loaded) {
                continue;
            }

            $xpath = new \DOMXPath($document);
            $xpath->registerNamespace('w', $wordNamespace);
            $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/officeDocument/2006/math');
            $paragraphNode = $xpath->query('//*[local-name()="p"]')->item(0);
            if (!$paragraphNode) {
                continue;
            }

            $runs = [];
            foreach ($xpath->query('.//w:r', $paragraphNode) as $run) {
                $parts = [];
                foreach ($xpath->query('.//w:t | .//m:t | .//w:tab | .//w:br | .//w:cr', $run) as $textNode) {
                    if ($textNode->localName === 'tab') {
                        $parts[] = "\t";
                    } elseif ($textNode->localName === 'br' || $textNode->localName === 'cr') {
                        $parts[] = "\n";
                    } else {
                        $parts[] = $textNode->textContent;
                    }
                }

                $runText = implode('', $parts);
                if ($runText === '') {
                    continue;
                }

                $boldNode = $xpath->query('./w:rPr/w:b | ./w:rPr/w:bCs', $run)->item(0);
                $italicNode = $xpath->query('./w:rPr/w:i | ./w:rPr/w:iCs', $run)->item(0);
                $underlineNode = $xpath->query('./w:rPr/w:u', $run)->item(0);
                $runs[] = [
                    'text' => $runText,
                    'bold' => $this->wordToggleEnabled($boldNode, $wordNamespace),
                    'italic' => $this->wordToggleEnabled($italicNode, $wordNamespace),
                    'underline' => $underlineNode !== null
                        && !in_array(strtolower($underlineNode->getAttributeNS($wordNamespace, 'val')), ['0', 'false', 'off', 'none'], true),
                ];
            }

            if ($runs !== []) {
                $paragraphText = implode('', array_column($runs, 'text'));
                $paragraphs[] = [
                    'direction' => $this->detectTextDirection($paragraphNode, $xpath, $paragraphText),
                    'runs' => $runs,
                ];
            }
        }

        return $paragraphs;
    }

    private function wordToggleEnabled(?DOMElement $node, string $wordNamespace): bool
    {
        if (!$node) {
            return false;
        }

        return !in_array(strtolower($node->getAttributeNS($wordNamespace, 'val')), ['0', 'false', 'off', 'none'], true);
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(["\u{00A0}", "\r"], [' ', "\n"], $text);
        // Preserve Word tab stops and multi-space column separators until option splitting.
        $text = preg_replace('/(?<! ) {1,2}(?! )/u', ' ', $text) ?? $text;
        return trim($text);
    }

    private function normalizeOptionTextForComparison(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/^\\s*[A-E]\\s*[.)=:]\\s*/iu', '', $text) ?? $text;
        $text = preg_replace('/[\\s\\p{Z}]+/u', ' ', trim($text)) ?? trim($text);

        return trim(mb_strtolower($text), " \\t\\n\\r\\0\\x0B.,;:");
    }

    private function sourceFragmentMatchesOptionText(array $fragment, array $normalizedOptions): bool
    {
        if (($fragment['kind'] ?? null) !== 'WORD_PARAGRAPH_OOXML' || empty($fragment['xml'])) {
            return false;
        }

        $paragraphs = $this->extractRichParagraphs([$fragment]);
        $text = implode('', array_map(
            fn (array $paragraph): string => implode('', array_column($paragraph['runs'] ?? [], 'text')),
            $paragraphs
        ));

        return $text !== ''
            && in_array($this->normalizeOptionTextForComparison($text), $normalizedOptions, true);
    }

    private function buildQuestions(array $blocks, string $fileHash, array $sanitizationWarnings = []): array
    {
        // Split Word's side-by-side answer columns before stateful question parsing.
        // The left segment retains automatic numbering; the right segment keeps
        // its explicit option label and is parsed as an independent paragraph.
        $expandedBlocks = [];
        foreach ($blocks as $block) {
            $blockText = (string) ($block['text'] ?? '');
            $segments = preg_split('/(?:\\t+|[ \\x{00A0}\\p{Z}]{2,})(?=[A-Ea-e][.)=:][\\s\\p{Z}]*)/u', $blockText) ?: [$blockText];
            if (count($segments) < 2 || ($block['locator']['kind'] ?? null) === 'table-row') {
                $expandedBlocks[] = $block;
                continue;
            }
            foreach ($segments as $segmentIndex => $segment) {
                $segmentBlock = $block;
                $segmentBlock['text'] = trim($segment);
                if ($segmentIndex > 0) {
                    $segmentBlock['automatic_number'] = null;
                    $segmentBlock['source_fragments'] = [];
                    $segmentBlock['has_media'] = false;
                    $segmentBlock['has_math'] = false;
                }
                $expandedBlocks[] = $segmentBlock;
            }
        }
        $blocks = $expandedBlocks;

        $rawQuestions = [];
        $answerSection = false;
        $answerKeys = [];
        $answerKeyWarnings = [];
        $sequentialAnswerKeys = [];
        $active = null;
        $stimulus = null;
        $excluded = [];
        $warnings = array_values(array_unique($sanitizationWarnings));
        $currentSection = null;
        $lastDetectedQuestionNumber = 0;

        // Select one concrete decimal list as the primary question sequence.
        // Level 0 remains the normal Word layout. Some templates place questions
        // at level 1 beneath a letter-formatted parent; accept that shape only
        // when its concrete list is a clear sequential run.
        $primaryQuestionListKey = null;
        $primaryQuestionListLevel = null;
        $primaryListCandidates = [];
        foreach ($blocks as $candidateBlock) {
            $candidateNumber = $candidateBlock['automatic_number'] ?? null;
            if (($candidateBlock['locator']['kind'] ?? null) === 'table-row'
                || trim((string) ($candidateBlock['text'] ?? '')) === ''
                || !is_array($candidateNumber)
                || ($candidateNumber['format'] ?? null) !== 'decimal'
                || trim((string) ($candidateNumber['num_id'] ?? '')) === '') {
                continue;
            }

            $level = (int) ($candidateNumber['level'] ?? -1);
            $supportedLevel = $level === 0
                || ($level === 1 && in_array(($candidateNumber['parent_format'] ?? null), ['lowerLetter', 'upperLetter'], true));
            if (!$supportedLevel) {
                continue;
            }

            $key = (string) $candidateNumber['num_id'] . '|' . $level;
            $primaryListCandidates[$key] ??= ['level' => $level, 'numbers' => []];
            $primaryListCandidates[$key]['numbers'][] = (int) ($candidateNumber['number'] ?? 0);
        }

        $rankedPrimaryLists = [];
        foreach ($primaryListCandidates as $key => $candidate) {
            $numbers = $candidate['numbers'];
            if (count($numbers) < 3 || ($numbers[0] ?? 0) < 1) {
                continue;
            }

            // A concrete Word list may intentionally resume at a non-one
            // question number (for example, a section beginning at question 4).
            // Validate continuity relative to its own start instead of requiring
            // every candidate list to restart at one.
            $startNumber = (int) $numbers[0];
            $sequential = true;
            foreach ($numbers as $index => $number) {
                if ($number !== $startNumber + $index) {
                    $sequential = false;
                    break;
                }
            }
            if ($sequential) {
                $candidate['start_number'] = $startNumber;
                $rankedPrimaryLists[$key] = $candidate;
            }
        }

        if ($rankedPrimaryLists !== []) {
            uasort($rankedPrimaryLists, static function (array $left, array $right): int {
                // A list with a non-one starting number is a strong signal for
                // the primary question sequence when nearby option/statement
                // lists restart at one. Otherwise prefer the longest sequence.
                $startOrder = ((int) ($right['start_number'] ?? 1) > 1)
                    <=> ((int) ($left['start_number'] ?? 1) > 1);
                if ($startOrder !== 0) {
                    return $startOrder;
                }
                $countOrder = count($right['numbers']) <=> count($left['numbers']);
                return $countOrder !== 0 ? $countOrder : ($left['level'] <=> $right['level']);
            });
            $rankedKeys = array_keys($rankedPrimaryLists);
            $bestKey = $rankedKeys[0];
            $best = $rankedPrimaryLists[$bestKey];
            $second = isset($rankedKeys[1]) ? $rankedPrimaryLists[$rankedKeys[1]] : null;
            $bestStartsAfterOne = (int) ($best['start_number'] ?? 1) > 1;
            $secondStartsAfterOne = is_array($second) && (int) ($second['start_number'] ?? 1) > 1;
            $clearlyPreferred = $second === null
                || ($bestStartsAfterOne && !$secondStartsAfterOne)
                || count($best['numbers']) > count($second['numbers']);
            if ($clearlyPreferred) {
                $primaryQuestionListKey = $bestKey;
                $primaryQuestionListLevel = (int) $best['level'];
            }
        }

        // Retain a compatibility fallback for legacy extracted blocks without
        // concrete numId metadata. Normal DOCX parsing always supplies num_id.
        $decimalListCounts = [];
        foreach ($blocks as $candidateBlock) {
            $candidateNumber = $candidateBlock['automatic_number'] ?? null;
            $candidateText = trim((string) ($candidateBlock['text'] ?? ''));
            if (($candidateBlock['locator']['kind'] ?? null) === 'table-row'
                || $candidateText === ''
                || !is_array($candidateNumber)
                || ($candidateNumber['format'] ?? null) !== 'decimal'
                || (int) ($candidateNumber['level'] ?? -1) !== 0) {
                continue;
            }

            $listFamily = (string) ($candidateNumber['abstract_num_id'] ?? $candidateNumber['num_id'] ?? '');
            $listSuffix = (string) ($candidateNumber['suffix'] ?? '');
            // Numbering identity is the abstract definition plus level and
            // suffix. Concrete numId values may differ for every question when
            // Word restarts lists, while nested decimal statements use another
            // level and must never join the primary question sequence.
            $listLevel = (int) ($candidateNumber['level'] ?? 0);
            $listKey = $listFamily . '|' . $listLevel . '|' . $listSuffix;
            if ($listFamily !== '') {
                $decimalListCounts[$listKey] = ($decimalListCounts[$listKey] ?? 0) + 1;
            }
        }
        $dominantDecimalListFamily = null;
        if ($decimalListCounts !== []) {
            arsort($decimalListCounts);
            $families = array_keys($decimalListCounts);
            $topCount = $decimalListCounts[$families[0]];
            $secondCount = $decimalListCounts[$families[1] ?? ''] ?? 0;
            if ($topCount > $secondCount) {
                $dominantDecimalListFamily = (string) $families[0];
            }
        }

        foreach ($blocks as $blockIndex => $block) {
            $text = trim((string) ($block['text'] ?? ''));
            $locator = $block['locator'] ?? [];
            $isTableRow = ($locator['kind'] ?? null) === 'table-row';
            $cells = array_values($block['cells'] ?? []);
            $primaryText = $isTableRow ? trim((string) ($cells[0] ?? '')) : $text;
            // Teacher DOCX files often store the question number in cell 1
            // and the question text in cell 2. Parse them as one header.
            $tableHeaderContainsQuestion = false;
            if ($isTableRow && !$answerSection && count($cells) >= 2
                && preg_match('/^(?:(?:SOAL|NOMOR)\\s*)?\\(?\\d{1,3}\\)?\\s*[.):=-]?$/iu', $primaryText) === 1
                && trim((string) $cells[1]) !== '') {
                $primaryText = preg_replace('/\\s+/u', ' ', trim($primaryText . ' ' . implode(' ', array_slice($cells, 1)))) ?? trim($primaryText . ' ' . implode(' ', array_slice($cells, 1)));
                $tableHeaderContainsQuestion = true;
            }
            $optionLabelMatch = [];
            $isOptionParagraph = !$isTableRow && $active !== null
                && (preg_match('/^([A-E])\\s*[.)=:]\\s*(.*)$/iu', $primaryText, $optionLabelMatch) === 1
                    || (($this->isMultipleResponseHint($active['hint'] ?? null) || empty($active['hint']))
                        && preg_match('/^(?:[☐□☑✓]|\[\s*\])\s*(?:[A-E]\s*[.)=:]\s*)?.+$/u', $primaryText) === 1));
            $blockSourceFragments = array_values($block['source_fragments'] ?? []);
            $blockImageFragments = array_values(array_filter(
                $blockSourceFragments,
                fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
            ));
            $pendingOptionKey = strtoupper((string) ($active['pending_option_media_key'] ?? ''));
            $isPendingOptionImageOnlyBlock = $active !== null
                && $primaryText === ''
                && $blockImageFragments !== []
                && in_array($pendingOptionKey, ['A', 'B', 'C', 'D'], true);

            $blockUnsupported = [];
            $blockUnsupportedFeatures = [];
            $blockWarnings = [];
            if (!$isTableRow && preg_match('/^\\s*\\|.*\\|\\s*$/u', $primaryText) === 1) {
                $blockUnsupported[] = 'Baris menyerupai tabel pipe terdeteksi sebagai teks paragraph, bukan tabel Word OOXML. Buat ulang menggunakan Insert Table di Word atau perbaiki struktur soal secara manual.';
            }
            if (!empty($block['has_media'])) {
                $imageFragments = array_values(array_filter(
                    $blockSourceFragments,
                    fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                ));
                $supportedImages = $imageFragments !== [];
                foreach ($imageFragments as $imageFragment) {
                    $target = (string) ($imageFragment['target'] ?? '');
                    $extension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
                    $isChart = ($imageFragment['source_kind'] ?? null) === 'OOXML_CHART';
                    $validTarget = $isChart
                        ? (str_starts_with($target, 'word/charts/') && $extension === 'xml')
                        : (str_starts_with($target, 'word/media/') && in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true));
                    if (empty($imageFragment['relationship_resolved'])
                        || empty($imageFragment['media_valid'])
                        || !$validTarget) {
                        $supportedImages = false;
                        break;
                    }
                }
                if (!$supportedImages) {
                    $blockUnsupported[] = 'Gambar DOCX tidak memiliki relasi internal yang valid atau formatnya tidak didukung (JPEG, PNG, GIF, WebP).';
                    $blockUnsupportedFeatures[] = 'IMAGE_OR_DIAGRAM';
                } else {
                    $blockWarnings[] = 'Gambar terdeteksi dan akan diekstrak sebagai media privat tenant.';
                }
            }
            if (!empty($block['has_math'])) {
                $blockUnsupported[] = 'Rumus Word dipertahankan sebagai sumber OMML dan teks fallback. Soal ditandai PERLU DITINJAU agar Guru memeriksa bentuk rumus sebelum menerbitkan.';
                $blockWarnings[] = 'Periksa kembali susunan pecahan, akar, pangkat, indeks, dan simbol rumus terhadap dokumen Word asli.';
            }
            if (!empty($block['has_nested_table'])) {
                $blockUnsupported[] = 'Tabel bersarang disimpan sebagai sumber OOXML dan teks sel ringkas. Periksa kembali tata letak tabel sebelum menerbitkan.';
                $blockWarnings[] = 'Preview meratakan teks sel; struktur tabel bersarang asli tetap tersimpan pada metadata versi soal.';
            }

            $questionPattern = '/^(?:(?:SOAL|NOMOR)\s+)?(?:\((\d{1,3})\)|(\d{1,3})\s*[.):=-])\s*(.*)$/iu';
            $questionMatch = [];
            $isExplicitQuestionStart = !$isTableRow && preg_match($questionPattern, $primaryText, $questionMatch) === 1;
            // Recognize the current AKM/TKA type tags before their optional question number.
            $taggedQuestionMatch = [];
            $isTaggedQuestionStart = !$isTableRow
                && preg_match('/(?:\\((?:PGK|PG|B\\s*\\/\\s*S|BS|BENAR\\s*\\/\\s*SALAH|ESSAY|URAIAN|MENJODOHKAN|MATCHING|ISIAN(?:\\s+SINGKAT)?|SHORT\\s+ANSWER)\\b[^)]*\\)|\\[(?:PGK|PG|B\\s*\\/\\s*S|BS|BENAR\\s*\\/\\s*SALAH|ESSAY|URAIAN|MENJODOHKAN|MATCHING|ISIAN(?:\\s+SINGKAT)?|SHORT\\s+ANSWER)\\b[^]]*\\])/iu', $primaryText, $taggedQuestionMatch) === 1;
            // A leading inline image with a stem is a valid first question even
            // when the teacher omitted its literal question number.
            if (!$isTableRow && $active === null && $rawQuestions === [] && $stimulus === null
                && !empty($block['has_media']) && trim($primaryText) !== ''
                && empty($block['automatic_number'])
                && !$isExplicitQuestionStart && !$isTaggedQuestionStart) {
                $isTaggedQuestionStart = true;
            }

            // Preserve an unnumbered type tag inside an unfinished question
            // for the active-question update below, instead of converting it to
            // a synthetic sequential question start.
            $midQuestionTypeTag = null;
            $activeAnswerAlreadyComplete = $active !== null
                && ((count($active['options'] ?? []) >= 2)
                    || ($this->isTrueFalseGroupHint($active['hint'] ?? null)
                        && count($active['statements'] ?? []) >= 3));
            if ($active !== null && !$activeAnswerAlreadyComplete && !$isTableRow
                && !$isExplicitQuestionStart && $isTaggedQuestionStart
                && !is_array($block['automatic_number'] ?? null)) {
                $midQuestionTypeTag = $this->extractQuestionTypeHint($primaryText);
                $isTaggedQuestionStart = false;
            }

            if (!$isExplicitQuestionStart && $isTaggedQuestionStart) {
                $questionMatch = ['', '', (string) ($lastDetectedQuestionNumber + 1), $primaryText];
                $isExplicitQuestionStart = true;
            }

            // Parenthesized numeric lines inside an active question are commonly
            // enumerated statements (e.g. (1) ..., (2) ...), not new questions.
            // Only keep them as question headers when explicitly prefixed by SOAL/NOMOR
            // or when they carry a recognized question-type marker.
            $automaticNumber = $block['automatic_number'] ?? null;
            $isPrimaryQuestionListParagraph = !$isTableRow
                && is_array($automaticNumber)
                && ($automaticNumber['format'] ?? null) === 'decimal'
                && (int) ($automaticNumber['level'] ?? -1) === $primaryQuestionListLevel
                && $primaryQuestionListKey !== null
                && ((string) ($automaticNumber['num_id'] ?? '') . '|' . (int) ($automaticNumber['level'] ?? -1)) === $primaryQuestionListKey;

            $isNumericOptionParagraph = !$isPrimaryQuestionListParagraph
                && $active !== null
                && !$isTableRow
                && in_array($this->resolveType($active), ['MULTIPLE_CHOICE', 'UNSUPPORTED'], true)
                && ($this->resolveType($active) !== 'UNSUPPORTED' || trim((string) ($active['hint'] ?? '')) === '')
                && $this->isNumericChoiceStem($active)
                && $this->belongsToNumericChoiceSequence($blocks, $blockIndex);
            if ($isNumericOptionParagraph) {
                $isExplicitQuestionStart = false;
                $isTaggedQuestionStart = false;
                $questionMatch = [];
            }

            $isParenthesizedListItem = $active !== null
                && ($questionMatch[1] ?? '') !== ''
                && preg_match('/^(?:SOAL|NOMOR)\\s+/iu', $primaryText) !== 1
                && preg_match('/\\[(?:PG|PGK|B\\s*\\/\\s*S|BENAR\\s*\\/\\s*SALAH|ESSAY|URAIAN|MENJODOHKAN|MATCHING|ISIAN(?:\\s+SINGKAT)?|SHORT\\s+ANSWER)\\]|\\((?:PG|PGK|B\\s*\\/\\s*S|BENAR\\s*\\/\\s*SALAH|ESSAY|URAIAN|MENJODOHKAN|MATCHING|ISIAN(?:\\s+SINGKAT)?|SHORT\\s+ANSWER)\\)/iu', $questionMatch[3] ?? '') !== 1;
            if ($isParenthesizedListItem) {
                $isExplicitQuestionStart = false;
                $questionMatch = [];
            }

            // A paragraph in the locked primary numPr sequence is an
            // unconditional question boundary. Do not let option/statement
            // heuristics reinterpret it after a preceding question is complete.
            $isAutomaticQuestionStart = $isPrimaryQuestionListParagraph
                || (!$isTableRow
                    && !$isNumericOptionParagraph
                    && (!$isExplicitQuestionStart || $isTaggedQuestionStart)
                    && is_array($automaticNumber)
                    && ($automaticNumber['format'] ?? null) === 'decimal'
                    && (int) ($automaticNumber['level'] ?? -1) === 0
                    && $primaryText !== ''
                    && $primaryQuestionListKey === null
                    && (($dominantDecimalListFamily !== null
                        && ((string) ($automaticNumber['abstract_num_id'] ?? $automaticNumber['num_id'] ?? '')
                            . '|' . (int) ($automaticNumber['level'] ?? 0)
                            . '|' . (string) ($automaticNumber['suffix'] ?? '')) === $dominantDecimalListFamily)
                        || ($active !== null && count($active['options'] ?? []) >= 2)));
            $isQuestionStart = $isTableRow
                ? (!$answerSection
                    && $active === null
                    && preg_match($questionPattern, $primaryText, $tableQuestionMatch) === 1
                    && trim((string) ($tableQuestionMatch[3] ?? '')) !== '')
                : ($isExplicitQuestionStart || $isAutomaticQuestionStart);
            $isUnformattedQuestionCandidate = !$isTableRow && !$answerSection && $primaryText !== ''
                && preg_match('/(?:\\?|…|\\.\\.\\.|\\b(?:adalah|ialah|yaitu))\\s*$/iu', $primaryText) === 1
                && $this->isUnformattedPgOptionRun($blocks, $blockIndex + 1);
            if (!$isQuestionStart && $isUnformattedQuestionCandidate
                && ($active === null || !empty($active['unformatted_option_candidates']))) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $isTaggedQuestionStart = true;
                $isExplicitQuestionStart = true;
                $questionMatch = ['', '', (string) ($lastDetectedQuestionNumber + 1), $primaryText];
                $isQuestionStart = true;
            }
            if ($isAutomaticQuestionStart) {
                $questionMatch = ['', '', (string) $automaticNumber['number'], $primaryText];
            }

            // Plain numbered paragraphs inside an unfinished stem are statements,
            // not question headers. Explicit SOAL/NOMOR and type tags remain intact.
            $numberedQuestionTypeHint = $this->extractQuestionTypeHint((string) ($questionMatch[3] ?? ''));
            $activeStemForNumberedList = $active !== null
                ? trim(implode(' ', array_map('strval', $active['stem_parts'] ?? [])))
                : '';
            $hasNumberedStatementIntro = preg_match(
                '/\\bPERHATIKAN(?:LAH)?\\s+(?:PERNYATAAN|DATA)\\b/iu',
                $activeStemForNumberedList
            ) === 1;
            $manualStatementMatch = [];
            $hasManualStatementLabel = preg_match('/^(\\d{1,2})[).]\\s+\\S/u', $primaryText, $manualStatementMatch) === 1;
            $manualStatementNumber = $hasManualStatementLabel ? (int) $manualStatementMatch[1] : 0;
            $automaticNumber = $block['automatic_number'] ?? null;
            $automaticStatementNumber = is_array($automaticNumber)
                && ($automaticNumber['format'] ?? null) === 'decimal'
                && !$isPrimaryQuestionListParagraph
                ? (int) ($automaticNumber['number'] ?? 0)
                : 0;
            $numberedStatementNumber = $hasManualStatementLabel ? $manualStatementNumber : $automaticStatementNumber;
            $isNumberedStatementSequenceItem = !$isPrimaryQuestionListParagraph
                && $active !== null
                && ($active['options'] ?? []) === []
                && !$isTableRow
                && !$isTaggedQuestionStart
                && ($numberedQuestionTypeHint['hint'] ?? null) === null
                && $numberedStatementNumber > 0
                && (($numberedStatementNumber === 1 && $hasNumberedStatementIntro)
                    || (int) ($active['numbered_statement_next'] ?? 0) === $numberedStatementNumber);
            if ($isNumberedStatementSequenceItem) {
                $active['numbered_statement_next'] = $numberedStatementNumber + 1;
                $isExplicitQuestionStart = false;
                $isAutomaticQuestionStart = false;
                $isQuestionStart = false;
                $questionMatch = [];
            }

            // Word's numPr label is not part of w:t. Materialize only members
            // of a numbered statement sequence; unrelated decimal numbers remain
            // eligible to start an independent question.
            $isManualStatementNumber = $isNumberedStatementSequenceItem && $hasManualStatementLabel;
            $isAutomaticStatementNumber = $isNumberedStatementSequenceItem
                && !$hasManualStatementLabel
                && is_array($automaticNumber)
                && ($automaticNumber['format'] ?? null) === 'decimal'
                && $primaryText !== '';
            if ($isAutomaticStatementNumber) {
                $statementSuffix = (string) ($automaticNumber['suffix'] ?? ')');
                $statementLabel = (string) ($automaticNumber['label'] ?? $automaticNumber['number'] ?? '');
                $statementPrefix = $statementLabel . ($statementSuffix !== '' ? $statementSuffix : ')') . ' ';
                $primaryText = $statementPrefix . $primaryText;
                $text = $statementPrefix . $text;
                foreach ($blockSourceFragments as &$sourceFragment) {
                    if (($sourceFragment['kind'] ?? null) !== 'WORD_PARAGRAPH_OOXML') {
                        continue;
                    }
                    $sourceXml = (string) ($sourceFragment['xml'] ?? '');
                    $prefixedXml = preg_replace(
                        '/^(<w:p\\b[^>]*>)/u',
                        '$1<w:r><w:t xml:space="preserve">' . $statementPrefix . '</w:t></w:r>',
                        $sourceXml,
                        1
                    );
                    if (is_string($prefixedXml) && $prefixedXml !== $sourceXml) {
                        $sourceFragment['xml'] = $prefixedXml;
                        $sourceFragment['xml_sha256'] = hash('sha256', $prefixedXml);
                    }
                }
                unset($sourceFragment);
            }

            $sectionTitle = $this->detectSubjectSection($primaryText);
            if ($sectionTitle !== null) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $currentSection = $sectionTitle;
                $stimulus = null;
                $answerSection = false;
                continue;
            }

            if ($isTableRow && $isQuestionStart) {
                preg_match($questionPattern, $primaryText, $questionMatch);
            }

            $isExplicitStimulusStart = preg_match('/^STIMULUS(?:\s*\[[A-Z0-9_-]+\])?\s*:?/iu', $primaryText) === 1;
            $isReadingPrompt = !$isQuestionStart
                && $active === null
                && preg_match('/^(?:BACA(?:LAH)?|CERMATI|SIMAK|PERHATIKAN)\b|^TEKS\s+BERIKUT\s+(?:UNTUK|DIGUNAKAN)\b/iu', $primaryText) === 1;
            $answerSectionText = $isTableRow ? trim(implode(' ', array_filter(array_map('trim', $cells)))) : $primaryText;
            $isAnswerKeyTableHeader = $isTableRow
                && preg_match('/\\b(?:NOMOR|NO\\.?|SOAL)\\b/iu', $answerSectionText) === 1
                && preg_match('/\\b(?:KUNCI|JAWABAN|ANSWER)\\b/iu', $answerSectionText) === 1;
            $isAnswerKeyLine = preg_match('/^(?:KUNCI(?:\\s+JAWABAN)?|JAWABAN)\\s*[:=]/iu', $answerSectionText) === 1;
            $isAnswerSectionHeading = !$isAnswerKeyLine && (
                $isAnswerKeyTableHeader
                || preg_match('/^(?:[A-Z0-9][.)]\\s*)?(?:KUNCI\\s+JAWABAN\\s+DAN\\s+PEDOMAN\\s+PENSKORAN|PEDOMAN\\s+PENSKORAN|KUNCI(?:\\s+JAWABAN)?|DAFTAR\\s+JAWABAN|JAWABAN\\s+SOAL|ANSWER\\s+KEY)\\b.*$/iu', $answerSectionText) === 1
            );

            if ($isAnswerSectionHeading) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $answerSection = true;
                $stimulus = null;
                continue;
            }

            if ($answerSection) {
                // Capture only explicitly numbered answer-key rows. Never infer
                // an answer from option formatting, color, bold text, or order.
                if (preg_match('/^(?:SOAL|NOMOR)\s+\d{1,3}\s*[.):]/iu', $primaryText) === 1) {
                    $answerSection = false;
                } else {
                    $answerLine = $primaryText;
                    $answerNumbering = $block['automatic_number'] ?? null;
                    if (is_array($answerNumbering)
                        && ($answerNumbering['format'] ?? null) === 'decimal'
                        && (int) ($answerNumbering['number'] ?? 0) > 0) {
                        $answerLabel = (string) ($answerNumbering['label'] ?? $answerNumbering['number']);
                        $answerSuffix = (string) ($answerNumbering['suffix'] ?? '.');
                        $answerLine = $answerLabel . ($answerSuffix !== '' ? $answerSuffix : '.') . ' ' . $answerLine;
                    }
                    $answerPairs = [];
                    if ($isTableRow && count($cells) >= 2) {
                        // Support answer-key tables with several number/key
                        // pairs in one row (e.g. 1 | A | 2 | C | 3 | B).
                        for ($pairIndex = 0; $pairIndex + 1 < count($cells); $pairIndex += 2) {
                            $numberCell = trim((string) $cells[$pairIndex]);
                            $valueCell = trim((string) $cells[$pairIndex + 1]);
                            if (preg_match('/^(?:SOAL\\s*)?(\\d{1,3})\\s*[.):=|\\-]?$/iu', $numberCell, $numberMatch) === 1
                                && $valueCell !== '') {
                                $answerPairs[] = [(int) $numberMatch[1], $valueCell];
                            }
                        }
                    }
                    if ($answerPairs === []
                        && preg_match('/^(?:SOAL\\s*)?(\\d{1,3})\\s*[.):=|\\-]\\s*(.+)$/iu', $answerLine, $answerMatch) === 1) {
                        $answerPairs[] = [(int) $answerMatch[1], trim($answerMatch[2])];
                    }
                    foreach ($answerPairs as [$answerNumber, $answerValue]) {
                        if ($answerNumber < 1 || $answerValue === '') {
                            continue;
                        }
                        if (isset($answerKeys[$answerNumber]) && $answerKeys[$answerNumber] !== $answerValue) {
                            $answerKeyWarnings[$answerNumber] = 'Terdapat lebih dari satu kunci jawaban berbeda untuk nomor ini; kunci tidak dipilih otomatis.';
                            unset($answerKeys[$answerNumber]);
                        } elseif (!isset($answerKeyWarnings[$answerNumber])) {
                            $answerKeys[$answerNumber] = $answerValue;
                        }
                    }
                    // A plain one-answer-per-paragraph list is positional only
                    // when its complete length matches the detected question set.
                    // Keep source values until every question has been parsed.
                    if ($answerPairs === [] && !is_array($answerNumbering)
                        && preg_match('/^(?:[A-Ea-e]|[1-5]|BENAR|SALAH|TRUE|FALSE|B|S)(?:\\s*[-–—,;&+]\\s*(?:[A-Ea-e]|[1-5]|BENAR|SALAH|TRUE|FALSE|B|S))*[.)]?$/iu', trim($answerLine)) === 1) {
                        $sequentialAnswerKeys[] = rtrim(trim($answerLine), '.)');
                    }
                    continue;
                }
            }

            // An explicit "untuk menjawab soal/pertanyaan nomor ..." cue
            // starts a shared reading stimulus even when the cue itself is short.
            // In particular, do not let it leak into the preceding completed stem.
            $numberedStimulusRange = !$isQuestionStart && !$answerSection
                ? $this->extractStimulusQuestionRange($primaryText)
                : null;
            $isNumberedStimulusCue = is_array($numberedStimulusRange)
                && preg_match('/\\buntuk\\s+menjawab\\s+(?:soal|pertanyaan)\\s+nomor\\b/iu', $primaryText) === 1;
            if ($isNumberedStimulusCue) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $stimulus = [
                    'id' => 'STIMULUS-' . ($locator['sequence'] ?? (count($rawQuestions) + 1)),
                    'content' => $primaryText,
                    'source' => $locator,
                    'scope' => 'SHARED',
                    'first_question_pending' => true,
                    'unsupported_blocks' => $blockUnsupported,
                    'unsupported_features' => $blockUnsupportedFeatures,
                    'source_fragments' => $blockSourceFragments,
                    'source_warnings' => $blockWarnings,
                    'table_rows' => [],
                    'question_numbers' => $numberedStimulusRange,
                    'quote_boxes' => [],
                    'has_table_content' => false,
                ];
                continue;
            }

            // A completed question may be followed by an unnumbered reading
            // prompt before the next tagged/automatically numbered question.
            // Close that question first so the prompt and following paragraphs
            // become the next stimulus instead of leaking into its stem.
            $isReadingPromptCandidate = !$isQuestionStart
                && preg_match('/^(?:BACA(?:LAH)?|CERMATI|SIMAK|PERHATIKAN)\\b|^TEKS\\s+BERIKUT\\s+(?:UNTUK|DIGUNAKAN)\\b/iu', $primaryText) === 1;
            $activeQuestionComplete = $active !== null
                && ((count($active['options'] ?? []) >= 2)
                    || ($this->isTrueFalseGroupHint($active['hint'] ?? null) && count($active['statements'] ?? []) >= 3));
            if ($activeQuestionComplete && $isReadingPromptCandidate) {
                $rawQuestions[] = $active;
                $active = null;
            }

            // A paragraph or table after the final option/statement starts the
            // next reading stimulus; it must not be appended to the prior stem.
            $activeQuestionComplete = $active !== null
                && ((count($active['options'] ?? []) >= 2)
                    || ($this->isTrueFalseGroupHint($active['hint'] ?? null)
                        && count($active['statements'] ?? []) >= 3));

            if ($midQuestionTypeTag !== null && !$activeQuestionComplete && $active !== null) {
                $readingContext = trim(implode("\n", $active['stem_parts'] ?? []));
                if ($readingContext !== '') {
                    if (empty($active['stimulus'])) {
                        $active['stimulus'] = [
                            'id' => 'STIMULUS-' . ($active['number'] ?? ($locator['sequence'] ?? count($rawQuestions) + 1)),
                            'content' => $readingContext,
                            'source' => $active['locator'] ?? $locator,
                            'scope' => 'ONE_QUESTION',
                            'first_question_pending' => false,
                            'unsupported_blocks' => [],
                            'unsupported_features' => [],
                            'source_fragments' => [],
                            'source_warnings' => [],
                            'table_rows' => [],
                            'question_numbers' => [(int) ($active['number'] ?? 0)],
                            'quote_boxes' => [],
                            'has_table_content' => false,
                        ];
                    } else {
                        $active['stimulus']['content'] = trim(
                            (string) ($active['stimulus']['content'] ?? '') . "\n" . $readingContext
                        );
                        $active['stimulus']['scope'] = 'ONE_QUESTION';
                    }
                    $active['stem_parts'] = [];
                }

                $active['hint'] = $midQuestionTypeTag['hint'];
                $active['expected_selections'] = $this->extractExpectedSelections($active['hint']);
                $cleanQuestionText = trim((string) ($midQuestionTypeTag['header'] ?? ''));
                if ($cleanQuestionText !== '') {
                    $active['stem_parts'][] = $cleanQuestionText;
                }
                $primaryText = $cleanQuestionText;
                $text = $cleanQuestionText;
            }

            $isTableOptionRow = $isTableRow && $active !== null
                && $this->extractTableOptions($cells, $active['hint'] ?? null, $this->isBareLetterOptionRow($cells, $active)) !== [];
            $automaticOptionCandidate = $block['automatic_number'] ?? null;
            $isAutomaticOptionParagraph = $active !== null
                && is_array($automaticOptionCandidate)
                && in_array(($automaticOptionCandidate['format'] ?? null), ['lowerLetter', 'upperLetter'], true)
                && in_array((int) ($automaticOptionCandidate['number'] ?? 0), [1, 2, 3, 4, 5], true)
                && $primaryText !== '';
            $isOptionLikeParagraph = $isOptionParagraph || $isAutomaticOptionParagraph
                || preg_match('/^[A-E]\\s*[.)=:]\\s*/iu', $primaryText) === 1;
            $isLongUnpromptedStimulus = mb_strlen($primaryText) >= 120
                && !$isOptionLikeParagraph
                && !$isTableRow;
            if (!$isQuestionStart && $activeQuestionComplete && !$isOptionLikeParagraph && !$isTableOptionRow
                && !$isReadingPrompt && !$isExplicitStimulusStart && !$isAnswerKeyLine
                && !$isAnswerSectionHeading && !$answerSection && $isLongUnpromptedStimulus) {
                $rawQuestions[] = $active;
                $active = null;
                $stimulus = [
                    'id' => 'STIMULUS-' . ($locator['sequence'] ?? (count($rawQuestions) + 1)),
                    'content' => '',
                    'source' => $locator,
                    'scope' => 'SHARED',
                    'first_question_pending' => true,
                    'unsupported_blocks' => [],
                    'unsupported_features' => [],
                    'source_fragments' => [],
                    'source_warnings' => [],
                    'table_rows' => [],
                    'question_numbers' => $this->extractStimulusQuestionRange($primaryText),
                    'quote_boxes' => [],
                    'has_table_content' => false,
                ];
            }

            if ($isTableRow && $this->extractStimulusQuestionRange($primaryText) !== null
                && count(array_filter($cells, fn ($cell) => trim((string) $cell) !== '')) === 1
                && preg_match('/(?:untuk\\s+menjawab|soal\\s+nomor)/iu', $primaryText) === 1
                && !$answerSection) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $stimulus = [
                    'id' => 'STIMULUS-' . ($locator['sequence'] ?? (count($rawQuestions) + 1)),
                    'content' => $primaryText,
                    'source' => $locator,
                    'scope' => 'SHARED',
                    'first_question_pending' => true,
                    'unsupported_blocks' => $blockUnsupported,
                    'unsupported_features' => $blockUnsupportedFeatures,
                    'source_fragments' => $blockSourceFragments,
                    'source_warnings' => $blockWarnings,
                    'table_rows' => [$cells],
                    'question_numbers' => $this->extractStimulusQuestionRange($primaryText),
                    'quote_boxes' => [],
                    'has_table_content' => true,
                ];
                continue;
            }

            if ($isTableRow) {
                if ($active !== null) {
                    $active['has_table_content'] = true;
                } elseif ($stimulus !== null) {
                    $stimulus['has_table_content'] = true;
                }
            }

            if (($blockUnsupported !== [] || $blockWarnings !== []) && !$isQuestionStart && !$isExplicitStimulusStart && !$isReadingPrompt) {
                if ($active !== null) {
                    $active['unsupported_blocks'] = array_merge($active['unsupported_blocks'] ?? [], $blockUnsupported);
                    $active['unsupported_features'] = array_merge($active['unsupported_features'] ?? [], $blockUnsupportedFeatures);
                    // A paragraph beginning with A./B./C./D. belongs to that option.
                    // Its image fragments are attached when the option record is created below.
                    if (!$isOptionParagraph && !$isPendingOptionImageOnlyBlock) {
                        $active['source_fragments'] = array_merge($active['source_fragments'] ?? [], $blockSourceFragments);
                    }
                    $active['source_warnings'] = array_merge($active['source_warnings'] ?? [], $blockWarnings);
                } elseif ($stimulus !== null) {
                    $stimulus['unsupported_blocks'] = array_merge($stimulus['unsupported_blocks'] ?? [], $blockUnsupported);
                    $stimulus['unsupported_features'] = array_merge($stimulus['unsupported_features'] ?? [], $blockUnsupportedFeatures);
                    $stimulus['source_fragments'] = array_merge($stimulus['source_fragments'] ?? [], $blockSourceFragments);
                    $stimulus['source_warnings'] = array_merge($stimulus['source_warnings'] ?? [], $blockWarnings);
                }
            }

            if ($blockUnsupported === [] && $blockWarnings === [] && !$isQuestionStart && !$isExplicitStimulusStart && !$isReadingPrompt) {
                if ($active !== null && !$isOptionParagraph) {
                    $active['source_fragments'] = array_merge($active['source_fragments'] ?? [], $blockSourceFragments);
                } elseif ($stimulus !== null && !$answerSection) {
                    $stimulus['source_fragments'] = array_merge($stimulus['source_fragments'] ?? [], $blockSourceFragments);
                }
            }

            // Word can keep an automatically generated option label on an
            // otherwise empty paragraph and place the option text in the next
            // paragraph. Preserve that list item as a pending option before the
            // empty-paragraph early return below.
            if ($active !== null
                && $primaryText === ''
                && is_array($automaticOptionCandidate)
                && in_array(($automaticOptionCandidate['format'] ?? null), ['lowerLetter', 'upperLetter'], true)
                && in_array((int) ($automaticOptionCandidate['number'] ?? 0), [1, 2, 3, 4, 5], true)) {
                $pendingOptionKey = chr(64 + (int) $automaticOptionCandidate['number']);
                $active['options'][] = [
                    'option_key' => $pendingOptionKey,
                    'content' => '',
                    'source_fragments' => [],
                ];
                $active['pending_option_media_key'] = $pendingOptionKey;
            }

            if ($primaryText === '') {
                // Word often stores the option label (e.g. "A.") and its picture
                // in separate paragraphs. Bind a following image-only paragraph
                // to the immediately preceding option instead of the question stem.
                $imageOnlyFragments = array_values(array_filter(
                    $blockSourceFragments,
                    fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                ));
                if ($active !== null && $imageOnlyFragments !== []) {
                    $pendingOptionKey = strtoupper((string) ($active['pending_option_media_key'] ?? ''));
                    $optionIndex = null;
                    if (in_array($pendingOptionKey, ['A', 'B', 'C', 'D'], true)) {
                        foreach (($active['options'] ?? []) as $candidateIndex => $candidateOption) {
                            if (strtoupper((string) ($candidateOption['option_key'] ?? '')) === $pendingOptionKey) {
                                $optionIndex = $candidateIndex;
                                break;
                            }
                        }
                    }
                    if ($optionIndex !== null) {
                        $active['options'][$optionIndex]['source_fragments'] = array_merge(
                            $active['options'][$optionIndex]['source_fragments'] ?? [],
                            $imageOnlyFragments
                        );
                    } else {
                        $active['source_fragments'] = array_merge($active['source_fragments'] ?? [], $imageOnlyFragments);
                    }
                    continue;
                }
                continue;
            }

            if ($active !== null && !$isOptionParagraph) {
                $pendingKey = strtoupper((string) ($active['pending_option_media_key'] ?? ''));
                $nextBlockIsAutomaticOption = is_array($automaticOptionCandidate)
                    && in_array(($automaticOptionCandidate['format'] ?? null), ['lowerLetter', 'upperLetter'], true)
                    && in_array((int) ($automaticOptionCandidate['number'] ?? 0), [1, 2, 3, 4, 5], true);
                if ($pendingKey !== '' && !$isQuestionStart && !$answerSection && !$isReadingPrompt
                    && !$nextBlockIsAutomaticOption
                    && !preg_match('/^(?:KUNCI(?:\\s+JAWABAN)?|JAWABAN|STIMULUS|AKHIR\\s+STIMULUS)\\b/iu', $primaryText)) {
                    foreach ($active['options'] as &$pendingOption) {
                        if (strtoupper((string) ($pendingOption['option_key'] ?? '')) === $pendingKey) {
                            $existingOptionText = trim((string) ($pendingOption['content'] ?? ''));
                            $pendingOption['content'] = trim($existingOptionText === ''
                                ? $primaryText
                                : $existingOptionText . ' ' . $primaryText);
                            $pendingOption['source_fragments'] = array_merge($pendingOption['source_fragments'] ?? [], $blockSourceFragments);
                            unset($pendingOption);
                            unset($active['pending_option_media_key']);
                            continue 2;
                        }
                    }
                    unset($pendingOption);
                }
                unset($active['pending_option_media_key']);
            }

            if (preg_match('/^(?:KUNCI(?:\s+JAWABAN)?|JAWABAN)\s*[:=]\s*([A-E])\s*[.)]?\s*$/iu', $text, $inlineAnswerMatch)) {
                $answerNumber = (int) ($active['number'] ?? 0);
                if ($answerNumber > 0) {
                    $answerValue = strtoupper($inlineAnswerMatch[1]);
                    if (isset($answerKeys[$answerNumber]) && $answerKeys[$answerNumber] !== $answerValue) {
                        $answerKeyWarnings[$answerNumber] = 'Terdapat lebih dari satu kunci jawaban berbeda untuk nomor ini; kunci tidak dipilih otomatis.';
                        unset($answerKeys[$answerNumber]);
                    } elseif (!isset($answerKeyWarnings[$answerNumber])) {
                        $answerKeys[$answerNumber] = $answerValue;
                    }
                }
                continue;
            }

            // Capture descriptive short-answer keys before the generic answer-line
            // discard below. This handles paragraph and table-row blocks uniformly.
            if ($active !== null
                && $this->resolveType($active) === 'SHORT_ANSWER'
                && preg_match('/^(?:KUNCI(?:\s+JAWABAN)?|JAWABAN)\s*[:=]\s*(.+)$/iu', trim($text), $shortAnswerMatch) === 1) {
                $answerValue = trim($shortAnswerMatch[1]);
                if ($answerValue !== '') {
                    $questionNumber = (int) $active['number'];
                    if (isset($answerKeys[$questionNumber]) && $answerKeys[$questionNumber] !== $answerValue) {
                        $answerKeyWarnings[$questionNumber] = 'Terdapat lebih dari satu kunci jawaban berbeda untuk nomor ini; kunci tidak dipilih otomatis.';
                        unset($answerKeys[$questionNumber]);
                    } elseif (!isset($answerKeyWarnings[$questionNumber])) {
                        $answerKeys[$questionNumber] = $answerValue;
                    }
                }
                continue;
            }

            if (preg_match('/^(?:KUNCI(?:\s+JAWABAN)?|JAWABAN)\s*[:=]\s*.+$/iu', $text)) {
                continue;
            }
            if (preg_match('/^([a-c])\s*[.)=:]\s*(.+)$/iu', $text, $statementMatch)
                && $active !== null
                && $this->isTrueFalseGroupHint($active['hint'] ?? null)) {
                $active['statements'][] = [
                    'id' => 's' . strtolower($statementMatch[1]),
                    'text' => trim($statementMatch[2]),
                    'is_true' => null,
                ];
                continue;
            }
            if (preg_match('/^(?:[☐□☑✓]|\[\s*\])\s*(.+)$/u', $text, $checkboxMatch)
                && $active !== null
                && ($this->isMultipleResponseHint($active['hint'] ?? null) || empty($active['hint']))) {
                if (empty($active['hint'])) {
                    $active['hint'] = 'PGK';
                    $active['inferred_type'] = true;
                }
                $content = trim(preg_replace('/^[A-E]\s*[.)=:]\s*/iu', '', $checkboxMatch[1]));
                if ($content !== '') {
                    $active['options'][] = ['option_key' => chr(65 + count($active['options'])), 'content' => $content];
                }
                continue;
            }
            $inline = $this->extractInlineOptions($text);
            if ($inline !== null) {
                if ($inline['stem'] !== '') {
                    $active['stem_parts'][] = $inline['stem'];
                }
                $active['options'] = array_merge($active['options'], $inline['options']);
                continue;
            }

            if (preg_match('/^(?:[A-Z0-9][.)]\s*)?(?:KUNCI\s+JAWABAN\s+DAN\s+PEDOMAN\s+PENSKORAN|PEDOMAN\s+PENSKORAN|KUNCI(?:\s+JAWABAN)?|DAFTAR\s+JAWABAN|JAWABAN\s+SOAL|ANSWER\s+KEY)\b.*$/iu', $primaryText)) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $answerSection = true;
                // An answer-key section closes question parsing, not the shared reading stimulus.
                continue;
            }

            if (preg_match('/^(?:AKHIR\s+STIMULUS|END\s+STIMULUS)\s*$/iu', $primaryText)) {
                $stimulus = null;
                continue;
            }

            if (preg_match('/^(?:STIMULUS)(?:\s*\[([A-Z0-9_-]+)\])?\s*:?\s*(.*)$/iu', $primaryText, $stimulusMatch)) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $stimulus = [
                    'id' => strtoupper($stimulusMatch[1] ?? ('STIMULUS-' . ($locator['sequence'] ?? count($rawQuestions) + 1))),
                    'content' => trim($stimulusMatch[2] ?? ''),
                    'source' => $locator,
                    'scope' => 'SHARED',
                    'first_question_pending' => true,
                    'unsupported_blocks' => $blockUnsupported,
                    'unsupported_features' => $blockUnsupportedFeatures,
                    'source_fragments' => $blockSourceFragments,
                    'source_warnings' => $blockWarnings,
                    'table_rows' => [],
                    'question_numbers' => $this->extractStimulusQuestionRange($primaryText),
                    'quote_boxes' => [],
                ];
                continue;
            }



            // A numbered question may legitimately begin with "Perhatikan ...".
            // Do not consume that paragraph as a standalone/shared stimulus before
            // the automatic Word question-numbering branch can create the question.
            if (!$isQuestionStart
                && $active === null
                && preg_match('/^(?:BACA(?:LAH)?|CERMATI|SIMAK|PERHATIKAN)\b|^TEKS\s+BERIKUT\s+(?:UNTUK|DIGUNAKAN)\b/iu', $primaryText) === 1) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                    $active = null;
                }
                $isSingleQuestionPrompt = preg_match('/^PERHATIKAN\b/iu', $primaryText) === 1;
                $stimulus = [
                    'id' => 'STIMULUS-' . ($locator['sequence'] ?? (count($rawQuestions) + 1)),
                    'content' => $primaryText,
                    'source' => $locator,
                    'scope' => $isSingleQuestionPrompt ? 'ONE_QUESTION' : 'SHARED',
                    'first_question_pending' => true,
                    'unsupported_blocks' => $blockUnsupported,
                    'unsupported_features' => $blockUnsupportedFeatures,
                    'source_fragments' => $blockSourceFragments,
                    'source_warnings' => $blockWarnings,
                    'table_rows' => [],
                    'question_numbers' => $this->extractStimulusQuestionRange($primaryText),
                    'quote_boxes' => [],
                ];
                continue;
            }

            if ($isQuestionStart) {
                if ($active !== null) {
                    $rawQuestions[] = $active;
                }
                $number = (int) (($questionMatch[1] ?? '') !== '' ? $questionMatch[1] : ($questionMatch[2] ?? 0));
                if ($number < 1) {
                    $number = $lastDetectedQuestionNumber + 1;
                }
                $lastDetectedQuestionNumber = max($lastDetectedQuestionNumber, $number);
                if ($stimulus !== null) {
                    $stimulusNumbers = $stimulus['question_numbers'] ?? null;
                    $isInExplicitStimulusRange = is_array($stimulusNumbers)
                        && in_array($number, $stimulusNumbers, true);
                    $firstQuestionPending = !empty($stimulus['first_question_pending']);
                    $headerForStimulusCheck = trim($questionMatch[3] ?? '');
                    $referencesStimulus = preg_match('/\b(?:teks|bacaan|paragraf|cerita|cerpen|kutipan|wacana|isi|informasi)\b/iu', $headerForStimulusCheck) === 1;
                    if ((is_array($stimulusNumbers) && !$isInExplicitStimulusRange)
                        || (!is_array($stimulusNumbers) && !$firstQuestionPending && !$referencesStimulus)) {
                        $stimulus = null;
                    } elseif (!is_array($stimulusNumbers)) {
                        $stimulus['first_question_pending'] = false;
                    }
                }
                $header = trim($questionMatch[3] ?? '');
                $marker = $this->extractQuestionTypeHint($header);
                $hint = $marker['hint'];
                $header = $marker['header'];
                if (empty($hint) && preg_match('/TENTUKAN\\s+BENAR\\s+ATAU\\s+SALAH|BENAR\\s+ATAU\\s+SALAH\\s+UNTUK\\s+SETIAP/iu', $header) === 1) {
                    $hint = 'B/S';
                }
                $expectedSelections = $this->extractExpectedSelections($hint);
                $inline = $this->extractInlineOptions($header);
                $initialOptions = [];
                if ($inline !== null) {
                    $header = $inline['stem'];
                    $initialOptions = $inline['options'];
                }
                $header = trim(preg_replace('/(?:KUNCI|JAWABAN)\s*[:=]\s*.+$/iu', '', $header));

                $active = [
                    'number' => $number,
                    'number_source' => $isAutomaticQuestionStart
                        ? 'WORD_AUTOMATIC_NUMBERING'
                        : ($isTaggedQuestionStart ? 'SEQUENTIAL_TYPE_TAG' : 'EXPLICIT_TEXT'),
                    'numbering_num_id' => $isAutomaticQuestionStart ? (string) ($automaticNumber['num_id'] ?? '') : null,
                    'stem_parts' => $header !== '' ? [$header] : [],
                    'options' => $initialOptions,
                    'statements' => [],
                    'hint' => $hint,
                    'expected_selections' => $expectedSelections,
                    'locator' => $locator,
                    'quote_boxes' => [],
                    'stimulus' => $stimulus,
                    'source_section' => $currentSection,
                    'table_rows' => [],
                    'table_unclassified' => false,
                    'three_column_option_header' => null,
                    'inferred_type' => false,
                    'unsupported_blocks' => $blockUnsupported,
                    'unsupported_features' => $blockUnsupportedFeatures,
                    'source_fragments' => $blockSourceFragments,
                    'source_warnings' => $blockWarnings,
                    'has_table_content' => $isTableRow,
                ];
                if (($stimulus['scope'] ?? null) === 'ONE_QUESTION') {
                    $stimulus = null;
                }
                if ($isTableRow) {
                    $active['table_rows'][] = $cells;
                    if (preg_match('/(?:[☐□☑✓]|\\[\\s*\\])/u', implode(' ', $cells)) === 1 && empty($hint)) {
                        $hint = 'PGK';
                        $active['hint'] = 'PGK';
                        $active['inferred_type'] = true;
                    }
                    $optionCells = $tableHeaderContainsQuestion ? array_slice($cells, 1) : $cells;
                    if ($this->isThreeColumnOptionHeader($optionCells)) {
                        $active['three_column_option_header'] = array_slice($optionCells, 1);
                        continue;
                    }
                    $tableOptions = $this->extractTableOptions($optionCells, $hint);
                    if ($tableOptions !== []) {
                        foreach ($tableOptions as $tableOption) {
                            $cellIndex = (int) ($tableOption['_source_cell_index'] ?? -1)
                                + ($tableHeaderContainsQuestion ? 1 : 0);
                            unset($tableOption['_source_cell_index']);
                            $cellFragments = $block['cell_source_fragments'][$cellIndex] ?? [];
                            $tableOption['source_fragments'] = array_values(array_filter(
                                $cellFragments,
                                fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                            ));
                            $active['options'][] = $tableOption;
                        }
                    } elseif (count(array_filter($optionCells, fn ($cell) => trim((string) $cell) !== '')) > 0) {
                        $active['table_unclassified'] = true;
                        if (empty($block['has_nested_table'])) {
                            $active['stem_parts'][] = implode(' | ', $optionCells);
                        }
                    }
                }
                $answerSection = false;
                continue;
            }

            if ($active !== null && $isNumericOptionParagraph) {
                $active['options'][] = [
                    'option_key' => chr(65 + count($active['options'] ?? [])),
                    'content' => trim($primaryText),
                ];
                continue;
            }

            $automaticOption = $block['automatic_number'] ?? null;
            if ($active !== null
                && is_array($automaticOption)
                && in_array(($automaticOption['format'] ?? null), ['lowerLetter', 'upperLetter'], true)
                && in_array((int) ($automaticOption['number'] ?? 0), [1, 2, 3, 4, 5], true)
                && $primaryText !== ''
                && !preg_match('/^[A-E]\s*[.)=:]\s*/iu', $primaryText)) {
                $optionKey = chr(64 + (int) $automaticOption['number']);
                $active['options'][] = [
                    'option_key' => $optionKey,
                    'content' => preg_replace('/^[A-E]\\s*[.)=:]\\s*/iu', '', $primaryText) ?? $primaryText,
                ];
                $active['pending_option_media_key'] = $optionKey;
                continue;
            }

            if ($active === null) {
                if ($isTableRow) {
                    if ($stimulus !== null) {
                        $stimulus['has_table_content'] = true;
                        $stimulus['table_rows'][] = $cells;
                        if ($this->isQuoteBoxRow($block, $cells, $text)) {
                            $tableIndex = (int) ($locator['table'] ?? 0);
                            $stimulus['quote_boxes'][$tableIndex] ??= ['table_index' => $tableIndex, 'rows' => []];
                            $stimulus['quote_boxes'][$tableIndex]['rows'][] = ['cells' => $cells, 'text' => $text, 'source_fragments' => $blockSourceFragments];
                        }
                        if (empty($block['has_nested_table'])) {
                            $stimulus['content'] = trim(($stimulus['content'] ?? '') . "\n" . $text);
                        }
                    } elseif ($this->isQuoteBoxRow($block, $cells, $text)
                        && preg_match('/^(?:KUTIPAN|TEKS|BACAAN|WACANA)\b/iu', $text) === 1) {
                        $tableIndex = (int) ($locator['table'] ?? 0);
                        $stimulus = [
                            'id' => 'STIMULUS-' . ($locator['sequence'] ?? (count($rawQuestions) + 1)),
                            'content' => $text,
                            'source' => $locator,
                            'scope' => 'SHARED',
                            'unsupported_blocks' => [],
                            'unsupported_features' => [],
                            'source_fragments' => $blockSourceFragments,
                            'source_warnings' => [],
                            'table_rows' => [$cells],
                            'question_numbers' => null,
                            'quote_boxes' => [$tableIndex => ['table_index' => $tableIndex, 'rows' => [['cells' => $cells, 'text' => $text, 'source_fragments' => $blockSourceFragments]]]],
                            'has_table_content' => true,
                        ];
                    } else {
                        $excluded[] = [
                            'text' => mb_substr($text, 0, 500),
                            'locator' => $locator,
                            'reason' => 'Tabel sebelum soal tidak dikenali sebagai stimulus atau tabel soal; ditampilkan untuk pemeriksaan.',
                        ];
                    }
                    continue;
                }
                if ($stimulus !== null) {
                    $stimulus['content'] = trim(($stimulus['content'] ?? '') . "\n" . $text);
                    continue;
                }
                if (preg_match('/^(?:KISI[- ]KISI|IDENTITAS PENYUSUN|LEMBAR PENGESAHAN|CAPAIAN PEMBELAJARAN|TUJUAN PEMBELAJARAN)\b/iu', $primaryText)) {
                    $excluded[] = ['text' => mb_substr($primaryText, 0, 180), 'locator' => $locator, 'reason' => 'Konten administrasi/kisi-kisi tidak diimpor sebagai soal.'];
                } elseif ($primaryText !== '' && !$answerSection
                    && preg_match('/^(?:[A-E]\s*[.)=:]|KUNCI|JAWABAN)\b/iu', $primaryText) !== 1) {
                    // Capture unprompted title and reading paragraphs before the
                    // first question as a pending shared stimulus.
                    if ($stimulus === null) {
                        $stimulus = [
                            'id' => 'STIMULUS-' . ($locator['sequence'] ?? (count($rawQuestions) + 1)),
                            'content' => $primaryText,
                            'source' => $locator,
                            'scope' => 'SHARED',
                            'first_question_pending' => true,
                            'unsupported_blocks' => $blockUnsupported,
                            'unsupported_features' => $blockUnsupportedFeatures,
                            'source_fragments' => $blockSourceFragments,
                            'source_warnings' => $blockWarnings,
                            'table_rows' => [],
                            'question_numbers' => $this->extractStimulusQuestionRange($primaryText),
                            'quote_boxes' => [],
                        ];
                    } else {
                        $stimulus['content'] = trim(($stimulus['content'] ?? '') . "\n" . $primaryText);
                        $stimulus['source_fragments'] = array_merge($stimulus['source_fragments'] ?? [], $blockSourceFragments);
                        $stimulus['source_warnings'] = array_merge($stimulus['source_warnings'] ?? [], $blockWarnings);
                        $stimulus['unsupported_blocks'] = array_merge($stimulus['unsupported_blocks'] ?? [], $blockUnsupported);
                        $stimulus['unsupported_features'] = array_merge($stimulus['unsupported_features'] ?? [], $blockUnsupportedFeatures);
                    }
                }
                continue;
            }

            if ($isTableRow) {
                $active['table_rows'][] = $cells;
                if ($this->isQuoteBoxRow($block, $cells, $text)) {
                    $tableIndex = (int) ($locator['table'] ?? 0);
                    $active['quote_boxes'][$tableIndex] ??= ['table_index' => $tableIndex, 'rows' => []];
                    $active['quote_boxes'][$tableIndex]['rows'][] = [
                        'cells' => $cells,
                        'text' => $text,
                        'source_fragments' => $blockSourceFragments,
                    ];
                    $active['stem_parts'][] = $text;
                    continue;
                }
                if ($this->isThreeColumnOptionHeader($cells)) {
                    $active['three_column_option_header'] = array_slice($cells, 1);
                    continue;
                }
                if (is_array($active['three_column_option_header'] ?? null)) {
                    $comparisonOption = $this->extractThreeColumnOption($cells, $active['three_column_option_header'], count($active['options'] ?? []));
                    if ($comparisonOption !== null) {
                        $comparisonFragments = [];
                        foreach ([1, 2] as $comparisonCellIndex) {
                            $comparisonFragments = array_merge(
                                $comparisonFragments,
                                $block['cell_source_fragments'][$comparisonCellIndex] ?? []
                            );
                        }
                        $comparisonOption['source_fragments'] = array_values(array_filter(
                            $comparisonFragments,
                            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                        ));
                        $active['options'][] = $comparisonOption;
                        continue;
                    }
                }
                if ($this->isTrueFalseHeaderRow($cells)) {
                    if (empty($active['hint'])) {
                        $active['hint'] = 'B/S';
                        $active['inferred_type'] = true;
                    }
                    continue;
                }
                if ($this->isTrueFalseGroupHint($active['hint'])) {
                    $statementText = trim((string) ($cells[0] ?? ''));
                    if ($statementText !== '') {
                        $statementText = trim(preg_replace('/^(?:[a-c]|\d{1,2})\s*[.)=:]\s*/iu', '', $statementText));
                        $statementId = 's' . chr(97 + count($active['statements']));
                        $active['statements'][] = ['id' => $statementId, 'text' => $statementText, 'is_true' => null];
                        continue;
                    }
                }
                if (preg_match('/(?:[☐□☑✓]|\\[\\s*\\])/u', implode(' ', $cells)) === 1 && empty($active['hint'])) {
                    $active['hint'] = 'PGK';
                    $active['inferred_type'] = true;
                }
                $tableOptions = $this->extractTableOptions($cells, $active['hint'], $this->isBareLetterOptionRow($cells, $active));
                // Image-only choices are sometimes represented by a cell
                // containing just "A." plus an embedded drawing. Add them
                // even when other cells in the same row contain text options.
                foreach ($cells as $cellIndex => $cellText) {
                    if (preg_match('/^([A-E])\\s*[.)=:]?$/iu', trim((string) $cellText), $labelOnlyMatch) !== 1) {
                        continue;
                    }
                    $imageOptionKey = strtoupper($labelOnlyMatch[1]);
                    if (in_array($imageOptionKey, array_column($tableOptions, 'option_key'), true)) {
                        continue;
                    }
                    $cellFragments = $block['cell_source_fragments'][$cellIndex] ?? [];
                    $hasCellImage = count(array_filter(
                        $cellFragments,
                        fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                    )) > 0;
                    if ($hasCellImage) {
                        $tableOptions[] = [
                            'option_key' => $imageOptionKey,
                            'content' => '',
                            '_source_cell_index' => $cellIndex,
                        ];
                    }
                }
                if ($tableOptions !== []) {
                    foreach ($tableOptions as $tableOption) {
                        $cellIndex = (int) ($tableOption['_source_cell_index'] ?? -1);
                        unset($tableOption['_source_cell_index']);
                        $cellFragments = $block['cell_source_fragments'][$cellIndex] ?? [];
                        $tableOption['source_fragments'] = array_values(array_filter(
                            $cellFragments,
                            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                        ));
                        $active['options'][] = $tableOption;
                    }
                    continue;
                }
                if (preg_match('/MATCH|JODOH/iu', (string) ($active['hint'] ?? '')) === 1) {
                    continue;
                }
                $active['table_unclassified'] = true;
                if (empty($block['has_nested_table'])) {
                    $active['stem_parts'][] = $text;
                }
                continue;
            }

            // Preserve the complete ordered paragraph OOXML for options and media.
            if (preg_match('/^([A-E])\\s*[.)=:]\\s*(.*)$/iu', $text, $optionMatch)) {
                // Preserve the complete ordered paragraph OOXML for the option.
                // The media extractor still consumes only IMAGE_REFERENCE fragments,
                // while the importer can later resolve relationship IDs back to
                // private MediaAsset IDs without losing inline text/image positions.
                $optionSourceFragments = array_values($blockSourceFragments);
                $optionKey = strtoupper($optionMatch[1]);
                $active['options'][] = [
                    'option_key' => $optionKey,
                    'content' => trim($optionMatch[2]),
                    'source_fragments' => $optionSourceFragments,
                ];
                $active['pending_option_media_key'] = $optionKey;
                continue;
            }
            if ($active !== null && !$isTableRow && ($active['options'] ?? []) === []
                && in_array(mb_strtoupper(trim((string) ($active['hint'] ?? ''))), ['', 'PG', 'PGK'], true)
                && preg_match('/(?:\\?|…|\\.\\.\\.|\\b(?:adalah|ialah|yaitu))\\s*$/iu', trim((string) end($active['stem_parts']))) === 1
                && $this->isUnformattedPgOptionRun($blocks, $blockIndex)) {
                $active['hint'] = $active['hint'] ?: 'PG';
                $active['inferred_type'] = true;
                $active['unformatted_option_candidates'] = true;
                $active['options'][] = ['option_key' => 'A', 'content' => $text, 'source_fragments' => $blockSourceFragments];
                continue;
            }
            if ($active !== null && !empty($active['unformatted_option_candidates'])
                && !$isQuestionStart && !$isTableRow && $primaryText !== ''
                && count($active['options'] ?? []) < 5
                && !preg_match('/^(?:KUNCI(?:\\s+JAWABAN)?|JAWABAN|STIMULUS|AKHIR\\s+STIMULUS)\\b/iu', $primaryText)) {
                $active['options'][] = [
                    'option_key' => chr(65 + count($active['options'])),
                    'content' => $primaryText,
                    'source_fragments' => $blockSourceFragments,
                ];
                continue;
            }
            $active['stem_parts'][] = $text;
        }

        if ($active !== null) {
            $rawQuestions[] = $active;
        }
        if (count($rawQuestions) > self::MAX_QUESTIONS) {
            throw ValidationException::withMessages(['docx' => 'Maksimal 500 soal dalam satu dokumen DOCX.']);
        }

        $sequentialAnswerKeysMatch = $answerKeys === []
            && $sequentialAnswerKeys !== []
            && count($sequentialAnswerKeys) === count($rawQuestions);
        $sequentialAnswerKeyWarning = $sequentialAnswerKeys !== [] && !$sequentialAnswerKeysMatch
            ? 'Jumlah kunci jawaban berurutan (' . count($sequentialAnswerKeys)
                . ') tidak sama dengan jumlah soal (' . count($rawQuestions)
                . '); kunci tidak diterapkan otomatis. Periksa kunci pada preview.'
            : null;

        $questions = [];
        foreach ($rawQuestions as $rawIndex => $raw) {
            $number = $raw['number'];
            $sourceKeyForInference = trim((string) ($answerKeys[(int) $number]
                ?? ($sequentialAnswerKeysMatch ? ($sequentialAnswerKeys[$rawIndex] ?? '') : '')));
            // Some Word table-to-paragraph fallbacks flatten a multi-column row
            // into "unlabelled A | B. ... | C. ...". Recover only the strong
            // trailing-pipe pattern when the remaining labels are a complete
            // ordered B-E run; ordinary stem prose is never promoted to an option.
            $lastStemPart = trim((string) end($raw['stem_parts']));
            $rawOptionKeys = array_map(
                static fn (array $option): string => strtoupper(trim((string) ($option['option_key'] ?? ''))),
                $raw['options'] ?? []
            );
            $expectedFollowingKeys = count($rawOptionKeys) >= 2 && count($rawOptionKeys) <= 4
                ? range('B', chr(ord('B') + count($rawOptionKeys) - 1))
                : [];
            $sortedFollowingKeys = $rawOptionKeys;
            sort($sortedFollowingKeys);
            if ($lastStemPart !== ''
                && preg_match('/^(.+?)\\s*\\|$/u', $lastStemPart, $unlabelledFirstMatch) === 1
                && $expectedFollowingKeys !== []
                && $sortedFollowingKeys === $expectedFollowingKeys
                && count($rawOptionKeys) === count(array_unique($rawOptionKeys))
                && trim($unlabelledFirstMatch[1]) !== '') {
                $firstOptionFragments = array_values(array_filter(
                    $raw['source_fragments'] ?? [],
                    static fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                        && (int) ($fragment['table_cell_index'] ?? 0) === 1
                ));
                if ($firstOptionFragments === []) {
                    $unlocatedImages = array_values(array_filter(
                        $raw['source_fragments'] ?? [],
                        static fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                    ));
                    if (count($unlocatedImages) === 1) {
                        $firstOptionFragments = $unlocatedImages;
                    }
                }
                $raw['options'][] = [
                    'option_key' => 'A',
                    'content' => trim($unlabelledFirstMatch[1]),
                    'source_fragments' => $firstOptionFragments,
                ];
                array_pop($raw['stem_parts']);
                if ($firstOptionFragments !== []) {
                    $firstOptionTargets = array_fill_keys(array_map(
                        static fn (array $fragment): string => (string) ($fragment['target'] ?? ''),
                        $firstOptionFragments
                    ), true);
                    $raw['source_fragments'] = array_values(array_filter(
                        $raw['source_fragments'] ?? [],
                        static fn (array $fragment): bool => !(
                            ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                            && isset($firstOptionTargets[(string) ($fragment['target'] ?? '')])
                        )
                    ));
                }
            }
            $inferenceText = mb_strtoupper(implode(' ', $raw['stem_parts'] ?? []));
            if (!isset($raw['expected_selections'])) {
                $raw['expected_selections'] = $this->extractExpectedSelections($inferenceText);
            }
            if (empty($raw['hint']) && preg_match('/TENTUKAN\\s+BENAR\\s+ATAU\\s+SALAH|BENAR\\s+ATAU\\s+SALAH\\s+UNTUK\\s+SETIAP/iu', $inferenceText) === 1) {
                $raw['hint'] = 'B/S';
                $raw['inferred_type'] = true;
            }
            if (empty($raw['hint']) && preg_match('/PILIH(?:LAH)?\\s+(?:DUA|2)\\s+JAWABAN|PILIH\\s+LEBIH\\s+DARI\\s+SATU|JAWABAN\\s+BENAR\\s+LEBIH\\s+DARI\\s+SATU/iu', $inferenceText) === 1) {
                $raw['hint'] = 'PGK';
                $raw['inferred_type'] = true;
            }
            $keyForInference = preg_replace('/\\bPERNYATAAN\\s*/iu', '', $sourceKeyForInference) ?? $sourceKeyForInference;
            $keyTokensForInference = preg_split('/(?:\\s*[-–—,;&+]\\s*|\\s+DAN\\s+)/iu', $keyForInference, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $booleanKeyTokens = array_map(fn (string $token): ?bool => $this->booleanToken(trim($token, ".:()[]{} ")), $keyTokensForInference);
            if (empty($raw['hint']) && count($keyTokensForInference) >= 2 && !in_array(null, $booleanKeyTokens, true)) {
                $raw['hint'] = 'B/S';
                $raw['inferred_type'] = true;
            } elseif (count($keyTokensForInference) > 1
                && count($raw['options'] ?? []) >= 2
                && in_array(mb_strtoupper(trim((string) ($raw['hint'] ?? ''))), ['', 'PG'], true)) {
                // Multiple explicit option keys are authoritative evidence of PGK,
                // even when the document's generic type marker says only PG.
                $raw['hint'] = 'PGK';
                $raw['inferred_type'] = true;
            }
            if (empty($raw['hint']) && count($raw['options'] ?? []) >= 2 && count($raw['options'] ?? []) <= 5) {
                $optionKeys = array_map(
                    static fn (array $option): string => strtoupper(trim((string) ($option['option_key'] ?? ''))),
                    $raw['options']
                );
                $sortedOptionKeys = $optionKeys;
                sort($sortedOptionKeys);
                $expectedOptionKeys = range('A', chr(ord('A') + count($sortedOptionKeys) - 1));
                if ($sortedOptionKeys === $expectedOptionKeys
                    && count($optionKeys) === count(array_unique($optionKeys))
                    && collect($raw['options'])->every(
                        static fn (array $option): bool => trim((string) ($option['content'] ?? '')) !== ''
                    )) {
                    // A complete A-E labelled sequence is sufficient evidence
                    // to expose a PG preview even when the source omits [PG].
                    $raw['hint'] = 'PG';
                    $raw['inferred_type'] = true;
                }
            }
            if (empty($raw['hint'])) {
                $inferredHint = $this->inferQuestionTypeHintFromStructure($raw, $sourceKeyForInference);
                if ($inferredHint !== null) {
                    $raw['hint'] = $inferredHint;
                    $raw['inferred_type'] = true;
                }
            }
            if ($this->isTrueFalseGroupHint($raw['hint'] ?? null)
                && count($raw['statements'] ?? []) === 0
                && count($raw['options'] ?? []) >= 3) {
                $inferredStatements = [];
                foreach (array_values($raw['options']) as $statementIndex => $option) {
                    $statementText = trim((string) ($option['content'] ?? ''));
                    if ($statementText !== '') {
                        $inferredStatements[] = [
                            'id' => 's' . chr(97 + $statementIndex),
                            'text' => $statementText,
                            'is_true' => null,
                        ];
                    }
                }
                if (count($inferredStatements) >= 3) {
                    $raw['statements'] = $inferredStatements;
                    $raw['options'] = [];
                }
            }
            // Missing type markers are not silently treated as PG. A complete, explicitly labelled option structure may still be inferred above; otherwise the type remains UNSUPPORTED for teacher review.
            $type = $this->resolveType($raw);
            $mappedOptions = array_values($raw['options'] ?? []);
            $normalizedOptionTexts = array_values(array_unique(array_filter(array_map(
                fn (array $option): string => $this->normalizeOptionTextForComparison((string) ($option['content'] ?? '')),
                $mappedOptions
            ))));
            $stemParts = array_values($raw['stem_parts'] ?? []);
            while ($stemParts !== []) {
                $lastStemPart = (string) end($stemParts);
                if ($lastStemPart === ''
                    || !in_array($this->normalizeOptionTextForComparison($lastStemPart), $normalizedOptionTexts, true)) {
                    break;
                }
                array_pop($stemParts);
            }
            $stem = trim(implode("\n", $stemParts));
            $stemSourceFragments = array_values(array_filter(
                $raw['source_fragments'] ?? [],
                fn (array $fragment): bool => !$this->sourceFragmentMatchesOptionText($fragment, $normalizedOptionTexts)
            ));
            $errors = [];
            if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'UNSUPPORTED'], true)
                && count($mappedOptions) >= 2
                && count($mappedOptions) <= 5) {
                // Word tables are traversed row-by-row, while teachers commonly
                // place A/C on the first row and B/D on the second. Restore the
                // logical option order before assigning normalized option keys.
                $optionKeysBeforeNormalization = array_map(
                    fn (array $option): string => strtoupper((string) ($option['option_key'] ?? '')),
                    $mappedOptions
                );
                $hasUniqueExplicitLabels = count($optionKeysBeforeNormalization) === count(array_unique($optionKeysBeforeNormalization))
                    && !in_array('', $optionKeysBeforeNormalization, true);
                if ($hasUniqueExplicitLabels) {
                    usort($mappedOptions, static fn (array $left, array $right): int =>
                        strcmp(
                            strtoupper((string) ($left['option_key'] ?? '')),
                            strtoupper((string) ($right['option_key'] ?? ''))
                        )
                    );
                }
                foreach ($mappedOptions as $optionIndex => &$option) {
                    $content = (string) ($option['content'] ?? '');
                    $content = preg_replace('/^[A-E]\\s*[.)=:]\\s*/iu', '', $content) ?? $content;
                    // Flattened Word table rows can leave the cell delimiter on
                    // an automatically numbered option paragraph.
                    $content = preg_replace('/[\\s\\p{Z}]*\\|[\\s\\p{Z}]*$/u', '', $content) ?? $content;
                    $option['option_key'] = chr(65 + $optionIndex);
                    $option['content'] = trim(preg_replace('/[\\s\\p{Z}]+/u', ' ', $content) ?? $content);
                }
                unset($option);
            }
            if ($type === 'TRUE_FALSE' && $mappedOptions === []) {
                $mappedOptions = [
                    ['option_key' => 'A', 'content' => 'BENAR', 'is_correct' => false],
                    ['option_key' => 'B', 'content' => 'SALAH', 'is_correct' => false],
                ];
            }
            $mappedStatements = array_values($raw['statements'] ?? []);
            $matchingPairs = [];
            if ($type === 'MATCHING') {
                foreach (array_values($raw['table_rows'] ?? []) as $tableRow) {
                    $cells = array_values($tableRow);
                    if (count($cells) < 2) {
                        continue;
                    }
                    $left = trim((string) ($cells[0] ?? ''));
                    $right = trim((string) ($cells[1] ?? ''));
                    if (preg_match('/^(?:premis|pernyataan|kolom kiri|soal|hewan|nama|objek|istilah)$/iu', $left) === 1
                        && preg_match('/^(?:pasangan|target|jawaban|kolom kanan|makanan|arti|keterangan)$/iu', $right) === 1) {
                        continue;
                    }
                    if ($left !== '' && $right !== '') {
                        $matchingPairs[] = [
                            'key' => 'P' . (count($matchingPairs) + 1),
                            'left' => $left,
                            'right' => $right,
                        ];
                    }
                }
            }
            $sourceAnswerKey = $sourceKeyForInference !== ''
                ? ['text' => $sourceKeyForInference, 'status' => 'DETECTED_NEEDS_TEACHER_CONFIRMATION']
                : (isset($answerKeyWarnings[(int) $number])
                    ? ['text' => null, 'status' => 'AMBIGUOUS', 'warning' => $answerKeyWarnings[(int) $number]]
                    : ['text' => null, 'status' => 'NOT_FOUND']);
            if ($sequentialAnswerKeyWarning !== null && $sourceAnswerKey['status'] === 'NOT_FOUND') {
                // A count mismatch is a non-blocking review warning: never attach
                // an arbitrary key or turn every otherwise valid row into an error.
                $sourceAnswerKey['warning'] = $sequentialAnswerKeyWarning;
            }

            if ($sourceAnswerKey['status'] === 'DETECTED_NEEDS_TEACHER_CONFIRMATION') {
                $mapping = $this->mapSourceAnswerKey(
                    $type,
                    (string) $sourceAnswerKey['text'],
                    $mappedOptions,
                    $mappedStatements,
                    isset($raw['expected_selections']) ? (int) $raw['expected_selections'] : null
                );
                $mappedOptions = $mapping['options'];
                $mappedStatements = $mapping['statements'];
                if (!$mapping['valid']) {
                    $sourceAnswerKey['status'] = 'INVALID';
                    $sourceAnswerKey['warning'] = $mapping['warning'];
                    $errors[] = $mapping['warning'];
                } elseif (isset($mapping['normalized_answer'])) {
                    $sourceAnswerKey['text'] = $mapping['normalized_answer'];
                }
            } elseif ($sourceAnswerKey['status'] === 'AMBIGUOUS') {
                $errors[] = $sourceAnswerKey['warning'];
            }

            $warningsForQuestion = array_values(array_unique(array_merge(
                $raw['source_warnings'] ?? [],
                $raw['stimulus']['source_warnings'] ?? [],
                ($sequentialAnswerKeyWarning !== null && $sourceAnswerKey['status'] === 'NOT_FOUND')
                    ? [$sequentialAnswerKeyWarning]
                    : []
            )));
            foreach (($raw['unsupported_blocks'] ?? []) as $unsupportedBlock) {
                $errors[] = $unsupportedBlock;
            }
            foreach (($raw['stimulus']['unsupported_blocks'] ?? []) as $unsupportedStimulusBlock) {
                $errors[] = 'Stimulus bersama belum dapat diimpor penuh: ' . $unsupportedStimulusBlock;
            }
            if (!empty($raw['has_table_content']) || !empty($raw['stimulus']['has_table_content'])) {
                $warningsForQuestion[] = 'Konten berasal dari tabel Word. Sistem membaca urutan baris dan sel; periksa kembali susunan tabel pada preview.';
            }
            if (!empty($raw['table_unclassified']) && $type !== 'MATCHING') {
                $errors[] = 'Struktur tabel belum dapat diklasifikasikan secara otomatis. Periksa dan koreksi isi tabel pada preview.';
            }
            if (!empty($raw['inferred_type'])) {
                // Type inference is informational when the option structure is
                // complete; do not force a manual source review solely because
                // the DOCX omits a [PG] marker.
                $detectedTypeLabel = $type === 'MULTIPLE_RESPONSE' ? 'PGK' : 'PG';
                $warningsForQuestion[] = 'Jenis soal ' . $detectedTypeLabel . ' dikenali otomatis dari struktur pilihan jawaban. Guru tetap dapat mengubah jenis soal.';
            }
            if (!empty($raw['unformatted_option_candidates'])) {
                $errors[] = 'Pilihan PG/PGK tanpa format nomor atau huruf dipisahkan sebagai kandidat dan wajib ditinjau Guru.';
            }
            if ($type === 'UNSUPPORTED') {
                $errors[] = trim((string) ($raw['hint'] ?? '')) !== ''
                    ? 'Marker jenis soal tidak dikenali. Gunakan [PG], [PGK], [B/S], [MATCHING], [ISIAN], atau [ESSAY].'
                    : 'Jenis soal belum dapat dipastikan karena marker tipe tidak ditemukan dan struktur jawaban tidak cukup untuk inferensi aman.';
            }
            if ($stem === '') {
                $errors[] = 'Teks soal belum ditemukan.';
            }
            if (trim((string) ($raw['hint'] ?? '')) === ''
                && in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE'], true)
                && count($raw['options'] ?? []) < 2) {
                $errors[] = 'Jenis PG atau PGK belum dapat dipastikan karena pilihan jawaban belum lengkap.';
            }
            if ($type === 'TRUE_FALSE') {
                $raw['options'] = [
                    ['option_key' => 'A', 'content' => 'BENAR', 'is_correct' => false],
                    ['option_key' => 'B', 'content' => 'SALAH', 'is_correct' => false],
                ];
            }
            if ($type === 'MULTIPLE_CHOICE' || $type === 'MULTIPLE_RESPONSE') {
                if (count($raw['options']) < 2 || count($raw['options']) > 5) {
                    $errors[] = 'Pilihan ganda harus memiliki 2 sampai 5 opsi A-E.';
                }
                $keys = array_column($raw['options'], 'option_key');
                if (count($keys) !== count(array_unique($keys))) {
                    $errors[] = 'Label opsi duplikat.';
                }
            } elseif ($type === 'TRUE_FALSE_GROUP') {
                if (count($raw['statements']) !== 3) {
                    $errors[] = 'Benar/Salah kelompok wajib memiliki tepat tiga pernyataan.';
                }
            } elseif ($type === 'TRUE_FALSE') {
                // Answer keys are intentionally not extracted by the parser.
            } elseif ($type === 'MATCHING') {
                if (count($matchingPairs) < 2) {
                    $errors[] = 'Soal menjodohkan memerlukan tabel dengan minimal dua baris premis dan pasangan.';
                }
            } elseif ($type === 'SHORT_ANSWER') {
                if ($raw['options'] !== []) {
                    $errors[] = 'Soal isian singkat tidak boleh memiliki opsi pilihan ganda.';
                }
            } elseif ($type === 'ESSAY') {
                if ($raw['options'] !== []) {
                    $errors[] = 'Soal uraian tidak boleh memiliki opsi pilihan ganda.';
                }
            } else {
                $errors[] = 'Jenis soal belum didukung untuk import otomatis. Konten dipertahankan untuk pemeriksaan Guru.';
            }

            $blockedFeatures = array_values(array_unique(array_merge(
                $raw['unsupported_features'] ?? [],
                $raw['stimulus']['unsupported_features'] ?? []
            )));
            $questions[] = [
                'source_number' => $number,
                'source_number_source' => $raw['number_source'] ?? 'EXPLICIT_TEXT',
                'source_numbering_id' => $raw['numbering_num_id'] ?? null,
                'source_section' => $raw['source_section'] ?? null,
                'table_rows' => array_values($raw['table_rows'] ?? []),
                'source_fragments' => array_values(array_merge(
                    $stemSourceFragments,
                    $raw['stimulus']['source_fragments'] ?? []
                )),
                'rich_paragraphs' => $this->extractRichParagraphs(array_merge(
                    $stemSourceFragments,
                    $raw['stimulus']['source_fragments'] ?? []
                )),
                'mathml_fragments' => $this->buildMathMlFragments(array_merge(
                    $stemSourceFragments,
                    $raw['stimulus']['source_fragments'] ?? []
                )),
                'stem_media_count' => count(array_unique(array_filter(array_map(
                    fn (array $fragment): string => (string) ($fragment['target'] ?? ''),
                    array_merge($stemSourceFragments, $raw['stimulus']['source_fragments'] ?? [])
                )))),
                'option_media_count' => count(array_unique(array_filter(array_map(
                    fn (array $fragment): string => (string) ($fragment['target'] ?? ''),
                    array_merge([], ...array_map(fn (array $option): array => $option['source_fragments'] ?? [], $raw['options'] ?? []))
                )))),
                'media_count' => count(array_unique(array_filter(array_map(
                    fn (array $fragment): string => (string) ($fragment['target'] ?? ''),
                    array_merge(
                        $raw['source_fragments'] ?? [],
                        $raw['stimulus']['source_fragments'] ?? [],
                        ...array_map(fn (array $option): array => $option['source_fragments'] ?? [], $raw['options'] ?? [])
                    )
                )))),
                'math_count' => count(array_filter(
                    array_merge($stemSourceFragments, $raw['stimulus']['source_fragments'] ?? []),
                    fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_MATH_OMML'
                )),
                'rich_content' => [
                    'quote_boxes' => array_values(array_merge(
                        array_values($raw['stimulus']['quote_boxes'] ?? []),
                        array_values($raw['quote_boxes'] ?? [])
                    )),
                ],
                'metadata' => array_filter([
                    'expected_selections' => $raw['expected_selections'] ?? null,
                    'selection_constraint' => isset($raw['expected_selections']) ? 'EXACT' : null,
                ], fn ($value) => $value !== null),
                'table_structure' => (
                    !empty($raw['table_unclassified'])
                    || !empty($raw['stimulus']['has_table_content'])
                    || $this->countNestedTables(array_merge(
                        $raw['source_fragments'] ?? [],
                        $raw['stimulus']['source_fragments'] ?? []
                    )) > 0
                ) ? $this->extractNestedTableStructures(array_merge(
                    $raw['source_fragments'] ?? [],
                    $raw['stimulus']['source_fragments'] ?? []
                )) : [],
                'nested_table_count' => $this->countNestedTables(array_merge(
                    $raw['source_fragments'] ?? [],
                    $raw['stimulus']['source_fragments'] ?? []
                )),
                'text_direction' => preg_match('/[\\x{0590}-\\x{08FF}]/u', $stem) === 1 ? 'rtl' : 'auto',
                'blocked_features' => $blockedFeatures,
                'question_type' => $type,
                'stem' => $stem,
                'options' => array_map(fn (array $option): array => [
                    'option_key' => $option['option_key'],
                    'content' => $option['content'],
                    'is_correct' => (bool) ($option['is_correct'] ?? false),
                    'source_fragments' => array_values($option['source_fragments'] ?? []),
                ], $mappedOptions),
                'matching_pairs' => $matchingPairs,
                'statements' => $mappedStatements,
                'difficulty' => 'MEDIUM',
                'stimulus' => $raw['stimulus'],
                'source_locator' => $raw['locator'],
                // Preserve the detected source key as review evidence alongside mapped answer flags.
                'source_answer_key' => $sourceAnswerKey,
                'accepted_answers' => ($type === 'SHORT_ANSWER' && !empty($sourceAnswerKey['text']))
                    ? [(string) $sourceAnswerKey['text']]
                    : [],
                'errors' => array_values(array_unique($errors)),
                'warnings' => $warningsForQuestion,
                'status' => $errors === [] ? 'READY' : 'NEEDS_REVIEW',
            ];
        }

        $sectionCounts = [];
        foreach ($questions as $question) {
            $section = $question['source_section'] ?? null;
            if ($section !== null && $section !== '') {
                $sectionCounts[$section] = ($sectionCounts[$section] ?? 0) + 1;
            }
        }
        $sections = [];
        foreach ($sectionCounts as $title => $count) {
            $sections[] = ['title' => $title, 'count' => $count];
        }
        $requiresSectionSplit = count($sections) > 1;
        if ($requiresSectionSplit) {
            $warnings[] = 'Dokumen memuat beberapa bagian mata pelajaran. Pisahkan per bagian agar soal tidak tercampur ke satu penugasan.';
        }

        return [
            'file_sha256' => $fileHash,
            'total' => count($questions),
            'valid' => count(array_filter($questions, fn (array $question) => $question['status'] === 'READY')),
            'invalid' => count(array_filter($questions, fn (array $question) => $question['status'] !== 'READY')),
            'questions' => $questions,
            'sections' => $sections,
            'requires_section_split' => $requiresSectionSplit,
            'blocked_source_numbers' => array_values(array_unique(array_map(
                fn (array $question): int => (int) $question['source_number'],
                array_filter($questions, fn (array $question): bool => ($question['blocked_features'] ?? []) !== [])
            ))),
            'excluded_content' => $excluded,
            'warnings' => $warnings,
        ];
    }

    private function isNumericChoiceStem(array $active): bool
    {
        $stem = trim(implode(' ', array_map('strval', $active['stem_parts'] ?? [])));

        return $stem !== ''
            && preg_match('/(?:\\?|\\b(?:nomor|adalah|ialah|yaitu))\\s*$/iu', $stem) === 1;
    }

    private function isNumericChoiceBlock(array $block): bool
    {
        if (($block['locator']['kind'] ?? null) === 'table-row') {
            return false;
        }

        $text = trim((string) ($block['text'] ?? ''));

        return $text !== ''
            && preg_match('/^\\d{1,2}(?:\\s*,\\s*\\d{1,2})*\\s*[.)]?$/u', $text) === 1;
    }

    private function belongsToNumericChoiceSequence(array $blocks, int $blockIndex): bool
    {
        $start = $blockIndex;
        while ($start > 0 && $this->isNumericChoiceBlock($blocks[$start - 1])) {
            $start--;
        }

        $count = 0;
        for ($index = $start, $total = count($blocks); $index < $total && $this->isNumericChoiceBlock($blocks[$index]); $index++) {
            $count++;
            if ($count > 5) {
                return false;
            }
        }

        return $count >= 3 && $count <= 5;
    }

    private function detectSubjectSection(string $text): ?string
    {
        $value = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
        $value = preg_replace('/^[A-Z0-9][.)]\s*/u', '', $value) ?? $value;
        if (preg_match('/^MATA PELAJARAN\s*[:=]\s*(.+)$/u', $value, $match) === 1) {
            return trim($match[1]);
        }
        $aliases = [
            'MTK' => 'MATEMATIKA',
            'INDO' => 'BAHASA INDONESIA',
            'B INDONESIA' => 'BAHASA INDONESIA',
            'B INDONESIA' => 'BAHASA INDONESIA',
        ];
        $subjects = [
            'MATEMATIKA', 'BAHASA INDONESIA', 'BAHASA ARAB', 'IPAS', 'IPA', 'IPS',
            'PENDIDIKAN AGAMA ISLAM', 'AL-QURAN HADIS', 'QURAN HADIS', 'AKIDAH AKHLAK',
            'FIKIH', 'FIQIH', 'SKI', 'PJOK', 'PENDIDIKAN JASMANI', 'PENDIDIKAN PANCASILA',
            'PPKN', 'SENI BUDAYA',
        ];

        if (preg_match('/^(.+?)\s+KELAS\s+([1-6])$/u', $value, $classMatch) === 1) {
            $candidate = $aliases[$classMatch[1]] ?? $classMatch[1];
            if (in_array($candidate, $subjects, true)) {
                return $candidate . ' KELAS ' . $classMatch[2];
            }
        }

        $canonical = $aliases[$value] ?? $value;
        if (in_array($canonical, $subjects, true)) {
            return $canonical;
        }
        return null;
    }

    private function extractQuestionTypeHint(string $header): array
    {
        $hint = null;
        if (preg_match('/\\[([A-Z0-9_ \/.:-]{2,80})\\]|\\(((?:PGK|PG|B\\s*\\/\\s*S|BS|BENAR\\s*\\/\\s*SALAH|ESSAY|URAIAN|MENJODOHKAN|MATCHING|ISIAN(?:\\s+SINGKAT)?|SHORT\\s+ANSWER)\\b[^)]*)\\)/iu', $header, $match) === 1) {
            $marker = $match[1] !== '' ? $match[1] : ($match[2] ?? '');
            $hint = strtoupper(preg_replace('/\\s+/', ' ', trim($marker)));
            $header = trim(str_replace($match[0], '', $header));
        }
        return ['hint' => $hint, 'header' => $header];
    }

    private function extractExpectedSelections(?string $hint): ?int
    {
        if ($hint === null || preg_match('/\\bPILIH(?:LAH)?\\s+(DUA|2)\\b/iu', $hint, $match) !== 1) {
            return null;
        }
        return in_array(strtoupper($match[1]), ['DUA', '2'], true) ? 2 : null;
    }

    private function extractStimulusQuestionRange(string $text): ?array
    {
        if (preg_match('/untuk\\s+menjawab\\s+(?:soal|pertanyaan)\\s+nomor\\s+(.+?)(?:[!?]|$)/iu', $text, $match) !== 1) {
            return null;
        }
        preg_match_all('/\\d{1,3}/u', $match[1], $numberMatches);
        $numbers = array_map('intval', $numberMatches[0] ?? []);
        if ($numbers === [] || min($numbers) < 1 || max($numbers) > self::MAX_QUESTIONS) {
            return null;
        }
        if (preg_match('/(\\d{1,3})\\s*(?:-|–|—|s\\.?d\\.?|sampai(?:\\s+dengan)?)\\s*(\\d{1,3})/iu', $match[1], $range) === 1) {
            $start = (int) $range[1];
            $end = (int) $range[2];
            if ($end < $start || ($end - $start) > 49) {
                return null;
            }
            return range($start, $end);
        }
        return array_values(array_unique($numbers));
    }

    private function isQuoteBoxRow(array $block, array $cells, string $text): bool
    {
        // Teachers often format a quote box as a two-column Word table while
        // leaving the second cell empty. Treat one non-empty cell per row as
        // inline stem content, regardless of the number of quote paragraphs.
        $nonEmptyCells = array_values(array_filter(
            $cells,
            fn ($cell): bool => trim((string) $cell) !== ''
        ));

        return count($nonEmptyCells) === 1
            && count($cells) !== 3
            && (int) ($block['locator']['table_row_count'] ?? 0) >= 1
            && trim($text) !== ''
            && mb_strlen(trim($text)) <= 1500
            && !$this->isTrueFalseHeaderRow($cells)
            && $this->extractTableOptions($nonEmptyCells, null) === [];
    }

    private function isTrueFalseHeaderRow(array $cells): bool
    {
        $first = mb_strtolower(trim((string) ($cells[0] ?? '')));
        $second = mb_strtolower(trim((string) ($cells[1] ?? '')));
        $third = mb_strtolower(trim((string) ($cells[2] ?? '')));

        return count($cells) >= 3
            && str_contains($first, 'pernyataan')
            && in_array($second, ['benar', 'b'], true)
            && in_array($third, ['salah', 's'], true);
    }

    private function isTrueFalseGroupHint(?string $hint): bool
    {
        $hint = mb_strtoupper((string) $hint);
        return str_contains($hint, 'B/S') || str_contains($hint, 'BENAR/SALAH') || preg_match('/\bBS\b/u', $hint) === 1;
    }

    private function isMultipleResponseHint(?string $hint): bool
    {
        $hint = mb_strtoupper((string) $hint);
        return str_contains($hint, 'PGK') || str_contains($hint, 'MULTIPLE RESPONSE');
    }

    /**
     * Detect consecutive plain paragraphs that are plausible PG/PGK options.
     * They remain review candidates rather than being treated as a trusted key.
     */
    private function isUnformattedPgOptionRun(array $blocks, int $startIndex): bool
    {
        $firstBlock = $blocks[$startIndex] ?? null;
        if (!is_array($firstBlock)
            || ($firstBlock['locator']['kind'] ?? null) === 'table-row'
            || is_array($firstBlock['automatic_number'] ?? null)) {
            return false;
        }

        $firstValue = trim((string) ($firstBlock['text'] ?? ''));
        if ($firstValue === ''
            || preg_match('/^[A-Ea-e][\\s\\p{Z}]*[.)=:]/u', $firstValue) === 1
            || preg_match('/^(?:(?:SOAL|NOMOR)\\s*)?\\d{1,3}[.):=-]/iu', $firstValue) === 1
            || preg_match('/^(?:KUNCI(?:\\s+JAWABAN)?|JAWABAN|STIMULUS|AKHIR\\s+STIMULUS)\\b/iu', $firstValue) === 1) {
            return false;
        }

        // A common Word layout leaves the first choice unlabelled ("cerdas")
        // and labels only the following columns B., C., D. Treat that first
        // plain segment as A only when the remaining labels form an ordered run.
        $count = 1;
        $expectedLabel = 'B';
        $total = count($blocks);
        for ($index = $startIndex + 1; $index < $total && $index < $startIndex + 5; $index++) {
            $block = $blocks[$index];
            if (($block['locator']['kind'] ?? null) === 'table-row'
                || is_array($block['automatic_number'] ?? null)) {
                break;
            }

            $value = trim((string) ($block['text'] ?? ''));
            if ($value === ''
                || preg_match('/^(?:(?:SOAL|NOMOR)\\s*)?\\d{1,3}[.):=-]/iu', $value) === 1
                || preg_match('/^(?:KUNCI(?:\\s+JAWABAN)?|JAWABAN|STIMULUS|AKHIR\\s+STIMULUS)\\b/iu', $value) === 1) {
                break;
            }

            if (preg_match('/^([A-Ea-e])[\\s\\p{Z}]*[.)=:]/u', $value, $labelMatch) === 1) {
                $label = strtoupper($labelMatch[1]);
                if ($label !== $expectedLabel) {
                    break;
                }
                $count++;
                $expectedLabel = chr(ord($expectedLabel) + 1);
                continue;
            }

            // Preserve the legacy all-unformatted run, but do not mix arbitrary
            // prose into a partially labelled sequence.
            if ($expectedLabel !== 'B') {
                break;
            }
            $count++;
        }

        return $count >= 2 && $count <= 5;
    }

    private function hasUnlabelledFirstTableOption(array $cells): bool
    {
        $first = trim((string) ($cells[0] ?? ''));
        if ($first === '' || preg_match('/^[A-E]\\s*[.)=:]/iu', $first) === 1) {
            return false;
        }

        $following = array_values(array_filter(
            array_map(static fn ($cell): string => trim((string) $cell), array_slice($cells, 1)),
            static fn (string $cell): bool => $cell !== ''
        ));
        if ($following === [] || count($following) > 4) {
            return false;
        }

        $expected = 'B';
        foreach ($following as $value) {
            if (preg_match('/^([B-E])\\s*[.)=:]\\s*(.+)$/iu', $value, $match) !== 1
                || strtoupper($match[1]) !== $expected
                || trim($match[2]) === '') {
                return false;
            }
            $expected = chr(ord($expected) + 1);
        }

        return true;
    }

    /**
     * Bare a/b/c/d labels are accepted only for a two-cell row that continues
     * the active option sequence. Wider matrix rows remain ordinary table data.
     *
     * @param array<string, mixed> $active
     */
    private function isBareLetterOptionRow(array $cells, array $active): bool
    {
        $nonEmpty = [];
        foreach ($cells as $index => $cell) {
            $value = trim((string) $cell);
            if ($value !== '') {
                $nonEmpty[] = ['index' => $index, 'value' => $value];
            }
        }

        if (count($nonEmpty) !== 2
            || preg_match('/^([A-E])$/iu', $nonEmpty[0]['value'], $match) !== 1) {
            return false;
        }

        $optionCount = count($active['options'] ?? []);
        return $optionCount < 5
            && strtoupper($match[1]) === chr(65 + $optionCount)
            && trim((string) $nonEmpty[1]['value']) !== '';
    }

    /**
     * Recognize the explicit three-column comparison layout used for PG choices.
     * Requiring a No/Nomor first header prevents ordinary three-column matrices
     * from being reclassified as answer options.
     */
    private function isThreeColumnOptionHeader(array $cells): bool
    {
        $cells = array_values(array_map(static fn ($cell): string => trim((string) $cell), $cells));
        return count($cells) === 3
            && preg_match('/^(?:NO\\.?|NOMOR)$/iu', $cells[0]) === 1
            && $cells[1] !== ''
            && $cells[2] !== '';
    }

    /**
     * Map a bare a-e row into one PG option while retaining both comparison
     * columns with their original header labels.
     */
    private function extractThreeColumnOption(array $cells, array $headers, int $optionCount): ?array
    {
        $cells = array_values(array_map(static fn ($cell): string => trim((string) $cell), $cells));
        if (count($cells) !== 3 || $optionCount >= 5
            || preg_match('/^([A-E])$/iu', $cells[0], $label) !== 1
            || strtoupper($label[1]) !== chr(65 + $optionCount)
            || $cells[1] === '' || $cells[2] === '') {
            return null;
        }

        return [
            'option_key' => strtoupper($label[1]),
            'content' => trim((string) ($headers[0] ?? 'Kolom 1')) . ': ' . $cells[1]
                . ' | ' . trim((string) ($headers[1] ?? 'Kolom 2')) . ': ' . $cells[2],
        ];
    }

    private function extractTableOptions(array $cells, ?string $hint, bool $allowBareLetterLabel = false): array
    {
        $options = [];
        if ($allowBareLetterLabel) {
            $nonEmpty = [];
            foreach ($cells as $cellIndex => $cell) {
                $value = trim((string) $cell);
                if ($value !== '') {
                    $nonEmpty[] = ['index' => $cellIndex, 'value' => $value];
                }
            }
            if (count($nonEmpty) === 2
                && preg_match('/^([A-E])$/iu', $nonEmpty[0]['value'], $bareLabel) === 1) {
                return [[
                    'option_key' => strtoupper($bareLabel[1]),
                    'content' => $nonEmpty[1]['value'],
                    '_source_cell_index' => $nonEmpty[1]['index'],
                ]];
            }
        }
        if ($this->hasUnlabelledFirstTableOption($cells)) {
            $options[] = [
                'option_key' => 'A',
                'content' => trim((string) $cells[0]),
                '_source_cell_index' => 0,
            ];
        }

        foreach ($cells as $cellIndex => $cell) {
            if ($cellIndex === 0 && isset($options[0]) && ($options[0]['_source_cell_index'] ?? null) === 0) {
                continue;
            }
            $value = trim((string) $cell);
            if ($value === '') {
                continue;
            }
            $hasCheckbox = preg_match('/^(?:[☐□☑✓]|\\[\\s*\\])\\s*(.+)$/u', $value, $checkboxMatch) === 1;
            if ($hasCheckbox) {
                $value = trim($checkboxMatch[1]);
            }
            if (preg_match('/^([A-E])\\s*[.)=:]\\s*(.+)$/iu', $value, $optionMatch) === 1) {
                $key = strtoupper($optionMatch[1]);
                $content = trim($optionMatch[2]);
                // A trailing cell separator can survive when Word list text is
                // flattened from table cells; it is layout, not option content.
                $content = preg_replace('/\\s*\\|\\s*$/u', '', $content) ?? $content;
            } elseif ($hasCheckbox) {
                $key = chr(65 + count($options));
                $content = $value;
            } else {
                continue;
            }
            if ($content !== '') {
                $options[] = [
                    'option_key' => $key,
                    'content' => $content,
                    '_source_cell_index' => $cellIndex,
                ];
            }
        }
        return $options;
    }

    private function extractInlineOptions(string $text): ?array
    {
        $count = preg_match_all('/(?<!\\S)([A-E])\s*[.)=:]\s*/iu', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($count < 2) {
            return null;
        }
        $firstOffset = $matches[0][0][1];
        $stem = trim(substr($text, 0, $firstOffset));
        $options = [];
        for ($index = 0; $index < $count; $index++) {
            $start = $matches[0][$index][1] + strlen($matches[0][$index][0]);
            $end = $index + 1 < $count ? $matches[0][$index + 1][1] : strlen($text);
            $content = trim(substr($text, $start, $end - $start));
            if ($content !== '') {
                $options[] = ['option_key' => strtoupper($matches[1][$index][0]), 'content' => $content];
            }
        }
        return $options === [] ? null : ['stem' => $stem, 'options' => $options];
    }

    private function resolveType(array $raw): string
    {
        $hint = strtoupper((string) ($raw['hint'] ?? ''));
        if ($hint !== '') {
            if (str_contains($hint, 'B/S TUNGGAL') || str_contains($hint, 'BENAR/SALAH TUNGGAL')) {
                return 'TRUE_FALSE';
            }
            if (preg_match('/B\\s*\\/\\s*S/u', $hint) === 1 || str_contains($hint, 'BENAR/SALAH') || $hint === 'BS') {
                return 'TRUE_FALSE_GROUP';
            }
            if (preg_match('/\\bPGK\\b/u', $hint) === 1 || str_contains($hint, 'KOMPLEKS')) {
                return 'MULTIPLE_RESPONSE';
            }
            if ($hint === 'PG' || str_contains($hint, 'PILIHAN GANDA')) {
                return 'MULTIPLE_CHOICE';
            }
            if (str_contains($hint, 'MATCH') || str_contains($hint, 'JODOHKAN')) {
                return 'MATCHING';
            }
            if (str_contains($hint, 'ESSAY') || str_contains($hint, 'URAIAN')) {
                return 'ESSAY';
            }
            if (str_contains($hint, 'ISIAN') || str_contains($hint, 'SHORT ANSWER')) {
                return 'SHORT_ANSWER';
            }
            if (str_contains($hint, 'LENGKAPI') || str_contains($hint, 'URUT')) {
                return 'UNSUPPORTED';
            }

            return 'UNSUPPORTED';
        }

        $inferredHint = $this->inferQuestionTypeHintFromStructure($raw, (string) ($raw['source_answer_key']['text'] ?? ''));
        if ($inferredHint !== null) {
            return $this->resolveType(['hint' => $inferredHint]);
        }

        // Truly ambiguous or empty structures remain fail-closed.
        return 'UNSUPPORTED';
    }

    /**
     * Infer markerless question types only from converging structural evidence.
     * @param array<string, mixed> $raw
     */
    private function inferQuestionTypeHintFromStructure(array $raw, string $sourceAnswerKey = ''): ?string
    {
        $stem = mb_strtoupper(trim(implode(' ', array_map('strval', $raw['stem_parts'] ?? []))));
        $options = array_values(array_filter(
            $raw['options'] ?? [],
            static fn (array $option): bool => trim((string) ($option['content'] ?? '')) !== ''
        ));
        $statements = array_values(array_filter(
            $raw['statements'] ?? [],
            static fn (array $statement): bool => trim((string) ($statement['text'] ?? '')) !== ''
        ));
        $key = mb_strtoupper(trim($sourceAnswerKey));
        $keyWithoutLabel = preg_replace('/\\bPERNYATAAN\\s*/iu', '', $key) ?? $key;
        $booleanTokens = $this->answerTokens($keyWithoutLabel);
        $booleanValues = array_map(fn (string $token): ?bool => $this->booleanToken($token), $booleanTokens);
        $keyTokens = preg_split('/(?:\\s*[,;|&+–—-]\\s*|\\s+DAN\\s+|\\s+)/u', $keyWithoutLabel, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($this->isTrueFalseHeaderRowFromRaw($raw)
            || ($statements !== [] && count($booleanTokens) === count($statements)
                && $booleanTokens !== [] && !in_array(null, $booleanValues, true))) {
            return 'B/S';
        }

        $tableRows = array_values($raw['table_rows'] ?? []);
        $hasMatchingHeader = false;
        foreach ($tableRows as $row) {
            $rowText = mb_strtoupper(implode(' ', array_map('strval', $row)));
            if (preg_match('/\\b(?:PREMIS|PERNYATAAN|KOLOM\\s+KIRI)\\b/u', $rowText) === 1
                && preg_match('/\\b(?:PASANGAN|TARGET|JAWABAN|KOLOM\\s+KANAN)\\b/u', $rowText) === 1) {
                $hasMatchingHeader = true;
                break;
            }
        }
        if (($hasMatchingHeader || preg_match('/\\b(?:JODOHKAN|PASANGKAN|CARI\\s+PASANGAN)\\b/u', $stem) === 1)
            && count($tableRows) >= 2 && $options === []) {
            return 'MATCHING';
        }

        if (count($options) >= 2 && count($options) <= 5) {
            $keys = array_map(
                static fn (array $option): string => strtoupper(trim((string) ($option['option_key'] ?? ''))),
                $options
            );
            $expected = range('A', chr(ord('A') + count($options) - 1));
            $sorted = $keys;
            sort($sorted);
            $completeOptions = count($keys) === count(array_unique($keys))
                && !in_array('', $keys, true) && $sorted === $expected;
            if ($completeOptions) {
                $hasMultipleKeyTokens = count($keyTokens) > 1
                    && count($keyTokens) <= count($options)
                    && in_array(null, $booleanValues, true);
                if ($hasMultipleKeyTokens
                    || preg_match('/\\b(?:PILIH\\s+(?:DUA|2)|LEBIH\\s+DARI\\s+SATU|SEMUA\\s+JAWABAN)\\b/u', $stem) === 1) {
                    return 'PGK';
                }
                return 'PG';
            }
        }

        if ($options === [] && preg_match('/\\b(?:ISILAH|LENGKAPI\\s+(?:TITIK|KALIMAT)|JAWAB\\s+SINGKAT|ISIAN\\s+SINGKAT)\\b/u', $stem) === 1) {
            return 'ISIAN';
        }
        if ($options === [] && preg_match('/\\b(?:JELASKAN|URAIKAN|CERITAKAN|PAPARKAN|TULISKAN\\s+PENDAPAT|MENGAPA\\s+DEMIKIAN)\\b/u', $stem) === 1) {
            return 'ESSAY';
        }

        return null;
    }

    private function isTrueFalseHeaderRowFromRaw(array $raw): bool
    {
        foreach (($raw['table_rows'] ?? []) as $row) {
            if ($this->isTrueFalseHeaderRow(array_values($row))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Map an explicitly numbered source answer key without guessing.
     * Invalid or incomplete keys leave every answer flag unset.
     */
    private function mapSourceAnswerKey(
        string $type,
        string $answer,
        array $options,
        array $statements,
        ?int $expectedSelections
    ): array {
        if (in_array($type, ['MATCHING', 'SHORT_ANSWER', 'ESSAY'], true)) {
            return [
                'options' => $options,
                'statements' => $statements,
                'valid' => trim($answer) !== '',
                'warning' => trim($answer) !== '' ? null : 'Kunci jawaban sumber kosong.',
            ];
        }

        foreach ($options as &$option) {
            $option['is_correct'] = false;
        }
        unset($option);

        if ($type === 'TRUE_FALSE_GROUP') {
            foreach ($statements as &$statement) {
                $statement['is_true'] = null;
            }
            unset($statement);

            $tokens = $this->answerTokens($answer);
            $values = array_map(fn (string $token): ?bool => $this->booleanToken($token), $tokens);
            if (count($tokens) !== count($statements)
                || $tokens === []
                || in_array(null, $values, true)) {
                return [
                    'options' => $options,
                    'statements' => $statements,
                    'valid' => false,
                    'warning' => 'Jumlah atau format token kunci Benar/Salah tidak cocok dengan jumlah pernyataan; seluruh kunci dibiarkan kosong untuk pemeriksaan Guru.',
                ];
            }

            foreach ($statements as $index => &$statement) {
                $statement['is_true'] = $values[$index];
            }
            unset($statement);

            return ['options' => $options, 'statements' => $statements, 'valid' => true, 'warning' => null];
        }

        if (!in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
            return [
                'options' => $options,
                'statements' => $statements,
                'valid' => false,
                'warning' => 'Jenis soal tidak mendukung pemetaan kunci otomatis.',
            ];
        }

        $normalizedAnswer = str_ireplace('PERNYATAAN', '', strtoupper(trim($answer)));
        $normalizedAnswer = str_ireplace('DAN', ',', $normalizedAnswer);
        $normalizedAnswer = str_replace(['&', '–', '—', '-'], ',', $normalizedAnswer);
        $tokens = preg_split('/[,;|\\s]+/u', $normalizedAnswer, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === [] || count($tokens) !== count(array_unique($tokens))) {
            return [
                'options' => $options,
                'statements' => $statements,
                'valid' => false,
                'warning' => 'Token kunci pilihan ganda kosong atau duplikat; kunci tidak diterapkan.',
            ];
        }

        $optionKeys = array_map(
            fn (array $option): string => strtoupper((string) ($option['option_key'] ?? '')),
            $options
        );
        if ($options === [] || count($optionKeys) !== count(array_unique($optionKeys))
            || in_array('', $optionKeys, true)) {
            return [
                'options' => $options,
                'statements' => $statements,
                'valid' => false,
                'warning' => 'Daftar opsi kosong atau memiliki label duplikat; kunci tidak diterapkan.',
            ];
        }

        $resolvedKeys = [];
        foreach ($tokens as $token) {
            $resolvedKey = null;
            if (preg_match('/^[A-E]$/', $token) === 1) {
                foreach ($options as $option) {
                    if (strtoupper((string) ($option['option_key'] ?? '')) === $token) {
                        $resolvedKey = $token;
                        break;
                    }
                }
            } elseif (preg_match('/^[1-5]$/', $token) === 1) {
                $option = $options[(int) $token - 1] ?? null;
                if (is_array($option)) {
                    $resolvedKey = strtoupper((string) ($option['option_key'] ?? ''));
                }
            }

            if ($resolvedKey === null || $resolvedKey === ''
                || in_array($resolvedKey, $resolvedKeys, true)) {
                return [
                    'options' => $options,
                    'statements' => $statements,
                    'valid' => false,
                    'warning' => 'Token kunci tidak cocok dengan opsi yang tersedia atau menunjuk opsi yang sama lebih dari sekali; kunci tidak diterapkan.',
                ];
            }
            $resolvedKeys[] = $resolvedKey;
        }

        if (($type !== 'MULTIPLE_RESPONSE' && count($resolvedKeys) !== 1)
            || ($type === 'MULTIPLE_RESPONSE' && $expectedSelections !== null
                && count($resolvedKeys) !== $expectedSelections)) {
            return [
                'options' => $options,
                'statements' => $statements,
                'valid' => false,
                'warning' => $type === 'MULTIPLE_RESPONSE'
                    ? 'Jumlah kunci PGK tidak sama dengan expected_selections; seluruh opsi dibiarkan tidak benar untuk pemeriksaan Guru.'
                    : 'Soal pilihan tunggal harus memiliki tepat satu kunci; seluruh opsi dibiarkan tidak benar untuk pemeriksaan Guru.',
            ];
        }

        foreach ($options as &$option) {
            $option['is_correct'] = in_array(
                strtoupper((string) ($option['option_key'] ?? '')),
                $resolvedKeys,
                true
            );
        }
        unset($option);

        return [
            'options' => $options,
            'statements' => $statements,
            'valid' => true,
            'warning' => null,
            'normalized_answer' => implode(', ', $resolvedKeys),
        ];
    }

    private function answerTokens(string $answer): array
    {
        $answer = strtoupper(trim($answer));
        if ($answer === '') {
            return [];
        }

        // Keep unknown tokens so booleanToken() can reject the whole key
        // instead of silently dropping an unrecognized statement answer.
        $normalizedAnswer = preg_replace('/\\bPERNYATAAN\\s*/iu', '', strtoupper(trim($answer))) ?? strtoupper(trim($answer));
        $tokens = preg_split('/(?:\\s*[,;|&+–—-]\\s*|\\s+DAN\\s+|\\s+)/u', $normalizedAnswer, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_filter(array_map(
            fn (string $token): string => trim($token, ".:()[]{}"),
            $tokens
        ), fn (string $token): bool => $token !== ''));
    }

    private function booleanToken(string $token): ?bool
    {
        return match (strtoupper(trim($token))) {
            'B', 'BENAR', 'TRUE' => true,
            'S', 'SALAH', 'FALSE' => false,
            default => null,
        };
    }
}
