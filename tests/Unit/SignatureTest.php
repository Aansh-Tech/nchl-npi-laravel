<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests\Unit;

use Aansh\NchlNpi\Client\KeyStore;
use Aansh\NchlNpi\Client\SignatureSigner;
use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Exceptions\ConfigurationException;
use Aansh\NchlNpi\Exceptions\MalformedSignatureException;
use Aansh\NchlNpi\Support\TokenString;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    private function config(array $overrides = []): ConnectionConfig
    {
        return ConnectionConfig::fromArray('test', array_merge([
            'client_id' => 'c',
            'client_secret' => 's',
            'username' => 'u',
            'password' => 'p',
            'user_id' => 'TESTUSER@999',
            'base_url' => 'https://npi.test',
            'private_key' => (string) file_get_contents(__DIR__.'/../Fixtures/keys/private.pem'),
        ], $overrides));
    }

    #[Test]
    public function it_signs_and_verifies_the_canonical_string(): void
    {
        $signer = new SignatureSigner(new KeyStore);
        $config = $this->config();
        $tokenString = TokenString::of(['A', '100.00', 'NPR']);

        $signature = $signer->sign($config, $tokenString);

        self::assertNotSame('', $signature);
        self::assertTrue($signer->verify($config, (string) $tokenString, $signature));
    }

    #[Test]
    public function a_tampered_string_fails_verification(): void
    {
        $signer = new SignatureSigner(new KeyStore);
        $config = $this->config();

        $signature = $signer->sign($config, TokenString::of(['A', '100.00']));

        self::assertFalse($signer->verify($config, 'A,999.00', $signature));
    }

    #[Test]
    public function a_tampered_signature_fails_verification(): void
    {
        $signer = new SignatureSigner(new KeyStore);
        $config = $this->config();

        self::assertFalse($signer->verify($config, 'A,100.00', 'bm90LWEtc2lnbmF0dXJl'));
    }

    #[Test]
    public function it_produces_base64(): void
    {
        $signer = new SignatureSigner(new KeyStore);
        $signature = $signer->sign($this->config(), TokenString::of(['x']));

        self::assertNotFalse(base64_decode($signature, true));
    }

    #[Test]
    public function the_same_string_signs_deterministically_with_pkcs1_padding(): void
    {
        // RSASSA-PKCS1-v1_5 is deterministic, which is what lets a fixed sample
        // be asserted in a fixture. If this ever changes, the algorithm changed.
        $signer = new SignatureSigner(new KeyStore);
        $config = $this->config();
        $tokenString = TokenString::of(['deterministic']);

        self::assertSame(
            $signer->sign($config, $tokenString),
            $signer->sign($config, $tokenString),
        );
    }

    #[Test]
    public function it_opens_a_pkcs12_keystore_with_its_passphrase(): void
    {
        $signer = new SignatureSigner(new KeyStore);

        $config = $this->config([
            'private_key' => null,
            'pfx_path' => __DIR__.'/../Fixtures/keys/keystore.p12',
            'pfx_passphrase' => 'test-passphrase',
        ]);

        $signature = $signer->sign($config, TokenString::of(['a']));

        self::assertTrue($signer->verify($config, 'a', $signature));
    }

    #[Test]
    public function a_wrong_keystore_passphrase_fails_loudly(): void
    {
        $signer = new SignatureSigner(new KeyStore);

        $config = $this->config([
            'private_key' => null,
            'pfx_path' => __DIR__.'/../Fixtures/keys/keystore.p12',
            'pfx_passphrase' => 'wrong-passphrase',
        ]);

        $this->expectException(MalformedSignatureException::class);

        $signer->sign($config, TokenString::of(['a']));
    }

    #[Test]
    public function signing_without_material_is_a_configuration_error(): void
    {
        $signer = new SignatureSigner(new KeyStore);

        $config = $this->config(['private_key' => null]);

        $this->expectException(ConfigurationException::class);

        $signer->sign($config, TokenString::of(['a']));
    }
}
