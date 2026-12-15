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

        return is_array($notes) ? array_values(array_filter($notes, 'is_array')) : [];
    }

    public static function append(
        string $teacherUserId,
        string $authorRole,
        string $authorName,
        string $note,
        ?string $followUp = null,
        string $supervisionStatus = 'Memenuhi Standar'
    ): array {
        if (! in_array($authorRole, ['KAMAD', 'PENGAWAS_MADRASAH'], true)) {
            throw new InvalidArgumentException('Peran pencatat supervisi tidak valid.');
        }

        $note = trim(strip_tags($note));
        if ($teacherUserId === '' || $note === '') {
            throw new InvalidArgumentException('Guru dan catatan pembinaan wajib diisi.');
        }

        if (! in_array($supervisionStatus, ['Memenuhi Standar', 'Perlu Pembinaan', 'Tindak Lanjut PKB'], true)) {
            throw new InvalidArgumentException('Status supervisi tidak valid.');
        }

        $entry = [
            'id' => (string) Str::uuid(),
            'author_role' => $authorRole,
            'author_name' => trim(strip_tags($authorName)),
            'teacher_user_id' => $teacherUserId,
            'note' => mb_substr($note, 0, 5000),
            'follow_up' => mb_substr(trim(strip_tags((string) $followUp)), 0, 5000),
            'supervision_status' => $supervisionStatus,
            'created_at' => now(self::TIMEZONE)->toIso8601String(),
        ];

        $notes = self::forTeacher($teacherUserId);
        $notes[] = $entry;
        $encoded = json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (! Storage::disk('local')->put(self::path($teacherUserId), $encoded)) {
            throw new \RuntimeException('Catatan pembinaan gagal disimpan.');
        }

        return $entry;
    }

    private static function path(string $teacherUserId): string
    {
        abort_unless((bool) preg_match('/^[A-Za-z0-9-]{1,64}$/', $teacherUserId), 404);

        return 'supervision/teacher-'.$teacherUserId.'.json';
    }
}
