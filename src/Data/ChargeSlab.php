<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;

/**
 * One row of the NPI charge schedule for an application.
 *
 * Charges are returned as a slab table: a `maxAmount` upper bound with the
 * minimum and maximum charge that may be applied to it, plus a percentage for
 * the value-based component. Callers are expected to pick the first slab whose
 * `maxAmount` is not exceeded.
 */
final readonly class ChargeSlab
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $scheme,
        public string $currency,
        public Money $maxAmount,
        public Money $minChargeAmount,
        public Money $maxChargeAmount,
        public float|string $percent,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $percent = $row['percent'] ?? $row['percentage'] ?? $row['chargePercent'] ?? 0.0;

        return new self(
            scheme: self::str($row, 'scheme', 'schemeName', 'chargeScheme', 'appId') ?? '',
            currency: self::str($row, 'currency', 'ccy', 'crncy') ?? 'NPR',
            // A missing bound is treated as zero rather than null: the slab is
            // still usable for lookup, and zero fails closed for a max charge.
            maxAmount: self::money($row['maxAmount'] ?? $row['maximumAmount'] ?? $row['amount'] ?? null),
            minChargeAmount: self::money($row['minChargeAmount'] ?? $row['minimumChargeAmount'] ?? null),
            maxChargeAmount: self::money($row['maxChargeAmount'] ?? $row['maximumChargeAmount'] ?? null),
            // Percent arrives as either a number or a numeric string depending on
            // the gateway's serializer; preserving the original avoids rounding.
            percent: is_int($percent) || is_float($percent) || is_string($percent) ? $percent : 0.0,
            raw: $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'scheme' => $this->scheme,
            'currency' => $this->currency,
            'maxAmount' => $this->maxAmount->toDecimal(),
            'minChargeAmount' => $this->minChargeAmount->toDecimal(),
            'maxChargeAmount' => $this->maxChargeAmount->toDecimal(),
            'percent' => $this->percent,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function str(array $row, string ...$keys): ?string
    {
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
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
