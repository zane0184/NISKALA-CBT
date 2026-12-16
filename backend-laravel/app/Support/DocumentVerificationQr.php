<?php

namespace App\Support;

use App\Models\SchoolProfile;
use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

final class DocumentVerificationQr
{
    private static array $issuedVerificationIds = [];
    private const DATA_CODEWORDS_H = [1 => 9, 2 => 16, 3 => 26, 4 => 36, 5 => 46, 6 => 60, 7 => 66, 8 => 86, 9 => 100, 10 => 122, 11 => 140, 12 => 158];
    private const DATA_CODEWORDS_Q = [1 => 13, 2 => 22, 3 => 34, 4 => 48, 5 => 62, 6 => 76, 7 => 88, 8 => 110, 9 => 132, 10 => 154, 11 => 180, 12 => 206];
    private const ECC_PER_BLOCK_H = [1 => 17, 2 => 28, 3 => 22, 4 => 16, 5 => 22, 6 => 28, 7 => 26, 8 => 26, 9 => 24, 10 => 28, 11 => 24, 12 => 28];
    private const BLOCK_COUNT_H = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 4, 6 => 4, 7 => 5, 8 => 6, 9 => 8, 10 => 8, 11 => 11, 12 => 11];
    private const ECC_PER_BLOCK_Q = [1 => 13, 2 => 22, 3 => 18, 4 => 26, 5 => 18, 6 => 24, 7 => 18, 8 => 22, 9 => 20, 10 => 24, 11 => 28, 12 => 26];
    private const BLOCK_COUNT_Q = [1 => 1, 2 => 1, 3 => 2, 4 => 2, 5 => 4, 6 => 4, 7 => 6, 8 => 6, 9 => 8, 10 => 8, 11 => 8, 12 => 10];
    private const ALIGNMENT_CENTERS = [2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50], 11 => [6, 30, 54], 12 => [6, 32, 58]];

    public static function attachPdfSha256(array $verificationIds, string $pdfBinary): string
    {
        $sha256 = hash('sha256', $pdfBinary);
        if ($verificationIds === []) {
            $verificationIds = array_slice(self::$issuedVerificationIds, -2);
            if ($verificationIds === [] && preg_match_all('/([a-f0-9]{10})\.[a-f0-9]{16}/', $pdfBinary, $matches)) {
                $verificationIds = $matches[1];
            }
        }
        self::$issuedVerificationIds = [];

        foreach (array_unique($verificationIds) as $id) {
            if (! is_string($id) || ! preg_match('/^[a-f0-9]{10}$/', $id)) continue;
            $path = "qr-verifications/{$id}.json";
            if (! Storage::disk('local')->exists($path)) continue;
            try {
                $metadata = json_decode(Storage::disk('local')->get($path), true, 16, JSON_THROW_ON_ERROR);
                if (! is_array($metadata)) continue;
                $metadata['pdf_sha256'] = $sha256;
                $metadata['pdf_size'] = strlen($pdfBinary);
                Storage::disk('local')->put($path, json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } catch (\JsonException) {
                continue;
            }
        }

        return $sha256;
    }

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

        $id = bin2hex(random_bytes(5));
        self::$issuedVerificationIds[] = $id;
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
        if ($sig === '' && preg_match('/^([a-z0-9]{8,36})\.([0-9a-f]{16}|[0-9a-f]{64})$/', $payload, $matches)) {
            $id = $matches[1];
            $signature = $matches[2];
            $expected = strlen($signature) === 16
                ? self::idSignature($id)
                : hash_hmac('sha256', $id, (string) config('app.key'));

            // Authenticate the canonical lowercase identifier before touching local storage.
            if (! hash_equals($expected, $signature)) return null;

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

    public static function svg(string $text, int $points = 88, string $ecc = 'Q'): string
    {
        $matrix = self::encode($text, $ecc);
        $n = count($matrix);
        $path = '';
        foreach ($matrix as $y => $row) foreach ($row as $x => $dark) {
            if ($dark) $path .= 'M'.($x + 4).','.($y + 4).'h1v1h-1z';
        }
        $size = $n + 8;
        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$points.'pt" height="'.$points.'pt" viewBox="0 0 '.$size.' '.$size.'" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="'.$path.'" fill="#000"/></svg>';
    }

    public static function dataUri(string $text, int $points = 88, int $pixels = 300, string $ecc = 'Q'): string
    {
        if (! extension_loaded('gd') || ! function_exists('imagecreatetruecolor')) {
            return 'data:image/svg+xml;base64,'.base64_encode(self::svg($text, $points, $ecc));
        }

        $matrix = self::encode($text, $ecc);
        $matrixSize = count($matrix);
        $quietZone = 4;
        $moduleSize = max(6, (int) floor(320 / $matrixSize));
        $pixels = ($matrixSize + 2 * $quietZone) * $moduleSize;
        $image = imagecreatetruecolor($pixels, $pixels);
        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);
        imagefill($image, 0, 0, $white);

        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                if (! $dark) continue;
                $left = ($x + $quietZone) * $moduleSize;
                $top = ($y + $quietZone) * $moduleSize;
                $right = $left + $moduleSize - 1;
                $bottom = $top + $moduleSize - 1;
                imagefilledrectangle($image, $left, $top, $right, $bottom, $black);
            }
        }

        self::overlayMadrasahLogo($image, $pixels);

        ob_start();
        imagepng($image);
        $pngBinary = ob_get_clean();
        imagedestroy($image);

        if (! is_string($pngBinary) || $pngBinary === '') {
            return 'data:image/svg+xml;base64,'.base64_encode(self::svg($text, $points, $ecc));
        }

        return 'data:image/png;base64,'.base64_encode($pngBinary);
    }

    private static function overlayMadrasahLogo($image, int $pixels): void
    {
        if (! function_exists('imagecreatefromstring')) return;

        try {
            $logoBinary = self::madrasahLogoContents();
            if (! is_string($logoBinary) || $logoBinary === '') return;
            $logo = @imagecreatefromstring($logoBinary);
            if ($logo === false) return;

            $sourceWidth = imagesx($logo);
            $sourceHeight = imagesy($logo);
            if ($sourceWidth < 1 || $sourceHeight < 1) {
                imagedestroy($logo);
                return;
            }

            $boxSize = max(1, (int) round($pixels * 0.18));
            $center = intdiv($pixels, 2);
            $boxLeft = $center - intdiv($boxSize, 2);
            $boxTop = $center - intdiv($boxSize, 2);
            $white = imagecolorallocate($image, 255, 255, 255);
            $border = imagecolorallocate($image, 203, 213, 225);
            imagefilledrectangle($image, $boxLeft, $boxTop, $boxLeft + $boxSize - 1, $boxTop + $boxSize - 1, $white);
            imagerectangle($image, $boxLeft, $boxTop, $boxLeft + $boxSize - 1, $boxTop + $boxSize - 1, $border);

            $logoMax = max(1, (int) round($pixels * 0.15));
            $scale = min($logoMax / $sourceWidth, $logoMax / $sourceHeight);
            $targetWidth = max(1, (int) round($sourceWidth * $scale));
            $targetHeight = max(1, (int) round($sourceHeight * $scale));
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 255, 255, 255, 127);
            imagefill($target, 0, 0, $transparent);
            imagecopyresampled($target, $logo, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);

            imagealphablending($image, true);
            imagecopy(
                $image,
                $target,
                $center - intdiv($targetWidth, 2),
                $center - intdiv($targetHeight, 2),
                0,
                0,
                $targetWidth,
                $targetHeight
            );

            imagedestroy($target);
            imagedestroy($logo);
        } catch (\Throwable) {
            // A missing, inaccessible, or invalid school logo must never break PDF QR rendering.
        }
    }

    public static function madrasahLogoDataUri(): ?string
    {
        try {
            $contents = self::madrasahLogoContents();
            if (! is_string($contents) || $contents === '') return null;

            $image = @getimagesizefromstring($contents);
            $mime = is_array($image) ? ($image['mime'] ?? null) : null;
            if (! in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) return null;

            return 'data:'.$mime.';base64,'.base64_encode($contents);
        } catch (\\Throwable) {
            return null;
        }
    }

    private static function madrasahLogoContents(): ?string
    {
        try {
            $path = SchoolProfile::query()->value('logo_path');
            if (! is_string($path) || trim($path) === '') {
                $path = Tenant::query()->value('logo_path');
            }
            if (! is_string($path) || trim($path) === '') return null;

            $disk = Storage::disk('public');
            return $disk->exists($path) ? $disk->get($path) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function encode(string $text, string $ecc = 'Q'): array
    {
        if (! in_array($ecc, ['Q', 'H'], true)) throw new InvalidArgumentException('Unsupported QR error correction level.');
        $dataTable = $ecc === 'H' ? self::DATA_CODEWORDS_H : self::DATA_CODEWORDS_Q;
        $eccTable = $ecc === 'H' ? self::ECC_PER_BLOCK_H : self::ECC_PER_BLOCK_Q;
        $blockTable = $ecc === 'H' ? self::BLOCK_COUNT_H : self::BLOCK_COUNT_Q;
        $length = strlen($text);
        $version = null;
        foreach ($dataTable as $candidate => $dataCodewords) {
            $countBits = $candidate < 10 ? 8 : 16;
            $capacity = intdiv($dataCodewords * 8 - 4 - $countBits, 8);
            if ($length <= $capacity) {
                $version = $candidate;
                break;
            }
        }
        if ($version === null) {
            throw new InvalidArgumentException('Verification URL exceeds QR version 12-'.$ecc.' byte capacity.');
        }

        $countBits = $version < 10 ? 8 : 16;
        $bits = [0, 1, 0, 0];
        self::appendBits($bits, $length, $countBits);
        for ($i = 0; $i < $length; $i++) self::appendBits($bits, ord($text[$i]), 8);

        $maxBits = $dataTable[$version] * 8;
        for ($i = 0; $i < min(4, $maxBits - count($bits)); $i++) $bits[] = 0;
        while (count($bits) % 8) $bits[] = 0;

        $data = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $byte = 0;
            for ($j = 0; $j < 8; $j++) $byte = ($byte << 1) | $bits[$i + $j];
            $data[] = $byte;
        }
        for ($pad = 0; count($data) < $dataTable[$version]; $pad++) {
            $data[] = $pad % 2 ? 0x11 : 0xEC;
        }

        $blockCount = $blockTable[$version];
        $shortBlockLength = intdiv(count($data), $blockCount);
        $longBlockCount = count($data) % $blockCount;
        $shortBlockCount = $blockCount - $longBlockCount;
        $blocks = [];
        $offset = 0;
        for ($i = 0; $i < $blockCount; $i++) {
            $blockLength = $shortBlockLength + ($i >= $shortBlockCount ? 1 : 0);
            $block = array_slice($data, $offset, $blockLength);
            $offset += $blockLength;
            $blocks[] = ['data' => $block, 'ecc' => self::reedSolomon($block, $eccTable[$version])];
        }

        $words = [];
        for ($i = 0; $i <= $shortBlockLength; $i++) {
            foreach ($blocks as $block) {
                if (isset($block['data'][$i])) $words[] = $block['data'][$i];
            }
        }
        for ($i = 0; $i < $eccTable[$version]; $i++) {
            foreach ($blocks as $block) $words[] = $block['ecc'][$i];
        }

        $n = 17 + 4 * $version;
        $base = array_fill(0, $n, array_fill(0, $n, null));
        self::finder($base, 0, 0);
        self::finder($base, $n - 7, 0);
        self::finder($base, 0, $n - 7);

        for ($i = 8; $i < $n - 8; $i++) {
            if ($base[6][$i] === null) $base[6][$i] = $i % 2 === 0;
            if ($base[$i][6] === null) $base[$i][6] = $i % 2 === 0;
        }

        if ($version >= 2) {
            $centers = self::ALIGNMENT_CENTERS[$version];
            foreach ($centers as $cy) foreach ($centers as $cx) {
                if ($base[$cy][$cx] !== null) continue;
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $base[$cy + $dy][$cx + $dx] = max(abs($dx), abs($dy)) !== 1;
                    }
                }
            }
        }

        for ($i = 0; $i < 9; $i++) {
            if ($i !== 6) {
                $base[8][$i] = false;
                $base[$i][8] = false;
            }
        }
        for ($i = 0; $i < 8; $i++) {
            $base[8][$n - 1 - $i] = false;
            $base[$n - 1 - $i][8] = false;
        }
        $base[$n - 8][8] = true;

        if ($version >= 7) self::versionInformation($base, $version);

        $stream = [];
        foreach ($words as $word) self::appendBits($stream, $word, 8);
        $bit = 0;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right--;
            $up = ((($right + 1) & 2) === 0);
            for ($v = 0; $v < $n; $v++) {
                $y = $up ? $n - 1 - $v : $v;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if ($base[$y][$x] !== null) continue;
                    $base[$y][$x] = $bit < count($stream) ? (bool) $stream[$bit++] : false;
                }
            }
        }

        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = $base;
            for ($y = 0; $y < $n; $y++) {
                for ($x = 0; $x < $n; $x++) {
                    if (! self::functionCell($x, $y, $n, $version) && self::mask($mask, $x, $y)) {
                        $candidate[$y][$x] = ! $candidate[$y][$x];
                    }
                }
            }
            self::format($candidate, $mask, $ecc);
            if ($version >= 7) self::versionInformation($candidate, $version);
            $score = self::penalty($candidate);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $best;
    }

    private static function versionInformation(array &$matrix, int $version): void
    {
        $remainder = $version;
        for ($i = 0; $i < 12; $i++) {
            $remainder = ($remainder << 1) ^ ((($remainder >> 11) & 1) * 0x1F25);
        }
        $bits = ($version << 12) | $remainder;
        $size = count($matrix);
        for ($i = 0; $i < 18; $i++) {
            $dark = (bool) (($bits >> $i) & 1);
            $a = $size - 11 + ($i % 3);
            $b = intdiv($i, 3);
            $matrix[$b][$a] = $dark;
            $matrix[$a][$b] = $dark;
        }
    }


    private static function appendBits(array &$bits, int $value, int $count): void { for ($i = $count - 1; $i >= 0; $i--) $bits[] = ($value >> $i) & 1; }
    private static function finder(array &$m, int $left, int $top): void { $n = count($m); for ($dy = -1; $dy <= 7; $dy++) for ($dx = -1; $dx <= 7; $dx++) { $x = $left + $dx; $y = $top + $dy; if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) continue; $m[$y][$x] = ($dx >= 0 && $dx <= 6 && ($dy === 0 || $dy === 6)) || ($dy >= 0 && $dy <= 6 && ($dx === 0 || $dx === 6)) || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4); } }
    private static function multiply(int $x, int $y): int { $z = 0; for ($i = 7; $i >= 0; $i--) { $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF; if (($y >> $i) & 1) $z ^= $x; } return $z; }
    private static function power(int $power): int { $value = 1; for ($i = 0; $i < $power; $i++) $value = self::multiply($value, 2); return $value; }
    private static function reedSolomon(array $data, int $degree): array { $generator = [1]; for ($i = 0; $i < $degree; $i++) { $next = array_fill(0, count($generator) + 1, 0); foreach ($generator as $j => $coef) { $next[$j] ^= $coef; $next[$j + 1] ^= self::multiply($coef, self::power($i)); } $generator = $next; } $result = array_merge($data, array_fill(0, $degree, 0)); foreach ($data as $i => $_) { $factor = $result[$i]; if ($factor) for ($j = 0; $j < count($generator); $j++) $result[$i + $j] ^= self::multiply($generator[$j], $factor); } return array_slice($result, -$degree); }
    private static function mask(int $m, int $x, int $y): bool { return match ($m) { 0 => ($x + $y) % 2 === 0, 1 => $y % 2 === 0, 2 => $x % 3 === 0, 3 => ($x + $y) % 3 === 0, 4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0, 5 => (($x * $y) % 2 + ($x * $y) % 3) === 0, 6 => ((($x * $y) % 2 + ($x * $y) % 3) % 2) === 0, default => ((($x + $y) % 2 + ($x * $y) % 3) % 2) === 0 }; }
    private static function functionCell(int $x, int $y, int $n, int $version): bool { if (($x < 9 && $y < 9) || ($x >= $n - 8 && $y < 9) || ($x < 9 && $y >= $n - 8)) return true; if ($x === 6 || $y === 6) return true; if ($version >= 2) foreach (self::ALIGNMENT_CENTERS[$version] as $cx) foreach (self::ALIGNMENT_CENTERS[$version] as $cy) { if (($cx === 6 && $cy === 6) || ($cx === $n - 7 && $cy === 6) || ($cx === 6 && $cy === $n - 7)) continue; if (abs($x - $cx) <= 2 && abs($y - $cy) <= 2) return true; } if ($version >= 7 && (($x >= $n - 11 && $x <= $n - 9 && $y < 6) || ($y >= $n - 11 && $y <= $n - 9 && $x < 6))) return true; return false; }
    private static function format(array &$m, int $mask, string $ecc = 'Q'): void { $levelBits = $ecc === 'H' ? 2 : 3; $data = ($levelBits << 3) | $mask; $rem = $data; for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537); $bits = (($data << 10) | $rem) ^ 0x5412; $n = count($m); for ($i = 0; $i <= 5; $i++) $m[$i][8] = (bool) (($bits >> $i) & 1); $m[7][8] = (bool) (($bits >> 6) & 1); $m[8][8] = (bool) (($bits >> 7) & 1); $m[8][7] = (bool) (($bits >> 8) & 1); for ($i = 9; $i < 15; $i++) $m[8][14 - $i] = (bool) (($bits >> $i) & 1); for ($i = 0; $i < 8; $i++) $m[8][$n - 1 - $i] = (bool) (($bits >> $i) & 1); for ($i = 8; $i < 15; $i++) $m[$n - 15 + $i][8] = (bool) (($bits >> $i) & 1); $m[$n - 8][8] = true; }
    private static function penalty(array $m): int { $n = count($m); $score = 0; $lines = $m; for ($x = 0; $x < $n; $x++) $lines[] = array_column($m, $x); foreach ($lines as $line) { $run = 1; for ($i = 1; $i < $n; $i++) { if ($line[$i] === $line[$i - 1]) { $run++; if ($run === 5) $score += 3; elseif ($run > 5) $score++; } else $run = 1; } $s = implode('', array_map(fn ($v) => $v ? '1' : '0', $line)); $score += (substr_count($s, '10111010000') + substr_count($s, '00001011101')) * 40; } for ($y = 0; $y < $n - 1; $y++) for ($x = 0; $x < $n - 1; $x++) { $v = $m[$y][$x]; if ($m[$y][$x + 1] === $v && $m[$y + 1][$x] === $v && $m[$y + 1][$x + 1] === $v) $score += 3; } $dark = 0; foreach ($m as $row) foreach ($row as $v) if ($v) $dark++; $score += intdiv(abs($dark * 20 - $n * $n * 10), $n * $n) * 10; return $score; }
}
