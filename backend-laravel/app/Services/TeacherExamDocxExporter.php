<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\Tenant;
use App\Services\Questions\DocxInlineContentRenderer;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

final class TeacherExamDocxExporter
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DRAWING_NS = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
    private const A_NS = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private int $drawingSequence = 0;

    public function export(Exam $exam): string
    {
        $this->drawingSequence = 0;
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive wajib tersedia untuk ekspor DOCX.');
        }

        $assessment = $exam->assessment;
        $schoolName = (string) (Tenant::query()->whereKey($exam->tenant_id)->value('name') ?: 'Madrasah');
        $subjectName = (string) ($assessment?->subject?->name ?? '-');
        $rombelName = (string) ($assessment?->teacherSubjectAssignment?->rombel?->name ?? '-');
        $academicYear = (string) ($assessment?->academicYear?->name ?? '-');
        $semester = (string) ($assessment?->semester?->term ?? '-');
        $activity = (string) ($assessment?->activity_name ?: $assessment?->assessment_type ?: '-');
        $images = [];
        $imageRelationships = [];
        $archiveHeading = str_replace(
            '</w:p>',
            '<w:r><w:rPr><w:vanish/></w:rPr><w:t xml:space="preserve">[KUNCI JAWABAN</w:t></w:r></w:p>',
            $this->paragraph('ARSIP GURU — DILENGKAPI KUNCI JAWABAN', true, true)
        );
        $paragraphs = [
            $archiveHeading,
            $this->paragraph('Nama Madrasah: '.$schoolName, true),
            $this->paragraph('Judul Ujian: '.$exam->title, true),
            $this->paragraph('Mata Pelajaran: '.$subjectName),
            $this->paragraph('Kelas/Rombel: '.$rombelName),
            $this->paragraph('Tahun Ajaran: '.$academicYear),
            $this->paragraph('Semester: '.$semester),
            $this->paragraph('Jenis Kegiatan: '.$activity),
            $this->paragraph('Jumlah Soal: '.$exam->snapshots->count()),
            $this->paragraph(''),
        ];

        foreach ($exam->snapshots as $index => $snapshot) {
            $metadata = is_array($snapshot->metadata) ? $snapshot->metadata : [];
            $type = strtoupper((string) ($metadata['question_type'] ?? 'MC'));
            $allowedMedia = $this->snapshotMediaIndex($snapshot->snapshot_media);
            $paragraphs[] = $this->paragraph(
                'Soal '.($index + 1).' — '.$this->typeLabel($type).' — '.number_format((float) $snapshot->points, 2, ',', '.').' poin',
                true
            );

            $options = is_array($snapshot->snapshot_options) ? $snapshot->snapshot_options : [];
            $stemBlocks = (array) data_get($metadata, 'rich_content.inline_content_blocks', []);
            $stemParagraphs = $this->contentParagraphs(
                (string) ($snapshot->snapshot_stem ?? ''),
                $stemBlocks,
                $allowedMedia,
                $images,
                $imageRelationships
            );
            if ($options !== []) {
                $stemParagraphs = $this->stripEmbeddedOptionContent($stemParagraphs, $options);
            }
            $paragraphs = array_merge($paragraphs, $stemParagraphs);
            if ($type === 'MATCHING') {
                $left = array_values(array_filter($options, fn (array $option): bool =>
                    trim((string) ($option['option_key'] ?? '')) !== ''
                    && trim((string) ($option['matching_key'] ?? '')) === ''
                ));
                $right = array_values(array_filter($options, fn (array $option): bool =>
                    trim((string) ($option['matching_key'] ?? '')) !== ''
                    && trim((string) ($option['option_key'] ?? '')) === ''
                ));
                $rightByKey = [];
                foreach ($right as $rightOption) {
                    $rightByKey[(string) $rightOption['matching_key']] = $rightOption;
                }
                $paragraphs[] = $this->paragraph('Pasangan jawaban benar:', true);
                foreach ($left as $leftOption) {
                    $key = (string) $leftOption['option_key'];
                    $answer = $rightByKey[$key] ?? null;
                    $paragraphs[] = $this->paragraph($key.'. ');
                    $paragraphs = array_merge($paragraphs, $this->contentParagraphs(
                        (string) ($leftOption['content'] ?? ''),
                        (array) data_get($leftOption, 'metadata.inline_content_blocks', []),
                        $allowedMedia,
                        $images,
                        $imageRelationships
                    ));
                    if (is_array($answer)) {
                        $paragraphs[] = $this->paragraph('→ ');
                        $paragraphs = array_merge($paragraphs, $this->contentParagraphs(
                            (string) ($answer['content'] ?? ''),
                            (array) data_get($answer, 'metadata.inline_content_blocks', []),
                            $allowedMedia,
                            $images,
                            $imageRelationships
                        ));
                    }
                }
            } elseif ($type === 'TRUE_FALSE_GROUP') {
                foreach ((array) ($metadata['statement_items'] ?? []) as $statement) {
                    if (!is_array($statement)) {
                        continue;
                    }
                    $answer = ($statement['is_true'] ?? null) === true ? 'BENAR' : 'SALAH';
                    $paragraphs[] = $this->paragraph(
                        $this->plainText((string) ($statement['text'] ?? '')).' — KUNCI: '.$answer,
                        true,
                        true
                    );
                }
            } elseif ($options !== []) {
                foreach ($options as $optionIndex => $option) {
                    if (!is_array($option)) {
                        continue;
                    }
                    $key = (string) ($option['option_key'] ?? chr(65 + $optionIndex));
                    $correct = ($option['is_correct'] ?? false) === true || ($option['is_correct'] ?? false) === 1;
                    $optionParagraphs = $this->contentParagraphs((string) ($option['content'] ?? ''), (array) data_get($option, 'metadata.inline_content_blocks', []), $allowedMedia, $images, $imageRelationships);
                    if ($optionParagraphs === []) $optionParagraphs = [$this->paragraph($this->plainText((string) ($option['content'] ?? '')))];
                    $paragraphs = array_merge($paragraphs, $this->decorateOptionParagraphs($optionParagraphs, $key, $correct));
                }
            } elseif (in_array($type, ['ESSAY', 'SHORT_ANSWER'], true)) {
                $key = $metadata['answer_key']
                    ?? $metadata['accepted_answers']
                    ?? $metadata['expected_answer']
                    ?? $metadata['scoring_rubric']
                    ?? $metadata['rubric']
                    ?? $snapshot->snapshot_explanation
                    ?? '';
                $paragraphs[] = $this->paragraph('Kunci / Pedoman Jawaban:', true, true);
                foreach ($this->htmlLines(is_array($key) ? implode('; ', array_map('strval', $key)) : (string) $key) as $line) {
                    $paragraphs[] = $this->paragraph($line);
                }
            } else {
                $explanation = trim((string) ($snapshot->snapshot_explanation ?? ''));
                if ($explanation !== '') {
                    $paragraphs[] = $this->paragraph('Keterangan: '.$this->plainText($explanation));
                }
            }

            $paragraphs[] = $this->paragraph('');
        }

        return $this->makePackage(implode('', $paragraphs), $images, $imageRelationships);
    }

    private function decorateOptionParagraphs(array $paragraphs, string $key, bool $correct): array
    {
        $paragraphs = array_values($paragraphs);
        if ($paragraphs === []) return [$this->paragraph($key.'. ', false, $correct)];
        // Option labels are emitted centrally below; remove any label already
        // present in imported content to avoid output such as "A. A. ...".
        $paragraphs[0] = $this->stripLeadingOptionLabel($paragraphs[0], $key);
        if ($correct) {
            foreach ($paragraphs as &$paragraph) {
                $paragraph = preg_replace_callback('/<w:r>(.*?)<\\/w:r>/s', static function (array $match): string {
                    $run = $match[1];
                    $run = str_contains($run, '<w:rPr>') ? (preg_replace('/<w:rPr>/', '<w:rPr><w:highlight w:val="yellow"/>', $run, 1) ?? $run) : '<w:rPr><w:highlight w:val="yellow"/></w:rPr>'.$run;
                    return '<w:r>'.$run.'</w:r>';
                }, $paragraph) ?? $paragraph;
            }
            unset($paragraph);
        }
        $mark = $correct ? '<w:highlight w:val="yellow"/>' : '';
        $label = '<w:r><w:rPr>'.$mark.'</w:rPr><w:t xml:space="preserve">'.$this->xml($key.'. ').'</w:t></w:r>';
        $paragraphs[0] = preg_replace('/<w:p>/', '<w:p>'.$label, $paragraphs[0], 1) ?? $paragraphs[0];
        return $paragraphs;
    }

    private function stripLeadingOptionLabel(string $paragraph, string $key): string
    {
        $label = preg_quote(trim($key), '/');
        return preg_replace_callback(
            '/(<w:t\\b[^>]*>)(.*?)(<\\/w:t>)/s',
            static function (array $match) use ($label): string {
                $text = preg_replace('/^\\s*'.$label.'\\s*[.)=:]\\s*/iu', '', $match[2], 1);
                return $match[1].($text ?? $match[2]).$match[3];
            },
            $paragraph,
            1
        ) ?? $paragraph;
    }

    private function stripExplicitAnswerKey(string $paragraph): string
    {
        return preg_replace_callback(
            '/(<w:t\\b[^>]*>)(.*?)(<\\/w:t>)/s',
            static function (array $match): string {
                $text = preg_replace('/\\s*KUNCI\\s*:\\s*[A-E]\\s*$/iu', '', $match[2]);
                return $match[1].($text ?? $match[2]).$match[3];
            },
            $paragraph
        ) ?? $paragraph;
    }

    /**
     * Remove option lines duplicated in the stem while retaining all non-text
     * OOXML runs (notably inline drawings and their media relationships).
     */
    private function stripEmbeddedOptionContent(array $paragraphs, array $options): array
    {
        $candidates = [];
        foreach ($options as $index => $option) {
            if (!is_array($option)) {
                continue;
            }

            $key = trim((string) ($option['option_key'] ?? chr(65 + $index)));
            $text = trim($this->plainText((string) ($option['content'] ?? '')));
            $text = preg_replace('/\\s+/u', ' ', $text) ?? $text;
            if (mb_strlen($text) < 3) {
                continue;
            }

            $candidates[] = ['key' => $key, 'text' => $text];
        }

        foreach ($paragraphs as &$paragraph) {
            foreach ($candidates as $candidate) {
                preg_match_all('/(<w:t\\b[^>]*>)(.*?)(<\\/w:t>)/s', $paragraph, $nodes, PREG_SET_ORDER);
                if ($nodes === []) {
                    break;
                }

                $decoded = array_map(
                    static fn (array $node): string => html_entity_decode($node[2], ENT_QUOTES | ENT_XML1, 'UTF-8'),
                    $nodes
                );
                $combined = implode('', $decoded);
                $key = preg_quote($candidate['key'], '/');
                $option = preg_quote($candidate['text'], '/');
                $pattern = '/(?:^|\\s)(?:'.$key.'\\s*[.)=:]\\s*)?'.$option.'\\s*$/iu';
                if (preg_match($pattern, $combined, $match, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }

                $removeAt = $match[0][1];
                $offset = 0;
                $replacement = [];
                foreach ($decoded as $nodeText) {
                    $length = strlen($nodeText);
                    $keepLength = max(0, min($length, $removeAt - $offset));
                    $replacement[] = substr($nodeText, 0, $keepLength);
                    $offset += $length;
                }

                $nodeIndex = 0;
                $paragraph = preg_replace_callback(
                    '/(<w:t\\b[^>]*>)(.*?)(<\\/w:t>)/s',
                    function (array $node) use (&$nodeIndex, $replacement): string {
                        $text = $replacement[$nodeIndex] ?? '';
                        $nodeIndex++;
                        return $node[1].$this->xml($text).$node[3];
                    },
                    $paragraph
                ) ?? $paragraph;
            }
        }
        unset($paragraph);

        return $paragraphs;
    }

    private function snapshotMediaIndex(mixed $rows): array
    {
        $index = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = strtolower((string) ($row['id'] ?? ''));
            $path = (string) ($row['storage_path'] ?? '');
            if (preg_match('/^[0-9a-f-]{36}$/D', $id) !== 1 || $path === '' || str_contains($path, '..') || str_starts_with($path, '/')) {
                continue;
            }
            $index[$id] = $row;
        }
        return $index;
    }

    private function contentParagraphs(string $html, array $blocks, array $allowedMedia, array &$images, array &$relationships): array
    {
        // Normalize raw snapshot OOXML through the same safe renderer used by Preview.
        $hasRawDocxBlocks = collect($blocks)->contains(
            static fn ($block): bool => is_array($block) && in_array(($block['type'] ?? null), ['DOCX_PARAGRAPH', 'DOCX_TABLE', 'DOCX_CHART', 'DOCX_DIAGRAM', 'DOCX_MATH'], true)
        );
        if ($hasRawDocxBlocks) {
            $blocks = app(DocxInlineContentRenderer::class)->render($blocks);
        }

        $paragraphs = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || ($block['type'] ?? null) !== 'paragraph') {
                continue;
            }
            $runs = '';
            foreach ((array) ($block['runs'] ?? []) as $run) {
                if (!is_array($run)) {
                    continue;
                }
                if (($run['type'] ?? null) === 'text') {
                    $text = (string) ($run['text'] ?? '');
                    if ($text !== '') {
                        $rtl = ($run['dir'] ?? null) === 'rtl' ? '<w:rPr><w:rtl/></w:rPr>' : '';
                        $runs .= '<w:r>'.$rtl.'<w:t xml:space="preserve">'.$this->xml($text).'</w:t></w:r>';
                    }
                } elseif (($run['type'] ?? null) === 'break') {
                    $runs .= '<w:r><w:br/></w:r>';
                } elseif (($run['type'] ?? null) === 'image') {
                    $drawing = $this->drawingForMedia((string) ($run['media_id'] ?? ''), $allowedMedia, $images, $relationships);
                    if ($drawing !== '') {
                        $runs .= '<w:r>'.$drawing.'</w:r>';
                    }
                }
            }
            if ($runs !== '') {
                $paragraphProperties = ($block['dir'] ?? null) === 'rtl' ? '<w:pPr><w:bidi/></w:pPr>' : '';
                $paragraphs[] = $this->stripExplicitAnswerKey('<w:p>'.$paragraphProperties.$runs.'</w:p>');
            }
        }

        // Non-empty source metadata can still normalize to no usable content.
        // In that case retain the legacy HTML snapshot instead of dropping it.
        if ($paragraphs !== []) {
            return $paragraphs;
        }
        if (trim($html) === '') {
            return [];
        }
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><div id="docx-root">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $document->getElementsByTagName('div')->item(0);
        if (!$root instanceof DOMElement) {
            return [$this->stripExplicitAnswerKey($this->paragraph($this->plainFallback($html)))];
        }
        $runs = $this->htmlRuns($root, $allowedMedia, $images, $relationships);
        return $runs === '' ? [] : [$this->stripExplicitAnswerKey('<w:p>'.$runs.'</w:p>')];
    }

    private function htmlRuns(DOMNode $node, array $allowedMedia, array &$images, array &$relationships): string
    {
        if ($node instanceof DOMText) {
            $text = $node->nodeValue ?? '';
            return $text === '' ? '' : '<w:r><w:t xml:space="preserve">'.$this->xml($text).'</w:t></w:r>';
        }
        if (!$node instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'form', 'input', 'button'], true)) {
            return '';
        }
        if ($tag === 'br') {
            return '<w:r><w:br/></w:r>';
        }
        if ($tag === 'img') {
            $id = strtolower((string) ($node->getAttribute('data-media-id') ?: $this->uuidFromUrl($node->getAttribute('src'))));
            $drawing = $this->drawingForMedia($id, $allowedMedia, $images, $relationships);
            return $drawing === '' ? '' : '<w:r>'.$drawing.'</w:r>';
        }
        $runs = '';
        foreach ($node->childNodes as $child) {
            $runs .= $this->htmlRuns($child, $allowedMedia, $images, $relationships);
        }
        if (in_array($tag, ['strong', 'b', 'em', 'i', 'u'], true) && $runs !== '') {
            $property = match ($tag) {
                'strong', 'b' => '<w:b/>',
                'em', 'i' => '<w:i/>',
                'u' => '<w:u w:val="single"/>',
            };
            $runs = preg_replace('/<w:r>/', '<w:r><w:rPr>'.$property.'</w:rPr>', $runs) ?? $runs;
        }
        if (in_array($tag, ['p', 'div', 'li', 'tr', 'h1', 'h2', 'h3', 'blockquote'], true)) {
            $runs .= '<w:r><w:br/></w:r>';
        }
        return $runs;
    }

    private function drawingForMedia(string $mediaId, array $allowedMedia, array &$images, array &$relationships): string
    {
        $id = strtolower($mediaId);
        if (!isset($allowedMedia[$id])) {
            return '';
        }
        if (!isset($relationships[$id])) {
            $row = $allowedMedia[$id];
            $path = (string) $row['storage_path'];
            $disk = (string) ($row['disk'] ?? 'local');
            try {
                $binary = Storage::disk($disk)->get($path);
            } catch (\Throwable) {
                return '';
            }
            if (!is_string($binary) || $binary === '') {
                return '';
            }
            $mime = strtolower((string) ($row['mime_type'] ?? ''));
            $extension = match ($mime) {
                'image/jpeg', 'image/jpg' => 'jpeg',
                'image/png' => 'png',
                'image/gif' => 'gif',
                'image/bmp' => 'bmp',
                'image/tiff' => 'tiff',
                default => '',
            };
            if ($extension === '') {
                return '';
            }
            $number = count($images) + 1;
            $fileName = 'image'.$number.'.'.$extension;
            $relationshipId = 'rId'.($number + 1);
            $images['word/media/'.$fileName] = $binary;
            $relationships[$id] = [
                'id' => $relationshipId,
                'target' => 'media/'.$fileName,
                'mime' => $mime,
                'extension' => $extension,
            ];
        }
        $relationshipId = $relationships[$id]['id'];
        $drawingId = ++$this->drawingSequence;
        return '<w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0">'
            .'<wp:extent cx="3810000" cy="2540000"/><wp:docPr id="'.$drawingId.'" name="Ilustrasi soal"/>'
            .'<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
            .'<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:nvPicPr><pic:cNvPr id="'.$drawingId.'" name="Ilustrasi soal"/><pic:cNvPicPr/></pic:nvPicPr>'
            .'<pic:blipFill><a:blip r:embed="'.$relationshipId.'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="3810000" cy="2540000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            .'</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing>';
    }

    private function uuidFromUrl(string $url): string
    {
        return preg_match('/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $url, $matches) === 1
            ? strtolower($matches[1])
            : '';
    }

    private function typeLabel(string $type): string
    {
        return match ($type) {
            'MC', 'MULTIPLE_CHOICE' => 'Pilihan Ganda',
            'MULTIPLE_RESPONSE', 'MCMA' => 'Pilihan Ganda Kompleks',
            'TRUE_FALSE', 'TF', 'TRUE_FALSE_GROUP' => 'Benar/Salah',
            'MATCHING' => 'Menjodohkan',
            'SHORT_ANSWER' => 'Isian Singkat',
            'ESSAY' => 'Uraian',
            default => $type,
        };
    }

    private function htmlLines(string $html): array
    {
        if (trim($html) === '') {
            return [''];
        }
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><div id="docx-root">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $document->getElementById('docx-root');
        if (!$root instanceof DOMElement) {
            return [$this->plainFallback($html)];
        }
        $text = $this->nodeText($root);
        $lines = preg_split('/\R/u', $text) ?: [];
        $lines = array_map(fn (string $line): string => trim(preg_replace('/[\t ]+/u', ' ', $line) ?? $line), $lines);
        return array_values(array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    private function nodeText(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->nodeValue ?? '';
        }
        $tag = strtolower($node->nodeName);
        if ($tag === 'br') {
            return "\n";
        }
        $text = '';
        foreach ($node->childNodes ?? [] as $child) {
            $text .= $this->nodeText($child);
        }
        if ($tag === 'li') {
            return '• '.$text."\n";
        }
        if ($tag === 'td' || $tag === 'th') {
            return $text.' | ';
        }
        if (in_array($tag, ['p', 'div', 'tr', 'h1', 'h2', 'h3', 'h4', 'ul', 'ol', 'table', 'blockquote'], true)) {
            return $text."\n";
        }
        return $text;
    }

    private function plainText(string $value): string
    {
        return trim(implode(' ', $this->htmlLines($value)));
    }

    private function plainFallback(string $value): string
    {
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function paragraph(string $text, bool $bold = false, bool $highlight = false): string
    {
        $runProperties = '';
        if ($bold || $highlight) {
            $runProperties = '<w:rPr>'.($bold ? '<w:b/>' : '').($highlight ? '<w:highlight w:val="yellow"/>' : '').'</w:rPr>';
        }
        return '<w:p><w:r>'.$runProperties.'<w:t xml:space="preserve">'.$this->xml($text).'</w:t></w:r></w:p>';
    }

    private function xml(string $value): string
    {
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function makePackage(string $body, array $images = [], array $imageRelationships = []): string
    {
        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="'.self::WORD_NS.'" xmlns:r="'.self::REL_NS.'" xmlns:wp="'.self::DRAWING_NS.'" xmlns:a="'.self::A_NS.'"><w:body>'.$body
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr></w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>';
        $packageRelationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';
        $documentRelationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $declaredExtensions = [];
        foreach ($imageRelationships as $relationship) {
            $documentRelationships .= '<Relationship Id="'.$this->xml($relationship['id']).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="'.$this->xml($relationship['target']).'"/>';
            if (!isset($declaredExtensions[$relationship['extension']])) {
                $contentTypes .= '<Default Extension="'.$this->xml($relationship['extension']).'" ContentType="'.$this->xml($relationship['mime']).'"/>';
                $declaredExtensions[$relationship['extension']] = true;
            }
        }
        $contentTypes .= '</Types>';
        $documentRelationships .= '</Relationships>';

        $path = tempnam(sys_get_temp_dir(), 'niskala-docx-');
        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat berkas sementara DOCX.');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Tidak dapat membangun arsip DOCX.');
            }
            $zip->addFromString('[Content_Types].xml', $contentTypes);
            $zip->addFromString('_rels/.rels', $packageRelationships);
            $zip->addFromString('word/_rels/document.xml.rels', $documentRelationships);
            $zip->addFromString('word/document.xml', $documentXml);
            foreach ($images as $imagePath => $binary) {
                $zip->addFromString($imagePath, $binary);
            }
            $zip->close();
            $binary = file_get_contents($path);
            if (!is_string($binary) || $binary === '') {
                throw new RuntimeException('DOCX gagal dibaca setelah dibuat.');
            }
            return $binary;
        } finally {
            @unlink($path);
        }
    }
}
