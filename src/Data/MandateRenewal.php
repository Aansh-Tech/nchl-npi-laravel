<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * What NPI answered to a token renewal (specification §9.2.5).
 *
 * Renewal is only valid for an *expired* mandate and only for a participant
 * enabled for auto-renewal, which is why the failure codes are mapped rather
 * than passed through: T014/T015/T016 mean three very different things to the
 * caller.
 */
final readonly class MandateRenewal
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseMessage,
        public string $participantId,
        public ?string $mandateToken,
        public ?string $startDate,
        public ?string $expiryDate,
        public ?string $responseStatus,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        // A success nests the renewed token under `responseData`; a failure
        // carries only the envelope, so both levels are read.
        $data = Cast::asStringMap($payload['responseData'] ?? $payload['data'] ?? null);

        return new self(
            responseCode: Cast::asString($payload['responseCode'] ?? null),
            responseMessage: Cast::asString($payload['responseMessage'] ?? null),
            participantId: Cast::asString($data['participantId'] ?? null),
            mandateToken: Cast::asNullableString($data['mandateToken'] ?? null),
            startDate: Cast::asNullableString($data['startDate'] ?? null),
            expiryDate: Cast::asNullableString($data['expiryDate'] ?? null),
            responseStatus: Cast::asNullableString($payload['responseStatus'] ?? null),
            raw: $payload,
        );
    }

    /**
     * Renewed and a new expiry exists. The token alone is not enough: without an
     * expiry the mandate is not usable, so both must be present.
     */
    public function isRenewed(): bool
    {
        return $this->responseCode === '000'
          && $this->mandateToken !== null
          && $this->expiryDate !== null;
    }

    /**
     * The specification's documented renewal failures, expanded to a sentence a
     * caller can act on. Returns null on success or an unrecognised code, so the
     * raw message and code remain the fallback.
     */
    public function failureReason(): ?string
    {
        return match (strtoupper($this->responseCode)) {
            'T014' => 'The participant is enabled for auto-renewal, so this mandate cannot be renewed manually.',
            'T015' => 'The mandate token is invalid or unknown to NPI.',
            'T016' => 'The mandate token is already active; renewal is only valid after it has expired.',
            default => null,
        };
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
            'mandateToken' => $this->mandateToken,
            'startDate' => $this->startDate,
            'expiryDate' => $this->expiryDate,
            'responseStatus' => $this->responseStatus,
            'renewed' => $this->isRenewed(),
            'failureReason' => $this->failureReason(),
        ];
    }
}
