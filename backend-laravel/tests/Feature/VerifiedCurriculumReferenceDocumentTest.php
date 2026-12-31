<?php

declare(strict_types=1);

namespace Tests\\Feature;

use App\\Models\\CurriculumReferenceSource;
use App\\Services\\Curriculum\\VerifiedCurriculumReferenceDocument;
use Tests\\TestCase;

final class VerifiedCurriculumReferenceDocumentTest extends TestCase
{
    private string $root;
    private string $bytes = "%PDF-1.4\\nlocal verified fixture\\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/niskala-reference-pdf-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/catalog', 0777, true);
        config(['filesystems.disks.local.root' => $this->root]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root.'/catalog/*') ?: [] as $file) @unlink($file);
        @rmdir($this->root.'/catalog');
        @rmdir($this->root);
        parent::tearDown();
    }

    public function test_serves_only_checksum_verified_local_pdf(): void
    {
        file_put_contents($this->root.'/catalog/source.pdf', $this->bytes);
        $source = $this->source('catalog/source.pdf', hash('sha256', $this->bytes));
        self::assertSame($this->root.'/catalog/source.pdf', app(VerifiedCurriculumReferenceDocument::class)->resolve($source));
    }

    public function test_metadata_only_source_falls_back_to_external_reference(): void
    {
        file_put_contents($this->root.'/catalog/source.pdf', $this->bytes);
        $source = $this->source('catalog/source.pdf', hash('sha256', $this->bytes));
        $source->verification_status = 'METADATA_VERIFIED';
        self::assertNull(app(VerifiedCurriculumReferenceDocument::class)->resolve($source));
    }

    public function test_missing_or_mismatched_local_pdf_falls_back(): void
    {
        $source = $this->source('catalog/missing.pdf', hash('sha256', $this->bytes));
        self::assertNull(app(VerifiedCurriculumReferenceDocument::class)->resolve($source));
        file_put_contents($this->root.'/catalog/source.pdf', $this->bytes.'tampered');
        $source->archive_path = 'catalog/source.pdf';
        self::assertNull(app(VerifiedCurriculumReferenceDocument::class)->resolve($source));
    }

    public function test_path_traversal_is_rejected(): void
    {
        $source = $this->source('../outside.pdf', hash('sha256', $this->bytes));
        self::assertNull(app(VerifiedCurriculumReferenceDocument::class)->resolve($source));
    }

    private function source(string $path, string $checksum): CurriculumReferenceSource
    {
        $source = new CurriculumReferenceSource();
        $source->forceFill(['archive_path' => $path, 'checksum_sha256' => $checksum, 'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED']);
        return $source;
    }
}
