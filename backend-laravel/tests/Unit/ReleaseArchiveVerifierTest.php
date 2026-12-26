<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once __DIR__.'/../../../scripts/lib/ReleaseArchiveVerifier.php';

final class ReleaseArchiveVerifierTest extends TestCase
{
    private string $directory = '';

    /** @var array<string,string> */
    private array $catalog = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('PHP ZipArchive extension is required.');
        }
        $this->directory = sys_get_temp_dir().'/niskala-archive-test-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
        foreach ($this->catalogPaths() as $path) {
            $this->catalog[$path] = hash('sha256', 'fixture:'.$path);
        }
    }

    protected function tearDown(): void
    {
        if ($this->directory === '') {
            parent::tearDown();
            return;
        }
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function test_accepts_legacy_archive_without_root_release_manifest(): void
    {
        $result = (new \ReleaseArchiveVerifier($this->catalog))->verify($this->makeArchive());

        self::assertSame('absent-compatible', $result['root_manifest']);
        self::assertSame(9, $result['catalog_documents']);
        self::assertSame(7, $result['official_documents']);
        self::assertSame(2, $result['reference_documents']);
    }

    public function test_accepts_valid_external_root_manifest(): void
    {
        $archive = $this->makeArchive(['README.txt' => 'readme bytes']);
        $manifestPath = $this->directory.'/external-manifest.json';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive) === true);
        $files = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $bytes = $zip->getFromIndex($index);
            if (is_string($name) && is_string($bytes)) {
                $files[$name] = hash('sha256', $bytes);
            }
        }
        $zip->close();
        file_put_contents($manifestPath, json_encode(['files' => $files], JSON_THROW_ON_ERROR));

        $result = (new \ReleaseArchiveVerifier($this->catalog))->verify($archive, $manifestPath);
        self::assertSame('verified-external', $result['root_manifest']);
    }

    public function test_rejects_path_traversal_entry(): void
    {
        $archive = $this->makeArchive([], ['../outside.txt' => 'unsafe']);
        $this->expectException(\RuntimeException::class);
        (new \ReleaseArchiveVerifier($this->catalog))->verify($archive);
    }

    public function test_rejects_symlink_entry(): void
    {
        $archive = $this->makeArchive();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive) === true);
        self::assertTrue($zip->addFromString('unsafe-link', 'target'));
        self::assertTrue($zip->setExternalAttributesName('unsafe-link', ZipArchive::OPSYS_UNIX, 0120777 << 16));
        $zip->close();

        $this->expectException(\RuntimeException::class);
        (new \ReleaseArchiveVerifier($this->catalog))->verify($archive);
    }

    public function test_rejects_duplicate_normalized_entry_names(): void
    {
        $archive = $this->makeArchive();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive) === true);
        self::assertTrue($zip->addEmptyDir('duplicate.txt'));
        self::assertTrue($zip->addFromString('duplicate.txt', 'one'));
        $zip->close();

        $this->expectException(\RuntimeException::class);
        (new \ReleaseArchiveVerifier($this->catalog))->verify($archive);
    }

    public function test_rejects_special_file_entry_used_for_hardlink_like_payload(): void
    {
        $archive = $this->makeArchive();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive) === true);
        self::assertTrue($zip->addFromString('special-entry', 'not-a-regular-file'));
        self::assertTrue($zip->setExternalAttributesName('special-entry', ZipArchive::OPSYS_UNIX, 0060000 << 16));
        $zip->close();

        $this->expectException(\RuntimeException::class);
        (new \ReleaseArchiveVerifier($this->catalog))->verify($archive);
    }

    public function test_rejects_catalog_checksum_mismatch(): void
    {
        $this->expectException(\RuntimeException::class);
        (new \ReleaseArchiveVerifier($this->catalog))->verify($this->makeArchive([], [], true));
    }

    /** @return list<string> */
    private function catalogPaths(): array
    {
        return [
            'official/keputusan-kepala-bkpdm-020-tahun-2026.pdf',
            'official/keputusan-kepala-bskap-046-h-kr-2025.pdf',
            'official/kepdirjen-pendis-6077-tahun-2025.pdf',
            'official/kepdirjen-pendis-9941-tahun-2025.pdf',
            'official/kma-1503-tahun-2025.pdf',
            'official/kepmendikdasmen-126-p-2025-pembelajaran-mendalam.pdf',
            'official/permendikdasmen-10-tahun-2025.pdf',
            'references/panduan-pengembangan-ksp-edisi-revisi-2025.pdf',
            'references/siaran-pers-520-sipers-a6-vi-2026.pdf',
        ];
    }

    /** @param array<string,string> $extra @param array<string,string> $unsafe */
    private function makeArchive(array $extra = [], array $unsafe = [], bool $mismatch = false): string
    {
        $archive = $this->directory.'/fixture.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $documents = [];
        $sumLines = [];
        foreach ($this->catalog as $path => $digest) {
            $bytes = 'fixture:'.$path;
            if ($mismatch && str_starts_with($path, 'official/')) {
                $bytes .= '-altered';
            }
            $zip->addFromString('resources/regulatory-catalog/'.$path, $bytes);
            $documents[] = [
                'id' => pathinfo($path, PATHINFO_FILENAME),
                'path' => $path,
                'sha256' => $digest,
                'size_bytes' => strlen('fixture:'.$path),
                'document_class' => str_starts_with($path, 'official/') ? 'official_decision' : 'reference_guidance',
            ];
            $sumLines[] = $digest.'  '.$path;
        }
        $manifest = [
            'schema_version' => 1,
            'catalog_id' => 'niskala-cbt-regulatory-catalog',
            'collections' => [
                'official_instruments' => array_slice(array_column($documents, 'id'), 0, 7),
                'references' => array_slice(array_column($documents, 'id'), 7, 2),
            ],
            'documents' => $documents,
        ];
        $zip->addFromString('resources/regulatory-catalog/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->addFromString('resources/regulatory-catalog/SHA256SUMS.txt', implode("\n", $sumLines)."\n");
        foreach ($extra as $path => $bytes) {
            $zip->addFromString($path, $bytes);
        }
        foreach ($unsafe as $path => $bytes) {
            $zip->addFromString($path, $bytes);
        }
        $zip->close();

        return $archive;
    }
}
