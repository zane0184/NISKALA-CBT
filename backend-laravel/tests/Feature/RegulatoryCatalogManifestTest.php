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
        $this->root = sys_get_temp_dir().'/niskala-regulatory-v2-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/resources/regulatory-catalog/documents', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_repository_manifest_is_schema_two_pending_and_has_separate_document_types(): void
    {
        $path = dirname(__DIR__, 3).'/resources/regulatory-catalog/manifest.json';
        $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $manifest['schema_version']);
        self::assertSame('PENDING', $manifest['status']);
        self::assertCount(9, $manifest['documents']);
        self::assertCount(7, $manifest['collections']['official_instruments']);
        self::assertCount(2, $manifest['collections']['official_references']);
        foreach ($manifest['documents'] as $document) {
            self::assertSame('PENDING', $document['status']);
            self::assertNull($document['provenance']['source_url']);
            self::assertNull($document['provenance']['retrieved_at']);
            self::assertNull($document['provenance']['verified_by']);
            self::assertStringStartsWith('documents/', $document['path']);
            self::assertArrayNotHasKey('size_bytes', $document);
        }
    }

    public function test_valid_fixture_is_verified_and_reverification_is_idempotent(): void
    {
        $manifest = $this->fixture('official.pdf', 'official-bytes');
        $first = RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root);
        $second = RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root);
        self::assertSame(hash('sha256', 'official-bytes'), $first);
        self::assertSame($first, $second);
    }

    public function test_missing_file_is_rejected(): void
    {
        $manifest = $this->fixture('missing.pdf', 'valid-bytes', false);
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_empty_file_is_rejected(): void
    {
        $manifest = $this->fixture('empty.pdf', '');
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_symlink_is_rejected(): void
    {
        file_put_contents($this->root.'/outside.pdf', 'official-bytes');
        $link = $this->root.'/resources/regulatory-catalog/documents/link.pdf';
        if (!symlink($this->root.'/outside.pdf', $link)) {
            self::markTestSkipped('Symlink creation unavailable.');
        }
        $manifest = $this->fixture('link.pdf', 'official-bytes', false);
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_path_traversal_is_rejected(): void
    {
        $manifest = $this->fixture('safe.pdf', 'official-bytes');
        $manifest['documents'][0]['path'] = 'documents/../../outside.pdf';
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_byte_size_mismatch_is_rejected(): void
    {
        $manifest = $this->fixture('size.pdf', 'official-bytes');
        $manifest['documents'][0]['byte_size']++;
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_sha256_mismatch_is_rejected(): void
    {
        $manifest = $this->fixture('hash.pdf', 'official-bytes');
        $manifest['documents'][0]['sha256'] = str_repeat('0', 64);
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_missing_and_invalid_provenance_are_rejected(): void
    {
        foreach (['source_url', 'retrieved_at', 'verified_by'] as $field) {
            $manifest = $this->fixture('provenance-'.$field.'.pdf', 'official-bytes');
            $manifest['documents'][0]['provenance'][$field] = null;
            $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
        }
        $manifest = $this->fixture('http.pdf', 'official-bytes');
        $manifest['documents'][0]['provenance']['source_url'] = 'http://example.test/doc.pdf';
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
        $manifest = $this->fixture('bad-date.pdf', 'official-bytes');
        $manifest['documents'][0]['provenance']['retrieved_at'] = 'yesterday-ish';
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_duplicate_and_unknown_ids_are_rejected(): void
    {
        $manifest = $this->fixture('duplicate.pdf', 'official-bytes');
        $manifest['documents'][] = $manifest['documents'][0];
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
        $manifest = $this->fixture('unknown.pdf', 'official-bytes');
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'not-present', $this->root));
    }

    public function test_official_reference_can_be_verified_through_explicit_any_type_contract(): void
    {
        $manifest = $this->fixture('reference.pdf', 'reference-bytes', true, 'OFFICIAL_REFERENCE', 'siaran-pers-520');
        $digest = RegulatoryCatalogManifest::verifyDocument($manifest, 'siaran-pers-520', $this->root, null);
        self::assertSame(hash('sha256', 'reference-bytes'), $digest);
    }

    public function test_reference_cannot_be_verified_as_official_instrument(): void
    {
        $manifest = $this->fixture('press.pdf', 'press-release-bytes', true, 'OFFICIAL_REFERENCE', 'siaran-pers-520');
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'siaran-pers-520', $this->root));
    }

    public function test_press_release_520_cannot_substitute_for_bkpdm_020(): void
    {
        $manifest = $this->fixture('press.pdf', 'press-release-bytes', true, 'OFFICIAL_REFERENCE', 'siaran-pers-520');
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
        $manifest['documents'][0]['id'] = 'bkpdm-020';
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'bkpdm-020', $this->root));
    }

    public function test_kma_1503_exact_document_identity_is_required(): void
    {
        $manifest = $this->fixture('kma.pdf', 'kma-bytes', true, 'OFFICIAL_INSTRUMENT', 'kma-1503-2025');
        $digest = RegulatoryCatalogManifest::verifyDocument($manifest, 'kma-1503-2025', $this->root, 'OFFICIAL_INSTRUMENT');
        self::assertSame(hash('sha256', 'kma-bytes'), $digest);
        $this->assertRejected(fn () => RegulatoryCatalogManifest::verifyDocument($manifest, 'kma-1503-2025-substitute', $this->root, null));
    }

    public function test_collection_contract_requires_seven_instruments_and_two_references(): void
    {
        $manifest = $this->fixture('collection-0.pdf', 'bytes-0');
        $manifest['documents'] = [];
        $manifest['collections'] = ['official_instruments' => [], 'official_references' => []];
        for ($index = 0; $index < 9; $index++) {
            $type = $index < 7 ? 'OFFICIAL_INSTRUMENT' : 'OFFICIAL_REFERENCE';
            $id = 'catalog-'.$index;
            $manifest['documents'][] = [
                'id' => $id,
                'document_type' => $type,
                'status' => 'PENDING',
                'path' => 'documents/catalog-'.$index.'.pdf',
                'byte_size' => 1,
                'sha256' => hash('sha256', 'x'),
                'media_type' => 'application/pdf',
                'provenance' => ['source_url' => null, 'retrieved_at' => null, 'verified_by' => null],
            ];
            $manifest['collections'][$index < 7 ? 'official_instruments' : 'official_references'][] = $id;
        }
        RegulatoryCatalogManifest::assertCollectionContract($manifest);
        $manifest['collections']['official_references'][0] = 'catalog-0';
        $this->assertRejected(fn () => RegulatoryCatalogManifest::assertCollectionContract($manifest));
    }

    public function test_complete_catalog_requires_verified_status_for_every_document(): void
    {
        $manifest = $this->fixture('complete.pdf', 'official-bytes');
        $manifest['status'] = 'PENDING';
        $this->assertRejected(fn () => RegulatoryCatalogManifest::assertVerified($manifest, $this->root));
    }

    private function fixture(string $filename, string $bytes, bool $write = true, string $type = 'OFFICIAL_INSTRUMENT', string $id = 'bkpdm-020'): array
    {
        $path = 'resources/regulatory-catalog/documents/'.$filename;
        if ($write) {
            file_put_contents($this->root.'/'.$path, $bytes);
        }
        return [
            'schema_version' => 2,
            'catalog_id' => 'niskala-regulatory-catalog',
            'status' => 'PENDING',
            'documents' => [[
                'id' => $id,
                'document_type' => $type,
                'status' => 'PENDING',
                'path' => 'documents/'.$filename,
                'byte_size' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
                'media_type' => 'application/pdf',
                'provenance' => [
                    'source_url' => 'https://example.test/official.pdf',
                    'retrieved_at' => '2026-12-30T10:00:00+07:00',
                    'verified_by' => 'test-fixture-actor',
                ],
            ]],
        ];
    }

    private function assertRejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected fail-closed rejection.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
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
