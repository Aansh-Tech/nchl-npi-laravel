<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * The batch header of a third-party net settlement file (spec §8).
 *
 * The JSON keys are not the property names: NPI sends `msgId` and `ctrlSum`
 * while the specification's field table calls them messageId and controlSum.
 * Both spellings are read on the way in and the wire spelling is emitted on the
 * way out, so a response batch block can be echoed back unchanged.
 *
 * `ctrlSum`, `totalDebit` and `totalCredit` are the batch totals NPI re-derives
 * server-side; the Settlement domain checks them locally before sending.
 */
final readonly class SettlementBatch
{
    /**
     * @param  array<string, mixed>  $extra  Fields NPI may add that this class
     *                                       does not model, preserved on echo.
     */
    public function __construct(
        public string $messageId,
        public int $batchCount,
        public Money $controlSum,
        public Money $totalDebit,
        public Money $totalCredit,
        public string $settlementDate,
        public string $currencyCode,
        public array $extra = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            messageId: Cast::asString($data['msgId'] ?? $data['messageId'] ?? null),
            batchCount: Cast::asInt($data['batchCount'] ?? null),
            controlSum: self::money($data['ctrlSum'] ?? $data['controlSum'] ?? null),
            totalDebit: self::money($data['totalDebit'] ?? null),
            totalCredit: self::money($data['totalCredit'] ?? null),
            settlementDate: Cast::asString($data['settlementDate'] ?? null),
            currencyCode: Cast::asString($data['currencyCode'] ?? null),
            extra: $data,
        );
    }

    /**
     * The batch segment of the token string — the first seven fields, before any
     * transaction segment and before the trailing NPI user id.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->messageId,
            $this->batchCount,
            $this->controlSum,
            $this->totalDebit,
            $this->totalCredit,
            $this->settlementDate,
            $this->currencyCode,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'msgId' => $this->messageId,
            'batchCount' => $this->batchCount,
            'ctrlSum' => $this->controlSum,
            'totalDebit' => $this->totalDebit,
            'totalCredit' => $this->totalCredit,
            'settlementDate' => $this->settlementDate,
            'currencyCode' => $this->currencyCode,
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

        // A missing total is recorded as zero: it fails closed when compared
        // against the transactions that were actually supplied.
        return Money::zero();
    }
}
