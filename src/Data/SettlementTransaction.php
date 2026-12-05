<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * One instruction inside a third-party net settlement file (spec §8).
 *
 * `drCr` is the settlement direction: `DR` takes from the named bank, `CR` pays
 * it. The token segment is the six fields in the order the specification's
 * worked example uses — instructionId first, drCr last.
 */
final readonly class SettlementTransaction
{
    public function __construct(
        public string $instructionId,
        public string $endToEndId,
        public Money $amount,
        public string $bankId,
        public string $transactionId,
        public string $drCr,
        public ?string $instrForNextAgent1 = null,
        public ?string $instrForNextAgent2 = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            instructionId: Cast::asString($data['instructionId'] ?? null),
            endToEndId: Cast::asString($data['endToEndId'] ?? null),
            amount: self::money($data['amount'] ?? null),
            bankId: Cast::asString($data['bankId'] ?? null),
            transactionId: Cast::asString($data['txnId'] ?? $data['transactionId'] ?? null),
            drCr: strtoupper(Cast::asString($data['drCr'] ?? null)),
            instrForNextAgent1: Cast::asNullableString($data['instrForNxtAgnt1'] ?? null),
            instrForNextAgent2: Cast::asNullableString($data['instrForNxtAgnt2'] ?? null),
        );
    }

    /**
     * The per-transaction segment appended to the batch segment. The user id
     * that closes the token string is the domain's job, not this one's.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->instructionId,
            $this->endToEndId,
            $this->amount,
            $this->bankId,
            $this->transactionId,
            $this->drCr,
        ]);
    }

    public function isDebit(): bool
    {
        return strtoupper($this->drCr) === 'DR';
    }

    public function isCredit(): bool
    {
        return strtoupper($this->drCr) === 'CR';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'instructionId' => $this->instructionId,
            'endToEndId' => $this->endToEndId,
            'amount' => $this->amount,
            'bankId' => $this->bankId,
            'txnId' => $this->transactionId,
            'drCr' => $this->drCr,
            'instrForNxtAgnt1' => $this->instrForNextAgent1,
            'instrForNxtAgnt2' => $this->instrForNextAgent2,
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
