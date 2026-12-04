<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Support\Money;

/**
 * One settlement record from the reporting API, flattened from the two-level
 * shape NPI actually sends.
 *
 * The specification nests a per-transaction object (`cipsBatchDetail` or
 * `nchlIpsBatchDetail`) beside a batch header (`cipsBatchResource` or
 * `nchlIpsBatchResource`). Reconciling a payment needs fields from both, so the
 * batch header is promoted onto this object and the untouched block is kept in
 * `batchDetails` for anything the flattened view does not cover.
 *
 * The status predicates deliberately read the raw gateway strings instead of the
 * DebitState/CreditState enums: this class is a faithful record of what NPI
 * reported, and must not silently reinterpret an unknown status as a known one.
 */
final readonly class ReportedTransaction
{
    /**
     * @param  array<string, mixed>  $batchDetails
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $batchId,
        public string $instructionId,
        public string $endToEndId,
        public Money $amount,
        public ?Money $chargeAmount,
        public string $debitStatus,
        public string $creditStatus,
        public string $reasonCode,
        public string $reasonDescription,
        public string $reversalStatus,
        public string $creditorAgent,
        public string $creditorBranch,
        public string $creditorName,
        public string $creditorAccount,
        public string $refId,
        public string $remarks,
        public string $particulars,
        public string $merchantId,
        public string $appId,
        public string $appTxnId,
        public ?string $recordDate = null,
        public ?string $createdAt = null,
        public string $isoTransactionId = '',
        public ?int $nchlBatchId = null,
        public array $batchDetails = [],
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data  One row from the reporting response.
     */
    public static function fromArray(array $data, TransferMode $mode): self
    {
        $detail = self::firstArray($data, $mode->isRealTime()
          ? ['cipsBatchDetail', 'cipsTransactionDetail', 'cipsTxnDetail', 'transactionDetail']
          : ['nchlIpsBatchDetail', 'nchlIpsTransactionDetail', 'nchlIpsTxnDetail', 'transactionDetail']);

        $batch = self::firstArray($data, $mode->isRealTime()
          ? ['cipsBatchResource', 'cipsBatch', 'batchResource']
          : ['nchlIpsBatchResource', 'nchlIpsBatch', 'batchResource']);

        // Some rows carry no nesting at all — the field list is flat. Fall back to
        // the row when neither block exists so a flat payload is not silently
        // reduced to empty strings.
        if ($detail === []) {
            $detail = $data;
        }

        return new self(
            batchId: self::str([$detail, $batch, $data], 'batchId', 'batchID', 'batch_id') ?? '',
            instructionId: self::str([$detail, $data], 'instructionId', 'instructionID', 'instruction_id') ?? '',
            endToEndId: self::str([$detail, $data], 'endToEndId', 'endToEndID', 'end_to_end_id') ?? '',
            amount: self::money($detail['amount'] ?? $data['amount'] ?? $data['txnAmount'] ?? null) ?? Money::zero(),
            chargeAmount: self::money($detail['chargeAmount'] ?? $detail['charge'] ?? $data['chargeAmount'] ?? null),
            debitStatus: self::str([$detail, $batch, $data], 'debitStatus', 'debit_status') ?? '',
            creditStatus: self::str([$detail, $data], 'creditStatus', 'credit_status') ?? '',
            // NPI documents `reasonCode` but some rows use `rejectionReason`.
            reasonCode: self::str([$detail, $data], 'reasonCode', 'reason_code', 'rejectionReasonCode') ?? '',
            reasonDescription: self::str(
                [$detail, $data],
                'reasonDescription',
                'reasonDesc',
                'reason',
                'rejectionReason',
            ) ?? '',
            reversalStatus: self::str([$detail, $data], 'reversalStatus', 'reversal_status') ?? '',
            creditorAgent: self::str([$detail, $data], 'creditorAgent', 'creditor_agent', 'creditorBank') ?? '',
            creditorBranch: self::str([$detail, $data], 'creditorBranch', 'creditor_branch') ?? '',
            creditorName: self::str([$detail, $data], 'creditorName', 'creditor_name', 'beneficiaryName') ?? '',
            creditorAccount: self::str(
                [$detail, $data],
                'creditorAccount',
                'creditor_account',
                'beneficiaryAccount',
            ) ?? '',
            refId: self::str([$detail, $data], 'refId', 'refID', 'referenceId') ?? '',
            remarks: self::str([$detail, $data], 'remarks', 'remark', 'narration') ?? '',
            // The docs use both `particulars` and the misspelled `particulers`.
            particulars: self::str([$detail, $data], 'particulars', 'particulers', 'particular') ?? '',
            merchantId: self::str([$detail, $data], 'merchantId', 'merchantID', 'merchant_id') ?? '',
            appId: self::str([$detail, $data], 'appId', 'appID', 'app_id') ?? '',
            appTxnId: self::str([$detail, $data], 'appTxnId', 'appTxnID', 'app_txn_id', 'appTransactionId') ?? '',
            recordDate: self::str([$detail, $data], 'recordDate', 'record_date', 'txnDate'),
            createdAt: self::str([$detail, $batch, $data], 'createdAt', 'created_at', 'createdDate', 'createdOn'),
            isoTransactionId: self::str(
                [$detail, $data],
                'isoTransactionId',
                'isoTxnId',
                'iso_txn_id',
            ) ?? '',
            nchlBatchId: self::intOrNull($batch['id'] ?? $batch['batchPkId'] ?? $data['nchlBatchId'] ?? null),
            batchDetails: $batch,
            raw: $data,
        );
    }

    /**
     * The money left the debtor account. Only `000` guarantees that.
     */
    public function isDebited(): bool
    {
        return self::status($this->debitStatus) === '000';
    }

    /**
     * The beneficiary has been, or is treated as, paid.
     *
     * `999` and `DEFER` are inclusive: the credit may well have landed, and
     * reporting them as failures is how duplicate payments get posted.
     */
    public function isCredited(): bool
    {
        return in_array(self::status($this->creditStatus), ['000', '999', 'DEFER', 'ACSC'], true);
    }

    /**
     * At least one leg timed out, so the true outcome is unknown and this record
     * must be reconciled against the settlement file — never re-posted.
     */
    public function needsReconciliation(): bool
    {
        return self::status($this->debitStatus) === '999'
          || self::status($this->creditStatus) === '999';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'batchId' => $this->batchId,
            'instructionId' => $this->instructionId,
            'endToEndId' => $this->endToEndId,
            'amount' => $this->amount->toDecimal(),
            'chargeAmount' => $this->chargeAmount?->toDecimal(),
            'debitStatus' => $this->debitStatus,
            'creditStatus' => $this->creditStatus,
            'reasonCode' => $this->reasonCode,
            'reasonDescription' => $this->reasonDescription,
            'reversalStatus' => $this->reversalStatus,
            'creditorAgent' => $this->creditorAgent,
            'creditorBranch' => $this->creditorBranch,
            'creditorName' => $this->creditorName,
            'creditorAccount' => $this->creditorAccount,
            'refId' => $this->refId,
            'remarks' => $this->remarks,
            'particulars' => $this->particulars,
            'merchantId' => $this->merchantId,
            'appId' => $this->appId,
            'appTxnId' => $this->appTxnId,
            'recordDate' => $this->recordDate,
            'createdAt' => $this->createdAt,
            'isoTransactionId' => $this->isoTransactionId,
            'nchlBatchId' => $this->nchlBatchId,
        ];
    }

    private static function status(string $value): string
    {
        return strtoupper(trim($value));
    }

    /**
     * First non-empty scalar found under any of the given keys, searching the
     * sources in order. NPI's typo and casing variants make a single lookup
     * unreliable.
     *
     * @param  list<array<string, mixed>>  $sources
     */
    private static function str(array $sources, string ...$keys): ?string
    {
        foreach ($sources as $source) {
            foreach ($keys as $key) {
                $value = $source[$key] ?? null;

                if (is_scalar($value) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function firstArray(array $row, array $keys): array
    {
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;

            if (! is_array($value)) {
                continue;
            }

            // NPI sends JSON objects here, so the keys are names. Keeping only
            // string keys reflects that and keeps the shape uniform for callers.
            $clean = [];

            foreach ($value as $nestedKey => $nestedValue) {
                if (is_string($nestedKey)) {
                    $clean[$nestedKey] = $nestedValue;
                }
            }

            return $clean;
        }

        return [];
    }

    private static function money(mixed $value): ?Money
    {
        if (is_int($value) || is_float($value)) {
            return Money::fromDecimal($value);
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return Money::fromDecimal(trim($value));
        }

        return null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
