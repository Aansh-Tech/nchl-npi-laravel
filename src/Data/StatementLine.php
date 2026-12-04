<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;

/**
 * One posting on an account statement.
 *
 * NPI omits the side that did not happen (`credit` is null on a debit), so both
 * amounts are nullable and `transactionType` is the authoritative D/C marker.
 */
final readonly class StatementLine
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $transactionDate,
        public string $description,
        public string $valueDate,
        public ?Money $debit,
        public ?Money $credit,
        public string $transactionType,
        public ?Money $balance,
        public string $remarks,
        public string $chequeNumber,
        public string $transactionId,
        public string $referenceNumber,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            // The spec labels this `tranDate`, but the response table also says
            // "transactionDate"; accept the long spelling too.
            transactionDate: self::string($data, 'tranDate', 'transactionDate'),
            description: self::string($data, 'description'),
            valueDate: self::string($data, 'valueDate'),
            debit: self::money($data, 'debit'),
            credit: self::money($data, 'credit'),
            transactionType: strtoupper(self::string($data, 'tranType', 'transactionType')),
            balance: self::money($data, 'balance'),
            remarks: self::string($data, 'remarks'),
            chequeNumber: self::string($data, 'chequeNo', 'chequeNumber'),
            transactionId: self::string($data, 'tranId', 'transactionId'),
            referenceNumber: self::string($data, 'referenceNo', 'referenceNumber'),
            raw: $data,
        );
    }

    public function isDebit(): bool
    {
        return $this->transactionType === 'D';
    }

    public function isCredit(): bool
    {
        return $this->transactionType === 'C';
    }

    /**
     * Signed amount: debits negative, credits positive. Null when the line
     * carries neither leg, which happens on informational postings.
     */
    public function signedAmount(): ?Money
    {
        $leg = $this->isCredit() ? $this->credit : $this->debit;

        if ($leg === null) {
            $leg = $this->credit ?? $this->debit;
        }

        if ($leg === null) {
            return null;
        }

        return $this->isDebit()
          ? Money::fromMinor(-$leg->minor(), $leg->scale())
          : $leg;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tranDate' => $this->transactionDate,
            'description' => $this->description,
            'valueDate' => $this->valueDate,
            'debit' => $this->debit?->toDecimal(),
            'credit' => $this->credit?->toDecimal(),
            'tranType' => $this->transactionType,
            'balance' => $this->balance?->toDecimal(),
            'remarks' => $this->remarks,
            'chequeNo' => $this->chequeNumber,
            'tranId' => $this->transactionId,
            'referenceNo' => $this->referenceNumber,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function money(array $data, string ...$keys): ?Money
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (! is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value === '' || ! is_numeric($value)) {
                continue;
            }

            return Money::fromDecimal($value);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function string(array $data, string ...$keys): string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (! is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }
}
