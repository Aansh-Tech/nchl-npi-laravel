<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * What NPI answered when the request to pay was raised.
 *
 * The envelope carries `responseCode` and the request's own state lives one
 * level down under `data`, which is why both are kept: the pair is the outcome.
 */
final readonly class R2pRequestResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseDescription,
        public string $requestToPayId,
        public string $originatorUniqueId,
        public string $status,
        public ?string $requestExpiryDate,
        public ?Money $amount = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(
        array $payload,
        string $responseCode,
        string $responseDescription,
    ): self {
        $data = Cast::asStringMap($payload['data'] ?? $payload['responseData'] ?? null);

        return new self(
            responseCode: $responseCode,
            responseDescription: $responseDescription,
            requestToPayId: Cast::asString($data['requestToPayId'] ?? null),
            originatorUniqueId: Cast::asString($data['originatorUniqueId'] ?? null),
            status: Cast::asString($data['status'] ?? null),
            // Documented as part of the success payload only; a failure envelope
            // has `data: null` and therefore no expiry.
            requestExpiryDate: Cast::asNullableString($data['requestExpiryDate'] ?? null),
            amount: self::money($data['amount'] ?? null),
            raw: $payload,
        );
    }

    /**
     * NPI accepted the request and a `requestToPayId` now exists. `RECEIVED` is
     * the only status that means the payer has been asked; anything else (or a
     * missing id) leaves the payee with nothing to poll.
     */
    public function wasReceived(): bool
    {
        return $this->responseCode === '000'
          && strtoupper($this->status) === 'RECEIVED'
          && $this->requestToPayId !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseDescription' => $this->responseDescription,
            'requestToPayId' => $this->requestToPayId,
            'originatorUniqueId' => $this->originatorUniqueId,
            'status' => $this->status,
            'requestExpiryDate' => $this->requestExpiryDate,
            'amount' => $this->amount?->toDecimal(),
        ];
    }

    private static function money(mixed $value): ?Money
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return Money::fromDecimal($value);
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return Money::fromDecimal(trim($value));
        }

        return null;
    }
}
