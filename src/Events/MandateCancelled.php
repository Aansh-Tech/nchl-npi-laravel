<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Events;

use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * NPI notified the member that a mandate was cancelled (specification §9.2.7).
 *
 * Fired after the inbound request has been parsed, so a listener may persist the
 * cancellation or stop collecting against the mandate. The inbound controller
 * answers NPI itself, so nothing else has to happen in reply.
 *
 * The payload is kept as typed fields rather than a data object because this
 * message has no outcome to interpret — it is a notification, not a result.
 */
final readonly class MandateCancelled
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $identifier,
        public string $participantId,
        public string $userIdentifier,
        public ?Money $amount,
        public string $debitType,
        public string $mobileNo,
        public string $email,
        public string $mandateToken,
        public string $mandateTokenNickName,
        public string $mandateTokenType,
        public string $entryId,
        public ?string $remarks,
        public string $connection,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload, string $connection): self
    {
        $entryId = Cast::asString($payload['entryId'] ?? null);
        $participantId = Cast::asString($payload['participantId'] ?? null);

        // entryId and participantId identify the notification. Without them the
        // acknowledgement cannot be signed, so a malformed message is rejected
        // here rather than acknowledged with a signature over empty values.
        if ($entryId === '' || $participantId === '') {
            throw new ValidationException(
                'An NPI mandate cancellation notification must carry both [entryId] and [participantId].'
            );
        }

        return new self(
            identifier: Cast::asString($payload['identifier'] ?? null),
            participantId: $participantId,
            userIdentifier: Cast::asString($payload['userIdentifier'] ?? null),
            amount: self::money($payload['amount'] ?? null),
            debitType: strtoupper(Cast::asString($payload['debitType'] ?? null)),
            mobileNo: Cast::asString($payload['mobileNo'] ?? null),
            email: Cast::asString($payload['email'] ?? null),
            mandateToken: Cast::asString($payload['mandateToken'] ?? null),
            mandateTokenNickName: Cast::asString($payload['mandateTokenNickName'] ?? null),
            mandateTokenType: Cast::asString($payload['mandateTokenType'] ?? null),
            entryId: $entryId,
            remarks: Cast::asNullableString($payload['remarks'] ?? null),
            connection: $connection,
            raw: $payload,
        );
    }

    /**
     * The string NPI signs on the way in. Kept beside the parse so a listener
     * can re-verify the message itself if it stores the raw body.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->participantId,
            $this->identifier,
            $this->userIdentifier,
            $this->mobileNo,
            $this->email,
            $this->amount,
            $this->debitType,
            $this->mandateToken,
            $this->mandateTokenType,
        ]);
    }

    /**
     * The string the member signs back in the acknowledgement:
     * `identifier,participantId,entryId`.
     */
    public function acknowledgementSegment(): TokenString
    {
        return TokenString::of([
            $this->identifier,
            $this->participantId,
            $this->entryId,
        ]);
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
