<?php

namespace Tests\\Unit;

use App\\Services\\Questions\\DocxQuestionParser;
use PHPUnit\\Framework\\TestCase;

class DocxQuestionParserMidQuestionTypeTagTest extends TestCase
{
    public function test_mid_question_grouped_true_false_tag_keeps_reading_as_stimulus_and_closes_before_next_number(): void
    {
        $parser = new DocxQuestionParser();
        $build = new \\ReflectionMethod($parser, 'buildQuestions');

        $blocks = [
            $this->paragraph('Bacalah teks berikut!', 5),
            $this->paragraph('Teknologi Pertanian Hidroponik di Lahan Terbatas'),
            $this->paragraph('Hidroponik memungkinkan tanaman tumbuh tanpa tanah dengan larutan nutrisi.'),
            $this->paragraph('Metode ini dapat diterapkan pada lahan terbatas dan membantu penggunaan air.'),
            $this->paragraph('(B/S- 3 Pernyataan) Berdasarkan isi teks bacaan tersebut, tentukan Benar atau Salah untuk setiap pernyataan berikut!'),
            $this->tableRow(['Pernyataan', 'Benar', 'Salah'], 1),
            $this->tableRow(['Hidroponik tidak membutuhkan tanah.', '☐', '☐'], 2),
            $this->tableRow(['Tanaman memperoleh nutrisi dari larutan.', '☐', '☐'], 3),
            $this->tableRow(['Metode ini hanya dapat dilakukan di lahan luas.', '☐', '☐'], 4),
            $this->paragraph('(PG) Apa manfaat utama metode hidroponik?', 6),
            $this->paragraph('A. Menghemat lahan'),
            $this->paragraph('B. Memerlukan tanah luas'),
            $this->paragraph('C. Mengurangi nutrisi'),
            $this->paragraph('D. Menghentikan pertumbuhan', null),
            $this->paragraph('(PG) Pertanyaan berikutnya?', 7),
            $this->paragraph('A. Opsi satu'),
            $this->paragraph('B. Opsi dua'),
            $this->paragraph('C. Opsi tiga'),
            $this->paragraph('D. Opsi empat'),
        ];

        $parsed = $build->invoke($parser, $blocks, str_repeat('a', 64), []);
        $questions = $parsed['questions'];

        $this->assertCount(3, $questions);
        $this->assertSame(5, $questions[0]['source_number']);
        $this->assertSame('TRUE_FALSE_GROUP', $questions[0]['question_type']);
        $this->assertCount(3, $questions[0]['statements']);
        $this->assertSame([
            'Hidroponik tidak membutuhkan tanah.',
            'Tanaman memperoleh nutrisi dari larutan.',
            'Metode ini hanya dapat dilakukan di lahan luas.',
        ], array_column($questions[0]['statements'], 'text'));
        $this->assertStringContainsString('Teknologi Pertanian Hidroponik', $questions[0]['stimulus']['content']);
        $this->assertStringContainsString('Hidroponik memungkinkan tanaman', $questions[0]['stimulus']['content']);
        $this->assertStringNotContainsString('(B/S-', $questions[0]['stem']);

        $this->assertSame(6, $questions[1]['source_number']);
        $this->assertSame('MULTIPLE_CHOICE', $questions[1]['question_type']);
        $this->assertCount(4, $questions[1]['options']);
        $this->assertStringNotContainsString('Pertanyaan berikutnya', $questions[1]['stem']);

        $this->assertSame(7, $questions[2]['source_number']);
        $this->assertSame('MULTIPLE_CHOICE', $questions[2]['question_type']);
    }

    private function paragraph(string $text, ?int $number = null): array
    {
        return [
            'text' => $text,
            'automatic_number' => $number === null ? null : [
                'format' => 'decimal',
                'level' => 0,
                'number' => $number,
                'num_id' => '1',
                'abstract_num_id' => '1',
                'suffix' => '.',
            ],
            'locator' => ['kind' => 'paragraph', 'sequence' => $number ?? 1],
            'source_fragments' => [],
            'has_media' => false,
            'has_math' => false,
            'has_nested_table' => false,
        ];
    }

    private function tableRow(array $cells, int $sequence): array
    {
        return [
            'text' => implode(' | ', $cells),
            'cells' => $cells,
            'automatic_number' => null,
            'locator' => ['kind' => 'table-row', 'sequence' => $sequence, 'table' => 1, 'row' => $sequence],
            'source_fragments' => [],
            'cell_source_fragments' => [],
            'has_media' => false,
            'has_math' => false,
            'has_nested_table' => false,
        ];
    }
}
