<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Contracts;

/**
 * Verifies an inbound message against NCHL's signature.
 *
 * Split from SignatureSigner because its input is asymmetric: outbound signing
 * uses the member's own key, but inbound messages are signed by NCHL with
 * NCHL's certificate, so verification needs the public key the member supplied
 * (their CA bundle) rather than one derived from their private key.
 */
interface InboundSignatureVerifier
{
    /**
     * @param  string  $plain  The canonical token string rebuilt from the
     *                         request's own fields.
     * @param  string  $signature  The base64 `token` the sender provided.
     */
    public function verify(string $plain, string $signature): bool;
}
