<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * The result of a lodge or confirm bill call.
 *
 * Both return the same envelope. Lodge returns the creditor's validated amounts
 * and reference numbers in the transaction block — the caller echoes the amount
 * and the returned identifiers back on confirm.
 */
final readonly class BillerLodgeResult
{
    /**
     * @param  array<string, mixed>  $batch
     * @param  array<string, mixed>  $transaction
     * @param  list<array{field: string, message: string}>  $fieldErrors
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseMessage,
        public DebitState $debit,
        public CreditState $credit,
        public ?Money $amount = null,
        public ?Money $chargeAmount = null,
        public ?string $batchId = null,
        public ?string $instructionId = null,
        public ?string $appId = null,
        public ?string $refId = null,
        public ?string $appTransactionId = null,
        public ?string $particulars = null,
        public ?string $remarks = null,
        public array $batch = [],
        public array $transaction = [],
        public array $fieldErrors = [],
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array{field: string, message: string}>  $fieldErrors
     */
    public static function fromArray(
        array $payload,
        string $responseCode,
        string $responseMessage,
        array $fieldErrors = [],
    ): self {
        $batch = self::array($payload['cipsBatchDetail'] ?? $payload['nchlIpsBatchDetail'] ?? null);
        $transaction = self::array($payload['cipsTransactionDetail'] ?? $payload['nchlIpsTransactionDetail'] ?? null);

        return new self(
            responseCode: $responseCode,
            responseMessage: $responseMessage,
            debit: DebitState::fromGateway(Cast::asNullableString($batch['debitStatus'] ?? null)),
            credit: CreditState::fromGateway(Cast::asNullableString($transaction['creditStatus'] ?? null)),
            amount: self::money($transaction['amount'] ?? $batch['batchAmount'] ?? null),
            chargeAmount: self::money($transaction['chargeAmount'] ?? $batch['batchChargeAmount'] ?? null),
            batchId: Cast::asNullableString($batch['batchId'] ?? null),
            instructionId: Cast::asNullableString($transaction['instructionId'] ?? null),
            appId: Cast::asNullableString($transaction['appId'] ?? null),
            refId: Cast::asNullableString($transaction['refId'] ?? null),
            appTransactionId: Cast::asNullableString($transaction['appTxnId'] ?? null),
            particulars: Cast::asNullableString($transaction['particulars'] ?? null),
            remarks: Cast::asNullableString($transaction['remarks'] ?? null),
            batch: $batch,
            transaction: $transaction,
            fieldErrors: $fieldErrors,
            raw: $payload,
        );
    }

    /**
     * A lodge call succeeds without any debit — nothing has moved yet. Only the
     * confirm call populates the status fields.
     */
    public function isLodged(): bool
    {
        return $this->responseCode === '000';
    }

    public function isConfirmed(): bool
    {
        return $this->debit->isDebited() && $this->credit->isCredited();
    }

    public function isRejected(): bool
    {
        return $this->responseCode !== '000' || $this->fieldErrors !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
            'debitStatus' => $this->debit->value,
            'creditStatus' => $this->credit->value,
            'amount' => $this->amount?->toDecimal(),
            'chargeAmount' => $this->chargeAmount?->toDecimal(),
            'batchId' => $this->batchId,
            'instructionId' => $this->instructionId,
            'appId' => $this->appId,
            'refId' => $this->refId,
            'appTxnId' => $this->appTransactionId,
            'particulars' => $this->particulars,
            'remarks' => $this->remarks,
            'fieldErrors' => $this->fieldErrors,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function array(mixed $value): array
    {
        return Cast::asStringMap($value);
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
