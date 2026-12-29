<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\UserPasskey;
use App\Services\WebAuthnVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class WebAuthnVerificationServiceTest extends TestCase
{
    use RefreshDatabase;

    private WebAuthnVerificationService $service;
    private $privateKey;
    private string $publicPem;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->service = app(WebAuthnVerificationService::class);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);
        $this->privateKey = $key;
        $details = openssl_pkey_get_details($key);
        $this->publicPem = $details['key'];
    }

    protected function tearDown(): void
    {
        if ($this->privateKey) openssl_free_key($this->privateKey);
        parent::tearDown();
    }

    public function test_registration_parses_cbor_cose_and_returns_valid_es256_pem(): void
    {
        $user = new User(['name' => 'Guru Uji', 'email' => 'guru@example.test']);
        $user->id = '11111111-1111-4111-8111-111111111111';
        $options = $this->service->generateRegistrationOptions($user, 'cbt.example.test', 'NISKALA-CBT');
        $credentialId = random_bytes(24);
        $cose = $this->coseEcPublicKey();
        $authData = hash('sha256', 'cbt.example.test', true)."\x41".pack('N', 0).str_repeat("\x00", 16)
            .pack('n', strlen($credentialId)).$credentialId.$cose;
        $attestation = self::cborMap([
            [self::cborText('fmt'), self::cborText('none')],
            [self::cborText('attStmt'), self::cborMap([])],
            [self::cborText('authData'), self::cborBytes($authData)],
        ]);
        $payload = ['rawId' => self::b64($credentialId), 'response' => [
            'clientDataJSON' => self::b64(json_encode([
                'type' => 'webauthn.create', 'origin' => 'https://cbt.example.test',
                'challenge' => $options['publicKey']['challenge'],
            ], JSON_THROW_ON_ERROR)),
            'attestationObject' => self::b64($attestation),
            'transports' => ['internal'],
        ]];

        $result = $this->service->verifyRegistration($options['challengeId'], $payload, 'https://cbt.example.test', 'cbt.example.test');
        $this->assertSame(self::b64($credentialId), $result['credential_id']);
        $this->assertSame(-7, $result['algorithm']);
        $this->assertSame(0, $result['sign_count']);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $result['public_key']);
        $this->assertNotFalse(openssl_pkey_get_public($result['public_key']));
    }

    public function test_assertion_accepts_synced_zero_counter_and_incrementing_counter(): void
    {
        $passkey = new UserPasskey([
            'public_key' => $this->publicPem,
            'algorithm' => -7,
            'sign_count' => 0,
        ]);
        $options = $this->service->generateAuthenticationOptions('cbt.example.test');
        $zeroPayload = $this->assertionPayload($options['publicKey']['challenge'], 0);
        $this->assertSame(0, $this->service->verifyAssertion(
            $options['challengeId'], $zeroPayload, $passkey, 'https://cbt.example.test', 'cbt.example.test'
        ));

        $options = $this->service->generateAuthenticationOptions('cbt.example.test');
        $nextPayload = $this->assertionPayload($options['publicKey']['challenge'], 1);
        $this->assertSame(1, $this->service->verifyAssertion(
            $options['challengeId'], $nextPayload, $passkey, 'https://cbt.example.test', 'cbt.example.test'
        ));
    }

    public function test_assertion_rejects_modified_signature_and_wrong_origin_and_rp_id(): void
    {
        $passkey = new UserPasskey(['public_key' => $this->publicPem, 'algorithm' => -7, 'sign_count' => 0]);

        $options = $this->service->generateAuthenticationOptions('cbt.example.test');
        $badSignature = $this->assertionPayload($options['publicKey']['challenge'], 1);
        $signature = self::unb64($badSignature['response']['signature']);
        $signature[10] = chr(ord($signature[10]) ^ 1);
        $badSignature['response']['signature'] = self::b64($signature);
        $this->expectException(\RuntimeException::class);
        $this->service->verifyAssertion($options['challengeId'], $badSignature, $passkey, 'https://cbt.example.test', 'cbt.example.test');
    }

    public function test_assertion_rejects_wrong_origin(): void
    {
        $passkey = new UserPasskey(['public_key' => $this->publicPem, 'algorithm' => -7, 'sign_count' => 0]);
        $options = $this->service->generateAuthenticationOptions('cbt.example.test');
        $payload = $this->assertionPayload($options['publicKey']['challenge'], 1);
        $this->expectException(\RuntimeException::class);
        $this->service->verifyAssertion($options['challengeId'], $payload, $passkey, 'https://wrong.example.test', 'cbt.example.test');
    }

    public function test_assertion_rejects_wrong_rp_id(): void
    {
        $passkey = new UserPasskey(['public_key' => $this->publicPem, 'algorithm' => -7, 'sign_count' => 0]);
        $options = $this->service->generateAuthenticationOptions('cbt.example.test');
        $payload = $this->assertionPayload($options['publicKey']['challenge'], 1);
        $this->expectException(\RuntimeException::class);
        $this->service->verifyAssertion($options['challengeId'], $payload, $passkey, 'https://cbt.example.test', 'wrong.example.test');
    }

    public function test_challenge_cannot_be_replayed_or_used_after_expiry(): void
    {
        $passkey = new UserPasskey(['public_key' => $this->publicPem, 'algorithm' => -7, 'sign_count' => 0]);
        $options = $this->service->generateAuthenticationOptions('cbt.example.test');
        $payload = $this->assertionPayload($options['publicKey']['challenge'], 1);
        $this->service->verifyAssertion($options['challengeId'], $payload, $passkey, 'https://cbt.example.test', 'cbt.example.test');
        try {
            $this->service->verifyAssertion($options['challengeId'], $payload, $passkey, 'https://cbt.example.test', 'cbt.example.test');
            $this->fail('A consumed challenge must not be reusable.');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }

        $expired = $this->service->generateAuthenticationOptions('cbt.example.test');
        Cache::forget('webauthn:challenge:'.$expired['challengeId']);
        $expiredPayload = $this->assertionPayload($expired['publicKey']['challenge'], 1);
        $this->expectException(\RuntimeException::class);
        $this->service->verifyAssertion($expired['challengeId'], $expiredPayload, $passkey, 'https://cbt.example.test', 'cbt.example.test');
    }

    private function assertionPayload(string $challenge, int $signCount): array
    {
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'origin' => 'https://cbt.example.test',
            'challenge' => $challenge,
        ], JSON_THROW_ON_ERROR);
        $authData = hash('sha256', 'cbt.example.test', true)."\x01".pack('N', $signCount);
        openssl_sign($authData.hash('sha256', $clientData, true), $signatureDer, $this->privateKey, OPENSSL_ALGO_SHA256);
        $signatureRaw = $this->derSignatureToRaw($signatureDer);

        return ['response' => [
            'clientDataJSON' => self::b64($clientData),
            'authenticatorData' => self::b64($authData),
            'signature' => self::b64($signatureRaw),
        ]];
    }

    private function coseEcPublicKey(): string
    {
        $details = openssl_pkey_get_details($this->privateKey);
        $x = $details['ec']['x'];
        $y = $details['ec']['y'];

        $this->assertLessThanOrEqual(32, strlen($x), 'P-256 X coordinate must fit in 32 bytes.');
        $this->assertLessThanOrEqual(32, strlen($y), 'P-256 Y coordinate must fit in 32 bytes.');

        $x = str_pad($x, 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($y, 32, "\x00", STR_PAD_LEFT);

        $this->assertSame(32, strlen($x));
        $this->assertSame(32, strlen($y));

        return self::cborMap([
            [self::cborInt(1), self::cborInt(2)],
            [self::cborInt(3), self::cborInt(-7)],
            [self::cborInt(-1), self::cborInt(1)],
            [self::cborInt(-2), self::cborBytes($x)],
            [self::cborInt(-3), self::cborBytes($y)],
        ]);
    }

    private function derSignatureToRaw(string $der): string
    {
        $offset = 2;
        if ((ord($der[1]) & 0x80) !== 0) $offset = 2 + (ord($der[1]) & 0x7f);
        $offset++;
        $rLength = ord($der[$offset++]);
        $r = substr($der, $offset, $rLength);
        $offset += $rLength + 1;
        $sLength = ord($der[$offset++]);
        $s = substr($der, $offset, $sLength);
        return str_pad(substr($r, -32), 32, "\x00", STR_PAD_LEFT)
            .str_pad(substr($s, -32), 32, "\x00", STR_PAD_LEFT);
    }

    private static function cborInt(int $value): string
    {
        if ($value >= 0) return self::cborHead(0, $value);
        return self::cborHead(1, -1 - $value);
    }

    private static function cborText(string $value): string
    {
        return self::cborHead(3, strlen($value)).$value;
    }

    private static function cborBytes(string $value): string
    {
        return self::cborHead(2, strlen($value)).$value;
    }

    private static function cborMap(array $pairs): string
    {
        $result = self::cborHead(5, count($pairs));
        foreach ($pairs as [$key, $value]) $result .= $key.$value;
        return $result;
    }

    private static function cborHead(int $major, int $value): string
    {
        if ($value < 24) return chr(($major << 5) | $value);
        if ($value < 256) return chr(($major << 5) | 24).chr($value);
        if ($value < 65536) return chr(($major << 5) | 25).pack('n', $value);
        return chr(($major << 5) | 26).pack('N', $value);
    }

    private static function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function unb64(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    }
}
