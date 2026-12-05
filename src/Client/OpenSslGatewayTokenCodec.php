<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Contracts\GatewayTokenCodec;
use Aansh\NchlNpi\Exceptions\MalformedSignatureException;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\JsonBody;

/**
 * The JWS-then-JWE codec the NPI Billers Gateway specification (§4.4) mandates.
 *
 * ## Why two layers, in this order
 *
 * Sign-then-encrypt is the only order that is both confidential and
 * authenticated. Signing the plaintext and *then* encrypting proves authorship
 * to the holder of the decryption key, and only that holder learns the claims.
 * Encrypt-then-sign would broadcast a signature over ciphertext anyone can
 * observe, and sign-after-encrypt lets an attacker re-sign a payload they
 * cannot read. The gateway validates exactly this order, so it is not a free
 * choice.
 *
 *   JWS  = base64url({"alg":"RS256","typ":"JWT"}) . base64url(claims) . base64url(sig)
 *   JWE  = base64url({"alg":"RSA-OAEP-256","enc":"A256GCM",...}) . base64url(encrypted CEK) . iv . ciphertext . tag
 *
 * RS256 is RSA PKCS#1 v1.5 with SHA-256 — the same primitive SignatureSigner
 * already uses for the body `token` field, so one key pair covers both. A256GCM
 * is AES-256-GCM: one authenticated cipher instead of encrypt+HMAC, so a
 * tampered ciphertext fails at decrypt time with no separate MAC to check.
 *
 * ## What this can and cannot do without NCHL's public key
 *
 * JWE is *asymmetric*: to encrypt for NCHL you must hold NCHL's public key, and
 * NCHL supplies that out of band (it is the same certificate family as the CA
 * bundle in `ca_path`). Without it this codec can only encrypt to *our own*
 * public key — which round-trips locally and exercises every code path, but is
 * useless to NCHL, because only we can unwrap it.
 *
 * Pass `$recipientPublicKeyPem` to encrypt toward the counterparty. When it is
 * omitted the fallback is documented rather than silent: `encode()` wraps the
 * content key to our own public key, `decode()` unwraps with our private key,
 * and verification falls back to our own public key. Production use against the
 * real gateway therefore *requires* that argument.
 *
 * One further limitation is PHP's, not this class's: OpenSSL's OAEP padding in
 * `openssl_public_encrypt()` is fixed to SHA-1 / MGF1-SHA1. PHP exposes no way
 * to select the OAEP digest, so a strict RSA-OAEP-256 peer (which the spec
 * names) will reject this key wrap. The header is still written as
 * `RSA-OAEP-256` because that is what the specification says the token is, and
 * swapping in a JWE implementation that really does OAEP-256 (phpseclib,
 * web-token/jwt-framework) is a constructor argument away, since the domain
 * depends only on GatewayTokenCodec.
 *
 * ## Key material
 *
 * The specification's confirm call (§4.7) is signed with the *NPI* key, which
 * is a different certificate from the *NPI Billers* key used here. Until
 * `ConnectionConfig` grows `billers_private_key` / `billers_pfx_path` (owned by
 * another change), the gateway domain accepts that key material through its own
 * constructor — see `BillersGateway`'s docblock.
 */
final class OpenSslGatewayTokenCodec implements GatewayTokenCodec
{
    private const JWE_ALG = 'RSA-OAEP-256';

    private const JWE_ENC = 'A256GCM';

    /** A256GCM wants a 256-bit key and a 96-bit nonce; both are fixed by the spec. */
    private const CONTENT_KEY_BYTES = 32;

    private const IV_BYTES = 12;

    private const TAG_BYTES = 16;

    /**
     * @param  string|null  $recipientPublicKeyPem  PEM of the *counterparty's* public key.
     *                                              See the class docblock: without it the codec
     *                                              only round-trips against itself.
     */
    public function __construct(
        private readonly KeyStore $keys,
        private readonly ConnectionConfig $config,
        private readonly ?string $recipientPublicKeyPem = null,
    ) {}

    /**
     * Sign the claims with our private key, then encrypt the JWS to the
     * counterparty.
     *
     * @param  array<string, mixed>  $payload
     */
    public function encode(array $payload): string
    {
        $jws = $this->sign($payload);

        return $this->encrypt($jws);
    }

    /**
     * Decrypt with our private key, then verify the inner signature.
     *
     * @return array<string, mixed>
     */
    public function decode(string $token): array
    {
        $jws = $this->decrypt($token);

        return $this->verify($jws);
    }

    // --------------------------------------------------------------- JWS side

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload): string
    {
        // `typ: JWT` is what makes the nested value recognisably a JWT rather
        // than an arbitrary blob; the gateway inspects it.
        $header = $this->base64Url(JsonBody::encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64Url(JsonBody::encode($payload));

        $signingInput = $header.'.'.$claims;

        $signature = '';

        $ok = openssl_sign($signingInput, $signature, $this->keys->privateKey($this->config), OPENSSL_ALGO_SHA256);

        if ($ok !== true || ! is_string($signature) || $signature === '') {
            throw new MalformedSignatureException(sprintf(
                'Unable to build the NPI Billers Gateway JWS for connection [%s].',
                $this->config->name,
            ));
        }

        return $signingInput.'.'.$this->base64Url($signature);
    }

    /**
     * @return array<string, mixed>
     */
    private function verify(string $jws): array
    {
        $segments = explode('.', $jws);

        if (count($segments) !== 3) {
            throw new ValidationException(
                'The NPI Billers Gateway token payload is not a compact JWS (expected 3 segments).'
            );
        }

        [$header, $claims, $signature] = $segments;

        $rawSignature = $this->base64UrlDecode($signature);

        // Verification uses the *sender's* public key. When the caller supplied
        // a counterparty key we verify with it; otherwise we are round-tripping
        // our own tokens and our derived public half is correct.
        $publicKey = $this->recipientPublicKeyPem !== null
          ? $this->publicKeyFrom($this->recipientPublicKeyPem)
          : $this->keys->publicKeyFromPrivate($this->config);

        if (openssl_verify($header.'.'.$claims, $rawSignature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new MalformedSignatureException(
                'The NPI Billers Gateway token signature did not verify against the expected key.'
            );
        }

        $decoded = json_decode($this->base64UrlDecode($claims), true);

        if (! is_array($decoded)) {
            throw new ValidationException('The NPI Billers Gateway JWS payload is not a JSON object.');
        }

        return Cast::asStringMap($decoded);
    }

    // --------------------------------------------------------------- JWE side

    /**
     * Compact JWE serialisation, RSA-OAEP-256 key wrap + A256GCM content.
     */
    private function encrypt(string $plaintext): string
    {
        $header = $this->base64Url(JsonBody::encode([
            'alg' => self::JWE_ALG,
            'enc' => self::JWE_ENC,
            // `cty` announces that the plaintext is itself a JWS, which is how a
            // peer knows to unwrap one more layer. RFC 7516 §4.1.12.
            'cty' => 'JWT',
        ]));

        $contentKey = random_bytes(self::CONTENT_KEY_BYTES);

        $encryptedKey = '';

        $ok = openssl_public_encrypt(
            $contentKey,
            $encryptedKey,
            $this->recipientKey(),
            OPENSSL_PKCS1_OAEP_PADDING,
        );

        if ($ok !== true || ! is_string($encryptedKey) || $encryptedKey === '') {
            throw new MalformedSignatureException(sprintf(
                'Unable to wrap the NPI Billers Gateway content key for connection [%s].',
                $this->config->name,
            ));
        }

        $iv = random_bytes(self::IV_BYTES);
        $tag = '';

        // AAD is the base64url protected header, exactly as RFC 7516 §5.1 step 14
        // defines it. Binding the header into the tag stops an attacker
        // downgrading `alg`/`enc` without invalidating the message.
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $contentKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $header,
            self::TAG_BYTES,
        );

        if ($ciphertext === false || $tag === '') {
            throw new MalformedSignatureException(sprintf(
                'Unable to encrypt the NPI Billers Gateway token for connection [%s].',
                $this->config->name,
            ));
        }

        return implode('.', [
            $header,
            $this->base64Url($encryptedKey),
            $this->base64Url($iv),
            $this->base64Url($ciphertext),
            $this->base64Url($tag),
        ]);
    }

    private function decrypt(string $token): string
    {
        $segments = explode('.', $token);

        if (count($segments) !== 5) {
            throw new ValidationException(
                'The NPI Billers Gateway token is not a compact JWE (expected 5 segments).'
            );
        }

        [$header, $encryptedKey, $iv, $ciphertext, $tag] = $segments;

        $rawKey = $this->base64UrlDecode($encryptedKey);

        $contentKey = '';

        $ok = openssl_private_decrypt(
            $rawKey,
            $contentKey,
            $this->keys->privateKey($this->config),
            OPENSSL_PKCS1_OAEP_PADDING,
        );

        if ($ok !== true || ! is_string($contentKey) || $contentKey === '') {
            throw new ValidationException(
                'The NPI Billers Gateway token could not be decrypted with this connection\'s key.'
            );
        }

        $plaintext = openssl_decrypt(
            $this->base64UrlDecode($ciphertext),
            'aes-256-gcm',
            $contentKey,
            OPENSSL_RAW_DATA,
            $this->base64UrlDecode($iv),
            $this->base64UrlDecode($tag),
            $header,
        );

        if ($plaintext === false) {
            // GCM failure means either the key is wrong or the ciphertext, IV,
            // tag or header was altered. The distinction does not matter: the
            // token is untrusted either way.
            throw new ValidationException(
                'The NPI Billers Gateway token failed authenticated decryption (A256GCM tag mismatch).'
            );
        }

        return $plaintext;
    }

    /**
     * The key the content key is wrapped to: the counterparty's if we were given
     * one, otherwise our own (local round-trip only — see the class docblock).
     */
    private function recipientKey(): \OpenSSLAsymmetricKey
    {
        if ($this->recipientPublicKeyPem !== null) {
            return $this->publicKeyFrom($this->recipientPublicKeyPem);
        }

        $details = openssl_pkey_get_details($this->keys->privateKey($this->config));

        if ($details === false || ! isset($details['key']) || ! is_string($details['key'])) {
            throw new MalformedSignatureException(sprintf(
                'NPI Billers Gateway connection [%s] signing key has no usable public half.',
                $this->config->name,
            ));
        }

        return $this->publicKeyFrom($details['key']);
    }

    private function publicKeyFrom(string $pem): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($pem);

        if ($key === false) {
            throw new ValidationException(
                'The NPI Billers Gateway recipient public key is not a valid PEM public key.'
            );
        }

        return $key;
    }

    // ----------------------------------------------------------- base64url I/O

    /**
     * base64url without padding (RFC 7515 §2). Padding is stripped so the token
     * stays safe to drop into a URL or an HTML attribute untouched.
     */
    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $normalised = strtr($value, '-_', '+/');

        // base64_decode() tolerates missing padding but restores it anyway so
        // the length is always a multiple of four.
        $remainder = strlen($normalised) % 4;

        if ($remainder !== 0) {
            $normalised .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($normalised, true);

        if ($decoded === false) {
            throw new ValidationException('The NPI Billers Gateway token contains invalid base64url data.');
        }

        return $decoded;
    }
}
