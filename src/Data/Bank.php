<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

/**
 * A member bank as returned by the directory endpoints.
 *
 * `bankId` is the four-digit NPI bank code (the same value that appears as
 * `debtorAgent` / `creditorAgent` on a transfer), not a database identifier, so
 * it is kept as a string — leading zeroes are significant.
 */
final readonly class Bank
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $bankId,
        public string $bankName,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            // The spec names this column `bankId`, but the branch/charge families
            // of the same API spell it `bank_code` and `bankCode` interchangeably.
            bankId: self::str($row, 'bankId', 'bankID', 'bank_code', 'bankCode', 'id') ?? '',
            bankName: self::str($row, 'bankName', 'bank_name', 'name', 'bank') ?? '',
            raw: $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bankId' => $this->bankId,
            'bankName' => $this->bankName,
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
}
