<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Enums\PaymentState;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * The outcome of redeeming an e-mandate payment token (specification §9.2.3).
 *
 * The two legs are kept apart for the same reason as TransferResult: a debit
 * that succeeded with a credit that failed is not a failure, and the recovery
 * differs per leg (§9.2.8). Folding the pair to a boolean is how a member
 * re-initiates a payment NCHL is about to reverse.
 */
final readonly class MandatePaymentResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $participantId,
        public string $paymentToken,
        public DebitState $debit,
        public CreditState $credit,
        public PaymentState $state,
        public string $debitStatus,
        public string $creditStatus,
        public ?Money $amount,
        public string $appId,
        public ?int $txnId,
        public ?string $debitDescription,
        public ?string $creditDescription,
        public string $responseCode,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        // Upper case so a lower-case status from a lenient gateway still maps;
        // the raw codes are preserved beside the enums for audit.
        $debitStatus = strtoupper(Cast::asString($payload['debitStatus'] ?? null));
        $creditStatus = strtoupper(Cast::asString($payload['creditStatus'] ?? null));

        $debit = DebitState::fromGateway($debitStatus);
        $credit = CreditState::fromGateway($creditStatus);

        return new self(
            participantId: Cast::asString($payload['participantId'] ?? null),
            paymentToken: Cast::asString($payload['paymentToken'] ?? null),
            debit: $debit,
            credit: $credit,
            state: self::fold($debit, $credit),
            debitStatus: $debitStatus,
            creditStatus: $creditStatus,
            amount: self::money($payload['amount'] ?? null),
            appId: Cast::asString($payload['appId'] ?? null),
            // Documented as a number, but an int is wide enough and keeps the
            // caller from re-parsing a numeric string.
            txnId: is_numeric($payload['txnId'] ?? null) ? (int) $payload['txnId'] : null,
            debitDescription: Cast::asNullableString($payload['debitDescription'] ?? null),
            creditDescription: Cast::asNullableString($payload['creditDescription'] ?? null),
            responseCode: Cast::asString($payload['responseCode'] ?? null),
            raw: $payload,
        );
    }

    /**
     * The same fold TransferResult applies, so every payment path in the package
     * agrees about what a debit/credit pair means. A credit of 999 is
     * TimelyUnknown, never Failed.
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
     * Credit timed out (999). The payment may well have succeeded — reconcile
     * against the reporting API and never post a new one.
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
     * Whether the caller should raise a *new* payment for this mandate.
     *
     * §9.2.8 splits the two failure shapes apart, and getting them backwards is
     * expensive in both directions:
     *
     *   - debit 000 + credit failed → connectIPS reverses the debit, so the
     *     member has to initiate a new payment to actually collect;
     *   - debit 000 + credit 999 (timeout) → the money may already have landed,
     *     so a new payment would be a double debit. Reconcile instead.
     *
     * A 999 credit is therefore deliberately excluded even though it is not a
     * success.
     */
    public function needsNewPayment(): bool
    {
        return $this->debit->isDebited() && $this->credit->isRejected();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'participantId' => $this->participantId,
            'paymentToken' => $this->paymentToken,
            'debitStatus' => $this->debitStatus,
            'creditStatus' => $this->creditStatus,
            'state' => $this->state->value,
            'amount' => $this->amount?->toDecimal(),
            'appId' => $this->appId,
            'txnId' => $this->txnId,
            'debitDescription' => $this->debitDescription,
            'creditDescription' => $this->creditDescription,
            'responseCode' => $this->responseCode,
            'settled' => $this->isSettled(),
            'timelyUnknown' => $this->isTimelyUnknown(),
            'needsNewPayment' => $this->needsNewPayment(),
        ];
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
