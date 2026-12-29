<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\RegulatoryCatalogManifest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RegulatoryCatalogManifestTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/niskala-regulatory-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/resources/regulatory-catalog/documents', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_pending_catalog_fails_closed_without_claiming_verification(): void
    {
        $manifest = [
            'schema_version' => 1,
            'status' => 'PENDING',
            'documents' => [[
                'status' => 'PENDING',
                'path' => null,
                'byte_size' => null,
                'sha256' => null,
            ]],
        ];

        try {
            RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
            self::fail('Pending regulatory documents must never pass verification.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not in a verifiable state', $exception->getMessage());
        }
    }

    public function test_valid_bytes_and_sha256_are_accepted_idempotently(): void
    {
        $manifest = $this->verifiedManifest('official.pdf', 'official-pdf-bytes');

        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);

        self::assertSame('VERIFIED', $manifest['documents'][0]['status']);
    }

    public function test_byte_length_mismatch_is_rejected(): void
    {
        $manifest = $this->verifiedManifest('size.pdf', 'pdf-bytes');
        $manifest['documents'][0]['byte_size']++;

        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
    }

    public function test_sha256_mismatch_is_rejected(): void
    {
        $manifest = $this->verifiedManifest('hash.pdf', 'pdf-bytes');
        $manifest['documents'][0]['sha256'] = str_repeat('0', 64);

        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
    }

    public function test_path_traversal_is_rejected(): void
    {
        $manifest = $this->verifiedManifest('traversal.pdf', 'pdf-bytes');
        $manifest['documents'][0]['path'] = 'resources/regulatory-catalog/documents/../../outside.pdf';

        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
    }

    public function test_symlink_in_document_path_is_rejected(): void
    {
        $outside = $this->root.'/outside.pdf';
        file_put_contents($outside, 'pdf-bytes');
        $link = $this->root.'/resources/regulatory-catalog/documents/linked.pdf';
        if (!symlink($outside, $link)) {
            self::markTestSkipped('Symlink creation is unavailable in this environment.');
        }

        $manifest = $this->verifiedManifest('linked.pdf', 'pdf-bytes');

        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
    }

    private function verifiedManifest(string $filename, string $bytes): array
    {
        $relativePath = 'resources/regulatory-catalog/documents/'.$filename;
        file_put_contents($this->root.'/'.$relativePath, $bytes);

        return [
            'schema_version' => 1,
            'status' => 'VERIFIED',
            'documents' => [[
                'status' => 'VERIFIED',
                'path' => $relativePath,
                'byte_size' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ]],
        ];
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            @unlink($path);
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path.'/'.$entry);
            }
        }

        @rmdir($path);
    }
}
