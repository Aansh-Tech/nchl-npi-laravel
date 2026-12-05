<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * The body of /r2p/v1/request: a payee agent asking NPI to collect from a payer.
 *
 * Nothing moves yet — this only raises the request the payer has to approve.
 * The identifier trio for each side (mobile / user id / bank account) is
 * conditional on the matching `payeeIdentifierCode` / `payerIdentifierCode`,
 * which is why only one of them is normally set.
 */
final readonly class R2pRequest
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public string $originatorUniqueId,
        public string $originatorParticipantCode,
        public string $receiverParticipantCode,
        public string $payeeIdentifierCode,
        public string $payerIdentifierCode,
        public string $creditorName,
        public Money $amount,
        public bool $canAmountVary,
        public ?string $payeeMobileNumber = null,
        public ?string $payeeUserId = null,
        public ?string $creditBankAccount = null,
        public ?string $creditBankCode = null,
        public ?string $creditBranchCode = null,
        public ?string $payerUserId = null,
        public ?string $payerMobileNumber = null,
        public ?string $debitBankAccount = null,
        public ?string $debitBankCode = null,
        public ?string $debitBranchCode = null,
        public ?string $purpose = null,
        public array $extra = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            originatorUniqueId: Cast::asString($data['originatorUniqueId'] ?? null),
            originatorParticipantCode: Cast::asString($data['originatorParticipantCode'] ?? null),
            receiverParticipantCode: Cast::asString($data['receiverParticipantCode'] ?? null),
            payeeIdentifierCode: Cast::asString($data['payeeIdentifierCode'] ?? null),
            payerIdentifierCode: Cast::asString($data['payerIdentifierCode'] ?? null),
            creditorName: Cast::asString($data['creditorName'] ?? null),
            amount: self::money($data['amount'] ?? null) ?? Money::zero(),
            canAmountVary: self::flag($data['canAmountVary'] ?? null),
            payeeMobileNumber: Cast::asNullableString($data['payeeMobileNumber'] ?? null),
            payeeUserId: Cast::asNullableString($data['payeeUserId'] ?? null),
            creditBankAccount: Cast::asNullableString($data['creditBankAccount'] ?? null),
            creditBankCode: Cast::asNullableString($data['creditBankCode'] ?? null),
            creditBranchCode: Cast::asNullableString($data['creditBranchCode'] ?? null),
            payerUserId: Cast::asNullableString($data['payerUserId'] ?? null),
            payerMobileNumber: Cast::asNullableString($data['payerMobileNumber'] ?? null),
            debitBankAccount: Cast::asNullableString($data['debitBankAccount'] ?? null),
            debitBankCode: Cast::asNullableString($data['debitBankCode'] ?? null),
            debitBranchCode: Cast::asNullableString($data['debitBranchCode'] ?? null),
            purpose: Cast::asNullableString($data['purpose'] ?? null),
            extra: Cast::asStringMap($data['extra'] ?? null),
        );
    }

    /**
     * The signed segment, in the specification's order. The NPI user id is the
     * caller's and is appended by the token-string builder, not here.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->originatorUniqueId,
            $this->receiverParticipantCode,
            $this->payeeIdentifierCode,
            $this->payerIdentifierCode,
            $this->creditorName,
            $this->amount,
            $this->canAmountVary,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // The conditional identifier fields are omitted rather than sent as
        // null: NPI validates the fields the identifier code implies and an
        // explicit null for an unused one surfaces as a field error.
        return array_filter(array_merge([
            'originatorUniqueId' => $this->originatorUniqueId,
            'originatorParticipantCode' => $this->originatorParticipantCode,
            'receiverParticipantCode' => $this->receiverParticipantCode,
            'payeeIdentifierCode' => $this->payeeIdentifierCode,
            'payeeMobileNumber' => $this->payeeMobileNumber,
            'payeeUserId' => $this->payeeUserId,
            'creditBankAccount' => $this->creditBankAccount,
            'creditBankCode' => $this->creditBankCode,
            'creditBranchCode' => $this->creditBranchCode,
            'payerIdentifierCode' => $this->payerIdentifierCode,
            'payerUserId' => $this->payerUserId,
            'payerMobileNumber' => $this->payerMobileNumber,
            'debitBankAccount' => $this->debitBankAccount,
            'debitBankCode' => $this->debitBankCode,
            'debitBranchCode' => $this->debitBranchCode,
            'creditorName' => $this->creditorName,
            'amount' => $this->amount,
            'canAmountVary' => $this->canAmountVary ? 'Y' : 'N',
            'purpose' => $this->purpose,
        ], $this->extra), static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Y/N flag, tolerating both the wire form and a real boolean so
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
