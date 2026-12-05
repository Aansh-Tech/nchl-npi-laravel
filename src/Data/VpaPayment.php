<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * A request to pay a VPA from the member's own debtor account.
 *
 * Modelled as a request object, unlike the other VPA types: NPI echoes the
 * fields back, but the signed string has to be derived from what the caller
 * intends to send, not from what came back — so there is nothing to parse.
 */
final readonly class VpaPayment
{
    public function __construct(
        public string $originatorUniqueId,
        public string $vpa,
        public string $bankId,
        public string $requestIdentifier,
        public string $debtorAgent,
        public string $debtorBranch,
        public string $debtorAccountId,
        public string $debtorName,
        public Money $amount,
        public ?string $remark = null,
    ) {}

    /**
     * The JSON body, without the signature. NCHL appends `token` to this.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'requestIdentifier' => $this->requestIdentifier,
            'originatorUniqueId' => $this->originatorUniqueId,
            'vpa' => $this->vpa,
            'bankId' => $this->bankId,
            'debtorAgent' => $this->debtorAgent,
            'debtorBranch' => $this->debtorBranch,
            'debtorAccountId' => $this->debtorAccountId,
            'debtorName' => $this->debtorName,
            'amount' => $this->amount,
            'remark' => $this->remark,
        ];
    }

    /**
     * Everything the signature covers except the NPI user id, which the domain
     * appends last so the optional semicolon terminator lands on it.
     *
     * Note the ordering is *not* the JSON ordering: NCHL signs
     * originatorUniqueId first and requestIdentifier second.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->originatorUniqueId,
            $this->requestIdentifier,
            $this->vpa,
            $this->bankId,
            $this->debtorAgent,
            $this->debtorBranch,
            $this->debtorAccountId,
            $this->amount,
        ]);
    }
}
