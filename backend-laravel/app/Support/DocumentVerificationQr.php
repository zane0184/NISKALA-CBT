<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

final class DocumentVerificationQr
{
    private const DATA = [1 => 19, 2 => 34, 3 => 55, 4 => 80, 5 => 108, 6 => 136];
    private const ECC = [1 => 7, 2 => 10, 3 => 15, 4 => 20, 5 => 26, 6 => 18];

    public static function signUrl(array $payload): string
    {
        $role = (string) ($payload['r'] ?? $payload['role'] ?? 'K');
        $metadata = [
            'role' => in_array($role, ['Pengawas Madrasah'], true) ? 'Pengawas Madrasah' : (in_array($role, ['P', 'Pengawas / Proktor'], true) ? 'Pengawas / Proktor' : (in_array($role, ['G', 'Guru Mata Pelajaran'], true) ? 'Guru Mata Pelajaran' : 'Kepala Madrasah')),
            'signer_name' => self::clean($payload['s'] ?? $payload['signer_name'] ?? $payload['n'] ?? $payload['signer'] ?? '-'),
            'signer_nip' => self::clean($payload['i'] ?? $payload['signer_nip'] ?? '-'),
            'school_name' => self::clean($payload['school_name'] ?? $payload['school'] ?? '-'),
            'timezone' => self::clean($payload['timezone'] ?? 'Asia/Jakarta'),
            'timezone_label' => self::clean($payload['timezone_label'] ?? 'WIB'),
            'document_type' => self::clean($payload['d'] ?? $payload['document_type'] ?? $payload['type'] ?? 'Laporan Penilaian'),
            'exam_title' => self::clean($payload['u'] ?? $payload['exam_title'] ?? '-'),
            'subject_name' => self::clean($payload['m'] ?? $payload['subject_name'] ?? '-'),
            'class_name' => self::clean($payload['k'] ?? $payload['class_name'] ?? '-'),
            'issued_at' => (string) ($payload['t'] ?? $payload['issued_at'] ?? now()->timestamp),
        ];

        $id = bin2hex(random_bytes(16));
        $signature = self::idSignature($id);
        $metadata['verification_code'] = strtoupper($signature);
        $stored = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (! Storage::disk('local')->put("qr-verifications/{$id}.json", $stored)) {
            throw new InvalidArgumentException('Unable to persist document verification metadata.');
        }

        return url('/v/'.$id.'.'.$signature);
    }

    private static function clean(mixed $value): string
    {
        $value = trim(strip_tags((string) $value));
        return $value === '' ? '-' : $value;
    }

    private static function idSignature(string $id): string
    {
        return substr(hash_hmac('sha256', $id, (string) config('app.key')), 0, 16);
    }

    private static function shortSignature(string $payload): string
    {
        return rtrim(strtr(base64_encode(substr(hash_hmac('sha256', $payload, (string) config('app.key'), true), 0, 10)), '+/', '-_'), '=');
    }

    public static function verify(string $payload, string $sig = ''): ?array
    {
        if ($sig === '' && preg_match('/^([a-f0-9]{32})\.([a-f0-9]{16})$/i', $payload, $matches)) {
            $id = strtolower($matches[1]);
            $signature = strtolower($matches[2]);

            // Authenticate the opaque identifier before touching local storage.
            if (! hash_equals(self::idSignature($id), $signature)) return null;

            $path = "qr-verifications/{$id}.json";
            if (! Storage::disk('local')->exists($path)) return null;

            try {
                $metadata = json_decode(Storage::disk('local')->get($path), true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }

            if (! is_array($metadata)) return null;
            foreach (['role', 'signer_name', 'signer_nip', 'document_type', 'exam_title', 'subject_name', 'class_name', 'issued_at', 'verification_code'] as $key) {
                if (! array_key_exists($key, $metadata) || ! is_scalar($metadata[$key])) return null;
            }

            return $metadata;
        }

        // Backward compatibility with previously issued compact, self-contained tokens.
        if ($sig === '' && preg_match('/^([A-Za-z0-9_-]{1,256})\.([A-Za-z0-9_-]{14})$/', $payload, $matches)
            && hash_equals(self::shortSignature($matches[1]), $matches[2])) {
            $compressed = base64_decode(strtr($matches[1], '-_', '+/').str_repeat('=', (4 - strlen($matches[1]) % 4) % 4), true);
            $json = $compressed === false ? false : @gzinflate($compressed);
            if (! is_string($json)) return null;

            try {
                $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
                if (! is_array($data) || ! isset($data['r'], $data['i'], $data['d'], $data['u'], $data['m'], $data['k'], $data['t'])
                    || (! isset($data['s']) && ! isset($data['n']))) return null;
                $roleCode = (string) $data['r'];
                if (! in_array($roleCode, ['G', 'K'], true)) return null;

                return [
                    'role' => $roleCode === 'G' ? 'Guru Mata Pelajaran' : 'Kepala Madrasah',
                    'signer_name' => (string) ($data['s'] ?? $data['n']),
                    'signer_nip' => (string) $data['i'],
                    'document_type' => $data['d'],
                    'exam_title' => $data['u'],
                    'subject_name' => $data['m'],
                    'class_name' => $data['k'],
                    'issued_at' => $data['t'],
                    'verification_code' => strtoupper($matches[2]),
                    'r' => $roleCode, 't' => $data['d'], 'd' => $data['t'],
                ];
            } catch (\JsonException) {
                return null;
            }
        }

        // Backward compatibility with the original full SHA-256 query signature.
        if ($payload === '' || strlen($payload) > 2048 || ! preg_match('/^[A-Za-z0-9_-]+$/', $payload)
            || ! preg_match('/^[A-Za-z0-9_-]{43}$/', $sig)) return null;
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, (string) config('app.key'), true)), '+/', '-_'), '=');
        if (! hash_equals($expected, $sig)) return null;
        $compressed = base64_decode(strtr($payload, '-_', '+/').str_repeat('=', (4 - strlen($payload) % 4) % 4), true);
        $json = $compressed === false ? false : @gzinflate($compressed);
        if (! is_string($json)) return null;

        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            return is_array($data) ? $data : null;
        } catch (\JsonException) {
            return null;
        }
    }

    public static function svg(string $text, int $points = 88): string
    {
        if (strlen($text) > 125) {
            $path = parse_url($text, PHP_URL_PATH);
            $text = is_string($path) && $path !== '' ? $path : '/v/verification';
        }
        $matrix = self::encode($text);
        $n = count($matrix);
        $path = '';
        foreach ($matrix as $y => $row) foreach ($row as $x => $dark) {
            if ($dark) $path .= 'M'.($x + 4).','.($y + 4).'h1v1h-1z';
        }
        $size = $n + 8;
        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$points.'pt" height="'.$points.'pt" viewBox="0 0 '.$size.' '.$size.'" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="'.$path.'" fill="#000"/></svg>';
    }

    public static function dataUri(string $text, int $points = 88, int $pixels = 240): string
    {
        if (! extension_loaded('gd') || ! function_exists('imagecreatetruecolor')) {
            return 'data:image/svg+xml;base64,'.base64_encode(self::svg($text, $points));
        }

        if (strlen($text) > 125) {
            $path = parse_url($text, PHP_URL_PATH);
            $text = is_string($path) && $path !== '' ? $path : '/v/verification';
        }

        $matrix = self::encode($text);
        $modules = count($matrix) + 8;
        $pixels = max(1, $pixels);
        $image = imagecreatetruecolor($pixels, $pixels);
        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);
        imagefill($image, 0, 0, $white);

        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                if (! $dark) {
                    continue;
                }

                $left = (int) floor(($x + 4) * $pixels / $modules);
                $top = (int) floor(($y + 4) * $pixels / $modules);
                $right = (int) ceil(($x + 5) * $pixels / $modules) - 1;
                $bottom = (int) ceil(($y + 5) * $pixels / $modules) - 1;
                imagefilledrectangle($image, $left, $top, $right, $bottom, $black);
            }
        }

        ob_start();
        imagepng($image);
        $pngBinary = ob_get_clean();
        imagedestroy($image);

        if (! is_string($pngBinary) || $pngBinary === '') {
            return 'data:image/svg+xml;base64,'.base64_encode(self::svg($text, $points));
        }

        return 'data:image/png;base64,'.base64_encode($pngBinary);
    }

    private static function encode(string $text): array
    {
        $length = strlen($text); $version = null;
        foreach (self::DATA as $v => $capacity) if ($length <= $capacity - 2) { $version = $v; break; }
        if ($version === null) throw new InvalidArgumentException('Verification URL exceeds QR version 6-L capacity.');
        $bits = [0, 1, 0, 0]; self::appendBits($bits, $length, 8);
        for ($i = 0; $i < $length; $i++) self::appendBits($bits, ord($text[$i]), 8);
        $maxBits = self::DATA[$version] * 8;
        for ($i = 0; $i < min(4, $maxBits - count($bits)); $i++) $bits[] = 0;
        while (count($bits) % 8) $bits[] = 0;
        $data = [];
        for ($i = 0; $i < count($bits); $i += 8) { $byte = 0; for ($j = 0; $j < 8; $j++) $byte = ($byte << 1) | $bits[$i + $j]; $data[] = $byte; }
        for ($pad = 0; count($data) < self::DATA[$version]; $pad++) $data[] = $pad % 2 ? 0x11 : 0xEC;
        $blocks = $version === 6 ? [array_slice($data, 0, 68), array_slice($data, 68, 68)] : [$data];
        $ecc = array_map(fn ($block) => self::reedSolomon($block, self::ECC[$version]), $blocks); $words = [];
        for ($i = 0; $i < max(array_map('count', $blocks)); $i++) foreach ($blocks as $block) if (isset($block[$i])) $words[] = $block[$i];
        for ($i = 0; $i < self::ECC[$version]; $i++) foreach ($ecc as $block) $words[] = $block[$i];
        $n = 17 + 4 * $version; $base = array_fill(0, $n, array_fill(0, $n, null));
        self::finder($base, 0, 0); self::finder($base, $n - 7, 0); self::finder($base, 0, $n - 7);
        for ($i = 8; $i < $n - 8; $i++) { if ($base[6][$i] === null) $base[6][$i] = $i % 2 === 0; if ($base[$i][6] === null) $base[$i][6] = $i % 2 === 0; }
        if ($version >= 2) foreach ([6, $n - 7] as $cy) foreach ([6, $n - 7] as $cx) {
            if ($base[$cy][$cx] !== null) continue;
            for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $base[$cy + $dy][$cx + $dx] = max(abs($dx), abs($dy)) !== 1;
        }
        for ($i = 0; $i < 9; $i++) if ($i !== 6) { $base[8][$i] = false; $base[$i][8] = false; }
        for ($i = 0; $i < 8; $i++) { $base[8][$n - 1 - $i] = false; $base[$n - 1 - $i][8] = false; }
        $base[$n - 8][8] = true; $stream = []; foreach ($words as $word) self::appendBits($stream, $word, 8); $bit = 0;
        for ($right = $n - 1; $right >= 1; $right -= 2) { if ($right === 6) $right--; $up = ((($right + 1) & 2) === 0);
            for ($v = 0; $v < $n; $v++) { $y = $up ? $n - 1 - $v : $v; for ($j = 0; $j < 2; $j++) { $x = $right - $j; if ($base[$y][$x] !== null) continue; $base[$y][$x] = $bit < count($stream) ? (bool) $stream[$bit++] : false; } }
        }
        $best = null; $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) { $candidate = $base;
            for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) if (!self::functionCell($x, $y, $n, $version) && self::mask($mask, $x, $y)) $candidate[$y][$x] = !$candidate[$y][$x];
            self::format($candidate, $mask); $score = self::penalty($candidate); if ($score < $bestScore) { $bestScore = $score; $best = $candidate; }
        }
        return $best;
    }
    private static function appendBits(array &$bits, int $value, int $count): void { for ($i = $count - 1; $i >= 0; $i--) $bits[] = ($value >> $i) & 1; }
    private static function finder(array &$m, int $left, int $top): void { $n = count($m); for ($dy = -1; $dy <= 7; $dy++) for ($dx = -1; $dx <= 7; $dx++) { $x = $left + $dx; $y = $top + $dy; if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) continue; $m[$y][$x] = ($dx >= 0 && $dx <= 6 && ($dy === 0 || $dy === 6)) || ($dy >= 0 && $dy <= 6 && ($dx === 0 || $dx === 6)) || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4); } }
    private static function multiply(int $x, int $y): int { $z = 0; for ($i = 7; $i >= 0; $i--) { $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF; if (($y >> $i) & 1) $z ^= $x; } return $z; }
    private static function power(int $power): int { $value = 1; for ($i = 0; $i < $power; $i++) $value = self::multiply($value, 2); return $value; }
    private static function reedSolomon(array $data, int $degree): array { $generator = [1]; for ($i = 0; $i < $degree; $i++) { $next = array_fill(0, count($generator) + 1, 0); foreach ($generator as $j => $coef) { $next[$j] ^= $coef; $next[$j + 1] ^= self::multiply($coef, self::power($i)); } $generator = $next; } $result = array_merge($data, array_fill(0, $degree, 0)); foreach ($data as $i => $_) { $factor = $result[$i]; if ($factor) for ($j = 0; $j < count($generator); $j++) $result[$i + $j] ^= self::multiply($generator[$j], $factor); } return array_slice($result, -$degree); }
    private static function mask(int $m, int $x, int $y): bool { return match ($m) { 0 => ($x + $y) % 2 === 0, 1 => $y % 2 === 0, 2 => $x % 3 === 0, 3 => ($x + $y) % 3 === 0, 4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0, 5 => (($x * $y) % 2 + ($x * $y) % 3) === 0, 6 => ((($x * $y) % 2 + ($x * $y) % 3) % 2) === 0, default => ((($x + $y) % 2 + ($x * $y) % 3) % 2) === 0 }; }
    private static function functionCell(int $x, int $y, int $n, int $version): bool { if (($x < 9 && $y < 9) || ($x >= $n - 8 && $y < 9) || ($x < 9 && $y >= $n - 8)) return true; if ($x === 6 || $y === 6) return true; if ($version >= 2) foreach ([6, $n - 7] as $cx) foreach ([6, $n - 7] as $cy) { if (($cx === 6 && $cy === 6) || ($cx === $n - 7 && $cy === 6) || ($cx === 6 && $cy === $n - 7)) continue; if (abs($x - $cx) <= 2 && abs($y - $cy) <= 2) return true; } return false; }
    private static function format(array &$m, int $mask): void { $data = (1 << 3) | $mask; $rem = $data; for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537); $bits = (($data << 10) | $rem) ^ 0x5412; $n = count($m); for ($i = 0; $i <= 5; $i++) $m[$i][8] = (bool) (($bits >> $i) & 1); $m[7][8] = (bool) (($bits >> 6) & 1); $m[8][8] = (bool) (($bits >> 7) & 1); $m[8][7] = (bool) (($bits >> 8) & 1); for ($i = 9; $i < 15; $i++) $m[8][14 - $i] = (bool) (($bits >> $i) & 1); for ($i = 0; $i < 8; $i++) $m[8][$n - 1 - $i] = (bool) (($bits >> $i) & 1); for ($i = 8; $i < 15; $i++) $m[$n - 15 + $i][8] = (bool) (($bits >> $i) & 1); $m[$n - 8][8] = true; }
    private static function penalty(array $m): int { $n = count($m); $score = 0; $lines = $m; for ($x = 0; $x < $n; $x++) $lines[] = array_column($m, $x); foreach ($lines as $line) { $run = 1; for ($i = 1; $i < $n; $i++) { if ($line[$i] === $line[$i - 1]) { $run++; if ($run === 5) $score += 3; elseif ($run > 5) $score++; } else $run = 1; } $s = implode('', array_map(fn ($v) => $v ? '1' : '0', $line)); $score += (substr_count($s, '10111010000') + substr_count($s, '00001011101')) * 40; } for ($y = 0; $y < $n - 1; $y++) for ($x = 0; $x < $n - 1; $x++) { $v = $m[$y][$x]; if ($m[$y][$x + 1] === $v && $m[$y + 1][$x] === $v && $m[$y + 1][$x + 1] === $v) $score += 3; } $dark = 0; foreach ($m as $row) foreach ($row as $v) if ($v) $dark++; $score += intdiv(abs($dark * 20 - $n * $n * 10), $n * $n) * 10; return $score; }
}
