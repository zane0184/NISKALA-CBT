<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Services\Questions\DocxInlineContentRenderer;
use App\Services\TeacherExamDocxExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;
use ZipArchive;

class TeacherExamInlineMediaExportRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_preview_deduplicates_renderer_inline_media_but_keeps_unrelated_attachments(): void
    {
        $view = file_get_contents(resource_path('views/teacher/exams/preview.blade.php'));

        $this->assertStringContainsString("$"."inlineIds[] = strtolower($"."run['media_id']);", $view);
        $this->assertStringContainsString("!in_array(strtolower($"."mediaId), $"."inlineIds, true)", $view);
        $this->assertStringContainsString("route('teacher.exams.media.show'", $view);
        $this->assertStringContainsString('Buka lampiran soal', $view);
        $this->assertStringContainsString("$"."optionBlocksByIndex[$"."loop->index]", $view);

        $uuid = 'A12B3456-C789-4ABC-8DEF-1234567890AB';
        $renderer = new DocxInlineContentRenderer();
        $blocks = $renderer->render([[
            'type' => 'DOCX_PARAGRAPH',
            'source_xml' => '<w:p><w:r><w:drawing><a:blip r:embed="rId1"/></w:drawing></w:r></w:p>',
            'inline_media' => [[
                'relationship_id' => 'rId1',
                'media_asset_id' => $uuid,
            ]],
        ]]);

        $this->assertSame(strtolower($uuid), $blocks[0]['runs'][0]['media_id']);
    }

    public function test_docx_embeds_valid_snapshot_media_and_creates_relationship_and_drawingml_for_stem_and_option(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('exam-inline/test.png', "\x89PNG\r\n\x1a\nfixture-binary");
        $mediaId = 'a12b3456-c789-4abc-8def-1234567890ab';
        $allowed = [[
            'id' => strtoupper($mediaId),
            'storage_path' => 'exam-inline/test.png',
            'mime_type' => 'image/png',
        ]];

        $service = new TeacherExamDocxExporter();
        $contentMethod = new ReflectionMethod($service, 'contentParagraphs');
        $images = [];
        $relationships = [];
        $blocks = [[
            'type' => 'paragraph',
            'runs' => [
                ['type' => 'text', 'text' => 'Stem sebelum gambar'],
                ['type' => 'image', 'media_id' => $mediaId],
                ['type' => 'text', 'text' => 'Stem sesudah gambar'],
            ],
        ]];
        $stem = $contentMethod->invokeArgs($service, [
            'fallback stem',
            $blocks,
            $this->mediaIndex($service, $allowed),
            &$images,
            &$relationships,
        ]);
        $option = $contentMethod->invokeArgs($service, [
            'fallback option',
            [[
                'type' => 'paragraph',
                'runs' => [
                    ['type' => 'text', 'text' => 'Opsi'],
                    ['type' => 'image', 'media_id' => $mediaId],
                ],
            ]],
            $this->mediaIndex($service, $allowed),
            &$images,
            &$relationships,
        ]);

        $this->assertCount(1, $images, 'The same snapshot media should be embedded once and reused.');
        $this->assertCount(1, $relationships);
        $this->assertStringContainsString('Stem sebelum gambar', $stem[0]);
        $this->assertStringContainsString('Stem sesudah gambar', $stem[0]);
        $this->assertStringContainsString('w:drawing', $stem[0]);
        $this->assertStringContainsString('wp:inline', $stem[0]);
        $this->assertStringContainsString('a:blip', $stem[0]);
        $this->assertStringContainsString('w:drawing', $option[0]);

        $packageMethod = new ReflectionMethod($service, 'makePackage');
        $binary = $packageMethod->invoke($service, implode('', array_merge($stem, $option)), $images, $relationships);
        $path = tempnam(sys_get_temp_dir(), 'inline-docx-test-');
        try {
            file_put_contents($path, $binary);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $document = (string) $zip->getFromName('word/document.xml');
            $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
            $this->assertNotFalse($zip->locateName('word/media/image1.png'));
            $this->assertStringContainsString('w:drawing', $document);
            $this->assertStringContainsString('wp:inline', $document);
            $this->assertStringContainsString('a:blip', $document);
            $this->assertStringContainsString('relationships/image', $rels);
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_docx_ignores_media_ids_outside_snapshot_media_and_exports_text_without_images(): void
    {
        $service = new TeacherExamDocxExporter();
        $indexMethod = new ReflectionMethod($service, 'snapshotMediaIndex');
        $contentMethod = new ReflectionMethod($service, 'contentParagraphs');
        $allowed = $indexMethod->invoke($service, [[
            'id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'storage_path' => 'safe/image.png',
            'mime_type' => 'image/png',
        ]]);

        $images = [];
        $relationships = [];
        $paragraphs = $contentMethod->invokeArgs($service, [
            '',
            [[
                'type' => 'paragraph',
                'runs' => [
                    ['type' => 'text', 'text' => 'Teks tetap ada'],
                    ['type' => 'image', 'media_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'],
                ],
            ]],
            $allowed,
            &$images,
            &$relationships,
        ]);

        $this->assertCount(1, $paragraphs);
        $this->assertStringContainsString('Teks tetap ada', $paragraphs[0]);
        $this->assertStringNotContainsString('w:drawing', $paragraphs[0]);
        $this->assertSame([], $images);
        $this->assertSame([], $relationships);

        $empty = $contentMethod->invokeArgs($service, ['', [], $allowed, &$images, &$relationships]);
        $this->assertSame([], $empty);
    }

    private function mediaIndex(TeacherExamDocxExporter $service, array $rows): array
    {
        return (new ReflectionMethod($service, 'snapshotMediaIndex'))->invoke($service, $rows);
    }
}
