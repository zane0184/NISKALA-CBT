<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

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

        if (! is_array($notes)) {
            return [];
        }

        return array_values(array_map(function (array $entry) use ($teacherUserId): array {
            // Older PKG records did not carry a dedicated package identifier.
            // Derive a stable read-time identifier without rewriting legacy JSON.
            if (($entry['entry_type'] ?? null) === 'PKG' && blank($entry['pkg_id'] ?? null)) {
                $legacyKey = (string) ($entry['id'] ?? ($entry['created_at'] ?? json_encode($entry)));
                $entry['pkg_id'] = 'legacy-'.substr(hash('sha256', $teacherUserId.'|'.$legacyKey), 0, 40);
            }

            return $entry;
        }, array_filter($notes, 'is_array')));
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

        $notes = self::forTeacher($teacherUserId);
        $notes[] = $entry;
        self::persist($teacherUserId, $notes);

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
        $entry = self::append($teacherUserId, 'KAMAD', $authorName, $note, $followUp, $academicYearId);
        $notes = self::forTeacher($teacherUserId);
        $index = array_key_last($notes);

        if ($index === null) {
            throw new \RuntimeException('Penilaian PKG gagal disimpan.');
        }

        $notes[$index]['entry_type'] = 'PKG';
        $notes[$index]['pkg_id'] = (string) Str::uuid();
        $notes[$index]['academic_year_id'] = $academicYearId;
        $notes[$index]['pkg_assessment'] = $assessment;
        $notes[$index]['verification_status'] = 'Belum Diverifikasi';
        $notes[$index]['verified_pkg_id'] = null;
        $notes[$index]['verified_by'] = null;
        $notes[$index]['verified_at'] = null;
        self::persist($teacherUserId, $notes);

        return $notes[$index];
    }

    public static function updateEntry(string $teacherUserId, string $entryId, array $attributes): ?array
    {
        $notes = self::forTeacher($teacherUserId);
        foreach ($notes as $index => $entry) {
            if ((string) ($entry['id'] ?? '') !== $entryId) {
                continue;
            }

            $notes[$index] = array_merge($entry, $attributes);
            self::persist($teacherUserId, $notes);

            return $notes[$index];
        }

        return null;
    }

    public static function verifyPkg(
        string $teacherUserId,
        string $pkgId,
        string $verificationStatus,
        string $verifiedBy,
        ?string $verifiedAt = null
    ): ?array {
        $notes = self::forTeacher($teacherUserId);
        foreach ($notes as $index => $entry) {
            if (($entry['entry_type'] ?? null) !== 'PKG'
                || ! hash_equals((string) ($entry['pkg_id'] ?? ''), $pkgId)) {
                continue;
            }

            $notes[$index]['verified_pkg_id'] = $pkgId;
            $notes[$index]['verification_status'] = $verificationStatus;
            $notes[$index]['verified_by'] = trim(strip_tags($verifiedBy));
            $notes[$index]['verified_at'] = $verifiedAt ?: now(self::TIMEZONE)->toIso8601String();
            self::persist($teacherUserId, $notes);

            return $notes[$index];
        }

        return null;
    }

    private static function persist(string $teacherUserId, array $notes): void
    {
        $encoded = json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (! Storage::disk('local')->put(self::path($teacherUserId), $encoded)) {
            throw new \RuntimeException('Catatan pembinaan gagal disimpan.');
        }
    }

    private static function path(string $teacherUserId): string
    {
        abort_unless((bool) preg_match('/^[A-Za-z0-9-]{1,64}$/', $teacherUserId), 404);

        return 'supervision/teacher-'.$teacherUserId.'.json';
    }
}
