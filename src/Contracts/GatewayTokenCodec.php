<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Contracts;

/**
 * The NPI Billers Gateway hands the host app an opaque token and expects one
 * back. The specification (§4.4) requires that token to be a JWT signed with
 * JWS and then encrypted with JWE — signing alone leaks the claims to anyone
 * holding the iframe page, and encrypting alone leaves them unauthenticated.
 *
 * Keeping this behind an interface lets the package be used where a different
 * crypto stack (libsodium, phpseclib, an HSM) is mandated, and it keeps the
 * domain testable without touching OpenSSL.
 */
interface GatewayTokenCodec
{
    /**
     * Sign the claims (JWS) and encrypt the result (JWE) into one compact token.
     *
     * @param  array<string, mixed>  $payload
     */
    public function encode(array $payload): string;

    /**
     * Decrypt (JWE), then verify (JWS) and return the original claims.
     *
     * @return array<string, mixed>
     */
    public function decode(string $token): array;
}
