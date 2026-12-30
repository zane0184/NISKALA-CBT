<?php

declare(strict_types=1);

namespace Tests\\Feature;

use App\\Support\\RegulatoryCatalogManifest;
use PHPUnit\\Framework\\TestCase;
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

    public function test_pending_catalog_contains_all_nine_release_documents_and_fails_closed_without_provenance(): void
    {
        $repositoryRoot = dirname(__DIR__, 3);
        $contents = file_get_contents($repositoryRoot.'/resources/regulatory-catalog/manifest.json');

        self::assertNotFalse($contents);
        $manifest = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $manifest['schema_version'] ?? null);
        self::assertSame('PENDING', $manifest['status'] ?? null);
        self::assertCount(9, $manifest['documents'] ?? []);

        $expected = [
            'keputusan-kepala-bkpdm-020-2026' => [3524781, '6f7e34d737080c8df0a2be5cd496da9a905c845b00f935210e62f95b217dc8c2'],
            'keputusan-kepala-bskap-046-h-kr-2025' => [14936309, 'f8e5f478de4dc1790bfc800104135f992c8fe6cb2d8f770f46b616932a2aec34'],
            'kepdirjen-pendis-6077-2025' => [2285634, '0206c0f47ff7048fe6ab147d2e19ca0ea49afbf6eb27cf8a967f18a458dc4904'],
            'kepdirjen-pendis-9941-2025' => [867593, '81f64e3fc80f50ceb0128b3a2747bdffcb880650a1a437e0bcc88cb715e4708b'],
            'kma-1503-2025' => [14142569, '878b3bd3cf5accfb0984a22089b84d6926dea1b074003b869e1cd50ecbd255be'],
            'kepmendikdasmen-126-p-2025' => [2412960, '20706793bca33c17062d72cfc0fe0c362e31f867f42656287b5c05be4fab2da3'],
            'permendikdasmen-10-2025' => [143094, '207a66b76105aa3a180b6e50213be8ef44df15ff040efbcdb6305be86f7ae5b4'],
            'panduan-pengembangan-ksp-edisi-revisi-2025' => [10577957, '6202243d310e1add6fac3338759f4ca28069a7517e183a39e7b69bed37a302f3'],
            'siaran-pers-520-sipers-a6-vi-2026' => [211413, '2324f335963715e439dbcac62024c62ee4a2f08220f73b12aa8d1d1bf70b4e0f'],
        ];

        $actualIds = [];
        foreach ($manifest['documents'] as $document) {
            $id = $document['id'] ?? '';
            $actualIds[] = $id;
            self::assertArrayHasKey($id, $expected);
            self::assertSame('PENDING', $document['status'] ?? null);
            self::assertSame($expected[$id][0], $document['byte_size'] ?? null);
            self::assertSame($expected[$id][1], $document['sha256'] ?? null);
            self::assertNull($document['provenance']['source_url'] ?? null);
            self::assertNull($document['provenance']['retrieved_at'] ?? null);
            self::assertNull($document['provenance']['verified_by'] ?? null);
            self::assertFileDoesNotExist($repositoryRoot.'/'.$document['path']);
        }
        self::assertSame([], array_diff(array_keys($expected), $actualIds));
    }

    public function test_pending_catalog_fails_closed_without_claiming_verification(): void
    {
        $manifest = ['schema_version' => 1, 'status' => 'PENDING', 'documents' => [[
            'status' => 'PENDING', 'path' => null, 'byte_size' => null, 'sha256' => null,
        ]]];

        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
    }

    public function test_valid_bytes_and_complete_provenance_are_accepted_idempotently(): void
    {
        $manifest = $this->verifiedManifest('official.pdf', 'official-pdf-bytes');
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
        self::assertSame('VERIFIED', $manifest['documents'][0]['status']);
    }

    public function test_missing_provenance_is_rejected(): void
    {
        $manifest = $this->verifiedManifest('missing-provenance.pdf', 'pdf-bytes');
        $manifest['documents'][0]['provenance']['verified_by'] = null;
        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
    }

    public function test_non_https_source_url_is_rejected(): void
    {
        $manifest = $this->verifiedManifest('invalid-source.pdf', 'pdf-bytes');
        $manifest['documents'][0]['provenance']['source_url'] = 'http://example.org/file.pdf';
        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
    }

    public function test_invalid_retrieval_timestamp_is_rejected(): void
    {
        $manifest = $this->verifiedManifest('invalid-time.pdf', 'pdf-bytes');
        $manifest['documents'][0]['provenance']['retrieved_at'] = 'not-a-timestamp';
        $this->expectException(RuntimeException::class);
        RegulatoryCatalogManifest::assertVerified($manifest, $this->root);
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
                'provenance' => [
                    'source_url' => 'https://example.org/official.pdf',
                    'retrieved_at' => '2026-12-30T00:00:00Z',
                    'verified_by' => 'RegulatoryCatalogManifestTest',
                ],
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
