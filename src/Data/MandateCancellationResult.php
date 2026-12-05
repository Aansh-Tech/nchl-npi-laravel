<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * What NPI answered to an e-mandate cancellation (specification §9.2.4).
 *
 * The mandate fields are echoed back so the member can persist the cancellation
 * against the right mandate without re-reading the request.
 */
final readonly class MandateCancellationResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseMessage,
        public string $participantId,
        public string $identifier,
        public string $userIdentifier,
        public string $mandateToken,
        public string $cancelReasonCode,
        public string $cancelReasonMessage,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        // The acknowledgement nests the echoed fields under `data` or
        // `responseData`; read both so a shape change does not blank them.
        $data = Cast::asStringMap($payload['data'] ?? $payload['responseData'] ?? null);
        $source = $data === [] ? $payload : $data;

        return new self(
            responseCode: Cast::asString($payload['responseCode'] ?? null),
            responseMessage: Cast::asString($payload['responseMessage'] ?? null),
            participantId: Cast::asString($source['participantId'] ?? null),
            identifier: Cast::asString($source['identifier'] ?? null),
            userIdentifier: Cast::asString($source['userIdentifier'] ?? null),
            mandateToken: Cast::asString($source['mandateToken'] ?? null),
            cancelReasonCode: Cast::asString($source['cancelReasonCode'] ?? null),
            cancelReasonMessage: Cast::asString($source['cancelReasonMessage'] ?? null),
            raw: $payload,
        );
    }

    public function isCancelled(): bool
    {
        return $this->responseCode === '000';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
            'participantId' => $this->participantId,
            'identifier' => $this->identifier,
            'userIdentifier' => $this->userIdentifier,
            'mandateToken' => $this->mandateToken,
            'cancelReasonCode' => $this->cancelReasonCode,
            'cancelReasonMessage' => $this->cancelReasonMessage,
            'cancelled' => $this->isCancelled(),
        ];
    }
}
