<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\Tenant;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use RuntimeException;
use ZipArchive;

final class TeacherExamDocxExporter
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function export(Exam $exam): string
    {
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

        $paragraphs = [
            $this->paragraph('ARSIP GURU — DILENGKAPI KUNCI JAWABAN', true, true),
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
            $paragraphs[] = $this->paragraph(
                'Soal '.($index + 1).' — '.$this->typeLabel($type).' — '.number_format((float) $snapshot->points, 2, ',', '.').' poin',
                true
            );

            foreach ($this->htmlLines((string) ($snapshot->snapshot_stem ?? '')) as $line) {
                $paragraphs[] = $this->paragraph($line);
            }

            $options = is_array($snapshot->snapshot_options) ? $snapshot->snapshot_options : [];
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
                    $leftText = $this->plainText((string) ($leftOption['content'] ?? ''));
                    $rightText = $this->plainText((string) ($answer['content'] ?? 'Pasangan tidak tersedia'));
                    $paragraphs[] = $this->paragraph($key.'. '.$leftText.'  →  '.$rightText, true);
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
                    $text = $this->plainText((string) ($option['content'] ?? ''));
                    $correct = ($option['is_correct'] ?? false) === true || ($option['is_correct'] ?? false) === 1;
                    $paragraphs[] = $this->paragraph(
                        $key.'. '.$text.($correct ? '  [KUNCI JAWABAN ✓]' : ''),
                        $correct,
                        $correct
                    );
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

        return $this->makePackage(implode('', $paragraphs));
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

        $root = $document->getElementsByTagName('div')->item(0);
        if (!$root instanceof DOMElement) {
            return [$this->plainFallback($html)];
        }

        foreach (iterator_to_array($root->getElementsByTagName('*')) as $element) {
            if (in_array(strtolower($element->tagName), ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'form', 'input', 'button'], true)) {
                $element->parentNode?->removeChild($element);
            }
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
        $value = preg_replace('/[^\\x{9}\\x{A}\\x{D}\\x{20}-\\x{D7FF}\\x{E000}-\\x{FFFD}\\x{10000}-\\x{10FFFF}]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function makePackage(string $body): string
    {
        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="'.self::WORD_NS.'"><w:body>'.$body
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr></w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>';
        $relationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';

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
            $zip->addFromString('_rels/.rels', $relationships);
            $zip->addFromString('word/document.xml', $documentXml);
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
