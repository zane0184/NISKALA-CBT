<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SupervisionNotesStore
{
    private const TIMEZONE = 'Asia/Jakarta';

    public static function forTeacher(string $teacherUserId): array
    {
        $path = self::path($teacherUserId);
        if (! Storage::disk('local')->exists($path)) {
            return [];
        }

        try {
            $notes = json_decode(Storage::disk('local')->get($path), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return self::normalizeNotes($teacherUserId, $notes);
    }

    public static function append(
        string $teacherUserId,
        string $authorRole,
        string $authorName,
        string $note,
        ?string $followUp = null,
        ?string $academicYearId = null
    ): array {
        if (! in_array($authorRole, ['KAMAD', 'PENGAWAS_MADRASAH'], true)) {
            throw new InvalidArgumentException('Peran pencatat supervisi tidak valid.');
        }

        self::authorizeActor([$authorRole]);

        $note = trim(strip_tags($note));
        if ($teacherUserId === '' || $note === '') {
            throw new InvalidArgumentException('Guru dan catatan pembinaan wajib diisi.');
        }

        $entry = [
            'id' => (string) Str::uuid(),
            'author_role' => $authorRole,
            'author_name' => trim(strip_tags($authorName)),
            'teacher_user_id' => $teacherUserId,
            'note' => mb_substr($note, 0, 5000),
            'follow_up' => mb_substr(trim(strip_tags((string) $followUp)), 0, 5000),
            'academic_year_id' => $academicYearId,
            'created_at' => now(self::TIMEZONE)->toIso8601String(),
        ];

        self::mutate($teacherUserId, static function (array &$notes) use ($entry): void {
            $notes[] = $entry;
        });

        return $entry;
    }

    public static function appendPkgAssessment(
        string $teacherUserId,
        string $authorName,
        string $note,
        ?string $followUp,
        array $assessment,
        ?string $academicYearId = null
    ): array {
        self::authorizeActor(['KAMAD']);

        $note = trim(strip_tags($note));
        if ($teacherUserId === '' || $note === '') {
            throw new InvalidArgumentException('Guru dan catatan pembinaan wajib diisi.');
        }

        $entry = [
            'id' => (string) Str::uuid(),
            'author_role' => 'KAMAD',
            'author_name' => trim(strip_tags($authorName)),
            'teacher_user_id' => $teacherUserId,
            'note' => mb_substr($note, 0, 5000),
            'follow_up' => mb_substr(trim(strip_tags((string) $followUp)), 0, 5000),
            'academic_year_id' => $academicYearId,
            'created_at' => now(self::TIMEZONE)->toIso8601String(),
            'entry_type' => 'PKG',
            'pkg_id' => (string) Str::uuid(),
            'pkg_assessment' => $assessment,
            'verification_status' => 'Belum Diverifikasi',
            'verified_pkg_id' => null,
            'verified_by' => null,
            'verified_at' => null,
        ];

        self::mutate($teacherUserId, static function (array &$notes) use ($entry): void {
            $notes[] = $entry;
        });

        return $entry;
    }

    public static function updateEntry(string $teacherUserId, string $entryId, array $attributes): ?array
    {
        self::authorizeActor(['PENGAWAS_MADRASAH']);
        if (array_keys($attributes) !== ['supervision_status']
            || ! in_array($attributes['supervision_status'] ?? null, [
                'Memenuhi Standar', 'Perlu Pembinaan', 'Tindak Lanjut PKB', 'Terverifikasi Pengawas',
            ], true)) {
            throw new InvalidArgumentException('Perubahan catatan supervisi tidak valid.');
        }

        $updated = null;
        self::mutate($teacherUserId, static function (array &$notes) use ($entryId, $attributes, &$updated): void {
            foreach ($notes as $index => $entry) {
                if ((string) ($entry['id'] ?? '') !== $entryId) {
                    continue;
                }

                $notes[$index] = array_merge($entry, $attributes);
                $updated = $notes[$index];
                break;
            }
        });

        return $updated;
    }

    public static function verifyPkg(
        string $teacherUserId,
        string $pkgId,
        string $verificationStatus,
        string $verifiedBy,
        ?string $verifiedAt = null
    ): ?array {
        self::authorizeActor(['PENGAWAS_MADRASAH']);
        if ($verificationStatus !== 'Terverifikasi Pengawas' || trim($verifiedBy) === '') {
            throw new InvalidArgumentException('Status verifikasi PKG tidak valid.');
        }

        $verified = null;
        self::mutate($teacherUserId, static function (array &$notes) use (
            $pkgId, $verificationStatus, $verifiedBy, $verifiedAt, &$verified
        ): void {
            foreach ($notes as $index => $entry) {
                if (($entry['entry_type'] ?? null) !== 'PKG'
                    || ! hash_equals((string) ($entry['pkg_id'] ?? ''), $pkgId)) {
                    continue;
                }

                $notes[$index]['verified_pkg_id'] = $pkgId;
                $notes[$index]['verification_status'] = $verificationStatus;
                $notes[$index]['verified_by'] = trim(strip_tags($verifiedBy));
                $notes[$index]['verified_at'] = $verifiedAt ?: now(self::TIMEZONE)->toIso8601String();
                $verified = $notes[$index];
                break;
            }
        });

        return $verified;
    }

    /**
     * Execute a complete read-modify-write cycle under one stable per-teacher lock.
     *
     * @param callable(array&): void $callback
     */
    private static function mutate(string $teacherUserId, callable $callback): void
    {
        $relativePath = self::path($teacherUserId);
        $disk = Storage::disk('local');
        $absolutePath = $disk->path($relativePath);
        $directory = dirname($absolutePath);

        if (! is_dir($directory) && ! mkdir($directory, 0770, true) && ! is_dir($directory)) {
            throw new RuntimeException('Direktori catatan pembinaan gagal dibuat.');
        }

        $lock = fopen($absolutePath.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Lock catatan pembinaan gagal dibuka.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Lock catatan pembinaan gagal diperoleh.');
            }

            $notes = [];
            if (is_file($absolutePath)) {
                $contents = file_get_contents($absolutePath);
                if ($contents === false) {
                    throw new RuntimeException('Catatan pembinaan gagal dibaca.');
                }

                try {
                    $decoded = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
                } catch (\JsonException $exception) {
                    throw new RuntimeException('File catatan pembinaan berisi JSON rusak; mutasi dibatalkan.', 0, $exception);
                }

                if (! is_array($decoded) || ! array_is_list($decoded)) {
                    throw new RuntimeException('Struktur file catatan pembinaan tidak valid; mutasi dibatalkan.');
                }

                $notes = self::normalizeNotes($teacherUserId, $decoded);
            }

            $callback($notes);
            self::persist($absolutePath, $notes);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function persist(string $absolutePath, array $notes): void
    {
        $encoded = json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $directory = dirname($absolutePath);
        $temporaryPath = tempnam($directory, '.supervision-');

        if ($temporaryPath === false) {
            throw new RuntimeException('File sementara catatan pembinaan gagal dibuat.');
        }

        $handle = null;
        try {
            $handle = fopen($temporaryPath, 'wb');
            if ($handle === false) {
                throw new RuntimeException('File sementara catatan pembinaan gagal dibuka.');
            }

            $length = strlen($encoded);
            $written = 0;
            while ($written < $length) {
                $count = fwrite($handle, substr($encoded, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Catatan pembinaan gagal ditulis lengkap.');
                }
                $written += $count;
            }

            if (! fflush($handle)) {
                throw new RuntimeException('Catatan pembinaan gagal di-flush.');
            }
            if (function_exists('fsync') && ! fsync($handle)) {
                throw new RuntimeException('Catatan pembinaan gagal disinkronkan ke disk.');
            }

            fclose($handle);
            $handle = null;

            if (! @rename($temporaryPath, $absolutePath)) {
                throw new RuntimeException('Catatan pembinaan gagal dipublikasikan secara atomik.');
            }
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($temporaryPath);
            throw $exception;
        }
    }

    private static function normalizeNotes(string $teacherUserId, mixed $notes): array
    {
        if (! is_array($notes)) {
            return [];
        }

        return array_values(array_map(static function (array $entry) use ($teacherUserId): array {
            // Keep legacy identifiers stable without rewriting records on reads.
            if (($entry['entry_type'] ?? null) === 'PKG' && blank($entry['pkg_id'] ?? null)) {
                $legacyKey = (string) ($entry['id'] ?? ($entry['created_at'] ?? json_encode($entry)));
                $entry['pkg_id'] = 'legacy-'.substr(hash('sha256', $teacherUserId.'|'.$legacyKey), 0, 40);
            }

            return $entry;
        }, array_filter($notes, 'is_array')));
    }

    private static function authorizeActor(array $allowedRoles): void
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->hasExactlyOneOfRoles($allowedRoles) && $actor->hasPermission('executive.dashboard'), 403);
    }

    private static function path(string $teacherUserId): string
    {
        abort_unless((bool) preg_match('/^[A-Za-z0-9-]{1,64}$/', $teacherUserId), 404);

        return 'supervision/teacher-'.$teacherUserId.'.json';
    }
}
