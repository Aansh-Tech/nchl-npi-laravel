<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Enums\PaymentState;
use Aansh\NchlNpi\Support\Cast;

/**
 * The outcome of a VPA payment, with both legs kept separate.
 *
 * A successful VPA payment carries no response code — the payload is the debit
 * and credit status pair — so the fold, not a code, is the verdict. Collapsing
 * the pair is how an integration re-sends a payment whose credit merely timed
 * out: a 999 means "may have landed", never "failed".
 */
final readonly class VpaPaymentResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $requestIdentifier,
        public string $originatorUniqueId,
        public string $vpa,
        public DebitState $debit,
        public CreditState $credit,
        public PaymentState $state,
        public string $debitStatus,
        public string $creditStatus,
        public ?string $npiBatchId = null,
        public ?string $npiTransactionId = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        $debitStatus = strtoupper(Cast::asString($payload['debitStatus'] ?? null));
        $creditStatus = strtoupper(Cast::asString($payload['creditStatus'] ?? null));

        $debit = DebitState::fromGateway($debitStatus);
        $credit = CreditState::fromGateway($creditStatus);

        return new self(
            requestIdentifier: Cast::asString($payload['requestIdentifier'] ?? null),
            originatorUniqueId: Cast::asString($payload['originatorUniqueId'] ?? null),
            vpa: Cast::asString($payload['vpa'] ?? null),
            debit: $debit,
            credit: $credit,
            state: self::fold($debit, $credit),
            debitStatus: $debitStatus,
            creditStatus: $creditStatus,
            // The ids are documented as numbers, but they are opaque to the
            // caller and can exceed PHP's int on a 32-bit build, so they stay
            // strings.
            npiBatchId: Cast::asNullableString($payload['npiBatchId'] ?? null),
            npiTransactionId: Cast::asNullableString($payload['npiTransactionId'] ?? null),
            raw: $payload,
        );
    }

    /**
     * The same fold TransferResult applies, so the two payment paths cannot
     * disagree about what a debit/credit pair means.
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
            'requestIdentifier' => $this->requestIdentifier,
            'originatorUniqueId' => $this->originatorUniqueId,
            'vpa' => $this->vpa,
            'debitStatus' => $this->debitStatus,
            'creditStatus' => $this->creditStatus,
            'state' => $this->state->value,
            'npiBatchId' => $this->npiBatchId,
            'npiTransactionId' => $this->npiTransactionId,
        ];
    }
}
