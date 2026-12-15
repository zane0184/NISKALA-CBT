<?php

namespace Tests\Unit;

use App\Services\Questions\DocxQuestionMediaExtractor;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

class DocxQuestionMediaExtractorTest extends TestCase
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

    public function test_extracts_png_stem_and_webp_option_from_real_ooxml_relationships(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $webp = base64_decode('UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoBAAEAAUAmJaACdLoB+AADsAD+8ut//NgVzXPv9//S4P0uD9Lg/9KQAAA=', true);

        $path = $this->makeDocx([
            'word/media/stem.png' => $png,
            'word/media/option.webp' => $webp,
        ], [
            'rIdStem' => 'media/stem.png',
            'rIdOption' => 'media/option.webp',
        ]);

        $questions = [[
            'source_locator' => ['sequence' => 1],
            'source_fragments' => [[
                'kind' => 'IMAGE_REFERENCE',
                'relationship_id' => 'rIdStem',
                'relationship_resolved' => true,
                'media_valid' => true,
                'target' => 'word/media/stem.png',
            ]],
            'options' => [[
                'option_key' => 'A',
                'source_fragments' => [[
                    'kind' => 'IMAGE_REFERENCE',
                    'relationship_id' => 'rIdOption',
                    'relationship_resolved' => true,
                    'media_valid' => true,
                    'target' => 'word/media/option.webp',
                ]],
            ]],
        ]];

        $media = app(DocxQuestionMediaExtractor::class)->extractForQuestions($path, $questions);

        $this->assertSame('image/png', $media[1][0]['mime_type']);
        $this->assertSame('png', $media[1][0]['extension']);
        $this->assertSame('rIdStem', $media[1][0]['relationship_id']);
        $this->assertSame('image/webp', $media[1]['options']['A'][0]['mime_type']);
        $this->assertSame('webp', $media[1]['options']['A'][0]['extension']);
        $this->assertSame('rIdOption', $media[1]['options']['A'][0]['relationship_id']);
    }

    public function test_rejects_corrupt_image_payload_even_when_relationship_is_valid(): void
    {
        $path = $this->makeDocx([
            'word/media/broken.png' => 'not-an-image-payload',
        ], [
            'rIdBroken' => 'media/broken.png',
        ]);

        $questions = [[
            'source_locator' => ['sequence' => 1],
            'source_fragments' => [[
                'kind' => 'IMAGE_REFERENCE',
                'relationship_id' => 'rIdBroken',
                'relationship_resolved' => true,
                'media_valid' => true,
                'target' => 'word/media/broken.png',
            ]],
            'options' => [],
        ]];

        $this->expectException(ValidationException::class);
        app(DocxQuestionMediaExtractor::class)->extractForQuestions($path, $questions);
    }

    public function test_rejects_image_reference_not_bound_to_document_relationship_or_drawing(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true);
        $path = $this->makeDocx([
            'word/media/image.png' => $png,
        ], [
            'rIdReal' => 'media/image.png',
        ]);

        $questions = [[
            'source_locator' => ['sequence' => 1],
            'source_fragments' => [[
                'kind' => 'IMAGE_REFERENCE',
                'relationship_id' => 'rIdForged',
                'relationship_resolved' => true,
                'media_valid' => true,
                'target' => 'word/media/image.png',
            ]],
            'options' => [],
        ]];

        $this->expectException(ValidationException::class);
        app(DocxQuestionMediaExtractor::class)->extractForQuestions($path, $questions);
    }

    private function makeDocx(array $media, array $relationships): string
    {
        $path = tempnam(sys_get_temp_dir(), 'niskala-docx-media-');
        $this->assertNotFalse($path);
        $this->temporaryFiles[] = $path;

        $zip = new ZipArchive();
        $this->assertSame(true, $zip->open($path, ZipArchive::OVERWRITE));

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>');

        $drawingElements = '';
        $relationshipElements = '';
        foreach ($relationships as $id => $target) {
            $relationshipElements .= '<Relationship Id="' . htmlspecialchars($id, ENT_XML1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . htmlspecialchars($target, ENT_XML1) . '"/>';
            if (str_contains($id, 'Option')) {
                $drawingElements .= '<w:p><w:pict><v:imagedata r:id="' . htmlspecialchars($id, ENT_XML1) . '"/></w:pict></w:p>';
            } else {
                $drawingElements .= '<w:p><w:r><w:drawing><a:blip r:embed="' . htmlspecialchars($id, ENT_XML1) . '"/></w:drawing></w:r></w:p>';
            }
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:v="urn:schemas-microsoft-com:vml">'
            . '<w:body>' . $drawingElements . '</w:body></w:document>';

        $zip->addFromString('word/document.xml', $documentXml);
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relationshipElements . '</Relationships>');

        foreach ($media as $name => $bytes) {
            $zip->addFromString($name, (string) $bytes);
        }

        $this->assertSame(true, $zip->close());

        return $path;
    }
}
