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

                        if (empty($fragment['relationship_resolved'])
                            || empty($fragment['media_valid'])
                            || $relationshipId === ''
                            || !isset($documentImageReferences[$relationshipId])
                            || !is_array($relationship)
                            || $target === ''
                            || $target !== $relationship['target']
                            || !str_starts_with($target, 'word/media/')
                            || str_contains($target, "\0")
                            || preg_match('#(^|/)\.\.?(/|$)#', $target) === 1) {
                            throw ValidationException::withMessages([
                                'docx' => 'Relasi gambar DOCX tidak aman, rusak, atau tidak cocok dengan elemen gambar dokumen.',
                            ]);
                        }

                        $referenceKey = $group['role'] . '|' . ($group['option_key'] ?? '') . '|' . $target;
                        if (isset($seenTargets[$referenceKey])) {
                            continue;
                        }
                        $seenTargets[$referenceKey] = true;

                        if (!isset($uniquePayloads[$target])) {
                            $bytes = $zip->getFromName($target);
                            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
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
                            $targetExtension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
                            $extensionMatches = match ($mime) {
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
                if (!str_ends_with($type, '/image') || $target === null || !str_starts_with($target, 'word/media/')) {
                    continue;
                }
                $relationships[$id] = ['target' => $target];
            }

            $document = new DOMDocument();
            if (!$document->loadXML($documentXml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw ValidationException::withMessages(['docx' => 'Elemen gambar pada dokumen Word tidak dapat dibaca.']);
            }

            $xpath = new \DOMXPath($document);
            $references = [];
            foreach ($xpath->query('//*[local-name()="blip"] | //*[local-name()="imagedata"]') as $imageNode) {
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
                        preg_match_all('/\\b(?:r:embed|r:link|r:id)\\s*=\\s*["\\\']([^"\\\']+)["\\\']/', $xml, $matches);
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
            $target = str_replace('\\\\', '/', trim((string) ($fragment['target'] ?? '')));
            if ($id === '' || !isset($paragraphReferences[$id])
                || empty($fragment['relationship_resolved'])
                || empty($fragment['media_valid'])
                || $target === '' || str_contains($target, "\\0")) {
                throw ValidationException::withMessages([
                    'docx' => 'Peta relasi gambar dari parser tidak dapat diverifikasi secara aman.',
                ]);
            }

            if (!str_starts_with($target, 'word/media/')) {
                $target = $this->resolveMediaTarget($target) ?? '';
            }
            if ($target === '' || preg_match('#^word/media/[^/]+$#i', $target) !== 1) {
                throw ValidationException::withMessages([
                    'docx' => 'Target media dari parser berada di luar direktori media DOCX.',
                ]);
            }
            if (isset($relationships[$id]) && $relationships[$id]['target'] !== $target) {
                throw ValidationException::withMessages([
                    'docx' => 'ID relasi gambar DOCX memiliki target yang bertentangan.',
                ]);
            }

            $relationships[$id] = ['target' => $target];
            $references[$id] = true;
        }

        return [$relationships, $references];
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
        return preg_match('#^word/media/[^/]+$#i', $resolved) === 1 ? $resolved : null;
    }
}
