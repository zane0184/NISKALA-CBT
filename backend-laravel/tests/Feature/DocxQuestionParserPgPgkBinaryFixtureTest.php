<?php

namespace Tests\Feature;

use App\Services\Questions\DocxQuestionParser;
use Tests\TestCase;
use ZipArchive;

class DocxQuestionParserPgPgkBinaryFixtureTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_pg_reads_word_auto_numbering_for_question_and_answer_key(): void
    {
        $numbering = $this->numberingXml();
        $numPr = $this->numPr();
        $path = $this->createDocx([
            $this->paragraph('(PG) Pilih jawaban yang tepat.', $numPr(7)),
            $this->paragraph('a. Opsi pertama'),
            $this->paragraph('b. Opsi kedua'),
            $this->paragraph('c. Opsi ketiga'),
            $this->paragraph('d. Opsi keempat'),
            $this->paragraph('KUNCI JAWABAN'),
            $this->paragraph('A', $numPr(8)),
        ], $numbering);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame('WORD_AUTOMATIC_NUMBERING', $question['source_number_source']);
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($question['options'], 'option_key'));
        $this->assertSame('A', $question['source_answer_key']['text']);
    }

    public function test_pg_reads_plain_text_question_numbers_and_case_insensitive_lowercase_option_labels_and_key(): void
    {
        $path = $this->createDocx([
            $this->paragraph('1. (PG) Pilih jawaban yang tepat.'),
            $this->paragraph('a. Opsi alfa'),
            $this->paragraph('b. Opsi beta'),
            $this->paragraph('c. Opsi gama'),
            $this->paragraph('d. Opsi delta'),
            $this->paragraph('KUNCI JAWABAN'),
            $this->paragraph('1. d'),
            $this->paragraph('2. B'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame(1, $question['source_number']);
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($question['options'], 'option_key'));
        $this->assertSame('D', $question['source_answer_key']['text']);
        $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $question['source_answer_key']['status']);
    }

    public function test_pg_reads_uppercase_options_when_answer_key_uses_lowercase_label(): void
    {
        $path = $this->createDocx([
            $this->paragraph('(PG) Pilih jawaban yang tepat.'),
            $this->paragraph('A. Opsi alfa'),
            $this->paragraph('B. Opsi beta'),
            $this->paragraph('C. Opsi gama'),
            $this->paragraph('D. Opsi delta'),
            $this->paragraph('KUNCI JAWABAN'),
            $this->paragraph('1. c'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($question['options'], 'option_key'));
        $this->assertSame('C', $question['source_answer_key']['text']);
    }

    public function test_pgk_reads_two_column_descending_ooxml_table_and_plain_unformatted_question_number(): void
    {
        $table = '<w:tbl>'
            . '<w:tr>'
            . '<w:tc>' . $this->paragraph('a. Opsi alfa') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('c. Opsi gama') . '</w:tc>'
            . '</w:tr>'
            . '<w:tr>'
            . '<w:tc>' . $this->paragraph('b. Opsi beta') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('d. Opsi delta') . '</w:tc>'
            . '</w:tr>'
            . '</w:tbl>';
        $path = $this->createDocx([
            $this->paragraph('(PGK) Pilih semua jawaban yang benar.'),
            $table,
            $this->paragraph('KUNCI JAWABAN'),
            $this->paragraph('1. A dan c'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($question['options'], 'option_key'));
        $this->assertSame('MULTIPLE_RESPONSE', $question['question_type']);
        $this->assertSame('A, C', $question['source_answer_key']['text']);
        $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $question['source_answer_key']['status']);
    }

    private function paragraph(string $text, string $properties = ''): string
    {
        return '<w:p>' . $properties . '<w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';
    }

    private function numPr(int $numId): string
    {
        return '<w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="' . $numId . '"/></w:numPr></w:pPr>';
    }

    private function numberingXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="3"><w:lvl w:ilvl="0">'
            . '<w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="7"><w:abstractNumId w:val="3"/></w:num>'
            . '<w:num w:numId="8"><w:abstractNumId w:val="3"/></w:num></w:numbering>';
    }

    private function createDocx(array $blocks, ?string $numbering = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cbt-pg-pgk-');
        if ($path === false) {
            $this->fail('Unable to allocate a temporary DOCX path.');
        }
        @unlink($path);
        $path .= '.docx';
        $this->temporaryFiles[] = $path;

        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . implode('', $blocks) . '<w:sectPr/></w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';
        $rootRels = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->fail('Unable to create the temporary DOCX package.');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('word/document.xml', $document);
        if ($numbering !== null) {
            $zip->addFromString('word/numbering.xml', $numbering);
        }
        $zip->close();

        return $path;
    }
}
