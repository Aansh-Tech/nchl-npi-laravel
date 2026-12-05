<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * A resolved VPA: the masked account NPI will debit on behalf of the address.
 *
 * The account name and number are masked by NPI (`ANKI*****PANE`,
 * `0010********0018`) — they are for display and confirmation, not for
 * addressing a transfer, so they are kept verbatim.
 *
 * `requestIdentifier` must be echoed back on the `pay()` call, which is why it
 * is promoted out of `raw`.
 */
final readonly class VpaAccount
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $requestIdentifier,
        public string $originatorUniqueId,
        public string $vpa,
        public string $bankId,
        public string $accountName,
        public string $accountId,
        public string $branchId,
        public string $token,
        public string $responseCode = '',
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data  The `responseData` block.
     */
    public static function fromArray(array $data, string $responseCode = ''): self
    {
        return new self(
            requestIdentifier: Cast::asString($data['requestIdentifier'] ?? null),
            originatorUniqueId: Cast::asString($data['originatorUniqueId'] ?? null),
            vpa: Cast::asString($data['vpa'] ?? null),
            bankId: Cast::asString($data['bankId'] ?? null),
            accountName: Cast::asString($data['acctName'] ?? $data['accountName'] ?? null),
            accountId: Cast::asString($data['accountId'] ?? null),
            branchId: Cast::asString($data['branchId'] ?? null),
            token: Cast::asString($data['token'] ?? null),
            responseCode: $responseCode,
            raw: $data,
        );
    }

    /** The address resolved to a usable account. */
    public function isResolved(): bool
    {
        // A missing response code is not a rejection: this object is only built
        // from a decoded `responseData` block, which NPI sends on success.
        return $this->responseCode === '' || $this->responseCode === '000';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'requestIdentifier' => $this->requestIdentifier,
            'originatorUniqueId' => $this->originatorUniqueId,
            'vpa' => $this->vpa,
            'bankId' => $this->bankId,
            'acctName' => $this->accountName,
            'accountId' => $this->accountId,
            'branchId' => $this->branchId,
            'token' => $this->token,
            'responseCode' => $this->responseCode,
            'resolved' => $this->isResolved(),
        ];
    }
}
