<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\CreditState;
use Aansh\NchlNpi\Enums\DebitState;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * What NPI answered to the payer agent's /r2p/v1/payment call.
 *
 * The two legs are kept apart for the same reason as TransferResult: a debit
 * that succeeded with a credit that has not is not a failure, and collapsing
 * the pair to a boolean invites a duplicate payment.
 */
final readonly class R2pPaymentResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $requestToPayId,
        public string $originatorUniqueId,
        public DebitState $debit,
        public CreditState $credit,
        public ?Money $amount = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        // The payment acknowledgement nests its state under `data`, but the
        // specification's other payment endpoints answer flat, so read both.
        $data = Cast::asStringMap($payload['data'] ?? $payload['responseData'] ?? null);
        $source = $data === [] ? $payload : $data;

        return new self(
            requestToPayId: Cast::asString($source['requestToPayId'] ?? null),
            originatorUniqueId: Cast::asString($source['originatorUniqueId'] ?? null),
            debit: DebitState::fromGateway(Cast::asNullableString($source['debitStatus'] ?? null)),
            credit: CreditState::fromGateway(Cast::asNullableString($source['creditStatus'] ?? null)),
            amount: self::money($source['amount'] ?? null),
            raw: $payload,
        );
    }

    /**
     * Mirrors TransferResult::fold() so R2P and core transfers report the same
     * vocabulary to the same caller.
     */
    public function wasDebited(): bool
    {
        return $this->debit->isDebited();
    }

    /**
     * Both legs good, or the credit is treated as good (000 / 999 / DEFER / ACSC).
     */
    public function isSettled(): bool
    {
        return $this->debit->isDebited() && $this->credit->isCredited();
    }

    /**
     * Debit 000 and credit rejected: money moved and did not land, so a
     * reversal is in flight and reconciliation is required.
     */
    public function needsReversal(): bool
    {
        return $this->debit->isDebited() && $this->credit->isRejected();
    }

    /**
     * Credit timed out. Reconcile against the reporting API; never re-post.
     */
    public function needsReconciliation(): bool
    {
        return $this->debit->isTimelyUnknown() || $this->credit->needsReconciliation();
    }

    /**
     * Nothing left the debtor account, so a corrected retry is allowed.
     */
    public function canRetry(): bool
    {
        return $this->debit->isFailed();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'requestToPayId' => $this->requestToPayId,
            'originatorUniqueId' => $this->originatorUniqueId,
            'debitStatus' => $this->debit->value,
            'creditStatus' => $this->credit->value,
            'amount' => $this->amount?->toDecimal(),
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
