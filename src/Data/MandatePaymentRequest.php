<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * A request to stage a payment against an e-mandate (specification §9.2.2).
 *
 * Modelled as a request object for the same reason as VpaPayment: the signed
 * string is derived from what the caller intends to send, so there is nothing
 * to parse back.
 */
final readonly class MandatePaymentRequest
{
    /**
     * @param  string  $mandateToken  The token from the authorised mandate, not
     *                                the one-time token the stage call returns.
     */
    public function __construct(
        public string $participantId,
        public string $mandateToken,
        public string $userIdentifier,
        public Money $amount,
        public string $appId,
        public string $instructionId,
        public string $refId,
        public ?string $particulars = null,
        public ?string $remarks = null,
        public ?string $addnField1 = null,
        public ?string $addnField2 = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // The optional fields are omitted rather than sent as null: NPI
        // validates the fields it receives, and an explicit null for a
        // conditional field surfaces as a field error.
        return array_filter([
            'participantId' => $this->participantId,
            'mandateToken' => $this->mandateToken,
            'userIdentifier' => $this->userIdentifier,
            'amount' => $this->amount,
            'appId' => $this->appId,
            'instructionId' => $this->instructionId,
            'refId' => $this->refId,
            'particulars' => $this->particulars,
            'remarks' => $this->remarks,
            'addnField1' => $this->addnField1,
            'addnField2' => $this->addnField2,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Everything the signature covers except the NPI user id, which the domain
     * appends last so the optional semicolon terminator lands on it.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->participantId,
            $this->mandateToken,
            $this->userIdentifier,
            $this->amount,
            $this->appId,
            $this->instructionId,
            $this->refId,
        ]);
    }
}
