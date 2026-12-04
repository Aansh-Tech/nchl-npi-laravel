<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Support;

use Aansh\NchlNpi\Exceptions\InvalidAmountException;
use JsonSerializable;
use Stringable;

/**
 * Exact money value held in minor units. Never uses floats internally.
 *
 * NPI declares two distinct scales — BigDecimal(14,2) for batch totals and
 * (13,2) for individual transactions — so the scale is carried with the value
 * and checked at the boundary that cares.
 */
final class Money implements JsonSerializable, Stringable
{
    private function __construct(
        private readonly int $minor,
        private readonly int $scale,
    ) {}

    public static function fromDecimal(string|int|float $amount, int $scale = 2): self
    {
        $scale = max(0, $scale);
        $string = self::normalize($amount);

        if (! preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', $string, $matches)) {
            throw new InvalidAmountException("Invalid amount [{$amount}].");
        }

        $sign = $matches[1] === '-' ? -1 : 1;
        $whole = ltrim($matches[2], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = $matches[3] ?? '';

        if (strlen($fraction) > $scale) {
            $extra = substr($fraction, $scale);
            if (trim($extra, '0') !== '') {
                throw new InvalidAmountException("Amount [{$amount}] has more than {$scale} decimals.");
            }
            $fraction = substr($fraction, 0, $scale);
        }

        $fraction = str_pad($fraction, $scale, '0');
        $digits = $whole.($scale > 0 ? $fraction : '');

        if (strlen($digits) > 18) {
            throw new InvalidAmountException("Amount [{$amount}] is too large.");
        }

        return new self($sign * (int) $digits, $scale);
    }

    public static function fromMinor(int $minor, int $scale = 2): self
    {
        return new self($minor, max(0, $scale));
    }

    public static function zero(int $scale = 2): self
    {
        return new self(0, max(0, $scale));
    }

    public function minor(): int
    {
        return $this->minor;
    }

    public function scale(): int
    {
        return $this->scale;
    }

    public function toDecimal(): string
    {
        $absolute = abs($this->minor);
        $sign = $this->minor < 0 ? '-' : '';

        if ($this->scale === 0) {
            return $sign.(string) $absolute;
        }

        $divisor = 10 ** $this->scale;
        $whole = intdiv($absolute, $divisor);
        $fraction = str_pad((string) ($absolute % $divisor), $this->scale, '0', STR_PAD_LEFT);

        return $sign.$whole.'.'.$fraction;
    }

    /** NPI token strings use the bare decimal, never a formatted or quoted value. */
    public function toTokenString(): string
    {
        return $this->toDecimal();
    }

    public function equals(self $other): bool
    {
        return $this->compare($other) === 0;
    }

    public function compare(self $other): int
    {
        $left = $this->minor * (10 ** max(0, $other->scale - $this->scale));
        $right = $other->minor * (10 ** max(0, $this->scale - $other->scale));

        return $left <=> $right;
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    /**
     * Guard the per-field length the spec declares (13,2 for a transaction,
     * 14,2 for a batch total).
     */
    public function assertFits(int $integerDigits, string $field): void
    {
        $limit = $integerDigits;

        if ($this->scale > 0) {
            $limit += $this->scale + 1;
        }

        if (strlen(ltrim($this->toDecimal(), '-')) > $limit) {
            throw new InvalidAmountException(sprintf(
                'Amount [%s] exceeds the %d digits NPI allows for [%s].',
                $this->toDecimal(),
                $integerDigits,
                $field,
            ));
        }
    }

    public function __toString(): string
    {
        return $this->toDecimal();
    }

    public function jsonSerialize(): string
    {
        return $this->toDecimal();
    }

    private static function normalize(string|int|float $amount): string
    {
        if (is_float($amount)) {
            if (! is_finite($amount)) {
                throw new InvalidAmountException('Amount must be a finite number.');
            }

            $amount = rtrim(rtrim(sprintf('%.10F', $amount), '0'), '.');
        }

        if (is_int($amount)) {
            $amount = (string) $amount;
        }

        return trim($amount);
    }
}
