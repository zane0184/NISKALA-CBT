<?php

declare(strict_types=1);

namespace App\\Support;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class RegulatoryCatalogManifest
{
    public static function assertVerified(array $manifest, string $repositoryRoot): void
    {
        if (($manifest['schema_version'] ?? null) !== 1
            || ($manifest['status'] ?? null) !== 'VERIFIED'
            || !is_array($manifest['documents'] ?? null)
            || $manifest['documents'] === []) {
            throw new RuntimeException('Regulatory catalog is not in a verifiable state.');
        }

        $root = realpath($repositoryRoot);
        if ($root === false || !is_dir($root)) {
            throw new RuntimeException('Regulatory catalog repository root is unavailable.');
        }

        foreach ($manifest['documents'] as $document) {
            if (!is_array($document)
                || ($document['status'] ?? null) !== 'VERIFIED'
                || !is_string($document['path'] ?? null)
                || !is_int($document['byte_size'] ?? null)
                || $document['byte_size'] <= 0
                || !is_string($document['sha256'] ?? null)
                || !preg_match('/\\A[a-f0-9]{64}\\z/', $document['sha256'])) {
                throw new RuntimeException('Regulatory document metadata is incomplete or pending.');
            }

            $provenance = $document['provenance'] ?? null;
            if (!is_array($provenance)
                || !is_string($provenance['source_url'] ?? null)
                || filter_var($provenance['source_url'], FILTER_VALIDATE_URL) === false
                || strtolower((string) parse_url($provenance['source_url'], PHP_URL_SCHEME)) !== 'https'
                || !is_string($provenance['retrieved_at'] ?? null)
                || !is_string($provenance['verified_by'] ?? null)
                || trim($provenance['verified_by']) === '') {
                throw new RuntimeException('Regulatory document provenance is incomplete or invalid.');
            }

            try {
                new DateTimeImmutable($provenance['retrieved_at']);
            } catch (Throwable) {
                throw new RuntimeException('Regulatory document retrieval timestamp is invalid.');
            }

            $relativePath = $document['path'];
            if ($relativePath === ''
                || str_contains($relativePath, "\\0")
                || str_starts_with($relativePath, '/')
                || str_contains($relativePath, '\\\\')
                || preg_match('/\\A[A-Za-z]:/', $relativePath)) {
                throw new RuntimeException('Regulatory document path is unsafe.');
            }

            $segments = explode('/', $relativePath);
            if (in_array('', $segments, true)
                || in_array('.', $segments, true)
                || in_array('..', $segments, true)
                || ($segments[0] ?? null) !== 'resources'
                || ($segments[1] ?? null) !== 'regulatory-catalog'
                || ($segments[2] ?? null) !== 'documents') {
                throw new RuntimeException('Regulatory document path escapes the catalog directory.');
            }

            $candidate = $root;
            foreach ($segments as $segment) {
                $candidate .= DIRECTORY_SEPARATOR.$segment;
                if (is_link($candidate)) {
                    throw new RuntimeException('Symlinks are not permitted in regulatory document paths.');
                }
            }

            $realFile = realpath($candidate);
            $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            if ($realFile === false
                || !str_starts_with($realFile, $rootPrefix)
                || !is_file($realFile)) {
                throw new RuntimeException('Regulatory document file is missing or outside the repository.');
            }

            $actualSize = filesize($realFile);
            $actualHash = hash_file('sha256', $realFile);
            if ($actualSize !== $document['byte_size']
                || !is_string($actualHash)
                || !hash_equals($document['sha256'], $actualHash)) {
                throw new RuntimeException('Regulatory document byte size or SHA-256 does not match.');
            }
        }
    }
}
