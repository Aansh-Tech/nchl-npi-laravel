<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * What NPI answered to a stage payment call (specification §9.2.2).
 *
 * This is the one-time payment token, not the mandate token: it is valid for
 * five minutes and is what §9.2.3 immediately redeems. Two flags on it decide
 * the next call — `secondaryAuthorizationRequired` means an OTP must be
 * collected before redeeming, and a non-`000` code means there is nothing to
 * redeem at all.
 */
final readonly class PaymentToken
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $participantId,
        public string $paymentToken,
        public Money $amount,
        public ?Money $chargeAmount,
        public string $chargeLiability,
        public string $appId,
        public string $instructionId,
        public string $refId,
        public ?string $particulars,
        public ?string $remarks,
        public ?string $addnField1,
        public ?string $addnField2,
        public bool $secondaryAuthorizationRequired,
        public string $recDate,
        public string $responseCode,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            participantId: Cast::asString($payload['participantId'] ?? null),
            paymentToken: Cast::asString($payload['paymentToken'] ?? null),
            // A failure envelope carries no amount; zero keeps the type honest
            // without inventing a value the caller might act on.
            amount: self::money($payload['amount'] ?? null) ?? Money::zero(),
            chargeAmount: self::money($payload['chargeAmount'] ?? null),
            chargeLiability: Cast::asString($payload['chargeLiability'] ?? null),
            appId: Cast::asString($payload['appId'] ?? null),
            instructionId: Cast::asString($payload['instructionId'] ?? null),
            refId: Cast::asString($payload['refId'] ?? null),
            particulars: Cast::asNullableString($payload['particulars'] ?? null),
            remarks: Cast::asNullableString($payload['remarks'] ?? null),
            addnField1: Cast::asNullableString($payload['addnField1'] ?? null),
            addnField2: Cast::asNullableString($payload['addnField2'] ?? null),
            secondaryAuthorizationRequired: self::flag($payload['secondaryAuthorizationRequired'] ?? null),
            recDate: Cast::asString($payload['recDate'] ?? null),
            responseCode: Cast::asString($payload['responseCode'] ?? null),
            raw: $payload,
        );
    }

    /**
     * An OTP must be collected before §9.2.3, because NPI answered `Y`.
     */
    public function requiresSecondaryAuthorisation(): bool
    {
        return $this->secondaryAuthorizationRequired;
    }

    /**
     * Staged, and therefore redeemable. A missing payment token means there is
     * nothing to send to request payment even when the code looks good.
     */
    public function isSuccessful(): bool
    {
        return $this->responseCode === '000' && $this->paymentToken !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'participantId' => $this->participantId,
            'paymentToken' => $this->paymentToken,
            'amount' => $this->amount->toDecimal(),
            'chargeAmount' => $this->chargeAmount?->toDecimal(),
            'chargeLiability' => $this->chargeLiability,
            'appId' => $this->appId,
            'instructionId' => $this->instructionId,
            'refId' => $this->refId,
            'particulars' => $this->particulars,
            'remarks' => $this->remarks,
            'addnField1' => $this->addnField1,
            'addnField2' => $this->addnField2,
            'secondaryAuthorizationRequired' => $this->secondaryAuthorizationRequired ? 'Y' : 'N',
            'recDate' => $this->recDate,
            'responseCode' => $this->responseCode,
            'requiresSecondaryAuthorisation' => $this->requiresSecondaryAuthorisation(),
            'successful' => $this->isSuccessful(),
        ];
    }

    /**
     * Y/N flag, tolerating the wire form and a real boolean so
     * `fromArray(toArray())` round-trips.
     */
    private static function flag(mixed $value): bool
    {
        $flag = strtoupper(trim(Cast::asString($value)));

        if ($flag === 'Y' || $flag === 'N') {
            return $flag === 'Y';
        }

        return Cast::asBool($value);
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
