<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserPasskey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class WebAuthnVerificationService
{
    private const CHALLENGE_TTL_MINUTES = 5;
    private const SUPPORTED_ALGORITHMS = [-7, -257];

    public function generateRegistrationOptions(User $user, string $rpId, string $rpName): array
    {
        $this->assertRelyingParty($rpId, $rpName);
        $challengeId = (string) Str::uuid();
        $challenge = random_bytes(32);

        Cache::put($this->challengeKey($challengeId), [
            'challenge' => self::base64UrlEncode($challenge),
            'purpose' => 'registration',
        ], now()->addMinutes(self::CHALLENGE_TTL_MINUTES));

        $userId = (string) $user->getAuthIdentifier();

        return [
            'challengeId' => $challengeId,
            'publicKey' => [
                'challenge' => self::base64UrlEncode($challenge),
                'rp' => ['id' => $rpId, 'name' => $rpName],
                'user' => [
                    'id' => self::base64UrlEncode($userId),
                    'name' => (string) ($user->username ?: $user->email ?: $userId),
                    'displayName' => (string) $user->name,
                ],
                'pubKeyCredParams' => [
                    ['type' => 'public-key', 'alg' => -7],
                    ['type' => 'public-key', 'alg' => -257],
                ],
                'timeout' => 300000,
                'attestation' => 'none',
                'authenticatorSelection' => [
                    'residentKey' => 'preferred',
                    'userVerification' => 'preferred',
                ],
            ],
        ];
    }

    public function verifyRegistration(
        string $challengeId,
        array $credentialPayload,
        string $expectedOrigin,
        string $expectedRpId
    ): array {
        $challenge = $this->consumeChallenge($challengeId, 'registration');
        $response = $credentialPayload['response'] ?? null;
        if (!is_array($response)) {
            throw new RuntimeException('Invalid WebAuthn registration response.');
        }

        $clientDataJson = $this->decodeRequired($response['clientDataJSON'] ?? null);
        $clientData = $this->validateClientData($clientDataJson, 'webauthn.create', $challenge, $expectedOrigin);
        unset($clientData);

        $attestationBytes = $this->decodeRequired($response['attestationObject'] ?? null);
        $offset = 0;
        $attestation = self::decodeCbor($attestationBytes, $offset);
        if ($offset !== strlen($attestationBytes) || !is_array($attestation)
            || !isset($attestation['fmt'], $attestation['authData'])
            || !is_string($attestation['authData'])) {
            throw new RuntimeException('Malformed WebAuthn attestation object.');
        }

        // Only "none" attestation is accepted until a trust-chain policy is configured.
        if ($attestation['fmt'] !== 'none' || ($attestation['attStmt'] ?? null) !== []) {
            throw new RuntimeException('Unsupported attestation format.');
        }

        $authData = $attestation['authData'];
        if (strlen($authData) < 55) {
            throw new RuntimeException('Authenticator data is truncated.');
        }

        $rpIdHash = substr($authData, 0, 32);
        $flags = ord($authData[32]);
        if (!hash_equals(hash('sha256', $expectedRpId, true), $rpIdHash) || ($flags & 0x01) !== 0x01) {
            throw new RuntimeException('Relying party or user-presence validation failed.');
        }
        if (($flags & 0x40) !== 0x40) {
            throw new RuntimeException('Attested credential data is missing.');
        }

        $signCount = unpack('Ncount', substr($authData, 33, 4))['count'];
        $aaguidBytes = substr($authData, 37, 16);
        $credentialIdLength = unpack('nlength', substr($authData, 53, 2))['length'];
        $credentialOffset = 55;
        if ($credentialIdLength < 1 || strlen($authData) < $credentialOffset + $credentialIdLength + 1) {
            throw new RuntimeException('Credential identifier is malformed.');
        }

        $credentialId = substr($authData, $credentialOffset, $credentialIdLength);
        $coseOffset = $credentialOffset + $credentialIdLength;
        $coseKey = self::decodeCbor($authData, $coseOffset);
        if (!is_array($coseKey) || $coseOffset !== strlen($authData)) {
            throw new RuntimeException('COSE public key is malformed.');
        }

        $algorithm = $coseKey[3] ?? null;
        if (!in_array($algorithm, self::SUPPORTED_ALGORITHMS, true)) {
            throw new RuntimeException('Unsupported COSE algorithm.');
        }

        $pem = self::coseKeyToPem($coseKey, $algorithm);
        $publicKey = openssl_pkey_get_public($pem);
        if ($publicKey === false) {
            throw new RuntimeException('COSE public key could not be loaded by OpenSSL.');
        }
        openssl_free_key($publicKey);

        $rawId = $credentialPayload['rawId'] ?? $credentialPayload['id'] ?? null;
        if (is_string($rawId) && !hash_equals($credentialId, self::base64UrlDecode($rawId))) {
            throw new RuntimeException('Credential identifier does not match attested data.');
        }

        $transports = $response['transports'] ?? [];
        if (!is_array($transports) || array_filter($transports, 'is_string') !== $transports) {
            throw new RuntimeException('Invalid authenticator transports.');
        }

        return [
            'credential_id' => self::base64UrlEncode($credentialId),
            'public_key' => $pem,
            'algorithm' => $algorithm,
            'sign_count' => $signCount,
            'transports' => array_values(array_unique($transports)),
            'aaguid' => bin2hex($aaguidBytes),
            'device_name' => $this->cleanDeviceName($credentialPayload['deviceName'] ?? null),
        ];
    }

    public function generateAuthenticationOptions(string $rpId): array
    {
        $this->assertRelyingParty($rpId, $rpId);
        $challengeId = (string) Str::uuid();
        $challenge = random_bytes(32);

        Cache::put($this->challengeKey($challengeId), [
            'challenge' => self::base64UrlEncode($challenge),
            'purpose' => 'authentication',
        ], now()->addMinutes(self::CHALLENGE_TTL_MINUTES));

        return [
            'challengeId' => $challengeId,
            'publicKey' => [
                'challenge' => self::base64UrlEncode($challenge),
                'rpId' => $rpId,
                'timeout' => 300000,
                'userVerification' => 'preferred',
            ],
        ];
    }

    public function verifyAssertion(
        string $challengeId,
        array $assertionPayload,
        UserPasskey $passkey,
        string $expectedOrigin,
        string $expectedRpId
    ): int {
        $challenge = $this->consumeChallenge($challengeId, 'authentication');
        $response = $assertionPayload['response'] ?? null;
        if (!is_array($response)) {
            throw new RuntimeException('Invalid WebAuthn assertion response.');
        }

        $clientDataJson = $this->decodeRequired($response['clientDataJSON'] ?? null);
        $this->validateClientData($clientDataJson, 'webauthn.get', $challenge, $expectedOrigin);

        $authenticatorData = $this->decodeRequired($response['authenticatorData'] ?? null);
        if (strlen($authenticatorData) < 37) {
            throw new RuntimeException('Authenticator data is truncated.');
        }

        $rpIdHash = substr($authenticatorData, 0, 32);
        $flags = ord($authenticatorData[32]);
        if (!hash_equals(hash('sha256', $expectedRpId, true), $rpIdHash) || ($flags & 0x01) !== 0x01) {
            throw new RuntimeException('Relying party or user-presence validation failed.');
        }

        $newSignCount = unpack('Ncount', substr($authenticatorData, 33, 4))['count'];
        $storedSignCount = (int) $passkey->sign_count;
        if ($storedSignCount > 0 && $newSignCount > 0 && $newSignCount <= $storedSignCount) {
            throw new RuntimeException('Authenticator signature counter did not increase.');
        }

        $algorithm = (int) $passkey->algorithm;
        if (!in_array($algorithm, self::SUPPORTED_ALGORITHMS, true)) {
            throw new RuntimeException('Unsupported stored credential algorithm.');
        }

        $signature = $this->decodeRequired($response['signature'] ?? null);
        if ($algorithm === -7) {
            $signature = self::ecdsaRawSignatureToDer($signature);
        }

        $publicKey = openssl_pkey_get_public((string) $passkey->public_key);
        if ($publicKey === false) {
            throw new RuntimeException('Stored credential public key is invalid.');
        }

        $signedData = $authenticatorData.hash('sha256', $clientDataJson, true);
        try {
            $verified = openssl_verify($signedData, $signature, $publicKey, OPENSSL_ALGO_SHA256);
        } finally {
            openssl_free_key($publicKey);
        }

        if ($verified !== 1) {
            throw new RuntimeException('WebAuthn assertion signature verification failed.');
        }

        return $newSignCount;
    }

    private function consumeChallenge(string $challengeId, string $purpose): string
    {
        if (!Str::isUuid($challengeId)) {
            throw new RuntimeException('Invalid WebAuthn challenge identifier.');
        }

        $stored = Cache::pull($this->challengeKey($challengeId));
        if (!is_array($stored) || ($stored['purpose'] ?? null) !== $purpose
            || !is_string($stored['challenge'] ?? null)) {
            throw new RuntimeException('WebAuthn challenge expired, missing, or already used.');
        }

        return $stored['challenge'];
    }

    private function validateClientData(
        string $clientDataJson,
        string $expectedType,
        string $expectedChallenge,
        string $expectedOrigin
    ): array {
        $data = json_decode($clientDataJson, true);
        if (!is_array($data)
            || ($data['type'] ?? null) !== $expectedType
            || !is_string($data['origin'] ?? null)
            || !hash_equals($expectedOrigin, $data['origin'])
            || !is_string($data['challenge'] ?? null)
            || !hash_equals($expectedChallenge, $data['challenge'])
            || ($data['crossOrigin'] ?? false) === true) {
            throw new RuntimeException('WebAuthn client data validation failed.');
        }

        return $data;
    }

    private function assertRelyingParty(string $rpId, string $rpName): void
    {
        if ($rpId === '' || $rpName === '' || str_contains($rpId, '/') || str_contains($rpId, ':')
            || preg_match('/\s/', $rpId)) {
            throw new RuntimeException('Invalid relying party configuration.');
        }
    }

    private function decodeRequired(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Required WebAuthn binary field is missing.');
        }

        return self::base64UrlDecode($value);
    }

    private function challengeKey(string $challengeId): string
    {
        return 'webauthn:challenge:'.$challengeId;
    }

    private function cleanDeviceName(mixed $name): string
    {
        $name = is_string($name) ? trim(strip_tags($name)) : '';
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';
        return mb_substr($name !== '' ? $name : 'Perangkat Biometrik / PIN', 0, 120);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        if ($value === '' || preg_match('/[^A-Za-z0-9_\-=]/', $value)) {
            throw new RuntimeException('Invalid base64url WebAuthn value.');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url WebAuthn value.');
        }
        return $decoded;
    }

    private static function decodeCbor(string $data, int &$offset): mixed
    {
        if ($offset >= strlen($data)) {
            throw new RuntimeException('Unexpected end of CBOR data.');
        }

        $initial = ord($data[$offset++]);
        $major = $initial >> 5;
        $additional = $initial & 0x1f;
        $length = self::readCborLength($data, $offset, $additional);

        if ($major === 0) return $length;
        if ($major === 1) return -1 - $length;
        if ($major === 2 || $major === 3) {
            if ($length < 0 || $offset + $length > strlen($data)) {
                throw new RuntimeException('CBOR string exceeds input.');
            }
            $value = substr($data, $offset, $length);
            $offset += $length;
            return $major === 2 ? $value : $value;
        }
        if ($major === 4) {
            $items = [];
            for ($i = 0; $i < $length; $i++) $items[] = self::decodeCbor($data, $offset);
            return $items;
        }
        if ($major === 5) {
            $map = [];
            for ($i = 0; $i < $length; $i++) {
                $key = self::decodeCbor($data, $offset);
                $value = self::decodeCbor($data, $offset);
                if (!is_int($key) && !is_string($key)) {
                    throw new RuntimeException('Unsupported CBOR map key.');
                }
                $map[$key] = $value;
            }
            return $map;
        }
        if ($major === 7 && $additional === 20) return false;
        if ($major === 7 && $additional === 21) return true;
        if ($major === 7 && $additional === 22) return null;

        throw new RuntimeException('Unsupported or indefinite-length CBOR value.');
    }

    private static function readCborLength(string $data, int &$offset, int $additional): int
    {
        if ($additional < 24) return $additional;
        $bytes = match ($additional) { 24 => 1, 25 => 2, 26 => 4, 27 => 8, default => 0 };
        if ($bytes === 0 || $offset + $bytes > strlen($data)) {
            throw new RuntimeException('Invalid CBOR length encoding.');
        }
        $raw = substr($data, $offset, $bytes);
        $offset += $bytes;
        $unpacked = match ($bytes) {
            1 => ord($raw),
            2 => unpack('nvalue', $raw)['value'],
            4 => unpack('Nvalue', $raw)['value'],
            8 => self::decodeUint64($raw),
        };
        return $unpacked;
    }

    private static function decodeUint64(string $bytes): int
    {
        $parts = unpack('Nhigh/Nlow', $bytes);
        if ($parts['high'] > 0x7fffffff) {
            throw new RuntimeException('CBOR integer exceeds supported range.');
        }
        return ($parts['high'] << 32) | $parts['low'];
    }

    private static function coseKeyToPem(array $cose, int $algorithm): string
    {
        if ($algorithm === -7) {
            if (($cose[1] ?? null) !== 2 || ($cose[-1] ?? null) !== 1
                || !is_string($cose[-2] ?? null) || !is_string($cose[-3] ?? null)
                || strlen($cose[-2]) !== 32 || strlen($cose[-3]) !== 32) {
                throw new RuntimeException('Invalid ES256 COSE public key.');
            }
            $point = "\x04".$cose[-2].$cose[-3];
            $algorithmIdentifier = self::derSequence(
                self::derOid("\x2A\x86\x48\xCE\x3D\x02\x01").
                self::derOid("\x2A\x86\x48\xCE\x3D\x03\x01\x07")
            );
            return self::derToPem(self::derSequence($algorithmIdentifier.self::derBitString($point)));
        }

        if (($cose[1] ?? null) !== 3 || !is_string($cose[-1] ?? null) || !is_string($cose[-2] ?? null)
            || $cose[-1] === '' || $cose[-2] === '') {
            throw new RuntimeException('Invalid RS256 COSE public key.');
        }
        $rsaPublicKey = self::derSequence(self::derInteger($cose[-1]).self::derInteger($cose[-2]));
        $algorithmIdentifier = self::derSequence(
            self::derOid("\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01")."\x05\x00"
        );
        return self::derToPem(self::derSequence($algorithmIdentifier.self::derBitString($rsaPublicKey)));
    }

    private static function ecdsaRawSignatureToDer(string $signature): string
    {
        if (strlen($signature) !== 64) {
            throw new RuntimeException('ES256 signature must contain 64 raw bytes.');
        }
        $r = ltrim(substr($signature, 0, 32), "\x00");
        $s = ltrim(substr($signature, 32, 32), "\x00");
        if ($r === '') $r = "\x00";
        if ($s === '') $s = "\x00";
        if ((ord($r[0]) & 0x80) !== 0) $r = "\x00".$r;
        if ((ord($s[0]) & 0x80) !== 0) $s = "\x00".$s;
        return self::derSequence("\x02".self::derLength(strlen($r)).$r."\x02".self::derLength(strlen($s)).$s);
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function derSequence(string $value): string
    {
        return "\x30".self::derLength(strlen($value)).$value;
    }

    private static function derBitString(string $value): string
    {
        $value = "\x00".$value;
        return "\x03".self::derLength(strlen($value)).$value;
    }

    private static function derInteger(string $value): string
    {
        $value = ltrim($value, "\x00");
        if ($value === '') $value = "\x00";
        if ((ord($value[0]) & 0x80) !== 0) $value = "\x00".$value;
        return "\x02".self::derLength(strlen($value)).$value;
    }

    private static function derOid(string $value): string
    {
        return "\x06".self::derLength(strlen($value)).$value;
    }

    private static function derLength(int $length): string
    {
        if ($length < 128) return chr($length);
        $encoded = '';
        while ($length > 0) {
            $encoded = chr($length & 0xff).$encoded;
            $length >>= 8;
        }
        return chr(0x80 | strlen($encoded)).$encoded;
    }
}
