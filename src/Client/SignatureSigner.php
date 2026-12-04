<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Exceptions\MalformedSignatureException;
use Aansh\NchlNpi\Support\TokenString;

/**
 * Signs the canonical token string with the member's PKCS#12 key using
 * SHA256withRSA, and base64-encodes the result — exactly as the NPI
 * specification's "Digital Signature" section prescribes.
 *
 * The important distinction from a body signature: NCHL does not hash the JSON.
 * It re-derives a comma-joined field list from the request and verifies the
 * signature over *that string*. Signing the body would produce a token NCHL
 * rejects with E003 INVALID TOKEN.
 */
final class SignatureSigner
{
    public function __construct(
        private readonly KeyStore $keys,
    ) {}

    /**
     * Sign a canonical token string and return base64, ready for body["token"].
     */
    public function sign(ConnectionConfig $config, TokenString $tokenString): string
    {
        $key = $this->keys->privateKey($config);

        // openssl_sign() writes the raw signature into this buffer by reference.
        $signature = '';

        $ok = openssl_sign((string) $tokenString, $signature, $key, OPENSSL_ALGO_SHA256);

        if ($ok !== true) {
            throw new MalformedSignatureException(sprintf(
                'Unable to sign the NPI token string for connection [%s].',
                $config->name,
            ));
        }

        // openssl_sign() fills this buffer by reference and OpenSSL's stub leaves
        // it untyped, so narrow it before use.
        if (! is_string($signature)) {
            throw new MalformedSignatureException(sprintf(
                'NPI connection [%s] produced a signature of an unexpected type.',
                $config->name,
            ));
        }

        return base64_encode($signature);
    }

    /**
     * Verify a signature produced by NCHL against the canonical string. Used by
     * the inbound webhook middleware and by round-trip tests.
     */
    public function verify(ConnectionConfig $config, string $plain, string $signature): bool
    {
        $decoded = base64_decode($signature, true);

        if ($decoded === false || $decoded === '') {
            return false;
        }

        $key = $this->keys->publicKeyFromPrivate($config);

        return openssl_verify($plain, $decoded, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Verify against an explicit public key, for the case where NCHL signs with
     * a different certificate than the member's own.
     */
    public function verifyWithKey(string $publicKeyPem, string $plain, string $signature): bool
    {
        $decoded = base64_decode($signature, true);

        if ($decoded === false || $decoded === '') {
            return false;
        }

        $key = openssl_pkey_get_public($publicKeyPem);

        if ($key === false) {
            return false;
        }

        return openssl_verify($plain, $decoded, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public function forget(): void
    {
        $this->keys->flush();
    }
}
