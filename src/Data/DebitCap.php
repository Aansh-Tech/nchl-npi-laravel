<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;

/**
 * A member bank's debit cap for the current settlement session.
 *
 * `clearBalanceAmount` is the headroom still available against the cap; NPI
 * raises a cap breach as a debit rejection (`1000`), so checking this before a
 * batch is cheaper than discovering it per transaction.
 */
final readonly class DebitCap
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $bankName,
        public Money $debitCap,
        public Money $clearBalanceAmount,
        public int|string $sessionId,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $session = $row['sessionId'] ?? $row['sessionID'] ?? $row['session'] ?? 0;

        return new self(
            bankName: self::str($row, 'bankName', 'bank_name', 'name', 'bank') ?? '',
            debitCap: self::money($row['debitCap'] ?? $row['debitLimit'] ?? $row['cap'] ?? null),
            clearBalanceAmount: self::money(
                $row['clearBalanceAmount'] ?? $row['clearBalance'] ?? $row['availableBalance'] ?? null,
            ),
            // Numeric when it fits in an int, string otherwise — the gateway has
            // been seen emitting both, and the id is opaque either way.
            sessionId: self::sessionId($session),
            raw: $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bankName' => $this->bankName,
            'debitCap' => $this->debitCap->toDecimal(),
            'clearBalanceAmount' => $this->clearBalanceAmount->toDecimal(),
            'sessionId' => $this->sessionId,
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

    private static function sessionId(mixed $value): int|string
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            return (int) $value;
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
