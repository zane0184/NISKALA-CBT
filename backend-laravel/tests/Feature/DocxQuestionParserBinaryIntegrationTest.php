<?php

namespace Tests\Feature;

use App\Services\Questions\DocxInlineContentRenderer;
use App\Services\Questions\DocxQuestionParser;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class DocxQuestionParserBinaryIntegrationTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_detached_media_after_subject_boundary_is_not_bound_to_previous_question(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $imageOnly = '<w:p><w:r><w:drawing><a:blip r:embed="rIdDetachedImage"/></w:drawing></w:r></w:p>';
        $paragraph = static fn (string $text): string =>
            '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r></w:p>';

        $path = $this->createRawDocx([
            $paragraph('1. [PG] Apa hukum menjaga kebersihan?'),
            $paragraph('A. Wajib'),
            $paragraph('B. Sunnah'),
            $paragraph('FIKIH KELAS 4'),
            $imageOnly,
            $paragraph('2. [PG] Apa sumber hukum Islam?'),
            $paragraph('A. Al-Quran'),
            $paragraph('B. Tradisi'),
        ], [
            'word/media/detached.png' => $png,
        ], [
            'rIdDetachedImage' => 'media/detached.png',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(2, $parsed['total']);
        $this->assertSame([1, 2], array_column($parsed['questions'], 'source_number'));
        $this->assertSame(0, $parsed['questions'][0]['stem_media_count']);
        $this->assertSame(0, $parsed['questions'][1]['stem_media_count']);
        $this->assertSame(0, $parsed['questions'][0]['option_media_count']);
        $this->assertSame(0, $parsed['questions'][1]['option_media_count']);
    }

    public function test_real_docx_binary_extracts_images_inside_shared_stimulus_table_cells(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $table = '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Gambar pada tabel stimulus </w:t>'
            . '<w:drawing><a:blip r:embed="rIdTableImage"/></w:drawing></w:r></w:p></w:tc></w:tr></w:tbl>';
        $questionTable = '<w:tbl><w:tr>'
            . '<w:tc><w:p><w:r><w:t>A.</w:t><w:drawing><a:blip r:embed="rIdQuestionOption"/></w:drawing></w:r></w:p></w:tc>'
            . '<w:tc><w:p><w:r><w:t>B. Pilihan berupa teks</w:t></w:r></w:p></w:tc>'
            . '</w:tr></w:tbl>';
        $path = $this->createRawDocx([
            '<w:p><w:r><w:t>Bacalah stimulus berikut untuk menjawab soal nomor 1!</w:t></w:r></w:p>',
            $table,
            '<w:p><w:r><w:t>(PG) Informasi apa yang tampak pada stimulus?</w:t></w:r></w:p>',
            $questionTable,
        ], [
            'word/media/table-stimulus.png' => $png,
            'word/media/question-option.png' => $png,
        ], [
            'rIdTableImage' => 'media/table-stimulus.png',
            'rIdQuestionOption' => 'media/question-option.png',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $imageFragment = collect($question['source_fragments'])->first(
            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
        );

        $this->assertNotNull($imageFragment);
        $this->assertTrue($imageFragment['relationship_resolved']);
        $this->assertTrue($imageFragment['media_valid']);
        $this->assertSame(1, $imageFragment['table_cell_index']);
        $this->assertSame(1, $imageFragment['table_row_index']);

        $media = app(\App\Services\Questions\DocxQuestionMediaExtractor::class)
            ->extractForQuestions($path, [$question]);
        $stimulusImage = collect($media[$question['source_locator']['sequence']])
            ->firstWhere('relationship_id', 'rIdTableImage');
        $this->assertNotNull($stimulusImage);
        $this->assertSame('image/png', $stimulusImage['mime_type']);
        $questionTableImage = collect($media[$question['source_locator']['sequence']])
            ->firstWhere('relationship_id', 'rIdQuestionOption');
        $this->assertNotNull($questionTableImage);
        $this->assertSame('image/png', $questionTableImage['mime_type']);

        $assetId = (string) \Illuminate\Support\Str::uuid();
        $paragraphXml = collect($question['source_fragments'])->first(
            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_PARAGRAPH_OOXML'
                && str_contains((string) ($fragment['xml'] ?? ''), 'rIdTableImage')
        )['xml'];
        $rendered = app(DocxInlineContentRenderer::class)->render([[
            'type' => 'DOCX_PARAGRAPH',
            'source_xml' => $paragraphXml,
            'inline_media' => [['relationship_id' => 'rIdTableImage', 'media_asset_id' => $assetId]],
        ]]);

        $imageRun = collect($rendered[0]['runs'])->firstWhere('type', 'image');
        $this->assertNotNull($imageRun);
        $this->assertSame($assetId, $imageRun['media_id']);
    }

    public function test_real_docx_binary_handles_word_numbering_two_column_options_duplicate_labels_and_leading_image(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $p = static fn (string $text, string $properties = '', string $extra = ''): string =>
            '<w:p>' . $properties . '<w:r><w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r>' . $extra . '</w:p>';
        $numPr = static fn (int $level): string =>
            '<w:pPr><w:numPr><w:ilvl w:val="' . $level . '"/><w:numId w:val="7"/></w:numPr></w:pPr>';
        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="3">'
            . '<w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl>'
            . '<w:lvl w:ilvl="1"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%2."/></w:lvl>'
            . '</w:abstractNum><w:num w:numId="7"><w:abstractNumId w:val="3"/></w:num></w:numbering>';
        $image = '<w:r><w:drawing><a:blip r:embed="rIdQuestionImage"/></w:drawing></w:r>';
        $path = $this->createRawDocx([
            $p('Perhatikan gambar berikut! ', $numPr(0), $image),
            $p('Pilihan pertama', $numPr(1)),
            '<w:p>' . $numPr(1) . '<w:r><w:t>Pilihan kedua</w:t></w:r><w:r><w:tab/></w:r><w:r><w:t>c. Pilihan ketiga</w:t></w:r></w:p>',
            $p('d. Pilihan keempat'),
            $p('2. Pilih kata yang tepat.'),
            $p('a. Pilihan satu'),
            $p('b.rendah hati'),
            $p('d. Pilihan tiga   d. Pilihan empat'),
        ], [
            'word/media/question.png' => $png,
        ], [
            'rIdQuestionImage' => 'media/question.png',
        ], $numbering);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(2, $parsed['total']);
        $first = $parsed['questions'][0];
        $this->assertSame('WORD_AUTOMATIC_NUMBERING', $first['source_number_source']);
        $this->assertSame(4, count($first['options']));
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($first['options'], 'option_key'));
        $this->assertSame(['Pilihan pertama', 'Pilihan kedua', 'Pilihan ketiga', 'Pilihan keempat'], array_column($first['options'], 'content'));
        $this->assertGreaterThan(0, $first['stem_media_count']);

        $second = $parsed['questions'][1];
        $this->assertSame(4, count($second['options']));
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($second['options'], 'option_key'));
        $this->assertSame(['Pilihan satu', 'rendah hati', 'Pilihan tiga', 'Pilihan empat'], array_column($second['options'], 'content'));
    }

    public function test_real_docx_binary_extracts_two_column_table_options_and_does_not_promote_them_to_shared_stimulus(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $numPr = static fn (): string =>
            '<w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="8"/></w:numPr></w:pPr>';
        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="8">'
            . '<w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%1."/></w:lvl>'
            . '</w:abstractNum><w:num w:numId="8"><w:abstractNumId w:val="8"/></w:num></w:numbering>';
        $imageLedQuestion = '<w:p><w:r><w:drawing><a:blip r:embed="rIdQuestionImage"/></w:drawing></w:r>'
            . '<w:r><w:t xml:space="preserve">1. Perhatikan gambar berikut! Apa kegiatan pada gambar?</w:t></w:r></w:p>';
        $optionsTable = '<w:tbl>'
            . '<w:tr>'
            . '<w:tc><w:p>' . $numPr() . '<w:r><w:t>tanaman senang karena dirawat setiap hari</w:t></w:r></w:p></w:tc>'
            . '<w:tc><w:p><w:r><w:t>c. anak perempuan sedang menyiram tanaman</w:t></w:r></w:p></w:tc>'
            . '</w:tr>'
            . '<w:tr>'
            . '<w:tc><w:p>' . $numPr() . '<w:r><w:t>tanaman tumbuh subur</w:t></w:r></w:p></w:tc>'
            . '<w:tc><w:p><w:r><w:t>d. seorang anak berkebun bersama ibunya</w:t></w:r></w:p></w:tc>'
            . '</w:tr>'
            . '</w:tbl>';
        $paragraph = static fn (string $text): string =>
            '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r></w:p>';
        $path = $this->createRawDocx([
            $imageLedQuestion,
            $optionsTable,
            $paragraph('2. Kata sifat yang tepat untuk menggambarkan tanaman itu adalah ...'),
            $paragraph('a. subur'),
            $paragraph('b. tinggi'),
            $paragraph('c. hijau'),
            $paragraph('d. layu'),
        ], [
            'word/media/question.png' => $png,
        ], [
            'rIdQuestionImage' => 'media/question.png',
        ], $numbering);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(2, $parsed['total']);
        $first = $parsed['questions'][0];
        $this->assertSame(4, count($first['options']));
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($first['options'], 'option_key'));
        $this->assertSame([
            'tanaman senang karena dirawat setiap hari',
            'tanaman tumbuh subur',
            'anak perempuan sedang menyiram tanaman',
            'seorang anak berkebun bersama ibunya',
        ], array_column($first['options'], 'content'));
        $this->assertGreaterThan(0, $first['stem_media_count']);

        $second = $parsed['questions'][1];
        $this->assertSame(4, count($second['options']));
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($second['options'], 'option_key'));
        $this->assertSame(['subur', 'tinggi', 'hijau', 'layu'], array_column($second['options'], 'content'));
        $this->assertNull($second['stimulus'], 'Options from the previous question must never become a shared stimulus.');
    }

    public function test_real_docx_binary_preserves_valid_missing_and_ambiguous_answer_key_states(): void
    {
        $path = $this->createDocx([
            '1. [PG] Berapakah hasil 2 + 2?',
            'A. Empat',
            'B. Lima',
            'KUNCI: A',
            '2. [PG] Pilih jawaban yang tepat.',
            'A. Satu-satunya opsi',
            '3. [PG] Berapakah hasil 3 + 3?',
            'A. Enam',
            'B. Tujuh',
            'KUNCI: A',
            'JAWABAN: B',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(3, $parsed['total']);
        $this->assertSame(1, $parsed['valid']);
        $this->assertSame(2, $parsed['invalid']);
        $this->assertCount(3, $parsed['questions']);

        $valid = $parsed['questions'][0];
        $this->assertSame(1, $valid['source_number']);
        $this->assertSame('MULTIPLE_CHOICE', $valid['question_type']);
        $this->assertSame('Berapakah hasil 2 + 2?', $valid['stem']);
        $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $valid['source_answer_key']['status']);
        $this->assertSame('A', $valid['source_answer_key']['text']);
        $this->assertNotEmpty($valid['options']);
        $this->assertSame([true, false], array_column($valid['options'], 'is_correct'));

        $missing = $parsed['questions'][1];
        $this->assertSame(2, $missing['source_number']);
        $this->assertSame('NOT_FOUND', $missing['source_answer_key']['status']);
        $this->assertSame('NEEDS_REVIEW', $missing['status']);
        $this->assertNotEmpty($missing['errors']);

        $ambiguous = $parsed['questions'][2];
        $this->assertSame(3, $ambiguous['source_number']);
        $this->assertSame('AMBIGUOUS', $ambiguous['source_answer_key']['status']);
        $this->assertNull($ambiguous['source_answer_key']['text']);
        $this->assertSame([false, false], array_column($ambiguous['options'], 'is_correct'));
        $this->assertSame('NEEDS_REVIEW', $ambiguous['status']);
    }

    public function test_real_docx_binary_auto_maps_answer_key_section_for_pg_pgk_and_true_false_groups(): void
    {
        $p = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';

        $path = $this->createRawDocx([
            $p('1. [PG] Pilih jawaban tunggal.'),
            $p('A. Opsi A'),
            $p('B. Opsi B'),
            $p('2. [PGK] Pilih dua jawaban.'),
            $p('A. Opsi A'),
            $p('B. Opsi B'),
            $p('C. Opsi C'),
            $p('3. [PGK] Pilih dua jawaban dengan indeks.'),
            $p('A. Opsi A'),
            $p('B. Opsi B'),
            $p('C. Opsi C'),
            $p('4. (B/S- 3 Pernyataan) Tentukan benar atau salah.'),
            $p('A. Pernyataan pertama'),
            $p('B. Pernyataan kedua'),
            $p('C. Pernyataan ketiga'),
            $p('5. (B/S - 3 Pernyataan) Tentukan benar atau salah.'),
            $p('A. Pernyataan pertama'),
            $p('B. Pernyataan kedua'),
            $p('C. Pernyataan ketiga'),
            $p('6. (B/S - 3 Pernyataan) Kunci tidak lengkap.'),
            $p('A. Pernyataan pertama'),
            $p('B. Pernyataan kedua'),
            $p('C. Pernyataan ketiga'),
            $p('7. (PGK. Pilih Dua Jawaban Benar) Jumlah kunci tidak cocok.'),
            $p('A. Opsi A'),
            $p('B. Opsi B'),
            $p('C. Opsi C'),
            $p('8. [PG] Lima opsi.'),
            $p('A. Opsi A'),
            $p('B. Opsi B'),
            $p('C. Opsi C'),
            $p('D. Opsi D'),
            $p('E. Opsi E'),
            $p('9. (B/S - 3 Pernyataan) Kunci mengandung token tidak dikenal.'),
            $p('A. Pernyataan pertama'),
            $p('B. Pernyataan kedua'),
            $p('C. Pernyataan ketiga'),
            $p('PEDOMAN PENSKORAN'),
            $p('1. B'),
            $p('2. A, C'),
            $p('3. 1, 3'),
            $p('4. B, S, B'),
            $p('5. Benar, Salah, Benar'),
            $p('6. B, S'),
            $p('7. A'),
            $p('8. 5'),
            $p('9. B, X, B'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(9, $parsed['total']);

        $single = $parsed['questions'][0];
        $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $single['source_answer_key']['status']);
        $this->assertSame([false, true], array_column($single['options'], 'is_correct'));

        $pgkLetters = $parsed['questions'][1];
        $this->assertSame('MULTIPLE_RESPONSE', $pgkLetters['question_type']);
        $this->assertSame([true, false, true], array_column($pgkLetters['options'], 'is_correct'));

        $pgkIndices = $parsed['questions'][2];
        $this->assertSame([true, false, true], array_column($pgkIndices['options'], 'is_correct'));

        $trueFalseAbbreviated = $parsed['questions'][3];
        $this->assertSame([true, false, true], array_column($trueFalseAbbreviated['statements'], 'is_true'));
        $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $trueFalseAbbreviated['source_answer_key']['status']);

        $trueFalseWords = $parsed['questions'][4];
        $this->assertSame([true, false, true], array_column($trueFalseWords['statements'], 'is_true'));

        $invalidTrueFalse = $parsed['questions'][5];
        $this->assertSame([null, null, null], array_column($invalidTrueFalse['statements'], 'is_true'));
        $this->assertSame('INVALID', $invalidTrueFalse['source_answer_key']['status']);
        $this->assertNotEmpty($invalidTrueFalse['source_answer_key']['warning']);
        $this->assertSame('NEEDS_REVIEW', $invalidTrueFalse['status']);

        $invalidPgk = $parsed['questions'][6];
        $this->assertSame([false, false, false], array_column($invalidPgk['options'], 'is_correct'));
        $this->assertSame('INVALID', $invalidPgk['source_answer_key']['status']);
        $this->assertSame('NEEDS_REVIEW', $invalidPgk['status']);

        $fiveOptions = $parsed['questions'][7];
        $this->assertSame(5, count($fiveOptions['options']));
        $this->assertSame([false, false, false, false, true], array_column($fiveOptions['options'], 'is_correct'));

        $unknownToken = $parsed['questions'][8];
        $this->assertSame([null, null, null], array_column($unknownToken['statements'], 'is_true'));
        $this->assertSame('INVALID', $unknownToken['source_answer_key']['status']);
    }

    public function test_real_docx_binary_recognizes_combined_answer_key_and_scoring_heading(): void
    {
        $p = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';
        $path = $this->createRawDocx([
            $p('1. [PG] Pilih jawaban.'),
            $p('A. Opsi A'),
            $p('B. Opsi B'),
            $p('KUNCI JAWABAN DAN PEDOMAN PENSKORAN'),
            $p('1. A'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(1, $parsed['total']);
        $this->assertSame([true, false], array_column($parsed['questions'][0]['options'], 'is_correct'));
    }

    public function test_numbered_answer_key_accepts_dot_parenthesis_and_colon_separators(): void
    {
        $p = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';
        $path = $this->createRawDocx([
            $p('1. [PG] Soal pertama?'), $p('A. Opsi A'), $p('B. Opsi B'), $p('C. Opsi C'),
            $p('2. [PG] Soal kedua?'), $p('A. Opsi A'), $p('B. Opsi B'), $p('C. Opsi C'),
            $p('3. [PG] Soal ketiga?'), $p('A. Opsi A'), $p('B. Opsi B'), $p('C. Opsi C'),
            $p('KUNCI JAWABAN:'), $p('1. B'), $p('2) a'), $p('3: c'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(3, $parsed['total']);
        $this->assertSame(['B', 'A', 'C'], array_map(
            static fn (array $question): string => (string) ($question['source_answer_key']['text'] ?? ''),
            $parsed['questions']
        ));
        $this->assertSame([[false, true, false], [true, false, false], [false, false, true]], array_map(
            static fn (array $question): array => array_column($question['options'], 'is_correct'),
            $parsed['questions']
        ));
    }

    public function test_unnumbered_questions_and_unlabelled_options_map_sequential_answer_lines_only_on_exact_count(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $paragraph = static fn (string $text): string =>
            '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r></w:p>';
        $imageQuestion = '<w:p><w:r><w:t xml:space="preserve">Manakah gambar yang menunjukkan perilaku terpuji?</w:t>'
            . '<w:drawing><a:blip r:embed="rIdQuestionImage"/></w:drawing></w:r></w:p>';
        $path = $this->createRawDocx([
            $imageQuestion,
            $paragraph('Menolong teman'), $paragraph('Mengejek teman'), $paragraph('Mengabaikan teman'),
            $paragraph('Menjaga kebersihan'),
            $paragraph('Apa manfaat menjaga kebersihan lingkungan?'),
            $paragraph('Mencegah penyakit'), $paragraph('Mencemari sungai'),
            $paragraph('Membuang sampah sembarangan'), $paragraph('Membiarkan lingkungan kotor'),
            $paragraph('KUNCI JAWABAN:'), $paragraph('b'), $paragraph('a'),
        ], [
            'word/media/question.png' => $png,
        ], [
            'rIdQuestionImage' => 'media/question.png',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(2, $parsed['total']);
        $this->assertSame([1, 2], array_column($parsed['questions'], 'source_number'));
        $this->assertSame(['B', 'A'], array_map(
            static fn (array $question): string => (string) ($question['source_answer_key']['text'] ?? ''),
            $parsed['questions']
        ));
        $this->assertSame([true, false, false, false], array_column($parsed['questions'][0]['options'], 'is_correct'));
        $this->assertSame([true, false, false, false], array_column($parsed['questions'][1]['options'], 'is_correct'));
        $this->assertSame(1, $parsed['questions'][0]['stem_media_count']);
    }

    public function test_twenty_unlabelled_questions_map_twenty_sequential_answer_lines_in_order(): void
    {
        $paragraph = static fn (string $text): string =>
            '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r></w:p>';
        $blocks = [];
        $expectedKeys = [];
        for ($index = 1; $index <= 20; $index++) {
            $blocks[] = $paragraph("Apa manfaat kebiasaan nomor {$index}?");
            $blocks[] = $paragraph("Pilihan satu untuk soal {$index}");
            $blocks[] = $paragraph("Pilihan dua untuk soal {$index}");
            $blocks[] = $paragraph("Pilihan tiga untuk soal {$index}");
            $expectedKeys[] = ['A', 'B', 'C'][($index - 1) % 3];
        }
        $blocks[] = $paragraph('KUNCI JAWABAN:');
        foreach ($expectedKeys as $key) {
            $blocks[] = $paragraph(strtolower($key) . '.');
        }

        $parsed = app(DocxQuestionParser::class)->parse($this->createRawDocx($blocks));

        $this->assertSame(20, $parsed['total']);
        $this->assertSame(range(1, 20), array_column($parsed['questions'], 'source_number'));
        $this->assertSame($expectedKeys, array_map(
            static fn (array $question): string => (string) ($question['source_answer_key']['text'] ?? ''),
            $parsed['questions']
        ));
        foreach ($parsed['questions'] as $index => $question) {
            $correctKeys = array_values(array_map(
                static fn (array $option): string => $option['option_key'],
                array_filter($question['options'], static fn (array $option): bool => $option['is_correct'])
            ));
            $this->assertSame([$expectedKeys[$index]], $correctKeys, 'Question ' . ($index + 1) . ' must receive its own sequential key.');
        }
    }

    public function test_sequential_answer_key_count_mismatch_is_a_warning_and_never_guesses(): void
    {
        $p = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';
        $path = $this->createRawDocx([
            $p('1. [PG] Soal pertama?'), $p('A. Satu'), $p('B. Dua'),
            $p('2. [PG] Soal kedua?'), $p('A. Satu'), $p('B. Dua'),
            $p('KUNCI JAWABAN:'), $p('B'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(2, $parsed['total']);
        foreach ($parsed['questions'] as $question) {
            $this->assertSame('NOT_FOUND', $question['source_answer_key']['status']);
            $this->assertSame([], array_filter(array_column($question['options'], 'is_correct')));
            $this->assertContains(
                'Jumlah kunci jawaban berurutan (1) tidak sama dengan jumlah soal (2); kunci tidak diterapkan otomatis. Periksa kunci pada preview.',
                $question['warnings']
            );
        }
    }

    public function test_docx_without_answer_key_remains_importable_and_unanswered(): void
    {
        $path = $this->createDocx([
            '1. [PG] Berapa hasil dua ditambah dua?',
            'A. Tiga',
            'B. Empat',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $this->assertSame('NOT_FOUND', $parsed['questions'][0]['source_answer_key']['status']);
        $this->assertSame([false, false], array_column($parsed['questions'][0]['options'], 'is_correct'));
    }

    public function test_real_docx_binary_recovers_valid_gif_media(): void
    {
        $path = $this->createDocx([
            '1. [PG] Perhatikan gambar berikut. Apa yang ditunjukkan?',
            'A. Gambar pertama',
            'B. Gambar kedua',
            'KUNCI: A',
        ], withGif: true);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertNotContains('IMAGE_OR_DIAGRAM', $question['blocked_features']);

        $imageReference = collect($question['source_fragments'])
            ->first(fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE');

        $this->assertNotNull($imageReference);
        $this->assertTrue($imageReference['relationship_resolved']);
        $this->assertTrue($imageReference['media_valid']);
        $this->assertSame('image/gif', $imageReference['mime_type']);

        $media = app(\App\Services\Questions\DocxQuestionMediaExtractor::class)
            ->extractForQuestions($path, [$question]);
        $this->assertSame('image/gif', $media[1][0]['mime_type']);
        $this->assertSame('gif', $media[1][0]['extension']);
        $this->assertNotEmpty($media[1][0]['bytes']);
    }


    public function test_real_docx_binary_preserves_arabic_bidi_run_language_and_alignment(): void
    {
        $path = $this->createRawDocx([
            '<w:p><w:pPr><w:bidi/></w:pPr><w:r><w:t>السَّلَامُ؟</w:t></w:r></w:p>',
            '<w:p><w:r><w:rPr><w:rtl/><w:lang w:val="ar-SA" w:bidi="ar-SA"/></w:rPr><w:t>مرحبا؟</w:t></w:r><w:r><w:rPr><w:rtl w:val="0"/><w:lang w:val="en-US"/></w:rPr><w:t>ABC 123</w:t></w:r></w:p>',
            '<w:p><w:pPr><w:jc w:val="right"/></w:pPr><w:r><w:t>نص بمحاذاة اليمين</w:t></w:r></w:p>',
        ]);
        $blocks = $this->renderDocxParagraphs($path);
        $this->assertSame('rtl', $blocks[0]['dir']);
        $this->assertSame('السَّلَامُ؟', $blocks[0]['runs'][0]['text']);
        $this->assertSame('rtl', $blocks[1]['runs'][0]['dir']);
        $this->assertSame('ar-SA', $blocks[1]['runs'][0]['lang']);
        $this->assertSame('ltr', $blocks[1]['runs'][1]['dir']);
        $this->assertSame('en-US', $blocks[1]['runs'][1]['lang']);
        $this->assertSame('right', $blocks[2]['align']);
    }

    public function test_docx_renderer_rejects_xml_declarations_fail_closed(): void
    {
        $this->expectException(\RuntimeException::class);
        app(DocxInlineContentRenderer::class)->render([[
            'type' => 'DOCX_PARAGRAPH',
            'source_xml' => '<!DOCTYPE w:p [<!ENTITY x SYSTEM "file:///etc/passwd">]><w:p><w:r><w:t>&x;</w:t></w:r></w:p>',
        ]]);
    }

    public function test_docx_renderer_sanitizes_untrusted_direction_and_language_values(): void
    {
        $path = $this->createRawDocx([
            '<w:p><w:r><w:rPr><w:rtl w:val="maybe"/><w:lang w:val="ar-SA&quot; onmouseover=&quot;alert(1)"/></w:rPr><w:t>Plain text</w:t></w:r></w:p>',
        ]);
        $run = $this->renderDocxParagraphs($path)[0]['runs'][0];
        $this->assertArrayNotHasKey('dir', $run);
        $this->assertArrayNotHasKey('lang', $run);
        $this->assertSame('Plain text', $run['text']);
    }


    public function test_real_docx_binary_parses_akm_tka_pgk_true_false_quote_and_stimulus_ranges(): void
    {
        $table = static function (array $rows): string {
            $xml = '<w:tbl>';
            foreach ($rows as $row) {
                $xml .= '<w:tr>';
                foreach ($row as $cell) {
                    $xml .= '<w:tc><w:p><w:r><w:t xml:space="preserve">'
                        . htmlspecialchars((string) $cell, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                        . '</w:t></w:r></w:p></w:tc>';
                }
                $xml .= '</w:tr>';
            }
            return $xml . '</w:tbl>';
        };
        $p = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';

        $path = $this->createRawDocx([
            $p('1. (PGK. Pilih Dua Jawaban Benar) Pilih semua pernyataan yang tepat.'),
            $p('☐ A. Pilihan pertama'),
            $p('☐ B. Pilihan kedua'),
            $p('☐ C. Pilihan ketiga'),
            $p('2. (B/S- 3 Pernyataan) Tentukan benar atau salah.'),
            $table([
                ['Pernyataan', 'Benar', 'Salah'],
                ['Air mengalir dari tempat tinggi.', '', ''],
                ['Matahari terbit dari timur.', '', ''],
                ['Ikan hidup di darat.', '', ''],
            ]),
            $p('Bacalah teks berikut untuk menjawab soal nomor 3 dan 4!'),
            $p('3. [PG] Berdasarkan bacaan, pilih jawaban.'),
            $table([['KUTIPAN: Air merupakan sumber kehidupan bagi makhluk hidup.']]),
            $p('A. Benar'),
            $p('B. Salah'),
            $p('4. [PG] Apa kesimpulan bacaan?'),
            $p('A. Air penting'),
            $p('B. Air tidak penting'),
            $p('5. [PG] Soal di luar rentang stimulus.'),
            $p('A. Ya'),
            $p('B. Tidak'),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(5, $parsed['total']);
        $this->assertSame([1, 2, 3, 4, 5], array_column($parsed['questions'], 'source_number'));

        $pgk = $parsed['questions'][0];
        $this->assertSame('MULTIPLE_RESPONSE', $pgk['question_type']);
        $this->assertSame(2, $pgk['metadata']['expected_selections']);
        $this->assertSame('EXACT', $pgk['metadata']['selection_constraint']);
        $this->assertCount(3, $pgk['options']);

        $trueFalse = $parsed['questions'][1];
        $this->assertSame('TRUE_FALSE_GROUP', $trueFalse['question_type']);
        $this->assertCount(3, $trueFalse['statements']);
        $this->assertSame(['Air mengalir dari tempat tinggi.', 'Matahari terbit dari timur.', 'Ikan hidup di darat.'], array_column($trueFalse['statements'], 'text'));
        $this->assertSame('READY', $trueFalse['status']);

        $quoteQuestion = $parsed['questions'][2];
        $this->assertStringContainsString('KUTIPAN: Air merupakan sumber kehidupan', $quoteQuestion['stem']);
        $this->assertNotEmpty($quoteQuestion['rich_content']['quote_boxes']);

        $this->assertSame([3, 4], $quoteQuestion['stimulus']['question_numbers']);
        $this->assertSame([3, 4], $parsed['questions'][3]['stimulus']['question_numbers']);
        $this->assertNull($parsed['questions'][4]['stimulus']);
    }

    public function test_real_docx_binary_binds_unprompted_and_range_stimuli_to_unnumbered_tagged_questions(): void
    {
        $p = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';
        $table = static function (array $rows): string {
            $xml = '<w:tbl>';
            foreach ($rows as $row) {
                $xml .= '<w:tr>';
                foreach ($row as $cell) {
                    $xml .= '<w:tc><w:p><w:r><w:t xml:space="preserve">'
                        . htmlspecialchars((string) $cell, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                        . '</w:t></w:r></w:p></w:tc>';
                }
                $xml .= '</w:tr>';
            }
            return $xml . '</w:tbl>';
        };

        $path = $this->createRawDocx([
            $p('Mengenal Hutan Mangrove dan Perannya bagi Pesisir'),
            $p('Hutan mangrove tumbuh di wilayah pantai yang dipengaruhi pasang surut air laut.'),
            $p('Akar mangrove menahan lumpur dan membantu melindungi pesisir dari abrasi.'),
            $p('(PG) Ide pokok pada teks tersebut adalah ....'),
            $p('A. Manfaat hutan mangrove'),
            $p('B. Jenis ikan laut'),
            $p('C. Cara membuat perahu'),
            $p('D. Kegiatan nelayan'),
            $p('(PG) Kalimat tanya yang jawabannya terdapat pada teks tersebut adalah ....'),
            $p('A. Kapan hujan turun?'),
            $p('B. Di mana mangrove tumbuh?'),
            $p('C. Siapa pembuat perahu?'),
            $p('D. Berapa harga ikan?'),

            $p('Bacalah paragraf berikut untuk menjawab soal nomor 3 dan 4!'),
            $p('Pasar Tradisional'),
            $p('Pasar tradisional menjadi tempat bertemunya penjual dan pembeli.'),
            $p('Kegiatan jual beli berlangsung dengan tawar-menawar.'),
            $p('(PG) Gagasan utama paragraf tersebut adalah ....'),
            $p('A. Kegiatan di pasar tradisional'),
            $p('B. Perjalanan ke sekolah'),
            $p('C. Permainan anak'),
            $p('D. Kebersihan rumah'),
            $p('(PG) Ciri kegiatan jual beli pada bacaan tersebut adalah ....'),
            $p('A. Menggunakan mesin'),
            $p('B. Tawar-menawar'),
            $p('C. Membaca buku'),
            $p('D. Menanam pohon'),

            $p('Bacalah teks berikut!'),
            $p('Pentingnya Sarapan'),
            $p('Sarapan memberi energi sebelum anak memulai kegiatan belajar.'),
            $p('Menu sarapan sebaiknya bergizi dan seimbang.'),
            $p('(PG) Berdasarkan teks tersebut, sarapan bermanfaat untuk ....'),
            $p('A. Menambah energi'),
            $p('B. Mengurangi waktu tidur'),
            $p('C. Mengganti makan malam'),
            $p('D. Menghentikan kegiatan'),

            $p('Bacalah cerita fabel berikut untuk menjawab soal nomor 6-8!'),
            $p('Kancil dan Kura-Kura'),
            $p('Kancil merasa dirinya paling cepat di hutan.'),
            $p('Kura-kura mengajaknya berlomba dengan sabar.'),
            $p('Kancil akhirnya belajar untuk tidak sombong.'),
            $p('(PG) Siapakah tokoh yang merasa paling cepat?'),
            $p('A. Kancil'),
            $p('B. Kura-kura'),
            $p('C. Burung'),
            $p('D. Rusa'),
            $p('(PGK. Pilih Dua Jawaban Benar) Sikap baik yang dapat dipelajari adalah ....'),
            $p('☐ A. Rendah hati'),
            $p('☐ B. Sabar'),
            $p('☐ C. Sombong'),
            $p('(PG) Pesan cerita tersebut adalah ....'),
            $p('A. Jangan sombong'),
            $p('B. Harus selalu menang'),
            $p('C. Hindari teman'),
            $p('D. Berhenti belajar'),

            $p('Bacalah cerpen berikut untuk menjawab pertanyaan nomor 9 dan 10!'),
            $p('Sepeda Baru'),
            $p('Rani merawat sepeda pemberian ayahnya setiap hari.'),
            $p('Ia membersihkan sepeda setelah digunakan.'),
            $p('(PG) Apa yang dilakukan Rani setiap hari?'),
            $p('A. Menjual sepeda'),
            $p('B. Merawat sepeda'),
            $p('C. Meminjam sepeda'),
            $p('D. Menyimpan sepeda'),
            $p('(PG) Siapa yang memberikan sepeda kepada Rani?'),
            $p('A. Ibu'),
            $p('B. Kakak'),
            $p('C. Ayah'),
            $p('D. Teman'),

            $p('Bacalah kutipan teks berikut untuk menjawab soal nomor 11 dan 12!'),
            $p('Air bersih sangat penting bagi kehidupan manusia.'),
            $p('(PG) Mengapa air bersih penting?'),
            $p('A. Dibutuhkan dalam kehidupan'),
            $p('B. Membuat udara panas'),
            $p('C. Mengubah warna tanah'),
            $p('D. Menghentikan hujan'),
            $p('(B/S- 3 Pernyataan) Tentukan benar atau salah berdasarkan kutipan tersebut.'),
            $table([
                ['Pernyataan', 'Benar', 'Salah'],
                ['Air bersih penting bagi manusia.', '', ''],
                ['Air bersih tidak dibutuhkan.', '', ''],
                ['Air bersih berperan dalam kehidupan.', '', ''],
            ]),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(12, $parsed['total']);
        $this->assertSame(range(1, 12), array_column($parsed['questions'], 'source_number'));
        $this->assertSame('MULTIPLE_RESPONSE', $parsed['questions'][6]['question_type']);
        $this->assertSame(2, $parsed['questions'][6]['metadata']['expected_selections']);
        $this->assertCount(3, $parsed['questions'][6]['options']);
        $this->assertSame('TRUE_FALSE_GROUP', $parsed['questions'][11]['question_type']);
        $this->assertCount(3, $parsed['questions'][11]['statements']);

        $stimulusGroups = [
            [0, 1, ['Mengenal Hutan Mangrove', 'Akar mangrove menahan lumpur']],
            [2, 3, ['Bacalah paragraf berikut', 'Pasar Tradisional', 'tawar-menawar']],
            [4, 4, ['Bacalah teks berikut', 'Pentingnya Sarapan', 'Menu sarapan']],
            [5, 7, ['Bacalah cerita fabel', 'Kancil dan Kura-Kura', 'tidak sombong']],
            [8, 9, ['Bacalah cerpen berikut', 'Sepeda Baru', 'merawat sepeda']],
            [10, 11, ['Bacalah kutipan teks', 'Air bersih sangat penting']],
        ];

        foreach ($stimulusGroups as [$start, $end, $requiredText]) {
            $firstStimulus = $parsed['questions'][$start]['stimulus'];
            $this->assertIsArray($firstStimulus, 'Stimulus must be attached to question ' . ($start + 1));
            foreach ($requiredText as $fragment) {
                $this->assertStringContainsString($fragment, $firstStimulus['content']);
            }
            for ($index = $start; $index <= $end; $index++) {
                $this->assertSame(
                    $firstStimulus['id'],
                    $parsed['questions'][$index]['stimulus']['id'] ?? null,
                    'Stimulus group must be shared by source question ' . ($index + 1)
                );
                $this->assertSame($firstStimulus['content'], $parsed['questions'][$index]['stimulus']['content']);
            }
        }

        $previewView = file_get_contents(resource_path('views/livewire/teacher/question-docx-import.blade.php'));
        $this->assertIsString($previewView);
        $this->assertStringContainsString("updateQuestionField({{ \$index }}, 'stimulus.content', \$event.target.value)", $previewView);
    }

    private function renderDocxParagraphs(string $path): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $documentXml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertIsString($documentXml);
        $document = new DOMDocument('1.0', 'UTF-8');
        $this->assertTrue($document->loadXML($documentXml, LIBXML_NONET));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $paragraphs = [];
        foreach ($xpath->query('//w:body/w:p') as $paragraph) {
            $paragraphs[] = ['type' => 'DOCX_PARAGRAPH', 'source_xml' => $document->saveXML($paragraph), 'inline_media' => []];
        }
        return app(DocxInlineContentRenderer::class)->render($paragraphs);
    }


    public function test_tagged_and_untagged_docx_styles_infer_types_stimulus_and_answer_keys(): void
    {
        $paragraph = static fn (string $value): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r></w:p>';
        $table = static function (array $rows) use ($paragraph): string {
            $xml = '<w:tbl>';
            foreach ($rows as $row) {
                $xml .= '<w:tr>';
                foreach ($row as $cell) {
                    $xml .= '<w:tc>' . $paragraph((string) $cell) . '</w:tc>';
                }
                $xml .= '</w:tr>';
            }
            return $xml . '</w:tbl>';
        };

        foreach ([true, false] as $tagged) {
            $pg = $tagged ? '[PG] ' : '';
            $pgk = $tagged ? '[PGK - Pilih 2 Jawaban Benar] ' : '';
            $bs = $tagged ? '[B/S - 3 Pernyataan] ' : '';
            $path = $this->createRawDocx([
                ...($tagged
                    ? [$paragraph('Bacalah teks berikut untuk menjawab soal nomor 1 – 3!')]
                    : [$table([['Bacalah teks berikut untuk menjawab soal nomor 1 – 3!']])]),
                $paragraph('Air bersih penting bagi kehidupan dan kesehatan manusia.'),
                $paragraph('1. ' . $pg . 'Apa manfaat air bersih?'),
                $paragraph('A. Menjaga kesehatan'),
                $paragraph('B. Membuat haus'),
                $paragraph('C. Mendukung kehidupan'),
                $paragraph('D. Mengotori lingkungan'),
                $paragraph('2. ' . $pgk . 'Pilihlah dua jawaban yang benar.'),
                ...($tagged
                    ? [
                        $paragraph('☐ A. Menghemat air'),
                        $paragraph('☑ B. Menutup keran'),
                        $paragraph('☐ C. Membuang sampah ke sungai'),
                    ]
                    : [
                        $table([
                            ['☐ A. Menghemat air'],
                            ['☑ B. Menutup keran'],
                            ['☐ C. Membuang sampah ke sungai'],
                        ]),
                    ]),
                $paragraph('3. ' . $bs . 'Tentukan Benar atau Salah untuk setiap pernyataan.'),
                $table([
                    ['Pernyataan', 'Benar', 'Salah'],
                    ['Air bersih dibutuhkan manusia.', '', ''],
                    ['Sampah harus dibuang ke sungai.', '', ''],
                    ['Air perlu dijaga kebersihannya.', '', ''],
                ]),
                $table([['Nomor', 'Kunci Jawaban'], ['1', 'A'], ['2', 'Pernyataan 1 & 3'], ['3', 'B – S – B']]),
            ]);
            $parsed = app(DocxQuestionParser::class)->parse($path);
            $this->assertSame(3, $parsed['total']);
            $questions = $parsed['questions'];
            $this->assertSame([
                'MULTIPLE_CHOICE',
                'MULTIPLE_RESPONSE',
                'TRUE_FALSE_GROUP',
            ], array_column($questions, 'question_type'));
            if (!$tagged) {
                $this->assertSame('READY', $questions[0]['status'], 'A complete A-D option structure and a single source key infer markerless PG.');
                $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $questions[0]['source_answer_key']['status']);
            }
            $this->assertSame('Apa manfaat air bersih?', $questions[0]['stem']);
            $this->assertStringContainsString('Air bersih penting', (string) ($questions[0]['stimulus']['content'] ?? ''));
            $this->assertSame($questions[0]['stimulus']['id'], $questions[1]['stimulus']['id']);
            $this->assertSame($questions[0]['stimulus']['id'], $questions[2]['stimulus']['id']);
            $this->assertSame([true, false, true], array_column($questions[2]['statements'], 'is_true'));
            $this->assertSame(
                ['A', 'C'],
                array_column(array_filter($questions[1]['options'], fn (array $option): bool => $option['is_correct']), 'option_key'),
                'PGK source key mapping: ' . json_encode([
                    'source' => $questions[1]['source_answer_key'] ?? null,
                    'options' => array_column($questions[1]['options'], 'option_key'),
                    'expected_selections' => $questions[1]['expected_selections'] ?? null,
                ])
            );
            foreach ($questions as $index => $question) {
                if (!$tagged && $index === 0) {
                    $this->assertSame('READY', $question['status']);
                    $this->assertSame([], $question['errors']);
                } else {
                    $this->assertSame('READY', $question['status']);
                    $this->assertSame([], $question['errors']);
                }
                $this->assertStringNotContainsString('Kunci Jawaban', $question['stem']);
            }
        }


        $keyOnlyPath = $this->createRawDocx([
            $paragraph('1. Pernyataan berikut berkaitan dengan lingkungan.'),
            $paragraph('A. Sampah harus dibuang pada tempatnya.'),
            $paragraph('B. Sungai boleh dijadikan tempat sampah.'),
            $paragraph('C. Lingkungan bersih perlu dijaga.'),
            $paragraph('2. Pilih jawaban yang benar.'),
            $paragraph('A. Pilihan pertama'),
            $paragraph('B. Pilihan kedua'),
            $paragraph('C. Pilihan ketiga'),
            $paragraph('D. Pilihan keempat'),
            $paragraph('Kunci Jawaban'),
            $table([['1', 'B - B - S', '2', 'A, C']]),
        ]);
        $keyOnlyParsed = app(DocxQuestionParser::class)->parse($keyOnlyPath);
        $this->assertSame(['TRUE_FALSE_GROUP', 'MULTIPLE_RESPONSE'], array_column($keyOnlyParsed['questions'], 'question_type'));
        $this->assertSame([true, true, false], array_column($keyOnlyParsed['questions'][0]['statements'], 'is_true'));
        $this->assertSame(['A', 'C'], array_column(array_filter($keyOnlyParsed['questions'][1]['options'], fn (array $option): bool => $option['is_correct']), 'option_key'));
        $this->assertSame(['READY', 'READY'], array_column($keyOnlyParsed['questions'], 'status'));

    }


    public function test_real_docx_binary_splits_main_xml_numbering_after_child_statements_and_options(): void
    {
        $paragraph = static fn (string $value, bool $mainNumber = false): string =>
            '<w:p>' . ($mainNumber
                ? '<w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="7"/></w:numPr></w:pPr>'
                : '')
            . '<w:r><w:t xml:space="preserve">'
            . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r></w:p>';

        $numbering = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="3">'
            . '<w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl>'
            . '</w:abstractNum><w:num w:numId="7"><w:abstractNumId w:val="3"/></w:num>'
            . '</w:numbering>';

        $path = $this->createRawDocx([
            $paragraph('Pertanyaan pertama.', true),
            $paragraph('A. Pilihan satu'),
            $paragraph('B. Pilihan dua'),
            $paragraph('Pertanyaan kedua.', true),
            $paragraph('A. Pilihan satu'),
            $paragraph('B. Pilihan dua'),
            $paragraph('Pertanyaan ketiga.', true),
            $paragraph('A. Pilihan satu'),
            $paragraph('B. Pilihan dua'),
            $paragraph('Perhatikan pernyataan berikut!', true),
            $paragraph('1) Menutup aurat ketika berpakaian.'),
            $paragraph('2) Memakai pakaian yang bersih dan rapi.'),
            $paragraph('3) Memakai pakaian yang sesuai dengan syariat.'),
            $paragraph('Adab berpakaian yang benar terdapat pada nomor'),
            $paragraph('a. 1'),
            $paragraph('b. 2'),
            $paragraph('c. 3'),
            $paragraph('Syakir baru selesai bermain di halaman. Tubuhnya berkeringat dan kotor. Apa yang sebaiknya Syakir lakukan?', true),
            $paragraph('a. Langsung tidur'),
            $paragraph('b. Mandi dan membersihkan tubuh'),
            $paragraph('c. Memakai baju yang sama'),
            $paragraph('Pertanyaan keenam berlanjut normal.', true),
            $paragraph('A. Pilihan satu'),
            $paragraph('B. Pilihan dua'),
            $paragraph('KUNCI JAWABAN'),
            $paragraph('4. C'),
            $paragraph('5. B'),
        ], [], [], $numbering);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(6, $parsed['total']);
        $questionFour = $parsed['questions'][3];
        $questionFive = $parsed['questions'][4];
        $questionSix = $parsed['questions'][5];

        $this->assertSame(4, $questionFour['source_number']);
        $this->assertStringContainsString('Perhatikan pernyataan berikut', $questionFour['stem']);
        $this->assertStringContainsString('Adab berpakaian yang benar', $questionFour['stem']);
        $this->assertSame(['A', 'B', 'C'], array_column($questionFour['options'], 'option_key'));
        $this->assertSame(['1', '2', '3'], array_column($questionFour['options'], 'content'));
        $this->assertCount(3, $questionFour['options'], 'Question 5 must not leak into question 4 as options D-G.');
        $this->assertSame('C', $questionFour['source_answer_key']['text']);

        $this->assertSame(5, $questionFive['source_number']);
        $this->assertSame(
            'Syakir baru selesai bermain di halaman. Tubuhnya berkeringat dan kotor. Apa yang sebaiknya Syakir lakukan?',
            $questionFive['stem']
        );
        $this->assertSame(['A', 'B', 'C'], array_column($questionFive['options'], 'option_key'));
        $this->assertSame([
            'Langsung tidur',
            'Mandi dan membersihkan tubuh',
            'Memakai baju yang sama',
        ], array_column($questionFive['options'], 'content'));
        $this->assertCount(3, $questionFive['options']);
        $this->assertSame('B', $questionFive['source_answer_key']['text']);

        $this->assertSame(6, $questionSix['source_number']);
        $this->assertStringContainsString('Pertanyaan keenam berlanjut normal', $questionSix['stem']);
        $this->assertSame(['A', 'B'], array_column($questionSix['options'], 'option_key'));
    }

    public function test_real_docx_binary_renders_native_word_bar_chart_as_png_and_binds_it_to_its_question(): void
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            $this->markTestSkipped('PHP GD is required to render native Word charts.');
        }

        $chartXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<c:chart><c:title><c:tx><c:rich><a:p><a:r><a:t>Rantai Makanan</a:t></a:r></a:p></c:rich></c:tx></c:title>'
            . '<c:plotArea><c:barChart><c:barDir val="col"/><c:grouping val="clustered"/>'
            . '<c:ser><c:tx><c:strRef><c:strCache><c:pt idx="0"><c:v>Jumlah</c:v></c:pt></c:strCache></c:strRef></c:tx>'
            . '<c:cat><c:strRef><c:strCache>'
            . '<c:pt idx="0"><c:v>1. Padi</c:v></c:pt><c:pt idx="1"><c:v>2. Belalang</c:v></c:pt>'
            . '<c:pt idx="2"><c:v>3. Tikus</c:v></c:pt><c:pt idx="3"><c:v>4. Ular</c:v></c:pt>'
            . '<c:pt idx="4"><c:v>5. Elang</c:v></c:pt>'
            . '</c:strCache></c:strRef></c:cat><c:val><c:numRef><c:numCache>'
            . '<c:pt idx="0"><c:v>90</c:v></c:pt><c:pt idx="1"><c:v>65</c:v></c:pt>'
            . '<c:pt idx="2"><c:v>45</c:v></c:pt><c:pt idx="3"><c:v>25</c:v></c:pt>'
            . '<c:pt idx="4"><c:v>10</c:v></c:pt>'
            . '</c:numCache></c:numRef></c:val></c:ser></c:barChart></c:plotArea></c:chart></c:chartSpace>';

        $drawing = '<w:r><w:drawing><wp:inline><a:graphic>'
            . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">'
            . '<c:chart r:id="rIdChart1"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
        $paragraph = '<w:p><w:r><w:t>1. Perhatikan diagram rantai makanan berikut!</w:t></w:r>'
            . $drawing . '</w:p>';
        $path = $this->createRawDocx([
            $paragraph,
            '<w:p><w:r><w:t>A. Padi</w:t></w:r></w:p>',
            '<w:p><w:r><w:t>B. Elang</w:t></w:r></w:p>',
        ], [
            'word/charts/chart1.xml' => $chartXml,
        ], [], null, [
            'rIdChart1' => 'charts/chart1.xml',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $chartFragment = collect($question['source_fragments'])->first(
            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE'
                && ($fragment['source_kind'] ?? null) === 'OOXML_CHART'
        );
        $this->assertNotNull($chartFragment);
        $this->assertSame('rIdChart1', $chartFragment['relationship_id']);
        $this->assertTrue($chartFragment['relationship_resolved']);
        $this->assertTrue($chartFragment['media_valid']);
        $this->assertSame('word/charts/chart1.xml', $chartFragment['target']);

        $media = app(\App\Services\Questions\DocxQuestionMediaExtractor::class)
            ->extractForQuestions($path, [$question]);
        $sequence = $question['source_locator']['sequence'];
        $chartPayload = collect($media[$sequence] ?? [])->firstWhere('relationship_id', 'rIdChart1');
        $this->assertNotNull($chartPayload, 'The native chart must become a normal question media payload.');
        $this->assertSame('image/png', $chartPayload['mime_type']);
        $this->assertSame('png', $chartPayload['extension']);
        $this->assertSame('89504e470d0a1a0a', bin2hex(substr($chartPayload['bytes'], 0, 8)));
        $imageInfo = getimagesizefromstring($chartPayload['bytes']);
        $this->assertIsArray($imageInfo);
        $this->assertGreaterThan(0, $imageInfo[0]);
        $this->assertGreaterThan(0, $imageInfo[1]);

        $assetId = (string) \Illuminate\Support\Str::uuid();
        $paragraphFragment = collect($question['source_fragments'])->first(
            fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'WORD_PARAGRAPH_OOXML'
                && str_contains((string) ($fragment['xml'] ?? ''), 'rIdChart1')
        );
        $this->assertNotNull($paragraphFragment);
        $rendered = app(DocxInlineContentRenderer::class)->render([[
            'type' => 'DOCX_PARAGRAPH',
            'source_xml' => $paragraphFragment['xml'],
            'inline_media' => [['relationship_id' => 'rIdChart1', 'media_asset_id' => $assetId]],
        ]]);
        $chartRun = collect($rendered[0]['runs'] ?? [])->firstWhere('type', 'image');
        $this->assertNotNull($chartRun);
        $this->assertSame($assetId, $chartRun['media_id']);
    }

    public function test_real_docx_binary_locks_primary_numpr_list_and_keeps_nested_decimal_statements_inside_question(): void
    {
        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $numbering = '<w:numbering xmlns:w="' . $wordNs . '">'
            . '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="1"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1)"/></w:lvl></w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="2"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%1."/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/><w:lvlOverride w:ilvl="0"><w:startOverride w:val="4"/></w:lvlOverride></w:num>'
            . '<w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>'
            . '<w:num w:numId="3"><w:abstractNumId w:val="2"/></w:num>'
            . '<w:num w:numId="4"><w:abstractNumId w:val="2"/></w:num>'
            . '</w:numbering>';

        $p = static function (string $text, ?int $numId = null): string {
            $numPr = $numId === null
                ? ''
                : '<w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="' . $numId . '"/></w:numPr></w:pPr>';
            return '<w:p>' . $numPr . '<w:r><w:t xml:space="preserve">'
                . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</w:t></w:r></w:p>';
        };

        $path = $this->createRawDocx([
            $p('Perhatikan pernyataan berikut ini!', 1),
            $p('Memakai pakaian yang mewah', 2),
            $p('Tidak membaca doa ketika berpakaian', 2),
            $p('Mendahulukan anggota badan bagian kanna saat memakai pakaian', 2),
            $p('Adab berpakaian yang benar terdapat pada nomor'),
            $p('1', 3),
            $p('2', 3),
            $p('3', 3),
            $p('Syakir baru selesai bermain di halaman. Tubuhnya berkeringat dan kotor. Apa yang sebaiknya Syakir lakukan?', 1),
            $p('Langsung tidur', 4),
            $p('Mandi dan membersihkan tubuh', 4),
            $p('Memakai baju yang sama', 4),
            $p('Zahra akan pergi ke masjid. Ia melihat pakaiannya kotor. Apa yang sebaiknya Zahra lakukan?', 1),
            $p('Tetap memakai pakaian kotor', 3),
            $p('Membersihkan atau mengganti pakaian', 3),
            $p('Membiarkannya saja', 3),
            $p('KUNCI JAWABAN'),
            $p('4. C'),
            $p('5. B'),
            $p('6. A'),
        ], [], [], $numbering);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(3, $parsed['total']);

        $questionFour = $parsed['questions'][0];
        $this->assertSame(4, $questionFour['source_number']);
        $this->assertStringContainsString('Perhatikan pernyataan berikut ini!', $questionFour['stem']);
        $this->assertStringContainsString('1) Memakai pakaian yang mewah', $questionFour['stem']);
        $this->assertStringContainsString('2) Tidak membaca doa ketika berpakaian', $questionFour['stem']);
        $this->assertStringContainsString('3) Mendahulukan anggota badan bagian kanna saat memakai pakaian', $questionFour['stem']);
        $this->assertStringContainsString('Adab berpakaian yang benar terdapat pada nomor', $questionFour['stem']);
        $this->assertCount(3, $questionFour['options']);
        $this->assertSame(['1', '2', '3'], array_column($questionFour['options'], 'content'));
        $this->assertSame('C', $questionFour['source_answer_key']['text']);

        $questionFive = $parsed['questions'][1];
        $this->assertSame(5, $questionFive['source_number']);
        $this->assertSame(
            'Syakir baru selesai bermain di halaman. Tubuhnya berkeringat dan kotor. Apa yang sebaiknya Syakir lakukan?',
            $questionFive['stem']
        );
        $this->assertCount(3, $questionFive['options']);
        $this->assertSame(
            ['Langsung tidur', 'Mandi dan membersihkan tubuh', 'Memakai baju yang sama'],
            array_column($questionFive['options'], 'content')
        );
        $this->assertSame('B', $questionFive['source_answer_key']['text']);

        $questionSix = $parsed['questions'][2];
        $this->assertSame(6, $questionSix['source_number']);
        $this->assertStringContainsString('Zahra akan pergi ke masjid.', $questionSix['stem']);
    }

    public function test_real_docx_binary_recovers_options_from_unlabelled_first_choice_and_compact_lowercase_labels(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $paragraph = static fn (string $text, string $extra = ''): string =>
            '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '</w:t></w:r>' . $extra . '</w:p>';
        $image = '<w:r><w:drawing><a:blip r:embed="rIdQuestionImage"/></w:drawing></w:r>';

        $path = $this->createRawDocx([
            // Question 1: the first multi-column choice has no "A." prefix.
            $paragraph('1. Pilih sifat yang sesuai dengan tokoh berikut?'),
            '<w:tbl><w:tr>'
                . '<w:tc><w:p><w:r><w:t>cerdas</w:t></w:r>'
                . '<w:r><w:drawing><a:blip r:embed="rIdQuestionImage"/></w:drawing></w:r></w:p></w:tc>'
                . '<w:tc><w:p><w:r><w:t>b. rajin</w:t></w:r></w:p></w:tc>'
                . '<w:tc><w:p><w:r><w:t>c. malas</w:t></w:r></w:p></w:tc>'
                . '<w:tc><w:p><w:r><w:t>d. sombong</w:t></w:r></w:p></w:tc>'
                . '</w:tr></w:tbl>',

            // Question 2: an image is present in the stem; the first option is
            // still unlabelled while the remaining choices use B-D labels.
            '<w:p><w:r><w:t>2. Perhatikan gambar berikut! Apa yang terlihat?</w:t></w:r>' . $image . '</w:p>',
            $paragraph('tanaman'),
            $paragraph('B. hewan'),
            $paragraph('C. manusia'),
            $paragraph('D. benda'),

            // Question 6: compact lower-case labels without a space after ".".
            $paragraph('6. Pilih kata yang tepat.'),
            $paragraph('a.diberhentikan'),
            $paragraph('b.rendah hati'),
            $paragraph('c.menolong'),
            $paragraph('d.menghormati'),

            // Question 18: tab-separated choices in one paragraph.
            $paragraph('18. Pilih jawaban yang benar.'),
            '<w:p><w:r><w:t>a.diberhentikan</w:t></w:r><w:r><w:tab/></w:r>'
                . '<w:r><w:t>b.rendah hati</w:t></w:r><w:r><w:tab/></w:r>'
                . '<w:r><w:t>c.menolong</w:t></w:r><w:r><w:tab/></w:r>'
                . '<w:r><w:t>d.menghormati</w:t></w:r></w:p>',

            // Question 35: conventional, explicitly labelled control case.
            // Question 19: unlabelled A followed by lowercase pipe-separated labels.
            $paragraph('19. Pilih sikap yang tepat.'),
            $paragraph('cerdas | b. rendah hati | c. menolong | d. menghormati'),

            // Question 35: conventional, explicitly labelled control case.
            $paragraph('35. (PG) Pilih jawaban yang benar.'),
            $paragraph('A. satu'),
            $paragraph('B. dua'),
            $paragraph('C. tiga'),
            $paragraph('D. empat'),
        ], [
            'word/media/question.png' => $png,
        ], [
            'rIdQuestionImage' => 'media/question.png',
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);

        $this->assertSame(6, $parsed['total']);
        $this->assertSame([1, 2, 6, 18, 19, 35], array_column($parsed['questions'], 'source_number'));
        $expected = [
            1 => ['cerdas', 'rajin', 'malas', 'sombong'],
            2 => ['tanaman', 'hewan', 'manusia', 'benda'],
            6 => ['diberhentikan', 'rendah hati', 'menolong', 'menghormati'],
            18 => ['diberhentikan', 'rendah hati', 'menolong', 'menghormati'],
            19 => ['cerdas', 'rendah hati', 'menolong', 'menghormati'],
            35 => ['satu', 'dua', 'tiga', 'empat'],
        ];

        foreach ($parsed['questions'] as $question) {
            $number = (int) $question['source_number'];
            $this->assertArrayHasKey($number, $expected);
            $this->assertSame('MULTIPLE_CHOICE', $question['question_type'], 'Question ' . $number . ' must expose a PG preview. Debug=' . json_encode(['options' => $question['options'], 'stem' => $question['stem'], 'errors' => $question['errors'], 'table_rows' => $question['table_rows']]));
            $this->assertSame(['A', 'B', 'C', 'D'], array_column($question['options'], 'option_key'));
            $this->assertSame($expected[$number], array_column($question['options'], 'content'));
        }

        $questionOne = collect($parsed['questions'])->firstWhere('source_number', 1);
        $questionTwo = collect($parsed['questions'])->firstWhere('source_number', 2);
        $this->assertGreaterThan(0, $questionOne['option_media_count']);
        $this->assertGreaterThan(0, $questionTwo['stem_media_count']);
    }

    public function test_markerless_short_answer_essay_and_matching_are_inferred_and_answer_table_is_detached(): void
    {
        $paragraph = static fn (string $value): string => '<w:p><w:r><w:t xml:space="preserve">'
            . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r></w:p>';
        $table = static function (array $rows) use ($paragraph): string {
            $xml = '<w:tbl>';
            foreach ($rows as $row) {
                $xml .= '<w:tr>';
                foreach ($row as $cell) {
                    $xml .= '<w:tc>' . $paragraph((string) $cell) . '</w:tc>';
                }
                $xml .= '</w:tr>';
            }
            return $xml . '</w:tbl>';
        };

        $path = $this->createRawDocx([
            $paragraph('1. Isilah titik-titik berikut: Ibu kota Indonesia adalah ....'),
            $paragraph('2. Jelaskan manfaat menjaga kebersihan lingkungan.'),
            $paragraph('3. Pasangkan hewan dengan makanannya.'),
            $table([
                ['Hewan', 'Makanan'],
                ['Kucing', 'Ikan'],
                ['Sapi', 'Rumput'],
            ]),
            $table([
                ['Nomor', 'Kunci Jawaban'],
                ['1', 'Jakarta'],
                ['2', 'Menjaga kesehatan dan mencegah penyakit.'],
                ['3', '1-Ikan, 2-Rumput'],
            ]),
        ]);

        $parsed = app(DocxQuestionParser::class)->parse($path);
        $this->assertSame(3, $parsed['total']);
        $this->assertSame(['SHORT_ANSWER', 'ESSAY', 'MATCHING'], array_column($parsed['questions'], 'question_type'));
        $this->assertSame('Jakarta', $parsed['questions'][0]['source_answer_key']['text']);
        $this->assertSame('Menjaga kesehatan dan mencegah penyakit.', $parsed['questions'][1]['source_answer_key']['text']);
        $this->assertSame(2, count($parsed['questions'][2]['matching_pairs']));
        foreach ($parsed['questions'] as $question) {
            $this->assertStringNotContainsString('Kunci Jawaban', $question['stem']);
            $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $question['source_answer_key']['status']);
        }
    }

    private function createRawDocx(array $paragraphXml, array $media = [], array $imageRelationships = [], ?string $numberingXml = null, array $chartRelationships = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cbt-docx-');
        if ($path === false) $this->fail('Unable to allocate a temporary DOCX path.');
        @unlink($path); $path .= '.docx'; $this->temporaryFiles[] = $path;
        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:v="urn:schemas-microsoft-com:vml"><w:body>'
            . implode('', $paragraphXml) . '<w:sectPr/></w:body></w:document>';
        $contentTypes = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';
        $relationships = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) $this->fail('Unable to create the temporary DOCX package.');
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $relationships);
        $zip->addFromString('word/document.xml', $documentXml);
        if ($imageRelationships !== [] || $chartRelationships !== []) {
            $relationshipXml = '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
            foreach ($imageRelationships as $id => $target) {
                $relationshipXml .= '<Relationship Id="' . htmlspecialchars((string) $id, ENT_XML1)
                    . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
                    . ' Target="' . htmlspecialchars((string) $target, ENT_XML1) . '"/>';
            }
            foreach ($chartRelationships as $id => $target) {
                $relationshipXml .= '<Relationship Id="' . htmlspecialchars((string) $id, ENT_XML1)
                    . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart"'
                    . ' Target="' . htmlspecialchars((string) $target, ENT_XML1) . '"/>';
            }
            $relationshipXml .= '</Relationships>';
            $zip->addFromString('word/_rels/document.xml.rels', $relationshipXml);
        }
        foreach ($media as $name => $bytes) {
            $zip->addFromString((string) $name, (string) $bytes);
        }
        if ($numberingXml !== null) {
            $zip->addFromString('word/numbering.xml', $numberingXml);
        }
        $zip->close();
        return $path;
    }

    private function createDocx(array $paragraphs, bool $withGif = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cbt-docx-');
        if ($path === false) {
            $this->fail('Unable to allocate a temporary DOCX path.');
        }

        @unlink($path);
        $path .= '.docx';
        $this->temporaryFiles[] = $path;

        $paragraphXml = '';
        foreach ($paragraphs as $index => $text) {
            $paragraphXml .= '<w:p><w:r><w:t xml:space="preserve">'
                . htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</w:t></w:r>';

            if ($withGif && $index === 0) {
                $paragraphXml .= '<w:r><w:drawing><wp:inline>'
                    . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
                    . '<pic:pic><pic:blipFill><a:blip r:embed="rIdImage1"/></pic:blipFill></pic:pic>'
                    . '</a:graphicData></a:graphic>'
                    . '</wp:inline></w:drawing></w:r>';
            }

            $paragraphXml .= '</w:p>';
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document'
            . ' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<w:body>' . $paragraphXml . '<w:sectPr/></w:body></w:document>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="gif" ContentType="image/gif"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';

        $rootRelationships = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->fail('Unable to create the temporary DOCX package.');
        }

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRelationships);
        $zip->addFromString('word/document.xml', $documentXml);

        if ($withGif) {
            $documentRelationships = '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rIdImage1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.gif"/>'
                . '</Relationships>';
            $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', true);
            $zip->addFromString('word/_rels/document.xml.rels', $documentRelationships);
            $zip->addFromString('word/media/image1.gif', $gif === false ? '' : $gif);
        }

        $zip->close();

        return $path;
    }
}
