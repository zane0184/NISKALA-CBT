<?php

namespace Tests\Unit;

use App\Models\CurriculumReferenceSource;
use App\Services\Curriculum\OfficialCpArtifactVerifier;
use RuntimeException;
use Tests\TestCase;

class OfficialCpArtifactVerifierTest extends TestCase
{
    private string $artifactPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artifactPath = tempnam(sys_get_temp_dir(), 'niskala-cp-');
        file_put_contents($this->artifactPath, 'trusted official CP fixture');
    }

    protected function tearDown(): void
    {
        if (isset($this->artifactPath) && is_file($this->artifactPath)) {
            @unlink($this->artifactPath);
        }

        putenv('CURRICULUM_CP_TRUSTED_MANIFEST');
        unset($_ENV['CURRICULUM_CP_TRUSTED_MANIFEST'], $_SERVER['CURRICULUM_CP_TRUSTED_MANIFEST']);

        parent::tearDown();
    }

    public function test_matching_actual_sha256_and_exact_provenance_are_accepted(): void
    {
        $source = $this->source();
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath));

        $actual = app(OfficialCpArtifactVerifier::class)->verify($source);

        $this->assertSame(hash_file('sha256', $this->artifactPath), $actual);
    }

    public function test_sha256_mismatch_is_rejected(): void
    {
        $this->setTrustedManifest(str_repeat('a', 64));

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($this->source());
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
        $source->archive_path = $this->artifactPath . '.missing';
        $this->setTrustedManifest(hash_file('sha256', $this->artifactPath), $source->archive_path);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    public function test_database_status_alone_cannot_pass_without_trusted_manifest(): void
    {
        $source = $this->source();
        $source->verification_status = 'ARTIFACT_CHECKSUM_VERIFIED';
        putenv('CURRICULUM_CP_TRUSTED_MANIFEST');
        unset($_ENV['CURRICULUM_CP_TRUSTED_MANIFEST'], $_SERVER['CURRICULUM_CP_TRUSTED_MANIFEST']);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    public function test_provenance_identity_mismatch_is_rejected(): void
    {
        $source = $this->source();
        $manifest = [
            'Different Issuer|KMA 1503 Tahun 2025|2025-09-22' => [
                'sha256' => hash_file('sha256', $this->artifactPath),
                'archive_path' => $this->artifactPath,
            ],
        ];
        $this->setManifest($manifest);

        $this->expectException(RuntimeException::class);
        app(OfficialCpArtifactVerifier::class)->verify($source);
    }

    private function source(): CurriculumReferenceSource
    {
        $source = new CurriculumReferenceSource();
        $source->forceFill([
            'issuer' => 'Kementerian Agama Republik Indonesia',
            'document_number' => 'KMA 1503 Tahun 2025',
            'document_version' => '2025-09-22',
            'archive_path' => $this->artifactPath,
            'verification_status' => 'ARTIFACT_CHECKSUM_VERIFIED',
        ]);

        return $source;
    }

    private function setTrustedManifest(string $digest, ?string $archivePath = null): void
    {
        $this->setManifest([
            'Kementerian Agama Republik Indonesia|KMA 1503 Tahun 2025|2025-09-22' => [
                'sha256' => $digest,
                'archive_path' => $archivePath ?? $this->artifactPath,
            ],
        ]);
    }

    private function setManifest(array $manifest): void
    {
        $value = json_encode($manifest, JSON_THROW_ON_ERROR);
        putenv('CURRICULUM_CP_TRUSTED_MANIFEST=' . $value);
        $_ENV['CURRICULUM_CP_TRUSTED_MANIFEST'] = $value;
        $_SERVER['CURRICULUM_CP_TRUSTED_MANIFEST'] = $value;
    }
}
