<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\TokenString;

/**
 * A request to cancel an e-mandate (specification §9.2.4).
 *
 * Modelled as a request object because the signed string is derived from the
 * caller's intent, not from a response.
 */
final readonly class MandateCancellation
{
    public function __construct(
        public string $participantId,
        public string $identifier,
        public string $userIdentifier,
        public string $mandateToken,
        public string $cancelReasonCode,
        public string $cancelReasonMessage,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'participantId' => $this->participantId,
            'identifier' => $this->identifier,
            'userIdentifier' => $this->userIdentifier,
            'mandateToken' => $this->mandateToken,
            'cancelReasonCode' => $this->cancelReasonCode,
            'cancelReasonMessage' => $this->cancelReasonMessage,
        ];
    }

    /**
     * Everything the signature covers except the NPI user id, which the domain
     * appends last so the optional semicolon terminator lands on it.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->participantId,
            $this->identifier,
            $this->userIdentifier,
            $this->mandateToken,
            $this->cancelReasonCode,
        ]);
    }
}
