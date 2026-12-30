<?php

namespace Tests\Unit;

use App\Models\CurriculumReferenceSource;
use App\Services\Curriculum\OfficialCpArtifactVerifier;
use RuntimeException;
use Tests\TestCase;

class OfficialCpArtifactVerifierTest extends TestCase
{
    private string $relativePath;
    private string $artifactPath;
    private string $catalogArtifactPath;
    private string $catalogManifestPath;

    protected function setUp(): void
    {
        parent::setUp();

        $directory = storage_path('app/testing-cp-verifier');
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        $this->relativePath = 'testing-cp-verifier/' . uniqid('artifact-', true) . '.zip';
        $this->artifactPath = storage_path('app/' . $this->relativePath);
        file_put_contents($this->artifactPath, 'trusted official CP fixture');
    }

    protected function tearDown(): void
    {
        if (isset($this->artifactPath) && (is_file($this->artifactPath) || is_link($this->artifactPath))) {
            @unlink($this->artifactPath);
        }
        if (isset($this->catalogManifestPath) && is_file($this->catalogManifestPath)) {
            @unlink($this->catalogManifestPath);
        }
        if (isset($this->catalogArtifactPath) && is_file($this->catalogArtifactPath)) {
            @unlink($this->catalogArtifactPath);
        }
        if (isset($this->catalogArtifactPath)) {
            @rmdir(dirname($this->catalogArtifactPath));
            @rmdir(dirname(dirname($this->catalogArtifactPath)));
        }
        config(['app.curriculum_cp_trusted_manifest' => null]);

        parent::tearDown();
    }

    public function test_matching_actual_sha256_and_exact_unified_curriculum_provenance_are_accepted(): void
    {
        $source = $this->source();
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath));

        $actual = app(OfficialCpArtifactVerifier::class)->verify($source);

        $this->assertSame(hash_file('sha256', $this->artifactPath), $actual);
    }

    public function test_metadata_verified_source_can_be_byte_verified_before_import_promotion(): void
    {
        $source = $this->source();
        $source->verification_status = 'METADATA_VERIFIED';
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath));

        $this->assertSame(hash_file('sha256', $this->artifactPath), app(OfficialCpArtifactVerifier::class)->verify($source));
        $this->assertSame('METADATA_VERIFIED', $source->verification_status);
    }

    public function test_sha256_mismatch_is_rejected(): void
    {
        $this->setTrustedManifest(str_repeat('a', 64));

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_explicit_runtime_verification_does_not_promote_persisted_metadata_status(): void
    {
        $source = $this->source();
        $source->verification_status = 'METADATA_VERIFIED';
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath));

        $verifiedDigest = app(OfficialCpArtifactVerifier::class)->verify($source);

        $this->assertSame(hash_file('sha256', $this->artifactPath), $verifiedDigest);
        $this->assertSame('METADATA_VERIFIED', $source->verification_status);
    }

    public function test_empty_and_malformed_trusted_digests_are_rejected(): void
    {
        foreach (['', 'not-a-sha256', str_repeat('a', 63), str_repeat('g', 64)] as $digest) {
            $this->setTrustedManifest($digest);

            try {
                app(OfficialCpArtifactVerifier::class)->verify($this->source());
                $this->fail('Invalid trusted digest must be rejected.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_missing_artifact_is_rejected(): void
    {
        $source = $this->source();
        $source->archive_path = $this->relativePath . '.missing';
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath), $source->archive_path);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    public function test_database_status_alone_cannot_pass_without_trusted_manifest(): void
    {
        config(['app.curriculum_cp_trusted_manifest' => null]);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_provenance_identity_mismatch_is_rejected(): void
    {
        $this->setManifest([
            'Different Issuer|KMA 1503 Tahun 2025|2025-09-22' => $this->manifestEntry(hash_file('sha256', $this->artifactPath)),
        ]);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_path_traversal_is_rejected(): void
    {
        $source = $this->source();
        $source->archive_path = '../outside.zip';
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath), $source->archive_path);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    public function test_symlink_artifact_is_rejected(): void
    {
        $link = $this->artifactPath . '.link';
        if (!@symlink($this->artifactPath, $link)) {
            $this->markTestSkipped('Symlink creation is unavailable in this environment.');
        }

        $source = $this->source();
        $source->archive_path = $this->relativePath . '.link';
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath), $source->archive_path);

        try {
            $this->expectException(RuntimeException::class);
            app(OfficialCpArtifactVerifier::class)->verify($source);
        } finally {
            @unlink($link);
        }
    }

    public function test_incomplete_or_foreign_curriculum_identity_is_rejected(): void
    {
        $entry = $this->manifestEntry(hash_file('sha256', $this->artifactPath));
        $entry['curriculum_components'] = ['KURMER', 'KBC', 'PANCA_CINTA', 'OTHER'];
        $this->setManifest([
            'Kementerian Agama Republik Indonesia|KMA 1503 Tahun 2025|2025-09-22' => $entry,
        ]);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_configured_manifest_rejects_byte_size_mismatch(): void
    {
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath));
        $manifest = json_decode(config('app.curriculum_cp_trusted_manifest'), true, 512, JSON_THROW_ON_ERROR);
        $identity = 'Kementerian Agama Republik Indonesia|KMA 1503 Tahun 2025|2025-09-22';
        $manifest[$identity]['byte_size']++;
        $this->setManifest($manifest);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    public function test_bundled_catalog_accepts_explicit_document_id_without_per_document_component_labels(): void
    {
        $this->writeBundledCatalog();

        config(['app.curriculum_cp_trusted_manifest' => null]);

        $actual = app(OfficialCpArtifactVerifier::class)->verify($this->source());

        $this->assertSame(hash_file('sha256', $this->catalogArtifactPath), $actual);
    }

    public function test_bundled_catalog_rejects_byte_size_mismatch(): void
    {
        $this->writeBundledCatalog(sizeAdjustment: 1);
        config(['app.curriculum_cp_trusted_manifest' => null]);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
    }

    private function writeBundledCatalog(int $sizeAdjustment = 0): void
    {
        $catalogRoot = resource_path('regulatory-catalog');
        if (file_exists($catalogRoot)) {
            $this->markTestSkipped('Bundled regulatory catalog already exists in this test environment.');
        }

        $officialDirectory = $catalogRoot . '/official';
        mkdir($officialDirectory, 0770, true);
        $this->catalogArtifactPath = $officialDirectory . '/fixture-kma-1503.pdf';
        $this->catalogManifestPath = $catalogRoot . '/manifest.json';
        file_put_contents($this->catalogArtifactPath, 'official catalog fixture');

        $manifest = [
            'schema_version' => 1,
            'catalog_id' => 'niskala-cbt-regulatory-catalog',
            'verification' => [
                'algorithm' => 'SHA-256',
                'hash_scope' => 'Exact uploaded PDF bytes',
            ],
            'collections' => [
                'official_instruments' => ['kma-1503-tahun-2025'],
            ],
            'documents' => [[
                'id' => 'kma-1503-tahun-2025',
                'document_class' => 'official_decision',
                'path' => 'official/fixture-kma-1503.pdf',
                'media_type' => 'application/pdf',
                'size_bytes' => filesize($this->catalogArtifactPath) + $sizeAdjustment,
                'sha256' => hash_file('sha256', $this->catalogArtifactPath),
            ]],
        ];
        file_put_contents($this->catalogManifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    private function source(): CurriculumReferenceSource
    {
        $source = new CurriculumReferenceSource();
        $source->forceFill([
            'metadata' => ['regulatory_catalog_document_id' => 'kma-1503-tahun-2025'],
            'issuer' => 'Kementerian Agama Republik Indonesia',
            'document_number' => 'KMA 1503 Tahun 2025',
            'document_version' => '2025-09-22',
            'archive_path' => $this->relativePath,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
        ]);

        return $source;
    }

    private function manifestEntry(string $digest, ?string $archivePath = null): array
    {
        return [
            'sha256' => $digest,
            'byte_size' => filesize($this->artifactPath),
            'archive_path' => $archivePath ?? $this->relativePath,
            'curriculum_components' => ['KURMER', 'KBC', 'PANCA_CINTA', 'PEMBELAJARAN_MENDALAM'],
        ];
    }

    private function setTrustedManifest(string $digest, ?string $archivePath = null): void
    {
        $this->setManifest([
            'Kementerian Agama Republik Indonesia|KMA 1503 Tahun 2025|2025-09-22' => $this->manifestEntry($digest, $archivePath),
        ]);
    }

    private function setManifest(array $manifest): void
    {
        config(['app.curriculum_cp_trusted_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR)]);
    }
}
