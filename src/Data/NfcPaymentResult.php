<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Enums\PaymentState;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * The outcome of an NFC payment, with both legs kept separate.
 *
 * Mirrors TransferResult's fold deliberately: an NFC tap is a debit and a credit
 * like any other NPI payment, and a `DEFER` or `999` credit means the money may
 * have landed. Reporting one as a failure is how an integration double-charges a
 * card that merely settled later.
 */
final readonly class NfcPaymentResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $nfcTransactionId,
        public string $instructionId,
        public string $npiBatchId,
        public string $npiTransactionId,
        public string $validationTraceId,
        public string $acquirerId,
        public Money $amount,
        public string $currencyCode,
        public DebitState $debit,
        public CreditState $credit,
        public PaymentState $state,
        public string $debitDescription = '',
        public string $creditDescription = '',
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        $debit = DebitState::fromGateway(Cast::asNullableString($payload['debitStatus'] ?? null));
        $credit = CreditState::fromGateway(Cast::asNullableString($payload['creditStatus'] ?? null));

        return new self(
            responseCode: Cast::asString($payload['responseCode'] ?? null),
            nfcTransactionId: Cast::asString($payload['nfcTxnId'] ?? null),
            instructionId: Cast::asString($payload['instructionId'] ?? null),
            npiBatchId: Cast::asString($payload['npiBatchId'] ?? null),
            npiTransactionId: Cast::asString($payload['npiTransactionId'] ?? null),
            validationTraceId: Cast::asString($payload['validationTraceId'] ?? null),
            acquirerId: Cast::asString($payload['acquirerId'] ?? null),
            amount: self::money($payload['amount'] ?? null),
            currencyCode: Cast::asString($payload['currencyCode'] ?? null),
            debit: $debit,
            credit: $credit,
            state: self::fold($debit, $credit),
            debitDescription: Cast::asString($payload['debitDescription'] ?? null),
            creditDescription: Cast::asString($payload['creditDescription'] ?? null),
            raw: $payload,
        );
    }

    /**
     * The same fold TransferResult and VpaPaymentResult apply, so every payment
     * path in the package reports one vocabulary.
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
            // Money left the payer and did not reach the merchant; NCHL raises a
            // reversal, which the member must track.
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
     * Credit deferred or timed out. The payment may have succeeded — reconcile
     * against the settlement report and never re-tap.
     */
    public function isTimelyUnknown(): bool
    {
        return $this->state === PaymentState::TimelyUnknown;
    }

    public function wasDebited(): bool
    {
        return $this->debit->isDebited();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'nfcTxnId' => $this->nfcTransactionId,
            'instructionId' => $this->instructionId,
            'npiBatchId' => $this->npiBatchId,
            'npiTransactionId' => $this->npiTransactionId,
            'validationTraceId' => $this->validationTraceId,
            'acquirerId' => $this->acquirerId,
            'amount' => $this->amount->toDecimal(),
            'currencyCode' => $this->currencyCode,
            'debitStatus' => $this->debit->value,
            'creditStatus' => $this->credit->value,
            'state' => $this->state->value,
            'debitDescription' => $this->debitDescription,
            'creditDescription' => $this->creditDescription,
        ];
    }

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
