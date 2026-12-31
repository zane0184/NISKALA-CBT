<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\CurriculumReferenceSource;
use App\Services\Curriculum\OfficialCpArtifactVerifier;
use RuntimeException;
use Tests\TestCase;

class OfficialCpArtifactVerifierTest extends TestCase
{
    private string $repositoryRoot;
    private string $manifestPath;
    private string $documentPath;
    private string $documentBytes = 'official KMA 1503 PDF fixture';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repositoryRoot = storage_path('framework/testing/regulatory-catalog-'.uniqid('', true));
        $catalogRoot = $this->repositoryRoot.'/resources/regulatory-catalog';
        $this->manifestPath = $catalogRoot.'/manifest.json';
        $this->documentPath = $catalogRoot.'/documents/kma-1503-tahun-2025.pdf';
        mkdir(dirname($this->documentPath), 0770, true);
        file_put_contents($this->documentPath, $this->documentBytes);
        config(['app.regulatory_catalog_repository_root' => $this->repositoryRoot]);
        $this->writeManifest();
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->repositoryRoot);
        config(['app.regulatory_catalog_repository_root' => null, 'app.curriculum_cp_trusted_manifest' => null]);
        parent::tearDown();
    }

    public function test_matching_schema_v2_catalog_document_is_accepted(): void
    {
        $this->assertSame(hash('sha256', $this->documentBytes), app(OfficialCpArtifactVerifier::class)->verify($this->source()));
    }

    public function test_metadata_verified_source_can_be_byte_verified_before_promotion(): void
    {
        $source = $this->source();
        $source->verification_status = 'METADATA_VERIFIED';
        $this->assertSame(hash('sha256', $this->documentBytes), app(OfficialCpArtifactVerifier::class)->verify($source));
        $this->assertSame('METADATA_VERIFIED', $source->verification_status);
    }

    public function test_held_source_is_rejected(): void
    {
        $source = $this->source();
        $source->verification_status = 'PENDING';
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    public function test_missing_document_id_is_rejected(): void
    {
        $source = $this->source();
        $source->metadata = [];
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    public function test_schema_version_and_catalog_id_must_match_canonical_contract(): void
    {
        foreach ([['schema_version' => 1], ['catalog_id' => 'niskala-cbt-regulatory-catalog']] as $override) {
            $manifest = $this->manifest();
            foreach ($override as $key => $value) {
                $manifest[$key] = $value;
            }
            $this->writeManifest($manifest);
            try {
                app(OfficialCpArtifactVerifier::class)->verify($this->source());
                $this->fail('Non-canonical catalog contract must be rejected.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_missing_and_malformed_manifest_are_rejected(): void
    {
        unlink($this->manifestPath);
        try {
            app(OfficialCpArtifactVerifier::class)->verify($this->source());
            $this->fail('Missing manifest must be rejected.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
        file_put_contents($this->manifestPath, '{malformed');
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_unknown_document_id_is_rejected(): void
    {
        $source = $this->source();
        $source->metadata = ['regulatory_catalog_document_id' => 'unknown-document'];
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    public function test_byte_size_mismatch_is_rejected(): void
    {
        $manifest = $this->manifest();
        $manifest['documents'][0]['byte_size']++;
        $this->writeManifest($manifest);
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_sha256_mismatch_is_rejected(): void
    {
        $manifest = $this->manifest();
        $manifest['documents'][0]['sha256'] = str_repeat('a', 64);
        $this->writeManifest($manifest);
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_path_traversal_is_rejected(): void
    {
        $manifest = $this->manifest();
        $manifest['documents'][0]['path'] = 'documents/../../outside.pdf';
        $this->writeManifest($manifest);
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_missing_file_is_rejected(): void
    {
        unlink($this->documentPath);
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_non_official_reference_document_is_rejected(): void
    {
        $manifest = $this->manifest();
        $manifest['documents'][0]['document_type'] = 'OFFICIAL_REFERENCE';
        $this->writeManifest($manifest);
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_incomplete_provenance_is_rejected(): void
    {
        $manifest = $this->manifest();
        $manifest['documents'][0]['provenance']['source_url'] = null;
        $this->writeManifest($manifest);
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_symlink_document_is_rejected(): void
    {
        $outside = $this->repositoryRoot.'/outside.pdf';
        file_put_contents($outside, $this->documentBytes);
        unlink($this->documentPath);
        if (!symlink($outside, $this->documentPath)) {
            $this->markTestSkipped('Symlink creation is unavailable in this environment.');
        }
        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    private function source(): CurriculumReferenceSource
    {
        $source = new CurriculumReferenceSource();
        $source->forceFill([
            'metadata' => ['regulatory_catalog_document_id' => 'kma-1503-2025'],
            'issuer' => 'Kementerian Agama Republik Indonesia',
            'document_number' => '1503',
            'document_version' => '2025',
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
        ]);
        return $source;
    }

    private function manifest(): array
    {
        return [
            'schema_version' => 2,
            'catalog_id' => 'niskala-regulatory-catalog',
            'status' => 'PENDING',
            'documents' => [[
                'id' => 'kma-1503-2025',
                'document_type' => 'OFFICIAL_INSTRUMENT',
                'status' => 'PENDING',
                'path' => 'documents/kma-1503-tahun-2025.pdf',
                'byte_size' => strlen($this->documentBytes),
                'sha256' => hash('sha256', $this->documentBytes),
                'media_type' => 'application/pdf',
                'provenance' => [
                    'source_url' => 'https://example.test/kma-1503.pdf',
                    'retrieved_at' => '2026-12-30T10:00:00+07:00',
                    'verified_by' => 'unit-test-fixture',
                ],
            ]],
        ];
    }

    private function writeManifest(?array $manifest = null): void
    {
        file_put_contents($this->manifestPath, json_encode($manifest ?? $this->manifest(), JSON_THROW_ON_ERROR));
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
