<?php

namespace App\Services\Curriculum;

use App\Models\CurriculumReferenceSource;
use RuntimeException;

class OfficialCpArtifactVerifier
{
    private const REQUIRED_CURRICULUM_COMPONENTS = [
        'KURMER',
        'KBC',
        'PANCA_CINTA',
        'PEMBELAJARAN_MENDALAM',
    ];

    public function verify(CurriculumReferenceSource $source): string
    {
        if (!in_array($source->verification_status, ['METADATA_VERIFIED', 'ARTIFACT_CHECKSUM_VERIFIED'], true)) {
            throw new RuntimeException('Sumber CP belum lolos verifikasi metadata atau sedang ditahan.');
        }

        $manifestJson = config('app.curriculum_cp_trusted_manifest');
        if (is_string($manifestJson) && trim($manifestJson) !== '') {
            return $this->verifyConfiguredManifest($source, $manifestJson);
        }

        return $this->verifyBundledCatalog($source);
    }

    private function verifyConfiguredManifest(CurriculumReferenceSource $source, string $manifestJson): string
    {
        try {
            $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.', 0, $exception);
        }

        if (!is_array($manifest)) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $identity = implode('|', [
            trim((string) $source->issuer),
            trim((string) $source->document_number),
            trim((string) $source->document_version),
        ]);
        $trusted = $manifest[$identity] ?? null;

        if (!is_array($trusted)
            || !isset($trusted['sha256'], $trusted['archive_path'], $trusted['curriculum_components'])
            || !is_string($trusted['sha256'])
            || !is_string($trusted['archive_path'])
            || !is_array($trusted['curriculum_components'])) {
            throw new RuntimeException('Identitas, provenance, atau kesatuan kurikulum tidak memiliki entri manifest tepercaya.');
        }

        $components = array_map(
            static fn ($component): string => strtoupper(trim((string) $component)),
            $trusted['curriculum_components']
        );
        sort($components);
        $requiredComponents = self::REQUIRED_CURRICULUM_COMPONENTS;
        sort($requiredComponents);

        if (count($components) !== count(array_unique($components)) || $components !== $requiredComponents) {
            throw new RuntimeException('Paket harus memuat kesatuan Kurmer, KBC, Panca Cinta, dan Pembelajaran Mendalam.');
        }

        $expected = strtolower(trim($trusted['sha256']));
        if (preg_match('/\\A[a-f0-9]{64}\\z/', $expected) !== 1) {
            throw new RuntimeException('Checksum tepercaya harus berupa 64 karakter hexadecimal.');
        }

        $archivePath = str_replace('\\\\', '/', trim((string) $source->archive_path));
        if ($archivePath === '' || $archivePath !== $trusted['archive_path']
            || str_starts_with($archivePath, '/')
            || preg_match('/\\A[A-Za-z]:\\//', $archivePath) === 1
            || str_contains($archivePath, "\\0")) {
            throw new RuntimeException('Lokasi artefak harus relatif dan cocok dengan provenance manifest.');
        }

        $segments = explode('/', $archivePath);
        if (in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            throw new RuntimeException('Path artefak mengandung traversal atau segmen tidak valid.');
        }

        $storageRoot = realpath(storage_path('app'));
        if ($storageRoot === false || !is_dir($storageRoot)) {
            throw new RuntimeException('Direktori storage artefak tidak tersedia.');
        }

        $candidate = $storageRoot;
        foreach ($segments as $segment) {
            $candidate .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($candidate)) {
                throw new RuntimeException('Symlink tidak diperbolehkan pada path artefak CP.');
            }
        }

        $resolvedPath = realpath($candidate);
        if ($resolvedPath === false
            || !str_starts_with($resolvedPath, $storageRoot . DIRECTORY_SEPARATOR)
            || !is_file($resolvedPath)
            || !is_readable($resolvedPath)) {
            throw new RuntimeException('Artefak CP harus berupa file reguler yang dapat dibaca di dalam storage/app.');
        }

        $actual = hash_file('sha256', $resolvedPath);
        if (!is_string($actual) || !hash_equals($expected, strtolower($actual))) {
            throw new RuntimeException('SHA-256 byte aktual artefak CP tidak cocok dengan checksum tepercaya.');
        }

        return strtolower($actual);
    }

    private function verifyBundledCatalog(CurriculumReferenceSource $source): string
    {
        $manifestPath = resource_path('regulatory-catalog/manifest.json');
        if (!is_file($manifestPath) || !is_readable($manifestPath) || filesize($manifestPath) === 0) {
            throw new RuntimeException('Trusted CP artifact manifest belum dikonfigurasi.');
        }

        try {
            $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.', 0, $exception);
        }

        if (!is_array($manifest)
            || ($manifest['schema_version'] ?? null) !== 1
            || ($manifest['catalog_id'] ?? null) !== 'niskala-cbt-regulatory-catalog'
            || ($manifest['verification']['algorithm'] ?? null) !== 'SHA-256'
            || ($manifest['verification']['hash_scope'] ?? null) !== 'Exact uploaded PDF bytes'
            || !is_array($manifest['collections']['official_instruments'] ?? null)
            || !is_array($manifest['documents'] ?? null)) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $normalizeDocumentNumber = static function (string $number): string {
            $number = trim($number);
            $number = preg_replace('/\\AKMA\\s+/i', '', $number) ?? $number;

            return mb_strtolower(preg_replace('/\\s+/u', ' ', $number) ?? $number);
        };
        $sourceDocumentNumber = $normalizeDocumentNumber((string) $source->document_number);
        $matches = array_values(array_filter(
            $manifest['documents'],
            static fn ($document): bool => is_array($document)
                && in_array($document['document_class'] ?? null, ['official_decision', 'official_regulation'], true)
                && is_string($document['document_number'] ?? null)
                && $normalizeDocumentNumber($document['document_number']) === $sourceDocumentNumber
        ));

        if (count($matches) !== 1) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $document = $matches[0];
        $components = $document['curriculum_components'] ?? null;
        if (!is_array($components)) {
            throw new RuntimeException('Manifest artefak CP belum memuat empat komponen kurikulum wajib.');
        }
        $components = array_map(
            static fn ($component): string => strtoupper(trim((string) $component)),
            $components
        );
        sort($components);
        $requiredComponents = self::REQUIRED_CURRICULUM_COMPONENTS;
        sort($requiredComponents);
        if (count($components) !== count(array_unique($components)) || $components !== $requiredComponents) {
            throw new RuntimeException('Paket harus memuat kesatuan Kurmer, KBC, Panca Cinta, dan Pembelajaran Mendalam.');
        }

        $documentId = $document['id'] ?? null;
        $relativePath = $document['path'] ?? null;
        $expected = strtolower((string) ($document['sha256'] ?? ''));
        $expectedSize = $document['size_bytes'] ?? null;

        if (!is_string($documentId) || !in_array($documentId, $manifest['collections']['official_instruments'], true)
            || !is_string($relativePath) || !is_int($expectedSize) || $expectedSize <= 0
            || preg_match('/\\A[a-f0-9]{64}\\z/', $expected) !== 1
            || ($document['media_type'] ?? null) !== 'application/pdf') {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $segments = explode('/', str_replace('\\\\', '/', $relativePath));
        if (count($segments) < 2 || $segments[0] !== 'official'
            || in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $catalogRoot = realpath(resource_path('regulatory-catalog'));
        if ($catalogRoot === false || !is_dir($catalogRoot)) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $candidate = $catalogRoot;
        foreach ($segments as $segment) {
            $candidate .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($candidate)) {
                throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
            }
        }

        $resolvedPath = realpath($candidate);
        if ($resolvedPath === false || !str_starts_with($resolvedPath, $catalogRoot . DIRECTORY_SEPARATOR)
            || !is_file($resolvedPath) || !is_readable($resolvedPath)
            || filesize($resolvedPath) !== $expectedSize) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $actual = hash_file('sha256', $resolvedPath);
        if (!is_string($actual) || !hash_equals($expected, strtolower($actual))) {
            throw new RuntimeException('SHA-256 byte aktual artefak CP tidak cocok dengan checksum tepercaya.');
        }

        return strtolower($actual);
    }
}
