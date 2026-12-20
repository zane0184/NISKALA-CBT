<?php

namespace Tests\Feature;

use App\Services\Questions\DocxQuestionParser;
use Tests\TestCase;
use ZipArchive;

class DocxQuestionParserWordNumberingTest extends TestCase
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

    public function test_realistic_word_numbering_tags_stimuli_and_inline_quote_tables_keep_all_25_questions_separate(): void
    {
        $path = $this->makeExamDocument();
        $result = app(DocxQuestionParser::class)->parse($path);
        $questions = $result['questions'];

        $this->assertSame(25, $result['total']);
        $this->assertCount(25, $questions);
        $this->assertSame(range(1, 25), array_column($questions, 'source_number'));
        $this->assertSame(
            array_fill(0, 25, 'WORD_AUTOMATIC_NUMBERING'),
            array_column($questions, 'source_number_source')
        );

        foreach ([1, 2, 5, 6, 7, 8, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25] as $number) {
            $this->assertSame('MULTIPLE_CHOICE', $questions[$number - 1]['question_type'], 'Question ' . $number);
            $this->assertSame(['A', 'B', 'C', 'D'], array_column($questions[$number - 1]['options'], 'option_key'));
        }

        foreach ([3, 4] as $number) {
            $this->assertSame('MULTIPLE_RESPONSE', $questions[$number - 1]['question_type']);
            $this->assertSame(['A', 'B', 'C', 'D'], array_column($questions[$number - 1]['options'], 'option_key'));
        }

        foreach ([9, 10] as $number) {
            $this->assertSame('TRUE_FALSE_GROUP', $questions[$number - 1]['question_type']);
            $this->assertCount(3, $questions[$number - 1]['statements']);
        }

        foreach ($questions as $question) {
            $this->assertStringNotContainsString('(PG)', $question['stem']);
            $this->assertStringNotContainsString('(PGK.', $question['stem']);
            $this->assertStringNotContainsString('(B/S-', $question['stem']);
        }

        $this->assertStringContainsString('Mengenal Hutan Mangrove', (string) data_get($questions[0], 'stimulus.content'));
        $this->assertStringNotContainsString('Mengenal Hutan Mangrove', (string) data_get($questions[1], 'stimulus.content'));

        foreach ([3, 4] as $number) {
            $this->assertStringContainsString('Stimulus rentang 3 dan 4', (string) data_get($questions[$number - 1], 'stimulus.content'));
        }
        foreach ([6, 7, 8] as $number) {
            $this->assertStringContainsString('Stimulus rentang 6 sampai 8', (string) data_get($questions[$number - 1], 'stimulus.content'));
        }
        foreach ([9, 10] as $number) {
            $this->assertStringContainsString('Stimulus rentang 9 dan 10', (string) data_get($questions[$number - 1], 'stimulus.content'));
        }
        foreach ([11, 12] as $number) {
            $this->assertStringContainsString('Stimulus rentang 11 dan 12', (string) data_get($questions[$number - 1], 'stimulus.content'));
        }

        $this->assertStringContainsString('Teknologi Pertanian Hidroponik', (string) data_get($questions[4], 'stimulus.content'));
        foreach ([18, 19, 21, 23, 24] as $number) {
            $this->assertStringContainsString('Kutipan tabel soal ' . $number, $questions[$number - 1]['stem']);
            $this->assertSame(['A', 'B', 'C', 'D'], array_column($questions[$number - 1]['options'], 'option_key'));
        }
    }

    public function test_short_numeric_paragraphs_after_a_number_prompt_are_preserved_as_multiple_choice_options(): void
    {
        $blocks = [
            [
                'text' => '4. [PG] Adab berpakaian yang benar terdapat pada nomor',
                'locator' => ['kind' => 'paragraph', 'sequence' => 1],
                'source_fragments' => [],
            ],
            ['text' => '1', 'locator' => ['kind' => 'paragraph', 'sequence' => 2], 'source_fragments' => []],
            ['text' => '2', 'locator' => ['kind' => 'paragraph', 'sequence' => 3], 'source_fragments' => []],
            ['text' => '3', 'locator' => ['kind' => 'paragraph', 'sequence' => 4], 'source_fragments' => []],
            ['text' => 'KUNCI JAWABAN', 'locator' => ['kind' => 'paragraph', 'sequence' => 5], 'source_fragments' => []],
            ['text' => '4. C', 'locator' => ['kind' => 'paragraph', 'sequence' => 6], 'source_fragments' => []],
        ];

        $method = new \ReflectionMethod(DocxQuestionParser::class, 'buildQuestions');
        $result = $method->invoke(app(DocxQuestionParser::class), $blocks, str_repeat('a', 64), []);

        $this->assertSame(1, $result['total']);
        $question = $result['questions'][0];
        $this->assertSame(4, $question['source_number']);
        $this->assertSame('MULTIPLE_CHOICE', $question['question_type']);
        $this->assertSame(
            [['option_key' => 'A', 'content' => '1'], ['option_key' => 'B', 'content' => '2'], ['option_key' => 'C', 'content' => '3']],
            array_map(
                fn (array $option): array => ['option_key' => $option['option_key'], 'content' => $option['content']],
                $question['options']
            )
        );
        $this->assertSame('C', $question['source_answer_key']['text']);
        $this->assertSame(
            ['A' => false, 'B' => false, 'C' => true],
            array_column($question['options'], 'is_correct', 'option_key')
        );
    }

    public function test_multilevel_decimal_level_one_questions_keep_nested_statements_and_automatic_options_attached(): void
    {
        $body = [];
        $body[] = $this->numberedParagraphAtLevel('Apa hukum menjaga kebersihan?', 1, 1);
        $body[] = $this->paragraph('Perhatikan pernyataan berikut!');
        foreach (['Menjaga kebersihan badan', 'Membersihkan lingkungan', 'Membuang sampah sembarangan'] as $statement) {
            $body[] = $this->numberedParagraphAtLevel($statement, 8, 0);
        }
        foreach (['Wajib', 'Sunnah', 'Makruh', 'Haram'] as $option) {
            $body[] = $this->numberedParagraphAtLevel($option, 2, 0);
        }

        foreach ([2, 3, 4] as $number) {
            $body[] = $this->numberedParagraphAtLevel('Pertanyaan nomor ' . $number . '?', 1, 1);
            foreach (['Pilihan A ' . $number, 'Pilihan B ' . $number, 'Pilihan C ' . $number, 'Pilihan D ' . $number] as $option) {
                $body[] = $this->numberedParagraphAtLevel($option, $number + 1, 0);
            }
        }

        $body[] = $this->numberedParagraphAtLevel('Manakah pilihan yang benar?', 1, 1);
        foreach ([['a', 'Pilihan tabel A'], ['b', 'Pilihan tabel B'], ['c', 'Pilihan tabel C'], ['d', 'Pilihan tabel D'], ['e', 'Pilihan tabel E']] as [$label, $content]) {
            $body[] = $this->bareLetterOptionRow($label, $content);
        }

        $body[] = $this->numberedParagraphAtLevel('Pertanyaan nomor 6?', 1, 1);
        foreach (['Enam A', 'Enam B', 'Enam C', 'Enam D'] as $option) {
            $body[] = $this->numberedParagraphAtLevel($option, 7, 0);
        }

        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0">'
            . '<w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="upperLetter"/><w:lvlText w:val="%1."/></w:lvl>'
            . '<w:lvl w:ilvl="1"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%2."/></w:lvl>'
            . '</w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="1"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="2"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1)"/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>'
            . '<w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="3"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="4"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="5"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="6"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="7"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="8"><w:abstractNumId w:val="2"/></w:num>'
            . '</w:numbering>';

        $path = $this->createNumberedRawDocx($body, $numbering);
        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(6, $parsed['total']);
        $this->assertSame(range(1, 6), array_column($parsed['questions'], 'source_number'));
        $this->assertSame('WORD_AUTOMATIC_NUMBERING', $parsed['questions'][0]['source_number_source']);
        $this->assertStringContainsString('1) Menjaga kebersihan badan', $parsed['questions'][0]['stem']);
        $this->assertStringContainsString('2) Membersihkan lingkungan', $parsed['questions'][0]['stem']);
        $this->assertStringContainsString('3) Membuang sampah sembarangan', $parsed['questions'][0]['stem']);
        $this->assertSame(['Wajib', 'Sunnah', 'Makruh', 'Haram'], array_column($parsed['questions'][0]['options'], 'content'));
        $this->assertSame(
            ['Pilihan tabel A', 'Pilihan tabel B', 'Pilihan tabel C', 'Pilihan tabel D', 'Pilihan tabel E'],
            array_column($parsed['questions'][4]['options'], 'content')
        );
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], array_column($parsed['questions'][4]['options'], 'option_key'));
        foreach ($parsed['questions'] as $index => $question) {
            $expectedOptionKeys = $index === 4 ? ['A', 'B', 'C', 'D', 'E'] : ['A', 'B', 'C', 'D'];
            $this->assertSame($expectedOptionKeys, array_column($question['options'], 'option_key'));
        }
    }

    public function test_twenty_numbered_questions_keep_unlabelled_options_seven_images_and_sequential_answer_key_separate(): void
    {
        $body = [];
        for ($number = 1; $number <= 20; $number++) {
            $image = $number <= 7
                ? '<w:drawing><wp:inline><a:graphic><a:graphicData><pic:pic><pic:blipFill><a:blip r:embed="rId' . $number . '"/></pic:blipFill></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing>'
                : '';
            $body[] = $this->numberedParagraphWithImage('Pertanyaan akidah akhlak nomor ' . $number . '?', 1, $image);
            foreach (['Pilihan pertama ' . $number, 'Pilihan kedua ' . $number, 'Pilihan ketiga ' . $number] as $option) {
                $body[] = $this->paragraph($option);
            }
        }
        $body[] = $this->paragraph('KUNCI JAWABAN:');
        $keys = ['b', 'a', 'b', 'c', 'b', 'b', 'a', 'b', 'b', 'a', 'c', 'a', 'a', 'b', 'a', 'a', 'a', 'c', 'b', 'b'];
        foreach ($keys as $key) {
            $body[] = $this->numberedParagraphAtLevel($key, 2, 0);
        }

        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>'
            . '<w:num w:numId="2"><w:abstractNumId w:val="0"/></w:num>'
            . '</w:numbering>';

        $path = $this->createNumberedRawDocx($body, $numbering, 7);
        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(20, $parsed['total']);
        $this->assertSame(range(1, 20), array_column($parsed['questions'], 'source_number'));
        foreach ($parsed['questions'] as $index => $question) {
            $this->assertSame('MULTIPLE_CHOICE', $question['question_type'], 'Question ' . ($index + 1));
            $this->assertSame(['A', 'B', 'C'], array_column($question['options'], 'option_key'));
            $this->assertSame(
                $index < 7 ? 1 : 0,
                count(array_filter($question['source_fragments'] ?? [], fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE')),
                'Image binding for question ' . ($index + 1)
            );
            $this->assertSame($keys[$index], strtolower((string) ($question['source_answer_key']['text'] ?? '')));
            $this->assertSame(
                ['A' => strtolower($keys[$index]) === 'a', 'B' => strtolower($keys[$index]) === 'b', 'C' => strtolower($keys[$index]) === 'c'],
                array_column($question['options'], 'is_correct', 'option_key')
            );
        }
    }

    private function createNumberedRawDocx(array $body, string $numbering, int $imageCount = 0): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx-multilevel-');
        if ($path === false) {
            $this->fail('Could not create multilevel DOCX fixture.');
        }
        $this->temporaryFiles[] = $path;

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<w:body>' . implode('', $body) . '<w:sectPr/></w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
             . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>'
            . '</Types>';
        $relationships = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
        $documentRelationships = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($image = 1; $image <= $imageCount; $image++) {
            $documentRelationships .= '<Relationship Id="rId' . $image . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image' . $image . '.png"/>';
        }
        $documentRelationships .= '</Relationships>';

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $relationships);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->addFromString('word/numbering.xml', $numbering);
        if ($imageCount > 0) {
            $zip->addFromString('word/_rels/document.xml.rels', $documentRelationships);
            $pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=', true);
            for ($image = 1; $image <= $imageCount; $image++) {
                $zip->addFromString('word/media/image' . $image . '.png', $pixel);
            }
        }
        $zip->close();

        return $path;
    }

    private function numberedParagraphWithImage(string $text, int $numId, string $imageXml): string
    {
        return '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="' . $numId . '"/></w:numPr></w:pPr>'
            . '<w:r><w:t xml:space="preserve">' . $this->escapeXml($text) . '</w:t></w:r>' . $imageXml . '</w:p>';
    }

    private function numberedParagraphAtLevel(string $text, int $numId, int $level): string
    {
        return '<w:p><w:pPr><w:numPr><w:ilvl w:val="' . $level . '"/><w:numId w:val="' . $numId . '"/></w:numPr></w:pPr>'
            . '<w:r><w:t xml:space="preserve">' . $this->escapeXml($text) . '</w:t></w:r></w:p>';
    }

    private function bareLetterOptionRow(string $label, string $content): string
    {
        return '<w:tbl><w:tr><w:tc>' . $this->paragraph($label) . '</w:tc><w:tc>'
            . $this->paragraph($content) . '</w:tc></w:tr></w:tbl>';
    }

    private function makeExamDocument(): string
    {
        $body = [];
        $body[] = $this->paragraph('Mengenal Hutan Mangrove merupakan bacaan tentang ekosistem pesisir.');
        $body[] = $this->numberedQuestion(1, 'PG', 'Apa manfaat hutan mangrove?', 'PG');
        $body[] = $this->numberedQuestion(2, 'PG', 'Di mana mangrove tumbuh?', 'PG');
        $body[] = $this->paragraph('Bacaan untuk menjawab soal nomor 3 dan 4! Stimulus rentang 3 dan 4.');
        $body[] = $this->numberedQuestion(3, 'PGK. Pilih Dua Jawaban Benar', 'Pilih dua ciri mangrove.', 'PGK');
        $body[] = $this->numberedQuestion(4, 'PGK. Pilih Dua Jawaban Benar', 'Pilih dua manfaat mangrove.', 'PGK');
        $body[] = $this->paragraph('Bacalah teks berikut!');
        $body[] = $this->paragraph('Teknologi Pertanian Hidroponik adalah cara menanam tanpa tanah.');
        $body[] = $this->numberedQuestion(5, 'PG', 'Apa yang digunakan dalam hidroponik?', 'PG');
        $body[] = $this->paragraph('Bacaan untuk menjawab soal nomor 6-8! Stimulus rentang 6 sampai 8.');
        foreach ([6, 7, 8] as $number) {
            $body[] = $this->numberedQuestion($number, 'PG', 'Pertanyaan bacaan nomor ' . $number . '?', 'PG');
        }
        $body[] = $this->paragraph('Bacaan untuk menjawab pertanyaan nomor 9 dan 10! Stimulus rentang 9 dan 10.');
        foreach ([9, 10] as $number) {
            $body[] = $this->numberedQuestion($number, 'B/S- 3 Pernyataan', 'Tentukan benar atau salah.', 'BS');
            $body[] = $this->paragraph('a. Pernyataan pertama nomor ' . $number . '.');
            $body[] = $this->paragraph('b. Pernyataan kedua nomor ' . $number . '.');
            $body[] = $this->paragraph('c. Pernyataan ketiga nomor ' . $number . '.');
        }
        $body[] = $this->paragraph('Bacaan untuk menjawab soal nomor 11 dan 12! Stimulus rentang 11 dan 12.');
        foreach ([11, 12] as $number) {
            $body[] = $this->numberedQuestion($number, 'PG', 'Pertanyaan bacaan nomor ' . $number . '?', 'PG');
        }
        for ($number = 13; $number <= 25; $number++) {
            $stem = 'Pertanyaan pilihan ganda nomor ' . $number . '?';
            if (in_array($number, [18, 19, 21, 23, 24], true)) {
                $body[] = $this->numberedParagraph('(PG) ' . $stem);
                $body[] = $this->quoteTable('Kutipan tabel soal ' . $number . ' berisi informasi yang menjadi konteks pertanyaan.');
                $body[] = $this->paragraph('Berdasarkan kutipan tersebut, jawaban yang tepat adalah ...');
                foreach (['A', 'B', 'C', 'D'] as $option) {
                    $body[] = $this->paragraph($option . '. Opsi ' . $option . ' untuk soal ' . $number . '.');
                }
            } else {
                $body[] = $this->numberedQuestion($number, 'PG', $stem, 'PG');
            }
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . implode('', $body)
            . '<w:sectPr/></w:body></w:document>';
        $numberingXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:start w:val="1"/>'
            . '<w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>'
            . '</Types>';
        $rootRelationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $path = tempnam(sys_get_temp_dir(), 'docx-question-parser-');
        if ($path === false) {
            $this->fail('Could not create DOCX test fixture.');
        }
        $this->temporaryFiles[] = $path;

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRelationships);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->addFromString('word/numbering.xml', $numberingXml);
        $zip->close();

        return $path;
    }

    private function numberedQuestion(int $number, string $tag, string $stem, string $kind): string
    {
        $xml = $this->numberedParagraph('(' . $tag . ') ' . $stem);
        if ($kind === 'BS') {
            return $xml;
        }
        foreach (['A', 'B', 'C', 'D'] as $option) {
            $xml .= $this->paragraph($option . '. Opsi ' . $option . ' untuk soal ' . $number . '.');
        }
        return $xml;
    }

    private function numberedParagraph(string $text): string
    {
        return '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr>'
            . '<w:r><w:t xml:space="preserve">' . $this->escapeXml($text) . '</w:t></w:r></w:p>';
    }

    private function paragraph(string $text): string
    {
        return '<w:p><w:r><w:t xml:space="preserve">' . $this->escapeXml($text) . '</w:t></w:r></w:p>';
    }

    private function quoteTable(string $text): string
    {
        return '<w:tbl><w:tr><w:tc>' . $this->paragraph($text) . '</w:tc><w:tc><w:p/></w:tc></w:tr></w:tbl>';
    }

    private function escapeXml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
