<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * One participant returned by /r2p/v1/participants.
 *
 * `allowedIdentificationCode` is the part that matters: it says how the
 * participant can be addressed, and a payee that ignores it builds a request
 * NPI rejects because it carries an identifier the payer never registered.
 */
final readonly class R2pParticipant
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $participantCode,
        public string $participantName,
        public string $allowedIdentificationCode,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            participantCode: Cast::asString($data['participantCode'] ?? null),
            participantName: Cast::asString($data['participantName'] ?? null),
            allowedIdentificationCode: Cast::asString($data['allowedIdentificationCode'] ?? null),
            raw: $data,
        );
    }

    /** Addressable by mobile number. */
    public function acceptsMobile(): bool
    {
        return $this->code() === 'M';
    }

    /** Addressable by bank account. */
    public function acceptsAccount(): bool
    {
        return $this->code() === 'A';
    }

    /** Addressable by NPI user id. */
    public function acceptsUserId(): bool
    {
        return $this->code() === 'U';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'participantCode' => $this->participantCode,
            'participantName' => $this->participantName,
            'allowedIdentificationCode' => $this->allowedIdentificationCode,
        ];
    }

    /**
     * NPI documents the code in upper case, but compare normalised so a lower
     * case response cannot silently disable every identifier path.
     */
    private function code(): string
    {
        return strtoupper(trim($this->allowedIdentificationCode));
    }
}
