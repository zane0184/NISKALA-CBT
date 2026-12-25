<?php

namespace App\\Services\\Curriculum;

use App\\Models\\CurriculumReferenceSource;
use RuntimeException;

class OfficialCpArtifactVerifier
{
    /**
     * Verify the stored bytes against an independently provisioned trusted manifest.
     *
     * Manifest format (CURRICULUM_CP_TRUSTED_MANIFEST):
     * {
     *   "issuer|document_number|document_version": {
     *     "sha256": "<64-hex>",
     *     "archive_path": "curriculum/official-cp/package.zip"
     *   }
     * }
     *
     * The manifest is deployment configuration, never read from the source row.
     */
    public function verify(CurriculumReferenceSource $source): string
    {
        if ($source->verification_status !== 'ARTIFACT_CHECKSUM_VERIFIED') {
            throw new RuntimeException('Sumber CP belum berstatus ARTIFACT_CHECKSUM_VERIFIED.');
        }

        $manifestJson = env('CURRICULUM_CP_TRUSTED_MANIFEST');
        if (!is_string($manifestJson) || trim($manifestJson) === '') {
            throw new RuntimeException('Trusted CP artifact manifest belum dikonfigurasi.');
        }

        try {
            $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\\JsonException $exception) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.', 0, $exception);
        }

        if (!is_array($manifest)) {
            throw new RuntimeException('Trusted CP artifact manifest tidak valid.');
        }

        $identity = implode('|', [
            (string) $source->issuer,
            (string) $source->document_number,
            (string) $source->document_version,
        ]);
        $trusted = $manifest[$identity] ?? null;

        if (!is_array($trusted)
            || !isset($trusted['sha256'], $trusted['archive_path'])
            || !is_string($trusted['sha256'])
            || !is_string($trusted['archive_path'])) {
            throw new RuntimeException('Identitas, versi, atau provenance CP tidak memiliki entri manifest tepercaya.');
        }

        $expected = strtolower(trim($trusted['sha256']));
        if (preg_match('/\\A[a-f0-9]{64}\\z/', $expected) !== 1) {
            throw new RuntimeException('Checksum tepercaya harus berupa 64 karakter hexadecimal.');
        }

        $archivePath = (string) $source->archive_path;
        if ($archivePath === '' || $archivePath !== $trusted['archive_path']) {
            throw new RuntimeException('Lokasi artefak tidak cocok dengan provenance manifest tepercaya.');
        }

        $path = str_starts_with($archivePath, DIRECTORY_SEPARATOR)
            ? $archivePath
            : storage_path('app/' . ltrim($archivePath, '/\\'));

        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Artefak CP harus berupa file reguler yang tersedia dan dapat dibaca.');
        }

        $actual = hash_file('sha256', $path);
        if (!is_string($actual) || !hash_equals($expected, strtolower($actual))) {
            throw new RuntimeException('SHA-256 byte aktual artefak CP tidak cocok dengan checksum tepercaya.');
        }

        return strtolower($actual);
    }
}
