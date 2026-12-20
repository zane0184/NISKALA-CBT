<?php

namespace Tests\Feature;

use App\Services\Questions\DocxQuestionParser;
use Illuminate\Support\Facades\Blade;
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
        $path = $this->createDocx([
            $this->paragraph('(PG) Pilih jawaban yang tepat.', $this->numPr(7)),
            $this->paragraph('a. Opsi pertama'),
            $this->paragraph('b. Opsi kedua'),
            $this->paragraph('c. Opsi ketiga'),
            $this->paragraph('d. Opsi keempat'),
            $this->paragraph('KUNCI JAWABAN'),
            $this->paragraph('A', $this->numPr(8)),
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

    public function test_soal_b_indo_word_numbering_horizontal_lowercase_and_wrapped_options_are_recovered(): void
    {
        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="1"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>'
            . '<w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="3"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="4"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="5"><w:abstractNumId w:val="1"/></w:num>'
            . '</w:numbering>';
        $path = $this->createDocx([
            $this->paragraph('(PG) Pilih jawaban yang tepat.', $this->numPr(1)),
            $this->paragraph('tanaman senang karena dirawat setiap hari                 c. tanaman paling baik disiram setiap pagi', $this->numPr(2)),
            $this->paragraph('anak perempuan sedang menyiram tanaman                 d. seorang anak berkebun bersama ibunya', $this->numPr(2)),
            $this->paragraph('(PG) Kata sifat yang tepat untuk mendeskripsikan kegiatan adalah ...', $this->numPr(1)),
            $this->paragraph('a. cerdas' . "\t" . 'b. lincah' . "\u{00A0}\u{00A0}" . 'c. rajin' . "\t" . 'd. malas', $this->numPr(3)),
            $this->paragraph('(PGK) Pilih dua jawaban yang benar.', $this->numPr(1)),
            $this->paragraph('a. pilihan satu', $this->numPr(4)),
            $this->paragraph('b.rendah hati', $this->numPr(4)),
            $this->paragraph('c. pilihan tiga'),
            $this->paragraph('d.'),
            $this->paragraph('pilihan empat pada baris berikutnya'),
            $this->paragraph('e. pilihan lima', $this->numPr(5)),
        ], $numbering);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(3, $parsed['total']);
        $first = $parsed['questions'][0];
        $this->assertSame(1, $first['source_number']);
        $this->assertSame('WORD_AUTOMATIC_NUMBERING', $first['source_number_source']);
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($first['options'], 'option_key'));
        $this->assertSame('tanaman senang karena dirawat setiap hari', $first['options'][0]['content']);
        $this->assertSame('anak perempuan sedang menyiram tanaman', $first['options'][1]['content']);
        $this->assertSame('tanaman paling baik disiram setiap pagi', $first['options'][2]['content']);
        $this->assertSame('seorang anak berkebun bersama ibunya', $first['options'][3]['content']);
        $this->assertSame(['cerdas', 'lincah', 'rajin', 'malas'], array_column($parsed['questions'][1]['options'], 'content'));
        $third = $parsed['questions'][2];
        $this->assertSame('MULTIPLE_RESPONSE', $third['question_type']);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], array_column($third['options'], 'option_key'));
        $this->assertSame('rendah hati', $third['options'][1]['content']);
        $this->assertSame('pilihan empat pada baris berikutnya', $third['options'][3]['content']);
    }

    public function test_word_auto_numbered_label_only_paragraph_keeps_following_option_text(): void
    {
        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="4"><w:lvl w:ilvl="0">'
            . '<w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="9"><w:abstractNumId w:val="4"/></w:num></w:numbering>';
        $path = $this->createDocx([
            $this->paragraph('1. (PG) Pilih jawaban yang tepat.'),
            $this->paragraph('', $this->numPr(9)),
            $this->paragraph('Opsi pertama'),
            $this->paragraph('', $this->numPr(9)),
            $this->paragraph('Opsi kedua'),
            $this->paragraph('', $this->numPr(9)),
            $this->paragraph('Opsi ketiga'),
            $this->paragraph('', $this->numPr(9)),
            $this->paragraph('Opsi keempat'),
        ], $numbering);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $this->assertSame(
            [
                ['option_key' => 'A', 'content' => 'Opsi pertama'],
                ['option_key' => 'B', 'content' => 'Opsi kedua'],
                ['option_key' => 'C', 'content' => 'Opsi ketiga'],
                ['option_key' => 'D', 'content' => 'Opsi keempat'],
            ],
            array_map(
                fn (array $option): array => [
                    'option_key' => $option['option_key'],
                    'content' => $option['content'],
                ],
                $parsed['questions'][0]['options']
            )
        );
    }

    public function test_unformatted_question_and_options_are_retained_as_review_candidates(): void
    {
        $path = $this->createDocx([
            $this->paragraph('Pilih jawaban yang paling tepat?'),
            $this->paragraph('Pilihan pertama tanpa label'),
            $this->paragraph('Pilihan kedua tanpa label'),
            $this->paragraph('Pilihan ketiga tanpa label'),
            $this->paragraph('Pilihan keempat tanpa label'),
        ]);
        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame('MULTIPLE_CHOICE', $question['question_type']);
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($question['options'], 'option_key'));
        $this->assertSame('NEEDS_REVIEW', $question['status']);
        $this->assertStringContainsString('tanpa format', mb_strtolower(implode(' ', $question['errors'])));
    }

    public function test_style_numbered_pg_options_wrapped_text_and_numbered_answer_key_survive_parse(): void
    {
        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="1"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="21"><w:abstractNumId w:val="0"/></w:num>'
            . '<w:num w:numId="22"><w:abstractNumId w:val="1"/></w:num>'
            . '</w:numbering>';
        $styles = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:style w:type="paragraph" w:styleId="OptionBase"><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="21"/></w:numPr></w:pPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="OptionStyle"><w:basedOn w:val="OptionBase"/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="AnswerKeyStyle"><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="22"/></w:numPr></w:pPr></w:style>'
            . '</w:styles>';
        $path = $this->createDocx([
            $this->paragraph('1. (PG) Pilih jawaban yang tepat.'),
            $this->paragraph('Opsi alfa bagian awal', $this->stylePr('OptionStyle')),
            $this->paragraph('lanjutan opsi alfa pada baris berikutnya'),
            $this->paragraph('Opsi beta', $this->stylePr('OptionStyle')),
            $this->paragraph('Opsi gama', $this->stylePr('OptionStyle')),
            $this->paragraph('Opsi delta', $this->stylePr('OptionStyle')),
            $this->paragraph('KUNCI JAWABAN'),
            $this->paragraph('A', $this->stylePr('AnswerKeyStyle')),
        ], $numbering, $styles);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($question['options'], 'option_key'));
        $this->assertSame([
            'Opsi alfa bagian awal lanjutan opsi alfa pada baris berikutnya',
            'Opsi beta', 'Opsi gama', 'Opsi delta',
        ], array_column($question['options'], 'content'));
        $this->assertSame('A', $question['source_answer_key']['text']);
        $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $question['source_answer_key']['status']);
    }

    public function test_pg_maps_three_column_comparison_table_with_bare_a_to_e_labels(): void
    {
        $table = '<w:tbl><w:tr>'
            . '<w:tc>' . $this->paragraph('No') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('Haid') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('Istihadhoh') . '</w:tc>'
            . '</w:tr>'
            . implode('', array_map(function (array $row): string {
                return '<w:tr>'
                    . '<w:tc>' . $this->paragraph($row[0]) . '</w:tc>'
                    . '<w:tc>' . $this->paragraph($row[1]) . '</w:tc>'
                    . '<w:tc>' . $this->paragraph($row[2]) . '</w:tc>'
                    . '</w:tr>';
            }, [
                ['a', 'Darah keluar pada masa tertentu', 'Darah keluar di luar kebiasaan haid'],
                ['b', 'Memiliki batas waktu haid', 'Tidak memiliki batas waktu tertentu'],
                ['c', 'Berwarna merah atau kehitaman', 'Dapat memiliki warna yang beragam'],
                ['d', 'Disertai tanda selesai haid', 'Tidak didahului masa suci'],
                ['e', 'Menghalangi salat', 'Tidak menghalangi salat'],
            ]))
            . '</w:tbl>';
        $path = $this->createDocx([
            $this->paragraph('1. (PG) Perbedaan haid dan istihadhoh adalah ...'),
            $table,
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame('MULTIPLE_CHOICE', $question['question_type']);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], array_column($question['options'], 'option_key'));
        $this->assertSame(
            'Haid: Darah keluar pada masa tertentu | Istihadhoh: Darah keluar di luar kebiasaan haid',
            $question['options'][0]['content']
        );
        $this->assertSame(
            'Haid: Menghalangi salat | Istihadhoh: Tidak menghalangi salat',
            $question['options'][4]['content']
        );
        $this->assertSame('READY', $question['status']);
    }

    public function test_three_column_table_without_explicit_option_header_remains_review_data(): void
    {
        $table = '<w:tbl><w:tr>'
            . '<w:tc>' . $this->paragraph('Aspek') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('Data A') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('Data B') . '</w:tc>'
            . '</w:tr><w:tr>'
            . '<w:tc>' . $this->paragraph('1') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('Nilai pertama') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('Nilai kedua') . '</w:tc>'
            . '</w:tr></w:tbl>';
        $path = $this->createDocx([
            $this->paragraph('1. (PG) Perhatikan tabel berikut.'),
            $table,
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertSame([], $question['options']);
        $this->assertSame('NEEDS_REVIEW', $question['status']);
        $this->assertNotEmpty($question['table_rows']);
    }


    public function test_three_column_comparison_option_renders_as_a_semantic_table(): void
    {
        $html = Blade::render(
            '<x-questions.docx-option-content :content="$content" />',
            ['content' => 'Haid: Darah keluar saat masa tertentu | Istihadhoh: Darah keluar di luar masa haid']
        );

        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('>Haid</th>', $html);
        $this->assertStringContainsString('>Istihadhoh</th>', $html);
        $this->assertStringContainsString('Darah keluar saat masa tertentu', $html);
        $this->assertStringContainsString('Darah keluar di luar masa haid', $html);
    }

    public function test_teacher_import_review_collapses_raw_comparison_text_when_table_is_rendered(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('Edit teks sumber opsi', $view);
        $this->assertStringContainsString("preg_match('/^[^:|]+:\\\\s*.+\\\\s+\\\\|\\\\s+[^:|]+:\\\\s*.+$/u'", $view);
        $this->assertStringContainsString('<x-questions.docx-option-content :content="$option[\'content\'] ?? \'\'" />', $view);
    }

    public function test_regular_option_content_keeps_plain_text_rendering(): void
    {
        $html = Blade::render(
            '<x-questions.docx-option-content :content="$content" />',
            ['content' => 'Pilihan jawaban biasa']
        );

        $this->assertStringContainsString('Pilihan jawaban biasa', $html);
        $this->assertStringNotContainsString('<table', $html);
    }


    public function test_teacher_preview_keeps_stem_and_option_media_rendering(): void
    {
        $view = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString("@foreach(\$activeStudentQuestion['preview_stem_media'] as \$media)", $view);
        $this->assertStringContainsString("@foreach(\$option['preview_media'] ?? [] as \$optionMedia)", $view);
        $this->assertStringContainsString("<img src=\"{{ \$media['url'] }}\"", $view);
        $this->assertStringContainsString("<img src=\"{{ \$optionMedia['url'] }}\"", $view);
    }

    private function stylePr(string $styleId): string
    {
        return '<w:pPr><w:pStyle w:val="' . htmlspecialchars($styleId, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/></w:pPr>';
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

    private function createDocx(array $blocks, ?string $numbering = null, ?string $styles = null): string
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
        if ($styles !== null) {
            $zip->addFromString('word/styles.xml', $styles);
        }
        $zip->close();

        return $path;
    }
}
