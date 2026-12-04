<?php

namespace Tests\Feature;

use App\Services\Questions\DocxQuestionParser;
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
        $this->assertSame(2, $parsed['valid']);
        $this->assertSame(1, $parsed['invalid']);
        $this->assertCount(3, $parsed['questions']);

        $valid = $parsed['questions'][0];
        $this->assertSame(1, $valid['source_number']);
        $this->assertSame('MULTIPLE_CHOICE', $valid['question_type']);
        $this->assertSame('Berapakah hasil 2 + 2?', $valid['stem']);
        $this->assertSame('DETECTED_NEEDS_TEACHER_CONFIRMATION', $valid['source_answer_key']['status']);
        $this->assertSame('A', $valid['source_answer_key']['text']);
        $this->assertNotEmpty($valid['options']);
        $this->assertSame([false, false], array_column($valid['options'], 'is_correct'));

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
    }

    public function test_real_docx_binary_recovers_valid_gif_media(): void
    {
        $path = $this->createDocx([
            '1. [PG] Perhatikan gambar berikut. Apa yang ditunjukkan?',
            'A. Gambar pertama',
            'B. Gambar kedua',
            'KUNCI: A',
        ], withGif: true);

        $parsed =         $media = app(\App\Services\Questions\DocxQuestionMediaExtractor::class)

        $this->assertSame(1, $parsed['total']);
        $question = $parsed['questions'][0];
        $this->assertNotContains('IMAGE_OR_DIAGRAM', $question['blocked_features']);

        $imageReference = collect($question['source_fragments'])
            ->first(fn (array $fragment): bool => ($fragment['kind'] ?? null) === 'IMAGE_REFERENCE');

        $this->assertNotNull($imageReference);
        $this->assertTrue($imageReference['relationship_resolved']);
        $this->assertTrue($imageReference['media_valid']);
        $this->assertSame('image/gif', $imageReference['mime_type']);

        $media = app(\\App\\Services\\Questions\\DocxQuestionMediaExtractor::class)
            ->extractForQuestions($path, [$question]);
        $this->assertSame('image/gif', $media[1][0]['mime_type']);
        $this->assertSame('gif', $media[1][0]['extension']);
        $this->assertNotEmpty($media[1][0]['bytes']);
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
