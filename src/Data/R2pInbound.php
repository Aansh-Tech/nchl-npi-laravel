<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * The confirmation NPI posts into the payer agent after the money has moved.
 *
 * This is the only inbound R2P message that reports a settlement: the payer
 * answers a request with accept/reject, and NPI later confirms whether the
 * debit and credit actually happened.
 */
final readonly class R2pInbound
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $requestToPayId,
        public string $originatorUniqueId,
        public string $acceptedRejectedFlag,
        public string $debitBankAccount,
        public string $debitBankCode,
        public string $debitBranchCode,
        public string $payBatchId,
        public string $payTxnId,
        public DebitState $debit,
        public CreditState $credit,
        public ?Money $amount,
        public bool $amountVaryFlag,
        public string $senderName,
        public ?string $payerMessage,
        public ?string $timestamp,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            requestToPayId: Cast::asString($data['requestToPayId'] ?? null),
            originatorUniqueId: Cast::asString($data['originatorUniqueId'] ?? null),
            acceptedRejectedFlag: strtoupper(Cast::asString($data['acceptedRejectedFlag'] ?? null)),
            debitBankAccount: Cast::asString($data['debitBankAccount'] ?? null),
            debitBankCode: Cast::asString($data['debitBankCode'] ?? null),
            debitBranchCode: Cast::asString($data['debitBranchCode'] ?? null),
            payBatchId: Cast::asString($data['payBatchId'] ?? null),
            payTxnId: Cast::asString($data['payTxnId'] ?? null),
            debit: DebitState::fromGateway(Cast::asNullableString($data['debitStatus'] ?? null)),
            credit: CreditState::fromGateway(Cast::asNullableString($data['creditStatus'] ?? null)),
            amount: self::money($data['amount'] ?? null),
            amountVaryFlag: self::flag($data['amountVaryFlag'] ?? null),
            senderName: Cast::asString($data['senderName'] ?? null),
            payerMessage: Cast::asNullableString($data['payerMessage'] ?? null),
            timestamp: Cast::asNullableString($data['timestamp'] ?? null),
            raw: $data,
        );
    }

    /** The payer accepted the request (flag `A`, not `R`). */
    public function wasAccepted(): bool
    {
        return $this->acceptedRejectedFlag === 'A';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'requestToPayId' => $this->requestToPayId,
            'originatorUniqueId' => $this->originatorUniqueId,
            'acceptedRejectedFlag' => $this->acceptedRejectedFlag,
            'debitBankAccount' => $this->debitBankAccount,
            'debitBankCode' => $this->debitBankCode,
            'debitBranchCode' => $this->debitBranchCode,
            'payBatchId' => $this->payBatchId,
            'payTxnId' => $this->payTxnId,
            'debitStatus' => $this->debit->value,
            'creditStatus' => $this->credit->value,
            'amount' => $this->amount?->toDecimal(),
            'amountVaryFlag' => $this->amountVaryFlag ? 'Y' : 'N',
            'senderName' => $this->senderName,
            'payerMessage' => $this->payerMessage,
            'timestamp' => $this->timestamp,
        ];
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
