<?php

declare(strict_types=1);

namespace App\\Services\\Curriculum;

use App\\Models\\CurriculumReferenceSource;

final class VerifiedCurriculumReferenceDocument
{
    /** Return a private local PDF only when its persisted SHA-256 still matches. */
    public function resolve(CurriculumReferenceSource $source): ?string
    {
        $relative = $source->archive_path;
        $checksum = strtolower((string) $source->checksum_sha256);
        if ($source->verification_status !== 'ARTIFACT_CHECKSUM_VERIFIED'
            || !is_string($relative) || trim($relative) === ''
            || preg_match('/\\A[a-f0-9]{64}\\z/', $checksum) !== 1
            || str_contains($relative, "\\0") || str_contains($relative, '\\\\')
            || str_starts_with($relative, '/') || preg_match('/\\A[A-Za-z]:/', $relative)) {
            return null;
        }

        $segments = explode('/', $relative);
        if (in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            return null;
        }

        $root = config('filesystems.disks.local.root');
        if (!is_string($root) || ($realRoot = realpath($root)) === false || !is_dir($realRoot)) {
            return null;
        }

        $candidate = $realRoot;
        foreach ($segments as $segment) {
            $candidate .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($candidate)) {
                return null;
            }
        }
        $realFile = realpath($candidate);
        if ($realFile === false || !str_starts_with($realFile, $realRoot.DIRECTORY_SEPARATOR)
            || !is_file($realFile) || !is_readable($realFile)) {
            return null;
        }

        $mime = (new \\finfo(FILEINFO_MIME_TYPE))->file($realFile);
        $actual = hash_file('sha256', $realFile);
        if ($mime !== 'application/pdf' || !is_string($actual) || !hash_equals($checksum, $actual)) {
            return null;
        }

        return $realFile;
    }
}
