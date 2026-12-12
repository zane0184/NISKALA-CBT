<?php

namespace App\Services\Questions;

use DOMDocument;
use DOMElement;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class DocxQuestionMediaExtractor
{
    private const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
    private const MAX_TOTAL_IMAGE_BYTES = 8 * 1024 * 1024;
    private const MAX_IMAGES_PER_IMPORT = 25;
    private const MAX_IMAGE_PIXELS = 25000000;
    private const RELATIONSHIP_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * Extract only relationship-bound raster images referenced by the parser.
     * Both the OOXML relationship part and document drawing references are
     * independently revalidated; no archive entry is extracted to disk.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function extractForQuestions(string $path, array $questions): array
    {
        if (!is_file($path) || filesize($path) < 1 || filesize($path) > 10 * 1024 * 1024) {
            throw ValidationException::withMessages(['docx' => 'File DOCX berubah atau tidak tersedia saat ekstraksi media.']);
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['docx' => 'Paket DOCX tidak dapat dibuka kembali untuk ekstraksi media.']);
        }

        $result = [];
        $totalBytes = 0;
        $totalImages = 0;
        $uniquePayloads = [];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        try {
            [$relationships, $documentImageReferences] = $this->readDocumentImageRelationships($zip, $questions);

            foreach ($questions as $question) {
                $sequence = (int) ($question['source_locator']['sequence'] ?? 0);
                if ($sequence < 1) {
                    continue;
                }

                // Option ownership wins when legacy parser output duplicated a
                // reference in both the option and question fragment collections.
                $optionImageTargets = [];
                foreach (($question['options'] ?? []) as $option) {
                    foreach (($option['source_fragments'] ?? []) as $optionFragment) {
                        if (($optionFragment['kind'] ?? null) === 'IMAGE_REFERENCE') {
                            $optionTarget = str_replace('\\', '/', (string) ($optionFragment['target'] ?? ''));
                            if ($optionTarget !== '') {
                                $optionImageTargets[$optionTarget] = true;
                            }
                        }
                    }
                }

                $stemFragments = array_values(array_filter(
                    $question['source_fragments'] ?? [],
                    function (array $fragment) use ($optionImageTargets): bool {
                        if (($fragment['kind'] ?? null) !== 'IMAGE_REFERENCE') {
                            return true;
                        }
                        $target = str_replace('\\', '/', (string) ($fragment['target'] ?? ''));
                        return $target === '' || !isset($optionImageTargets[$target]);
                    }
                ));

                $fragmentGroups = [[
                    'role' => 'STEM',
                    'option_key' => null,
                    'fragments' => $stemFragments,
                ]];
                foreach (($question['options'] ?? []) as $option) {
                    $fragmentGroups[] = [
                        'role' => 'OPTION',
                        'option_key' => strtoupper((string) ($option['option_key'] ?? '')),
                        'fragments' => $option['source_fragments'] ?? [],
                    ];
                }

                $seenTargets = [];
                foreach ($fragmentGroups as $group) {
                    foreach (($group['fragments'] ?? []) as $fragment) {
                        if (($fragment['kind'] ?? null) !== 'IMAGE_REFERENCE') {
                            continue;
                        }

                        $relationshipId = trim((string) ($fragment['relationship_id'] ?? ''));
                        $target = str_replace('\\', '/', (string) ($fragment['target'] ?? ''));
                        $relationship = $relationships[$relationshipId] ?? null;

                        $isChart = ($fragment['source_kind'] ?? null) === 'OOXML_CHART';
                        $expectedRelationshipType = $isChart ? 'chart' : 'image';
                        $validTarget = $isChart
                            ? (str_starts_with($target, 'word/charts/') && strtolower(pathinfo($target, PATHINFO_EXTENSION)) === 'xml')
                            : str_starts_with($target, 'word/media/');
                        if (empty($fragment['relationship_resolved'])
                            || empty($fragment['media_valid'])
                            || $relationshipId === ''
                            || !isset($documentImageReferences[$relationshipId])
                            || !is_array($relationship)
                            || empty($relationship['is_' . $expectedRelationshipType])
                            || $target === ''
                            || $target !== $relationship['target']
                            || !$validTarget
                            || str_contains($target, "\0")
                            || preg_match('#(^|/)\.\.?(/|$)#', $target) === 1) {
                            throw ValidationException::withMessages([
                                'docx' => 'Relasi gambar atau grafik DOCX tidak aman, rusak, atau tidak cocok dengan elemen dokumen.',
                            ]);
                        }

                        $referenceKey = $group['role'] . '|' . ($group['option_key'] ?? '') . '|' . $target;
                        if (isset($seenTargets[$referenceKey])) {
                            continue;
                        }
                        $seenTargets[$referenceKey] = true;

                        if (!isset($uniquePayloads[$target])) {
                            $bytes = $zip->getFromName($target);
                            if ($isChart) {
                                if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 2 * 1024 * 1024) {
                                    continue;
                                }
                                $renderedChart = $this->renderNativeChartPng($bytes);
                                // GD is optional for legacy parsing: unsupported runtime
                                // environments safely omit the chart without aborting import.
                                if (!is_string($renderedChart) || $renderedChart === '') {
                                    continue;
                                }
                                $bytes = $renderedChart;
                            } elseif (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
                                throw ValidationException::withMessages([
                                    'docx' => 'Gambar DOCX kosong atau melebihi batas 2 MB per gambar.',
                                ]);
                            }

                            $mime = $finfo->buffer($bytes);
                            $extension = match ($mime) {
                                'image/jpeg' => 'jpg',
                                'image/png' => 'png',
                                'image/gif' => 'gif',
                                'image/webp' => 'webp',
                                default => null,
                            };
                            $targetExtension = $isChart ? 'png' : strtolower(pathinfo($target, PATHINFO_EXTENSION));
                            $extensionMatches = $isChart
                                ? $mime === 'image/png'
                                : match ($mime) {
                                'image/jpeg' => in_array($targetExtension, ['jpg', 'jpeg'], true),
                                'image/png' => $targetExtension === 'png',
                                'image/gif' => $targetExtension === 'gif',
                                'image/webp' => $targetExtension === 'webp',
                                default => false,
                            };
                            $imageInfo = @getimagesizefromstring($bytes);

                            if ($extension === null
                                || !$extensionMatches
                                || !is_array($imageInfo)
                                || ($imageInfo['mime'] ?? null) !== $mime
                                || (int) ($imageInfo[0] ?? 0) < 1
                                || (int) ($imageInfo[1] ?? 0) < 1
                                || ((int) $imageInfo[0] * (int) $imageInfo[1]) > self::MAX_IMAGE_PIXELS) {
                                throw ValidationException::withMessages([
                                    'docx' => 'Format gambar DOCX tidak didukung, korup, atau dimensinya melebihi batas keamanan.',
                                ]);
                            }

                            $uniquePayloads[$target] = [
                                'bytes' => $bytes,
                                'mime_type' => $mime,
                                'extension' => $extension,
                                'file_size' => strlen($bytes),
                                'sha256' => hash('sha256', $bytes),
                                'source_target' => $target,
                            ];
                        }

                        $payload = $uniquePayloads[$target];
                        $totalImages++;
                        $totalBytes += (int) $payload['file_size'];
                        if ($totalImages > self::MAX_IMAGES_PER_IMPORT || $totalBytes > self::MAX_TOTAL_IMAGE_BYTES) {
                            throw ValidationException::withMessages([
                                'docx' => 'Jumlah atau total ukuran lampiran gambar DOCX melebihi batas keamanan impor.',
                            ]);
                        }

                        $payload['relationship_id'] = $relationshipId;
                        if ($group['role'] === 'OPTION') {
                            $optionKey = $group['option_key'];
                            if (!in_array($optionKey, ['A', 'B', 'C', 'D'], true)) {
                                throw ValidationException::withMessages(['docx' => 'Label opsi gambar DOCX tidak valid.']);
                            }
                            $result[$sequence]['options'][$optionKey][] = $payload;
                        } else {
                            $result[$sequence][] = $payload;
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return $result;
    }

    /**
     * Read document.xml.rels and ensure every supplied parser reference occurs
     * in a real DrawingML blip or VML imagedata element in document.xml.
     *
     * @return array{0: array<string, array{target:string}>, 1: array<string, bool>}
     */
    private function readDocumentImageRelationships(ZipArchive $zip, array $questions): array
    {
        $relationshipsXml = $zip->getFromName('word/_rels/document.xml.rels');
        $documentXml = $zip->getFromName('word/document.xml');
        if (!is_string($relationshipsXml) || !is_string($documentXml)) {
            // Some valid legacy DOCX producers omit one package part after the
            // parser has already resolved relationships. In that case, rebuild
            // a constrained map from parser fragments and verify every ID against
            // the original paragraph OOXML retained by the parser. The image
            // bytes are still read and validated from this exact ZIP archive.
            return $this->readParserVerifiedImageRelationships($questions);
        }
        if (strlen($relationshipsXml) > 1024 * 1024 || strlen($documentXml) > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['docx' => 'Relasi atau isi dokumen Word melebihi batas verifikasi gambar.']);
        }

        foreach ([$relationshipsXml, $documentXml] as $xml) {
            if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
                throw ValidationException::withMessages(['docx' => 'Deklarasi DTD atau ENTITY dalam DOCX tidak diizinkan.']);
            }
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $relationshipDocument = new DOMDocument();
            if (!$relationshipDocument->loadXML($relationshipsXml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw ValidationException::withMessages(['docx' => 'Relasi gambar DOCX tidak dapat dibaca.']);
            }

            $relationshipXPath = new \DOMXPath($relationshipDocument);
            $relationships = [];
            foreach ($relationshipXPath->query('//*[local-name()="Relationship"]') as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                $id = trim($node->getAttribute('Id'));
                $type = strtolower(trim($node->getAttribute('Type')));
                $targetMode = strtolower(trim($node->getAttribute('TargetMode')));
                $target = $this->resolveMediaTarget($node->getAttribute('Target'));

                if ($id === '' || $targetMode === 'external') {
                    continue;
                }
                $isImage = str_ends_with($type, '/image');
                $isChart = str_ends_with($type, '/chart');
                if ((!$isImage && !$isChart) || $target === null) {
                    continue;
                }
                $relationships[$id] = ['target' => $target, 'is_image' => $isImage, 'is_chart' => $isChart];
            }

            $document = new DOMDocument();
            if (!$document->loadXML($documentXml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw ValidationException::withMessages(['docx' => 'Elemen gambar pada dokumen Word tidak dapat dibaca.']);
            }

            $xpath = new \DOMXPath($document);
            $references = [];
            foreach ($xpath->query('//*[local-name()="blip"] | //*[local-name()="imagedata"] | //*[local-name()="chart"]') as $imageNode) {
                if (!$imageNode instanceof DOMElement) {
                    continue;
                }
                $relationshipId = $imageNode->getAttributeNS(self::RELATIONSHIP_NS, 'embed');
                if ($relationshipId === '') {
                    $relationshipId = $imageNode->getAttributeNS(self::RELATIONSHIP_NS, 'link');
                }
                if ($relationshipId === '') {
                    $relationshipId = $imageNode->getAttributeNS(self::RELATIONSHIP_NS, 'id');
                }
                if ($relationshipId !== '') {
                    $references[$relationshipId] = true;
                }
            }

            return [$relationships, $references];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }


    /**
     * Rebuild a minimal relationship map from parser evidence when an OOXML
     * producer omitted a relationship/document part. Every relationship ID must
     * occur in retained paragraph XML, and every target must remain inside
     * word/media. Payload validation still happens against the opened ZIP.
     *
     * @return array{0: array<string, array{target:string}>, 1: array<string, bool>}
     */
    private function readParserVerifiedImageRelationships(array $questions): array
    {
        $paragraphReferences = [];
        $imageFragments = [];

        foreach ($questions as $question) {
            $fragments = $question['source_fragments'] ?? [];
            foreach (($question['options'] ?? []) as $option) {
                $fragments = array_merge($fragments, $option['source_fragments'] ?? []);
            }

            foreach ($fragments as $fragment) {
                if (($fragment['kind'] ?? null) === 'WORD_PARAGRAPH_OOXML') {
                    $xml = (string) ($fragment['xml'] ?? '');
                    if ($xml !== '') {
                        preg_match_all('/\b(?:r:embed|r:link|r:id)\s*=\s*["\']([^"\']+)["\']/', $xml, $matches);
                        foreach ($matches[1] ?? [] as $id) {
                            $paragraphReferences[trim((string) $id)] = true;
                        }
                    }
                } elseif (($fragment['kind'] ?? null) === 'IMAGE_REFERENCE') {
                    $imageFragments[] = $fragment;
                }
            }
        }

        $relationships = [];
        $references = [];
        foreach ($imageFragments as $fragment) {
            $id = trim((string) ($fragment['relationship_id'] ?? ''));
            $target = str_replace('\\', '/', trim((string) ($fragment['target'] ?? '')));
            if ($id === '' || !isset($paragraphReferences[$id])
                || empty($fragment['relationship_resolved'])
                || empty($fragment['media_valid'])
                || $target === '' || str_contains($target, "\0")) {
                throw ValidationException::withMessages([
                    'docx' => 'Peta relasi gambar dari parser tidak dapat diverifikasi secara aman.',
                ]);
            }

            if (!str_starts_with($target, 'word/media/') && !str_starts_with($target, 'word/charts/')) {
                $target = $this->resolveMediaTarget($target) ?? '';
            }
            $isChart = str_starts_with($target, 'word/charts/');
            if ($target === '' || (!$isChart && preg_match('#^word/media/[^/]+$#i', $target) !== 1)
                || ($isChart && preg_match('#^word/charts/[^/]+\\.xml$#i', $target) !== 1)) {
                throw ValidationException::withMessages([
                    'docx' => 'Target media atau grafik dari parser berada di luar direktori DOCX yang diizinkan.',
                ]);
            }
            if (isset($relationships[$id]) && $relationships[$id]['target'] !== $target) {
                throw ValidationException::withMessages([
                    'docx' => 'ID relasi gambar DOCX memiliki target yang bertentangan.',
                ]);
            }

            if (!$isChart && !str_starts_with($target, 'word/media/')) {
                throw ValidationException::withMessages(['docx' => 'Target media dari parser berada di luar direktori media DOCX.']);
            }
            $relationships[$id] = ['target' => $target, 'is_image' => !$isChart, 'is_chart' => $isChart];
            $references[$id] = true;
        }

        return [$relationships, $references];
    }


    /**
     * Render cached OOXML chart data into a safe PNG using PHP GD.
     * Unsupported chart XML or a runtime without GD returns null (never throws).
     */
    private function renderNativeChartPng(string $xml): ?string
    {
        foreach (['imagecreatetruecolor', 'imagepng', 'imagefilledrectangle', 'imagefilledellipse', 'imagefilledarc', 'imageline', 'imagestring', 'imagecolorallocate'] as $function) {
            if (!function_exists($function)) {
                return null;
            }
        }
        if ($xml === '' || strlen($xml) > 2 * 1024 * 1024 || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                return null;
            }
            $xpath = new \DOMXPath($document);
            $chartTypeNode = $xpath->query('//*[local-name()="barChart" or local-name()="lineChart" or local-name()="pieChart"]')->item(0);
            if (!$chartTypeNode instanceof DOMElement) {
                return null;
            }
            $type = $chartTypeNode->localName;
            $barDirection = $type === 'barChart'
                ? strtolower((string) ($xpath->query('./*[local-name()="barDir"]/@val', $chartTypeNode)->item(0)?->nodeValue ?? 'col'))
                : 'col';
            $title = trim((string) ($xpath->query('//*[local-name()="title"]//*[local-name()="t" or local-name()="v"]')->item(0)?->textContent ?? ''));
            $series = [];
            foreach ($xpath->query('./*[local-name()="ser"]', $chartTypeNode) as $seriesNode) {
                $name = trim((string) ($xpath->query('.//*[local-name()="tx"]//*[local-name()="v" or local-name()="t"]', $seriesNode)->item(0)?->textContent ?? ''));
                $categories = [];
                foreach ($xpath->query('.//*[local-name()="cat"]//*[local-name()="pt"]', $seriesNode) as $point) {
                    $index = (int) $point->getAttribute('idx');
                    $categories[$index] = trim((string) ($xpath->query('./*[local-name()="v"]', $point)->item(0)?->textContent ?? ''));
                }
                $values = [];
                foreach ($xpath->query('.//*[local-name()="val"]//*[local-name()="pt"]', $seriesNode) as $point) {
                    $index = (int) $point->getAttribute('idx');
                    $raw = trim((string) ($xpath->query('./*[local-name()="v"]', $point)->item(0)?->textContent ?? ''));
                    if ($raw !== '' && is_numeric($raw)) {
                        $values[$index] = (float) $raw;
                    }
                }
                if ($values !== []) {
                    ksort($values);
                    ksort($categories);
                    $series[] = ['name' => $name !== '' ? $name : 'Seri ' . (count($series) + 1), 'categories' => $categories, 'values' => $values];
                }
            }
            if ($series === []) {
                return null;
            }

            $labels = [];
            foreach ($series as $item) {
                foreach ($item['values'] as $index => $value) {
                    $labels[$index] = $item['categories'][$index] ?? (string) ($index + 1);
                }
            }
            ksort($labels);
            $labels = array_values($labels);
            $allValues = [];
            foreach ($series as $item) $allValues = array_merge($allValues, array_values($item['values']));
            if ($allValues === []) return null;

            $width = 1000; $height = 560;
            $image = imagecreatetruecolor($width, $height);
            if (!$image) return null;
            $white = imagecolorallocate($image, 255, 255, 255);
            $black = imagecolorallocate($image, 35, 42, 52);
            $muted = imagecolorallocate($image, 105, 113, 125);
            $grid = imagecolorallocate($image, 225, 230, 236);
            imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $white);
            $palette = [
                imagecolorallocate($image, 48, 112, 190),
                imagecolorallocate($image, 235, 139, 52),
                imagecolorallocate($image, 125, 132, 143),
                imagecolorallocate($image, 238, 190, 55),
                imagecolorallocate($image, 63, 151, 104),
                imagecolorallocate($image, 142, 93, 176),
            ];
            if ($title !== '') imagestring($image, 5, 32, 18, substr($title, 0, 90), $black);
            $left = 82; $right = 790; $top = 78; $bottom = 445;
            $maxValue = max(1.0, max($allValues));
            $minValue = min(0.0, min($allValues));
            $range = max(1.0, $maxValue - $minValue);
            for ($tick = 0; $tick <= 5; $tick++) {
                $y = (int) round($bottom - ($tick / 5) * ($bottom - $top));
                imageline($image, $left, $y, $right, $y, $grid);
                imagestring($image, 2, 28, $y - 7, (string) round($minValue + ($tick / 5) * $range, 1), $muted);
            }
            imageline($image, $left, $top, $left, $bottom, $black);
            imageline($image, $left, $bottom, $right, $bottom, $black);
            $count = max(1, count($labels));
            if ($type === 'pieChart') {
                $values = array_values($series[0]['values']);
                $sum = array_sum(array_map(fn ($v) => max(0, $v), $values));
                if ($sum <= 0) { imagedestroy($image); return null; }
                $cx = 410; $cy = 270; $diameter = 300; $start = 0;
                foreach ($values as $i => $value) {
                    $angle = (int) round(360 * max(0, $value) / $sum);
                    if ($angle > 0) imagefilledarc($image, $cx, $cy, $diameter, $diameter, $start, min(360, $start + $angle), $palette[$i % count($palette)], IMG_ARC_PIE);
                    $start += $angle;
                    $label = $labels[$i] ?? (string) ($i + 1);
                    imagestring($image, 2, 750, 115 + ($i * 25), substr($label, 0, 28), $black);
                }
            } elseif ($type === 'lineChart') {
                foreach ($series as $seriesIndex => $item) {
                    $previousPoint = null;
                    foreach ($item['values'] as $index => $value) {
                        $x = (int) round($left + (($index + 0.5) / $count) * ($right - $left));
                        $y = (int) round($bottom - (($value - $minValue) / $range) * ($bottom - $top));
                        if ($previousPoint !== null) imageline($image, $previousPoint[0], $previousPoint[1], $x, $y, $palette[$seriesIndex % count($palette)]);
                        imagefilledellipse($image, $x - 4, $y - 4, 8, 8, $palette[$seriesIndex % count($palette)]);
                        $previousPoint = [$x, $y];
                    }
                }
                foreach ($labels as $index => $label) {
                    $x = (int) ($left + ($index / $count) * ($right - $left));
                    imagestring($image, 2, $x, $bottom + 12, substr($label, 0, 12), $muted);
                }
            } elseif ($type === 'barChart' && $barDirection === 'bar') {
                $seriesCount = count($series);
                $groupHeight = ($bottom - $top) / $count;
                foreach ($labels as $categoryIndex => $label) {
                    $barHeight = max(5, (int) floor($groupHeight * 0.72 / $seriesCount));
                    imagestring($image, 2, 8, (int) ($top + $categoryIndex * $groupHeight + 3), substr($label, 0, 10), $muted);
                    foreach ($series as $seriesIndex => $item) {
                        $value = (float) ($item['values'][$categoryIndex] ?? 0);
                        $y1 = (int) ($top + $categoryIndex * $groupHeight + $groupHeight * 0.14 + $seriesIndex * $barHeight);
                        $x2 = (int) round($left + (($value - $minValue) / $range) * ($right - $left));
                        imagefilledrectangle($image, $left, $y1, max($left, $x2), $y1 + $barHeight - 2, $palette[$seriesIndex % count($palette)]);
                    }
                }
            } else {
                $seriesCount = count($series);
                foreach ($labels as $categoryIndex => $label) {
                    $groupWidth = ($right - $left) / $count;
                    foreach ($series as $seriesIndex => $item) {
                        $value = (float) ($item['values'][$categoryIndex] ?? 0);
                        $barWidth = max(5, (int) floor($groupWidth * 0.72 / $seriesCount));
                        $x1 = (int) ($left + $categoryIndex * $groupWidth + $groupWidth * 0.14 + $seriesIndex * $barWidth);
                        $y = (int) round($bottom - (($value - $minValue) / $range) * ($bottom - $top));
                        imagefilledrectangle($image, $x1, min($bottom, $y), $x1 + $barWidth - 2, max($top, $y), $palette[$seriesIndex % count($palette)]);
                    }
                    imagestring($image, 2, (int) ($left + $categoryIndex * $groupWidth), $bottom + 12, substr($label, 0, 12), $muted);
                }
            }
            foreach ($series as $index => $item) {
                $legendY = 92 + ($index * 26);
                imagefilledrectangle($image, 820, $legendY + 3, 834, $legendY + 17, $palette[$index % count($palette)]);
                imagestring($image, 3, 842, $legendY + 2, substr($item['name'], 0, 22), $black);
            }
            ob_start();
            $ok = imagepng($image, null, 6);
            $png = ob_get_clean();
            imagedestroy($image);
            return $ok && is_string($png) && str_starts_with($png, "\x89PNG\r\n\x1a\n") ? $png : null;
        } catch (\Throwable) {
            return null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function resolveMediaTarget(string $target): ?string
    {
        $target = str_replace('\\', '/', trim($target));
        if ($target === '' || str_contains($target, "\0")
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1
            || str_starts_with($target, '/')) {
            return null;
        }

        $segments = ['word'];
        foreach (explode('/', $target) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (count($segments) <= 1) {
                    return null;
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        $resolved = implode('/', $segments);
        return preg_match('#^word/(?:media/[^/]+|charts/[^/]+\\.xml)$#i', $resolved) === 1 ? $resolved : null;
    }
}
