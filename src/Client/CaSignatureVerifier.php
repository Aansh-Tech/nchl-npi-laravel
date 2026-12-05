<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Contracts\InboundSignatureVerifier;

/**
 * Verifies inbound NPI traffic against the configured CA bundle.
 *
 * Fails closed on purpose: if no CA is configured there is no way to prove the
 * message came from NCHL, and an unverified inbound R2P message is a direct
 * instruction to move a customer's money. Returning false turns that into a
 * 401 rather than a debit.
 */
final class CaSignatureVerifier implements InboundSignatureVerifier
{
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly KeyStore $keys,
        private readonly SignatureSigner $signer,
    ) {}

    public function verify(string $plain, string $signature): bool
    {
        // caBundle() throws when a path is set but unreadable — that is a
        // misconfiguration the caller must see, not a silent "not signed".
        $pem = $this->keys->caBundle($this->config);

        if ($pem === null) {
            return false;
        }

        return $this->signer->verifyWithKey($pem, $plain, $signature);
    }
}
