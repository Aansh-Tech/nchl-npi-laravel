<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * The payer agent's financial answer to a received request to pay: the body of
 * /r2p/v1/payment.
 *
 * `status` is the payer's decision — `A` accepted, `R` rejected — and it is
 * distinct from the debit/credit statuses NPI returns afterwards. A request
 * can be accepted here and still fail at the bank.
 */
final readonly class R2pResponse
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public string $requestToPayId,
        public string $originatorUniqueId,
        public string $status,
        public string $debitBankAccount,
        public string $debitBankCode,
        public string $senderName,
        public Money $amount,
        public bool $amountVaryFlag,
        public ?string $debitBranchCode = null,
        public ?string $payerMessage = null,
        // YYYYMMDDHHmmssSSS, as fixed-width text so no timezone or precision is
        // lost in the round trip.
        public ?string $actingTime = null,
        public array $extra = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            requestToPayId: Cast::asString($data['requestToPayId'] ?? null),
            originatorUniqueId: Cast::asString($data['originatorUniqueId'] ?? null),
            status: strtoupper(Cast::asString($data['status'] ?? null)),
            debitBankAccount: Cast::asString($data['debitBankAccount'] ?? null),
            debitBankCode: Cast::asString($data['debitBankCode'] ?? null),
            senderName: Cast::asString($data['senderName'] ?? null),
            amount: self::money($data['amount'] ?? null) ?? Money::zero(),
            amountVaryFlag: self::flag($data['amountVaryFlag'] ?? null),
            debitBranchCode: Cast::asNullableString($data['debitBranchCode'] ?? null),
            payerMessage: Cast::asNullableString($data['payerMessage'] ?? null),
            actingTime: Cast::asNullableString($data['actingTime'] ?? null),
            extra: Cast::asStringMap($data['extra'] ?? null),
        );
    }

    public function isAccepted(): bool
    {
        return $this->status === 'A';
    }

    /**
     * The signed segment. The NPI user id is appended by R2pTokenStrings, so it
     * is deliberately absent here.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->requestToPayId,
            $this->originatorUniqueId,
            $this->status,
            $this->debitBankAccount,
            $this->debitBankCode,
            $this->senderName,
            $this->amount,
            $this->amountVaryFlag,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter(array_merge([
            'requestToPayId' => $this->requestToPayId,
            'originatorUniqueId' => $this->originatorUniqueId,
            'status' => $this->status,
            'payerMessage' => $this->payerMessage,
            'debitBankAccount' => $this->debitBankAccount,
            'debitBankCode' => $this->debitBankCode,
            'debitBranchCode' => $this->debitBranchCode,
            'senderName' => $this->senderName,
            'actingTime' => $this->actingTime,
            'amount' => $this->amount,
            'amountVaryFlag' => $this->amountVaryFlag ? 'Y' : 'N',
        ], $this->extra), static fn (mixed $value): bool => $value !== null);
    }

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
        if ($value instanceof Money) {
            return $value;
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
