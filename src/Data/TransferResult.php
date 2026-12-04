<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Enums\PaymentState;
use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * The outcome of a posted transfer, with both legs kept separate.
 *
 * NPI reports a debit status and a credit status per transaction, and the
 * *pair* is the outcome. Collapsing them to a single boolean is how integrations
 * end up re-posting a payment whose credit merely timed out.
 */
final readonly class TransferResult
{
    /**
     * @param  array<string, mixed>  $raw
     * @param  list<array{field: string, message: string}>  $fieldErrors
     */
    public function __construct(
        public string $batchId,
        public string $instructionId,
        public TransferMode $mode,
        public string $responseCode,
        public string $responseMessage,
        public DebitState $debit,
        public CreditState $credit,
        public PaymentState $state,
        public ?Money $amount = null,
        public ?Money $chargeAmount = null,
        public ?int $nchlBatchId = null,
        public ?int $nchlTransactionId = null,
        public array $fieldErrors = [],
        public array $raw = [],
    ) {}

    /**
     * Build from a postcipsbatch / postnchlipsbatch response.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array{field: string, message: string}>  $fieldErrors
     */
    public static function fromArray(
        array $payload,
        TransferMode $mode,
        string $responseCode,
        string $responseMessage,
        array $fieldErrors = [],
    ): self {
        $batchKey = $mode->isRealTime() ? 'cipsBatchResponse' : 'nchlIpsBatchResponse';
        $txnListKey = $mode->isRealTime() ? 'cipsTxnResponseList' : 'nchlIpsTxnResponseList';

        // Some responses label the batch block the same way for both systems.
        $batch = self::firstMap($payload, [$batchKey, 'cipsBatchResponse', 'nchlIpsBatchResponse']);
        $txns = self::firstList($payload, [$txnListKey, 'cipsTxnResponseList', 'nchlIpsTxnResponseList']);
        $transaction = $txns === [] ? [] : self::firstRow($txns);

        $debitRaw = $batch['debitStatus'] ?? null;
        $creditRaw = $transaction['creditStatus'] ?? null;

        $debit = DebitState::fromGateway(self::scalarOrNull($debitRaw));
        $credit = CreditState::fromGateway(self::scalarOrNull($creditRaw));

        return new self(
            batchId: Cast::asString($batch['batchId'] ?? $payload['batchId'] ?? null),
            instructionId: Cast::asString($transaction['instructionId'] ?? null),
            mode: $mode,
            responseCode: $responseCode,
            responseMessage: $responseMessage,
            debit: $debit,
            credit: $credit,
            state: self::fold($debit, $credit),
            amount: self::money($transaction['amount'] ?? $batch['batchAmount'] ?? null),
            chargeAmount: self::money($transaction['chargeAmount'] ?? $batch['batchChargeAmount'] ?? null),
            nchlBatchId: self::intOrNull($batch['id'] ?? null),
            nchlTransactionId: self::intOrNull($transaction['id'] ?? null),
            fieldErrors: $fieldErrors,
            raw: $payload,
        );
    }

    /**
     * The single word to branch on.
     */
    private static function fold(DebitState $debit, CreditState $credit): PaymentState
    {
        if ($debit->isFailed()) {
            return PaymentState::Failed;
        }

        if ($debit->isTimelyUnknown() || $credit->needsReconciliation()) {
            return PaymentState::TimelyUnknown;
        }

        if ($debit->isDebited() && $credit->isCredited()) {
            return PaymentState::Completed;
        }

        if ($debit->isDebited() && $credit->isRejected()) {
            // Money left the debtor and did not reach the beneficiary; NCHL
            // raises a reversal, which the member must track.
            return PaymentState::ReversalPending;
        }

        if ($debit->isPending() || $credit === CreditState::InProgress) {
            return PaymentState::Pending;
        }

        if ($debit->isDebited()) {
            return PaymentState::Pending;
        }

        return PaymentState::Unknown;
    }

    public function isSettled(): bool
    {
        return $this->state->isSuccessful();
    }

    /**
     * Credit timed out. The payment may well have succeeded — reconcile against
     * the reporting API and never re-post.
     */
    public function isTimelyUnknown(): bool
    {
        return $this->state === PaymentState::TimelyUnknown;
    }

    public function needsReconciliation(): bool
    {
        return $this->state->requiresReconciliation();
    }

    public function wasDebited(): bool
    {
        return $this->debit->isDebited();
    }

    /**
     * Safe to retry: nothing left the debtor account.
     */
    public function canRetry(): bool
    {
        return $this->state === PaymentState::Failed || $this->state === PaymentState::Rejected;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'batchId' => $this->batchId,
            'instructionId' => $this->instructionId,
            'mode' => $this->mode->value,
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
            'debitStatus' => $this->debit->value,
            'creditStatus' => $this->credit->value,
            'state' => $this->state->value,
            'amount' => $this->amount?->toDecimal(),
            'chargeAmount' => $this->chargeAmount?->toDecimal(),
            'nchlBatchId' => $this->nchlBatchId,
            'nchlTransactionId' => $this->nchlTransactionId,
            'fieldErrors' => $this->fieldErrors,
        ];
    }

    /**
     * The first present sub-object under any of $keys.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function firstMap(array $payload, array $keys): array
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;

            if (is_array($value)) {
                return Cast::asStringMap($value);
            }
        }

        return [];
    }

    /**
     * The first present row list under any of $keys. The value may be a list, so
     * its numeric keys are kept rather than narrowed to string keys.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     * @return array<mixed>
     */
    private static function firstList(array $payload, array $keys): array
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;

            if (is_array($value)) {
                return $value;
            }
        }

        return [];
    }

    /**
     * @param  array<mixed>  $list
     * @return array<string, mixed>
     */
    private static function firstRow(array $list): array
    {
        foreach ($list as $row) {
            if (is_array($row)) {
                return Cast::asStringMap($row);
            }
        }

        return [];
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

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function scalarOrNull(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
