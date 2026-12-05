<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * One VPA transaction as the reporting API recorded it.
 *
 * The status predicates read the raw gateway strings rather than the
 * DebitState/CreditState enums on purpose: this is a faithful record of what NPI
 * reported for reconciliation, and it must not silently reinterpret an unknown
 * status as a known one.
 */
final readonly class VpaRepository
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $vpa,
        public Money $amount,
        public string $requestIdentifier,
        public string $isoTransactionId,
        public string $transactionDate,
        public string $bankId,
        public string $creditStatus,
        public string $debitStatus,
        public ?Money $chargeAmount,
        public string $originatorUniqueId,
        public string $endToEndId,
        public string $referenceId,
        public string $data1,
        public string $data2,
        public string $remarks,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data  One row of the by-date report, or the
     *                                      by-originator `responseData` object.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            vpa: Cast::asString($data['vpa'] ?? null),
            amount: self::money($data['txnAmount'] ?? $data['amount'] ?? null),
            requestIdentifier: Cast::asString($data['requestIdentifier'] ?? null),
            // The by-date rows name this `isoTxnId`; the by-id object may spell
            // it out in full.
            isoTransactionId: Cast::asString($data['isoTxnId'] ?? $data['isoTransactionId'] ?? null),
            transactionDate: Cast::asString($data['txnDate'] ?? $data['transactionDate'] ?? null),
            bankId: Cast::asString($data['bankId'] ?? null),
            creditStatus: strtoupper(Cast::asString($data['creditStatus'] ?? null)),
            debitStatus: strtoupper(Cast::asString($data['debitStatus'] ?? null)),
            chargeAmount: self::nullableMoney($data['chargeAmount'] ?? null),
            originatorUniqueId: Cast::asString($data['originatorUniqueId'] ?? null),
            endToEndId: Cast::asString($data['endToEndId'] ?? null),
            referenceId: Cast::asString($data['referenceId'] ?? null),
            data1: Cast::asString($data['data1'] ?? null),
            data2: Cast::asString($data['data2'] ?? null),
            remarks: Cast::asString($data['remarks'] ?? null),
            raw: $data,
        );
    }

    /** The money left the payer's account. */
    public function isDebited(): bool
    {
        return $this->debitStatus === '000';
    }

    /**
     * The money reached, or is treated as having reached, the payee. 999 and
     * DEFER are inclusive: reporting them as failures invites a double payment.
     */
    public function isCredited(): bool
    {
        return in_array($this->creditStatus, ['000', '999', 'DEFER'], true);
    }

    /**
     * A 999 on either leg is an ISO timeout — the outcome must be resolved from
     * a later report, never by re-posting.
     */
    public function needsReconciliation(): bool
    {
        return $this->debitStatus === '999' || $this->creditStatus === '999';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'vpa' => $this->vpa,
            'txnAmount' => $this->amount->toDecimal(),
            'requestIdentifier' => $this->requestIdentifier,
            'isoTxnId' => $this->isoTransactionId,
            'txnDate' => $this->transactionDate,
            'bankId' => $this->bankId,
            'creditStatus' => $this->creditStatus,
            'debitStatus' => $this->debitStatus,
            'chargeAmount' => $this->chargeAmount?->toDecimal(),
            'originatorUniqueId' => $this->originatorUniqueId,
            'endToEndId' => $this->endToEndId,
            'referenceId' => $this->referenceId,
            'data1' => $this->data1,
            'data2' => $this->data2,
            'remarks' => $this->remarks,
        ];
    }

    /**
     * A missing amount is recorded as zero rather than null: every reconciled
     * row has a value, and a zero fails closed when it is summed.
     */
    private static function money(mixed $value): Money
    {
        return self::nullableMoney($value) ?? Money::zero();
    }

    private static function nullableMoney(mixed $value): ?Money
    {
        if (is_int($value) || is_float($value)) {
            return Money::fromDecimal($value);
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return Money::fromDecimal(trim($value));
        }

        return null;
    }
}
