<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Unit;

use Aansh\NchlNpi\Client\KeyStore;
use Aansh\NchlNpi\Client\OpenSslGatewayTokenCodec;
use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Exceptions\MalformedSignatureException;
use Aansh\NchlNpi\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The gateway token is the one place in this package where being wrong is
 * invisible: a token NCHL cannot read looks exactly like a token it can, right
 * up until the iframe refuses to load. These tests pin the envelope shapes.
 */
final class GatewayTokenCodecTest extends TestCase
{
    #[Test]
    public function encode_then_decode_round_trips_the_payload(): void
    {
        $codec = $this->codec();

        $claims = [
            'participant_code' => 'himalayan',
            'session_id' => 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
            'channel' => 'web',
            'txn_type' => 'RT',
        ];

        self::assertSame($claims, $codec->decode($codec->encode($claims)));
    }

    #[Test]
    public function a_tampered_jws_segment_fails_verification(): void
    {
        $codec = $this->codec();

        $jws = $this->invoke($codec, 'sign', [[
            'participant_code' => 'himalayan',
            'session_id' => 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
            'channel' => 'web',
        ]]);

        self::assertIsString($jws);

        $segments = explode('.', $jws);
        self::assertCount(3, $segments);

        // Flip one byte of the signature so it is still well-formed base64url but
        // no longer the signature over the header+claims.
        $signature = $segments[2];
        $signature[0] = $signature[0] === 'A' ? 'B' : 'A';
        $segments[2] = $signature;

        // Re-wrap the tampered JWS as a valid JWE so the failure comes from the
        // signature check and not from GCM: we are testing the JWS layer.
        $token = $this->invoke($codec, 'encrypt', [implode('.', $segments)]);

        self::assertIsString($token);

        $this->expectException(MalformedSignatureException::class);

        $codec->decode($token);
    }

    #[Test]
    public function the_token_is_a_compact_jwe_with_five_segments(): void
    {
        $token = $this->codec()->encode(['participant_code' => 'himalayan']);

        self::assertCount(5, explode('.', $token));
    }

    #[Test]
    public function the_encrypted_content_is_a_compact_jws_with_three_segments(): void
    {
        $codec = $this->codec();

        $inner = $this->invoke($codec, 'decrypt', [$codec->encode(['participant_code' => 'himalayan'])]);

        self::assertIsString($inner);
        self::assertCount(3, explode('.', $inner), 'The JWE plaintext must itself be a JWS.');
    }

    #[Test]
    public function base64url_output_has_no_plus_slash_or_padding(): void
    {
        $token = $this->codec()->encode([
            'participant_code' => 'himalayan',
            // Deliberately non-ASCII and long, to push the encoder through
            // multi-byte and padding-boundary cases.
            'session_id' => 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
            'channel' => 'web',
            'note' => str_repeat('npi billers gateway ', 8).'✔',
        ]);

        self::assertStringNotContainsString('+', $token);
        self::assertStringNotContainsString('/', $token);
        self::assertStringNotContainsString('=', $token);
    }

    #[Test]
    public function a_malformed_token_is_rejected_as_validation_not_a_crash(): void
    {
        $this->expectException(ValidationException::class);

        $this->codec()->decode('not-a-jwe');
    }

    /**
     * The codec encrypts to its own public key when no recipient key was given,
     * which is the documented local round-trip mode.
     */
    private function codec(?string $recipientPublicKeyPem = null): OpenSslGatewayTokenCodec
    {
        $config = ConnectionConfig::fromArray('test', [
            'client_id' => 'c',
            'client_secret' => 's',
            'username' => 'u',
            'password' => 'p',
            'user_id' => 'TESTUSER@999',
            'base_url' => 'https://npi.test',
            'private_key' => (string) file_get_contents(__DIR__.'/../Fixtures/keys/private.pem'),
        ]);

        return new OpenSslGatewayTokenCodec(new KeyStore, $config, $recipientPublicKeyPem);
    }

    /**
     * Reach into the private JWS/JWE halves so the two layers can be asserted
     * independently. The public API only ever exposes both at once.
     *
     * @param  list<mixed>  $arguments
     */
    private function invoke(object $object, string $method, array $arguments): mixed
    {
        $reflection = new ReflectionMethod($object, $method);

        return $reflection->invokeArgs($object, $arguments);
    }
}
