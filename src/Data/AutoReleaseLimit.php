<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

/**
 * An auto-release limit configured for a member bank.
 *
 * `maxAutoReleaseAmount` stays a string on purpose: NPI returns it already
 * formatted with thousands separators (e.g. `"1,000,000.00"`), which does not
 * survive a cast to float without losing the original presentation, and the
 * value is only ever compared or displayed by the caller.
 */
final readonly class AutoReleaseLimit
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $categoryPurpose,
        public string $bankCode,
        public string $maxAutoReleaseAmount,
        public string $currency,
        public string $bankName,
        public string $status,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            categoryPurpose: self::str($row, 'categoryPurpose', 'category_purpose', 'purpose') ?? '',
            bankCode: self::str($row, 'bankCode', 'bank_code', 'bankId', 'bankID') ?? '',
            maxAutoReleaseAmount: self::str(
                $row,
                'maxAutoReleaseAmount',
                'max_auto_release_amount',
                'maxReleaseAmount',
            ) ?? '',
            currency: self::str($row, 'currency', 'ccy', 'crncy') ?? 'NPR',
            bankName: self::str($row, 'bankName', 'bank_name', 'name') ?? '',
            status: self::str($row, 'status', 'state') ?? '',
            raw: $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'categoryPurpose' => $this->categoryPurpose,
            'bankCode' => $this->bankCode,
            'maxAutoReleaseAmount' => $this->maxAutoReleaseAmount,
            'currency' => $this->currency,
            'bankName' => $this->bankName,
            'status' => $this->status,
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
