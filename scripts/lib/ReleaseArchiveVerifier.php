<?php

declare(strict_types=1);

/**
 * Read-only verifier for a NISKALA-CBT release ZIP.
 * Root release-manifest.json is optional for legacy ZIP compatibility.
 */
final class ReleaseArchiveVerifier
{
    private const CATALOG_MANIFEST = 'resources/regulatory-catalog/manifest.json';
    private const CATALOG_SUMS = 'resources/regulatory-catalog/SHA256SUMS.txt';
    private const PINNED_CATALOG = [
        'official/keputusan-kepala-bkpdm-020-tahun-2026.pdf' => '6f7e34d737080c8df0a2be5cd496da9a905c845b00f935210e62f95b217dc8c2',
        'official/keputusan-kepala-bskap-046-h-kr-2025.pdf' => 'f8e5f478de4dc1790bfc800104135f992c8fe6cb2d8f770f46b616932a2aec34',
        'official/kepdirjen-pendis-6077-tahun-2025.pdf' => '0206c0f47ff7048fe6ab147d2e19ca0ea49afbf6eb27cf8a967f18a458dc4904',
        'official/kepdirjen-pendis-9941-tahun-2025.pdf' => '81f64e3fc80f50ceb0128b3a2747bdffcb880650a1a437e0bcc88cb715e4708b',
        'official/kma-1503-tahun-2025.pdf' => '878b3bd3cf5accfb0984a22089b84d6926dea1b074003b869e1cd50ecbd255be',
        'official/kepmendikdasmen-126-p-2025-pembelajaran-mendalam.pdf' => '20706793bca33c17062d72cfc0fe0c362e31f867f42656287b5c05be4fab2da3',
        'official/permendikdasmen-10-tahun-2025.pdf' => '207a66b76105aa3a180b6e50213be8ef44df15ff040efbcdb6305be86f7ae5b4',
        'references/panduan-pengembangan-ksp-edisi-revisi-2025.pdf' => '6202243d310e1add6fac3338759f4ca28069a7517e183a39e7b69bed37a302f3',
        'references/siaran-pers-520-sipers-a6-vi-2026.pdf' => '2324f335963715e439dbcac62024c62ee4a2f08220f73b12aa8d1d1bf70b4e0f',
    ];

    /** @param array<string,string>|null $expectedCatalog Test seam; production uses pinned hashes. */
    public function __construct(private readonly ?array $expectedCatalog = null) {}

    /** @return array{entry_count:int,catalog_documents:int,official_documents:int,reference_documents:int,root_manifest:string} */
    public function verify(string $archivePath, ?string $externalManifestPath = null): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is required.');
        }
        if (!is_file($archivePath) || !is_readable($archivePath)) {
            throw new RuntimeException('Release archive is missing or unreadable.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Release archive is not a readable ZIP file.');
        }

        try {
            $entries = $this->indexAndValidateEntries($zip);
            $rootManifest = 'absent-compatible';
            if (isset($entries['release-manifest.json'])) {
                $this->verifyManifest($this->decodeJson($zip->getFromIndex($entries['release-manifest.json']['index']), 'root release manifest'), $entries, $zip);
                $rootManifest = 'verified-embedded';
            }
            if ($externalManifestPath !== null) {
                if (!is_file($externalManifestPath) || !is_readable($externalManifestPath)) {
                    throw new RuntimeException('External release manifest is missing or unreadable.');
                }
                $json = file_get_contents($externalManifestPath);
                if ($json === false) {
                    throw new RuntimeException('Unable to read external release manifest.');
                }
                $this->verifyManifest($this->decodeJson($json, 'external release manifest'), $entries, $zip);
                $rootManifest = 'verified-external';
            }
            [$official, $references] = $this->verifyRegulatoryCatalog($zip, $entries);

            return [
                'entry_count' => count($entries),
                'catalog_documents' => $official + $references,
                'official_documents' => $official,
                'reference_documents' => $references,
                'root_manifest' => $rootManifest,
            ];
        } finally {
            $zip->close();
        }
    }

    /** @return array<string,array{index:int,size:int,directory:bool}> */
    private function indexAndValidateEntries(ZipArchive $zip): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > 100000) {
            throw new RuntimeException('ZIP entry count is outside accepted safety bounds.');
        }
        $entries = [];
        $totalSize = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat) || !isset($stat['name'], $stat['size'])) {
                throw new RuntimeException("Unable to inspect ZIP entry {$index}.");
            }
            $name = $stat['name'];
            $this->assertSafePath($name);
            $normalized = rtrim($name, '/');
            if ($normalized === '' || isset($entries[$normalized])) {
                throw new RuntimeException("Duplicate or empty ZIP entry path: {$name}");
            }
            if (isset($stat['encryption_method']) && $stat['encryption_method'] !== ZipArchive::EM_NONE) {
                throw new RuntimeException("Encrypted ZIP entry is not allowed: {$name}");
            }

            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                $type = ($attributes >> 16) & 0170000;
                if ($type === 0120000) {
                    throw new RuntimeException("Symlink ZIP entry is not allowed: {$name}");
                }
                if ($type !== 0 && $type !== 0100000 && $type !== 0040000) {
                    throw new RuntimeException("Special or hardlink-like ZIP entry is not allowed: {$name}");
                }
                if (str_ends_with($name, '/') && $type === 0100000) {
                    throw new RuntimeException("ZIP entry has conflicting file type: {$name}");
                }
            }

            $size = (int) $stat['size'];
            if ($size < 0 || $size > 536870912) {
                throw new RuntimeException("ZIP entry exceeds per-file size limit: {$name}");
            }
            $totalSize += $size;
            if ($totalSize > 2147483648) {
                throw new RuntimeException('ZIP uncompressed size exceeds archive safety limit.');
            }
            $entries[$normalized] = [
                'index' => $index,
                'size' => $size,
                'directory' => str_ends_with($name, '/'),
            ];
        }

        foreach (array_keys($entries) as $path) {
            $parts = explode('/', $path);
            array_pop($parts);
            $parent = '';
            foreach ($parts as $part) {
                $parent = $parent === '' ? $part : $parent.'/'.$part;
                if (isset($entries[$parent]) && !$entries[$parent]['directory']) {
                    throw new RuntimeException("ZIP file/directory path collision: {$parent}");
                }
            }
        }
        return $entries;
    }

    private function assertSafePath(string $name): void
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\')
            || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name)) {
            throw new RuntimeException("Unsafe absolute or ambiguous ZIP path: {$name}");
        }
        $trimmed = rtrim($name, '/');
        if ($trimmed === '') {
            throw new RuntimeException('ZIP root directory entry is not allowed.');
        }
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException("ZIP traversal or empty path segment: {$name}");
            }
        }
    }

    /** @param array<string,mixed> $manifest @param array<string,array{index:int,size:int,directory:bool}> $entries */
    private function verifyManifest(array $manifest, array $entries, ZipArchive $zip): void
    {
        $files = $manifest['files'] ?? null;
        if (!is_array($files) || $files === []) {
            throw new RuntimeException('Release manifest must contain a non-empty files map.');
        }
        $verified = [];
        foreach ($files as $path => $digest) {
            if (is_int($path) && is_array($digest)) {
                $path = $digest['path'] ?? '';
                $digest = $digest['sha256'] ?? '';
            }
            if (!is_string($path) || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/i', $digest)) {
                throw new RuntimeException('Release manifest contains invalid path or SHA-256.');
            }
            $this->assertSafePath($path);
            if (isset($verified[$path]) || !isset($entries[$path])) {
                throw new RuntimeException("Release manifest references duplicate or missing file: {$path}");
            }
            $bytes = $zip->getFromIndex($entries[$path]['index']);
            if (!is_string($bytes) || !hash_equals(strtolower($digest), hash('sha256', $bytes))) {
                throw new RuntimeException("Release manifest checksum mismatch: {$path}");
            }
            $verified[$path] = true;
        }
        $archiveFiles = [];
        foreach ($entries as $path => $entry) {
            if (!$entry['directory'] && $path !== 'release-manifest.json') {
                $archiveFiles[$path] = true;
            }
        }
        if (array_diff_key($archiveFiles, $verified) !== [] || array_diff_key($verified, $archiveFiles) !== []) {
            throw new RuntimeException('Release manifest must cover every archive file exactly once, excluding itself.');
        }
    }

    /** @return array{0:int,1:int} */
    private function verifyRegulatoryCatalog(ZipArchive $zip, array $entries): array
    {
        foreach ([self::CATALOG_MANIFEST, self::CATALOG_SUMS] as $required) {
            if (!isset($entries[$required])) {
                throw new RuntimeException("Required regulatory catalog file is missing: {$required}");
            }
        }
        $manifest = $this->decodeJson($zip->getFromIndex($entries[self::CATALOG_MANIFEST]['index']), 'regulatory catalog manifest');
        if (($manifest['schema_version'] ?? null) !== 1 || ($manifest['catalog_id'] ?? null) !== 'niskala-cbt-regulatory-catalog') {
            throw new RuntimeException('Regulatory catalog manifest identity or schema version is invalid.');
        }
        $expected = $this->expectedCatalog ?? self::PINNED_CATALOG;
        $documents = $manifest['documents'] ?? null;
        $collections = $manifest['collections'] ?? null;
        if (!is_array($documents) || count($documents) !== 9 || !is_array($collections)
            || count($collections['official_instruments'] ?? []) !== 7
            || count($collections['references'] ?? []) !== 2) {
            throw new RuntimeException('Regulatory catalog must declare seven official documents and two references.');
        }

        $map = [];
        $official = 0;
        $references = 0;
        $officialIds = [];
        $referenceIds = [];
        foreach ($documents as $document) {
            if (!is_array($document) || !isset($document['id'], $document['path'], $document['sha256'], $document['document_class'])
                || !is_string($document['path']) || !is_string($document['sha256'])) {
                throw new RuntimeException('Regulatory catalog document metadata is incomplete.');
            }
            $path = $document['path'];
            $this->assertSafePath($path);
            if (str_starts_with($path, 'official/')) {
                if (!in_array($document['document_class'], ['official_decision', 'official_regulation'], true)) {
                    throw new RuntimeException("Invalid official catalog document class: {$path}");
                }
                $official++;
                $officialIds[] = (string) $document['id'];
            } elseif (str_starts_with($path, 'references/')) {
                if (!in_array($document['document_class'], ['reference_guidance', 'press_release'], true)) {
                    throw new RuntimeException("Invalid reference catalog document class: {$path}");
                }
                $references++;
                $referenceIds[] = (string) $document['id'];
            } else {
                throw new RuntimeException("Catalog PDF outside official/ or references/: {$path}");
            }
            if (isset($map[$path])) {
                throw new RuntimeException("Duplicate regulatory catalog path: {$path}");
            }
            $map[$path] = strtolower($document['sha256']);
            $entry = self::catalogEntryPath($path);
            if (!isset($entries[$entry])) {
                throw new RuntimeException("Catalog PDF missing from ZIP: {$path}");
            }
            $bytes = $zip->getFromIndex($entries[$entry]['index']);
            if (!is_string($bytes) || !hash_equals(strtolower($document['sha256']), hash('sha256', $bytes))) {
                throw new RuntimeException("Catalog PDF checksum mismatch: {$path}");
            }
            if (isset($document['size_bytes']) && (int) $document['size_bytes'] !== strlen($bytes)) {
                throw new RuntimeException("Catalog PDF size mismatch: {$path}");
            }
        }

        $expectedSorted = $expected;
        ksort($map);
        ksort($expectedSorted);
        sort($officialIds);
        sort($referenceIds);
        $declaredOfficial = $collections['official_instruments'];
        $declaredReferences = $collections['references'];
        sort($declaredOfficial);
        sort($declaredReferences);
        if ($official !== 7 || $references !== 2 || $map !== $expectedSorted
            || $officialIds !== $declaredOfficial || $referenceIds !== $declaredReferences) {
            throw new RuntimeException('Regulatory catalog does not match pinned nine-document release set.');
        }

        $sumBytes = $zip->getFromIndex($entries[self::CATALOG_SUMS]['index']);
        if (!is_string($sumBytes)) {
            throw new RuntimeException('Unable to read regulatory catalog SHA256SUMS.txt.');
        }
        $sums = [];
        foreach (preg_split('/\r?\n/', trim($sumBytes)) ?: [] as $line) {
            if (!preg_match('/^([a-f0-9]{64})  (.+)$/i', $line, $matches)) {
                throw new RuntimeException('Regulatory catalog SHA256SUMS.txt has an invalid line.');
            }
            $path = $matches[2];
            $this->assertSafePath($path);
            if (isset($sums[$path])) {
                throw new RuntimeException("Duplicate SHA256SUMS entry: {$path}");
            }
            $sums[$path] = strtolower($matches[1]);
        }
        ksort($sums);
        if ($sums !== $expectedSorted) {
            throw new RuntimeException('Regulatory catalog SHA256SUMS.txt does not match pinned checksums.');
        }
        return [$official, $references];
    }

    private static function catalogEntryPath(string $path): string
    {
        return 'resources/regulatory-catalog/'.$path;
    }

    /** @return array<string,mixed> */
    private function decodeJson(string|false $json, string $label): array
    {
        if (!is_string($json)) {
            throw new RuntimeException("Unable to read {$label}.");
        }
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Invalid JSON in {$label}.", 0, $exception);
        }
        if (!is_array($value)) {
            throw new RuntimeException("{$label} must decode to a JSON object.");
        }
        return $value;
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        if ($argc < 2 || $argc > 3) {
            fwrite(STDERR, "Usage: php ReleaseArchiveVerifier.php ARCHIVE.zip [EXTERNAL_RELEASE_MANIFEST.json]\n");
            exit(64);
        }
        $result = (new ReleaseArchiveVerifier())->verify($argv[1], $argv[2] ?? null);
        fwrite(STDOUT, 'Release archive verification: PASS '.json_encode($result, JSON_UNESCAPED_SLASHES).PHP_EOL);
        exit(0);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Release archive verification: FAIL '.$exception->getMessage().PHP_EOL);
        exit(1);
    }
}
