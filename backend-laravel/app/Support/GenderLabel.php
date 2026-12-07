<?php

namespace App\\Support;

final class GenderLabel
{
    public static function shortLabel(?string $value): ?string
    {
        return match (self::normalize($value)) {
            'm', 'l', 'male', 'laki-laki' => 'L',
            'f', 'p', 'female', 'perempuan' => 'P',
            default => null,
        };
    }

    public static function fullLabel(?string $value): ?string
    {
        return match (self::shortLabel($value)) {
            'L' => 'Laki-laki',
            'P' => 'Perempuan',
            default => null,
        };
    }

    private static function normalize(?string $value): string
    {
        $normalized = mb_strtolower(trim((string) $value));
        $normalized = preg_replace('/[\\s_]+/u', '-', $normalized) ?? $normalized;

        return preg_replace('/-+/u', '-', $normalized) ?? $normalized;
    }
}
