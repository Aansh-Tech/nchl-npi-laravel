<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * One NFC transaction as the transactional or settled-session report recorded it
 * (spec §4).
 *
 * Like VpaRepository this keeps the raw gateway strings: it is a faithful record
 * for reconciliation, and silently reinterpreting an unknown status as a known
 * one is exactly what a reconciliation report must not do.
 */
final readonly class NfcTransaction
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $sessionSerialNumber,
        public string $recordDate,
        public string $instructionId,
        public string $acquirerId,
        public string $issuerId,
        public string $network,
        public Money $amount,
        public Money $interchangeFee,
        public Money $transactionFee,
        public string $debitStatus,
        public string $creditStatus,
        public string $payerName,
        public string $payerMobileNumber,
        public string $merchantName,
        public string $merchantTransactionReference,
        public string $merchantBillNo,
        public string $nfcTransactionId,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            sessionSerialNumber: Cast::asString($data['sessionSrlNo'] ?? null),
            recordDate: Cast::asString($data['recordDate'] ?? $data['date'] ?? null),
            instructionId: Cast::asString($data['instructionId'] ?? null),
            acquirerId: Cast::asString($data['acquirerId'] ?? null),
            issuerId: Cast::asString($data['issuerId'] ?? null),
            network: Cast::asString($data['network'] ?? null),
            amount: self::money($data['amount'] ?? $data['txnAmount'] ?? null),
            interchangeFee: self::money($data['interchangeFee'] ?? null),
            transactionFee: self::money($data['transactionFee'] ?? null),
            // Uppercased for comparison, not reinterpreted: an unknown code stays
            // verbatim and simply matches no predicate below.
            debitStatus: strtoupper(Cast::asString($data['debitStatus'] ?? null)),
            creditStatus: strtoupper(Cast::asString($data['creditStatus'] ?? null)),
            payerName: Cast::asString($data['payerName'] ?? null),
            payerMobileNumber: Cast::asString($data['payerMobileNumber'] ?? null),
            merchantName: Cast::asString($data['merchantName'] ?? null),
            merchantTransactionReference: Cast::asString($data['merchantTransactionReference'] ?? null),
            merchantBillNo: Cast::asString($data['merchantBillNo'] ?? null),
            nfcTransactionId: Cast::asString($data['nfcTxnId'] ?? $data['nfcTransactionId'] ?? null),
            raw: $data,
        );
    }

    /** The money left the payer's account. */
    public function isDebited(): bool
    {
        return $this->debitStatus === '000';
    }

    /**
     * The money reached, or is treated as having reached, the merchant. 999,
     * DEFER and ACSC are inclusive: reporting them as failures invites a double
     * charge.
     */
    public function isCredited(): bool
    {
        return in_array($this->creditStatus, ['000', '999', 'DEFER', 'ACSC'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sessionSrlNo' => $this->sessionSerialNumber,
            'recordDate' => $this->recordDate,
            'instructionId' => $this->instructionId,
            'acquirerId' => $this->acquirerId,
            'issuerId' => $this->issuerId,
            'network' => $this->network,
            'amount' => $this->amount->toDecimal(),
            'interchangeFee' => $this->interchangeFee->toDecimal(),
            'transactionFee' => $this->transactionFee->toDecimal(),
            'debitStatus' => $this->debitStatus,
            'creditStatus' => $this->creditStatus,
            'payerName' => $this->payerName,
            'payerMobileNumber' => $this->payerMobileNumber,
            'merchantName' => $this->merchantName,
            'merchantTransactionReference' => $this->merchantTransactionReference,
            'merchantBillNo' => $this->merchantBillNo,
            'nfcTxnId' => $this->nfcTransactionId,
        ];
    }

    /**
     * A missing fee reads as zero: every reconciled row has one, and a zero fails
     * closed when summed.
     */
    private static function money(mixed $value): Money
    {
        if (is_int($value) || is_float($value)) {
            return Money::fromDecimal($value);
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return Money::fromDecimal(trim($value));
        }

        return Money::zero();
    }
}
