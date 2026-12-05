<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * What NPI answered to a mandate payment verification (specification §9.2.6).
 *
 * This is the reconciliation probe for a timed-out credit: it asks NPI whether a
 * given payment token was actually paid, which is the alternative to raising a
 * new payment (§9.2.8). `responseStatus` carries the verdict, not the code — a
 * paid token answers `PAID`.
 */
final readonly class MandateVerification
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseStatus,
        public string $responseMessage,
        public ?string $debitReasonDescription,
        public ?string $creditReasonDescription,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            responseCode: Cast::asString($payload['responseCode'] ?? null),
            responseStatus: strtoupper(Cast::asString($payload['responseStatus'] ?? null)),
            responseMessage: Cast::asString($payload['responseMessage'] ?? null),
            debitReasonDescription: Cast::asNullableString($payload['debitReasonDesc'] ?? null),
            creditReasonDescription: Cast::asNullableString($payload['creditReasonDesc'] ?? null),
            raw: $payload,
        );
    }

    /**
     * NPI confirms the payment landed. `PAID` is the only status that means the
     * money is accounted for; the code is not decisive here.
     */
    public function isPaid(): bool
    {
        return $this->responseStatus === 'PAID';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseStatus' => $this->responseStatus,
            'responseMessage' => $this->responseMessage,
            'debitReasonDesc' => $this->debitReasonDescription,
            'creditReasonDesc' => $this->creditReasonDescription,
            'paid' => $this->isPaid(),
        ];
    }
}
