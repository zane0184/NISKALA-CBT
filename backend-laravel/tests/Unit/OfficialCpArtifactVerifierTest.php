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

    private function source(): CurriculumReferenceSource
    {
        $source = new CurriculumReferenceSource();
        $source->forceFill([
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
