<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPasskey;
use App\Services\ActiveExamLoginGuard;
use App\Services\WebAuthnVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class WebAuthnPasskeyFlowTest extends TestCase
{
    use RefreshDatabase;

    private $privateKey;
    private string $publicPem;
    private string $host = 'cbt.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $tenantId = TenantContext::resolveDefaultTenantId();
        app(TenantContext::class)->setTenantId($tenantId);
        TenantContext::getInstance()?->setTenantId($tenantId);
        $this->privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($this->privateKey);
        $this->publicPem = openssl_pkey_get_details($this->privateKey)['key'];
    }

    protected function tearDown(): void
    {
        if ($this->privateKey) openssl_free_key($this->privateKey);
        parent::tearDown();
    }

    public function test_teacher_and_student_register_list_and_only_delete_their_own_passkeys(): void
    {
        foreach (['GURU', 'SISWA'] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user);
            $options = $this->postJson($this->url('/passkeys/register/options'))->assertOk()->json();
            $credential = $this->registrationCredential($options['publicKey']['challenge']);
            $diagnosticVerifier = new WebAuthnRegistrationDiagnosticVerifier();
            $this->app->instance(WebAuthnVerificationService::class, $diagnosticVerifier);
            $created = $this->postJson($this->url('/passkeys/register'), [
                'credential' => $credential, 'device_name' => '<b>HP Uji</b>',
            ]);

            $this->assertSame(
                201,
                $created->status(),
                sprintf('Registrasi passkey untuk role %s gagal: %s; verifier exception: %s', $role, $created->getContent(), $diagnosticVerifier->failureMessage ?? 'none')
            );
            $created->assertJsonPath('passkey.device_name', 'HP Uji');

            $passkey = $user->passkeys()->firstOrFail();
            $this->assertSame($created->json('passkey.id'), $passkey->id);
            $this->assertSame('HP Uji', $passkey->device_name);

            $otherPasskey = $this->createPasskey($this->makeUser($role));
            $this->deleteJson($this->url('/passkeys/'.$otherPasskey->id))->assertNotFound();
            $this->deleteJson($this->url('/passkeys/'.$passkey->id))->assertOk();
            $this->assertDatabaseMissing('user_passkeys', ['id' => $passkey->id]);
        }
    }

    public function test_guest_logs_in_with_valid_es256_assertion_for_teacher_and_student(): void
    {
        foreach (['GURU', 'SISWA'] as $role) {
            $user = $this->makeUser($role);
            $passkey = $this->createPasskey($user);
            $options = $this->postJson($this->url('/passkeys/login/options'))->assertOk()->json();
            $assertion = $this->assertionCredential($options['publicKey']['challenge'], $passkey->credential_id, 1);
            $response = $this->postJson($this->url('/passkeys/login'), ['credential' => $assertion])
                ->assertOk()->assertJsonPath('success', true);

            $path = $role === 'GURU' ? '/guru/dashboard' : '/student/exams';
            $this->assertSame($this->url($path), $response->json('redirect_url'));
            $this->assertAuthenticatedAs($user);
            $this->assertSame(1, $passkey->fresh()->sign_count);
            $this->assertNotNull($passkey->fresh()->last_used_at);
            auth()->logout();
        }
    }

    public function test_inactive_user_and_student_blocked_by_active_exam_guard_cannot_login(): void
    {
        $inactive = $this->makeUser('GURU', false);
        $passkey = $this->createPasskey($inactive);
        $options = $this->postJson($this->url('/passkeys/login/options'))->assertOk()->json();
        $this->postJson($this->url('/passkeys/login'), [
            'credential' => $this->assertionCredential($options['publicKey']['challenge'], $passkey->credential_id, 1),
        ])->assertForbidden();
        $this->assertGuest();

        $student = $this->makeUser('SISWA');
        $studentPasskey = $this->createPasskey($student);
        $guard = Mockery::mock(ActiveExamLoginGuard::class);
        $guard->shouldReceive('hasActiveAttempt')->once()->andReturn(true);
        $this->app->instance(ActiveExamLoginGuard::class, $guard);
        $options = $this->postJson($this->url('/passkeys/login/options'))->assertOk()->json();
        $this->postJson($this->url('/passkeys/login'), [
            'credential' => $this->assertionCredential($options['publicKey']['challenge'], $studentPasskey->credential_id, 1),
        ])->assertForbidden();
        $this->assertGuest();
        $this->assertSame(0, $studentPasskey->fresh()->sign_count);
        $this->assertNull($studentPasskey->fresh()->last_used_at);
    }

    private function makeUser(string $roleName, bool $active = true): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_active' => $active])->save();
        $role = Role::firstOrCreate(['name' => $roleName], ['label' => $roleName]);
        $user->roles()->attach($role->id);
        return $user;
    }

    private function createPasskey(User $user): UserPasskey
    {
        return $user->passkeys()->create([
            'credential_id' => self::b64(random_bytes(24)), 'public_key' => $this->publicPem,
            'algorithm' => -7, 'sign_count' => 0, 'transports' => ['internal'], 'device_name' => 'Test Authenticator',
        ]);
    }

    private function registrationCredential(string $challenge): array
    {
        $id = random_bytes(24);
        $ec = openssl_pkey_get_details($this->privateKey)['ec'];
        $cose = self::cborMap([
            [self::cborInt(1), self::cborInt(2)], [self::cborInt(3), self::cborInt(-7)],
            [self::cborInt(-1), self::cborInt(1)], [self::cborInt(-2), self::cborBytes($ec['x'])],
            [self::cborInt(-3), self::cborBytes($ec['y'])],
        ]);
        $authData = hash('sha256', $this->host, true)."\x41".pack('N', 0).str_repeat("\x00", 16)
            .pack('n', strlen($id)).$id.$cose;
        $attestation = self::cborMap([
            [self::cborText('fmt'), self::cborText('none')],
            [self::cborText('attStmt'), self::cborMap([])],
            [self::cborText('authData'), self::cborBytes($authData)],
        ]);
        return [
            'id' => self::b64($id), 'rawId' => self::b64($id), 'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64(json_encode([
                    'type' => 'webauthn.create', 'origin' => 'http://'.$this->host, 'challenge' => $challenge,
                ], JSON_THROW_ON_ERROR)),
                'attestationObject' => self::b64($attestation), 'transports' => ['internal'],
            ],
        ];
    }

    private function assertionCredential(string $challenge, string $id, int $counter): array
    {
        $clientData = json_encode(['type' => 'webauthn.get', 'origin' => 'http://'.$this->host, 'challenge' => $challenge], JSON_THROW_ON_ERROR);
        $authData = hash('sha256', $this->host, true)."\x01".pack('N', $counter);
        openssl_sign($authData.hash('sha256', $clientData, true), $der, $this->privateKey, OPENSSL_ALGO_SHA256);
        return [
            'id' => $id, 'rawId' => $id, 'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64($clientData), 'authenticatorData' => self::b64($authData),
                'signature' => self::b64($this->derToRaw($der)),
            ],
        ];
    }

    private function derToRaw(string $der): string
    {
        $offset = 2;
        if ((ord($der[1]) & 0x80) !== 0) $offset = 2 + (ord($der[1]) & 0x7f);
        $offset++;
        $rLength = ord($der[$offset++]);
        $r = substr($der, $offset, $rLength);
        $offset += $rLength + 1;
        $sLength = ord($der[$offset++]);
        $s = substr($der, $offset, $sLength);
        return str_pad(substr($r, -32), 32, "\x00", STR_PAD_LEFT).str_pad(substr($s, -32), 32, "\x00", STR_PAD_LEFT);
    }

    private function url(string $path): string { return 'http://'.$this->host.$path; }
    private static function b64(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }
    private static function cborHead(int $major, int $value): string
    {
        if ($value < 24) return chr(($major << 5) | $value);
        if ($value < 256) return chr(($major << 5) | 24).chr($value);
        if ($value < 65536) return chr(($major << 5) | 25).pack('n', $value);
        return chr(($major << 5) | 26).pack('N', $value);
    }
    private static function cborInt(int $value): string { return $value >= 0 ? self::cborHead(0, $value) : self::cborHead(1, -1 - $value); }
    private static function cborText(string $value): string { return self::cborHead(3, strlen($value)).$value; }
    private static function cborBytes(string $value): string { return self::cborHead(2, strlen($value)).$value; }
    private static function cborMap(array $pairs): string
    {
        $result = self::cborHead(5, count($pairs));
        foreach ($pairs as [$key, $value]) $result .= $key.$value;
        return $result;
    }
}


/** Test-only observer: preserves the production verifier and captures its exact failure stage. */
class WebAuthnRegistrationDiagnosticVerifier extends WebAuthnVerificationService
{
    public ?string $failureMessage = null;

    public function verifyRegistration(
        string $challengeId,
        array $credentialPayload,
        string $expectedOrigin,
        string $expectedRpId
    ): array {
        try {
            return parent::verifyRegistration($challengeId, $credentialPayload, $expectedOrigin, $expectedRpId);
        } catch (\\RuntimeException $exception) {
            $this->failureMessage = $exception->getMessage();
            throw $exception;
        }
    }
}
