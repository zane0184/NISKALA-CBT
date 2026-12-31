<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class RegulatoryCatalogManifest
{
    public static function assertVerified(array $manifest, string $repositoryRoot): void
    {
        if (($manifest['schema_version'] ?? null) !== 2
            || ($manifest['catalog_id'] ?? null) !== 'niskala-regulatory-catalog'
            || ($manifest['status'] ?? null) !== 'VERIFIED'
            || !is_array($manifest['documents'] ?? null)
            || $manifest['documents'] === []) {
            throw new RuntimeException('Regulatory catalog is not in a verifiable state.');
        }

        self::assertCollectionContract($manifest);
        self::assertUniqueIds($manifest['documents']);
        foreach ($manifest['documents'] as $document) {
            if (!is_array($document) || ($document['status'] ?? null) !== 'VERIFIED') {
                throw new RuntimeException('Regulatory document is not verified.');
            }
            self::verifyDocument($manifest, (string) ($document['id'] ?? ''), $repositoryRoot, null);
        }
    }

    /** Validate the declared 7 instrument / 2 reference collection contract without promoting manifest state. */
    public static function assertCollectionContract(array $manifest): void
    {
        if (!is_array($manifest['documents'] ?? null) || !is_array($manifest['collections'] ?? null)) {
            throw new RuntimeException('Regulatory catalog collections are invalid.');
        }

        $byId = [];
        foreach ($manifest['documents'] as $document) {
            if (!is_array($document) || !is_string($document['id'] ?? null)) {
                throw new RuntimeException('Regulatory catalog document entry is invalid.');
            }
            $byId[$document['id']] = $document['document_type'] ?? null;
        }

        foreach ([
            'official_instruments' => ['OFFICIAL_INSTRUMENT', 7],
            'official_references' => ['OFFICIAL_REFERENCE', 2],
        ] as $collection => [$expectedType, $expectedCount]) {
            $ids = $manifest['collections'][$collection] ?? null;
            if (!is_array($ids) || count($ids) !== $expectedCount
                || array_filter($ids, static fn ($id): bool => !is_string($id) || trim($id) === '') !== []
                || count($ids) !== count(array_unique($ids))) {
                throw new RuntimeException('Regulatory catalog collection cardinality is invalid.');
            }
            foreach ($ids as $id) {
                if (!is_string($id) || ($byId[$id] ?? null) !== $expectedType) {
                    throw new RuntimeException('Regulatory catalog collection membership is invalid.');
                }
            }
        }

        $declaredIds = array_merge($manifest['collections']['official_instruments'], $manifest['collections']['official_references']);
        if (count($byId) !== 9 || count($declaredIds) !== count(array_unique($declaredIds)) || array_diff(array_keys($byId), $declaredIds) !== [] || array_diff($declaredIds, array_keys($byId)) !== []) {
            throw new RuntimeException('Regulatory catalog collection coverage is invalid.');
        }
    }

    public static function verifyDocument(
        array $manifest,
        string $documentId,
        string $repositoryRoot,
        ?string $requiredType = 'OFFICIAL_INSTRUMENT'
    ): string {
        if (($manifest['schema_version'] ?? null) !== 2
            || ($manifest['catalog_id'] ?? null) !== 'niskala-regulatory-catalog'
            || !is_array($manifest['documents'] ?? null)
            || trim($documentId) === '') {
            throw new RuntimeException('Regulatory catalog contract is invalid.');
        }

        self::assertUniqueIds($manifest['documents']);
        if (array_key_exists('collections', $manifest)) {
            self::assertCollectionContract($manifest);
        }
        $matches = array_values(array_filter(
            $manifest['documents'],
            static fn ($entry): bool => is_array($entry) && ($entry['id'] ?? null) === $documentId
        ));
        if (count($matches) !== 1) {
            throw new RuntimeException('Regulatory document ID is missing or ambiguous.');
        }

        $document = $matches[0];
        $type = $document['document_type'] ?? null;
        if (!in_array($type, ['OFFICIAL_INSTRUMENT', 'OFFICIAL_REFERENCE'], true)
            || ($requiredType !== null && $type !== $requiredType)) {
            throw new RuntimeException('Regulatory document type is not eligible for this verification.');
        }

        if (($document['media_type'] ?? null) !== 'application/pdf'
            || !is_int($document['byte_size'] ?? null)
            || $document['byte_size'] <= 0
            || !is_string($document['sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/', $document['sha256']) !== 1) {
            throw new RuntimeException('Regulatory document byte metadata is invalid.');
        }

        $provenance = $document['provenance'] ?? null;
        $url = is_array($provenance) ? ($provenance['source_url'] ?? null) : null;
        $retrievedAt = is_array($provenance) ? ($provenance['retrieved_at'] ?? null) : null;
        $verifiedBy = is_array($provenance) ? ($provenance['verified_by'] ?? null) : null;
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || !is_string($retrievedAt) || trim($retrievedAt) === ''
            || !is_string($verifiedBy) || trim($verifiedBy) === '') {
            throw new RuntimeException('Regulatory document provenance is incomplete or invalid.');
        }
        try {
            $timestamp = new DateTimeImmutable($retrievedAt);
            if (!preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})\z/i', $retrievedAt)) {
                throw new RuntimeException('Timezone is required.');
            }
        } catch (Throwable) {
            throw new RuntimeException('Regulatory document retrieval timestamp is invalid.');
        }

        $relative = $document['path'] ?? null;
        if (!is_string($relative) || $relative === '' || str_contains($relative, "\0")
            || str_contains($relative, '\\') || str_starts_with($relative, '/')
            || preg_match('/\A[A-Za-z]:/', $relative)) {
            throw new RuntimeException('Regulatory document path is unsafe.');
        }
        $segments = explode('/', $relative);
        if (count($segments) < 2 || $segments[0] !== 'documents'
            || in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            throw new RuntimeException('Regulatory document path traversal is rejected.');
        }

        $catalogRoot = realpath(rtrim($repositoryRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'regulatory-catalog');
        if ($catalogRoot === false || !is_dir($catalogRoot)) {
            throw new RuntimeException('Regulatory catalog root is unavailable.');
        }
        $candidate = $catalogRoot;
        foreach ($segments as $segment) {
            $candidate .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($candidate)) {
                throw new RuntimeException('Symlink in regulatory document path is rejected.');
            }
        }
        $realFile = realpath($candidate);
        if ($realFile === false || !str_starts_with($realFile, $catalogRoot.DIRECTORY_SEPARATOR)
            || !is_file($realFile) || !is_readable($realFile)) {
            throw new RuntimeException('Regulatory document file is missing or unreadable.');
        }
        $actualSize = filesize($realFile);
        if (!is_int($actualSize) || $actualSize === 0 || $actualSize !== $document['byte_size']) {
            throw new RuntimeException('Regulatory document byte size mismatch.');
        }
        $actualHash = hash_file('sha256', $realFile);
        if (!is_string($actualHash) || !hash_equals($document['sha256'], $actualHash)) {
            throw new RuntimeException('Regulatory document SHA-256 mismatch.');
        }

        return $actualHash;
    }

    private static function assertUniqueIds(array $documents): void
    {
        $ids = [];
        foreach ($documents as $document) {
            if (!is_array($document) || !is_string($document['id'] ?? null) || trim($document['id']) === '') {
                throw new RuntimeException('Regulatory document ID is invalid.');
            }
            $ids[] = $document['id'];
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Duplicate regulatory document ID.');
        }
    }
}
