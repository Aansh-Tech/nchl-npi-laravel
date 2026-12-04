<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

/**
 * A bank branch. NPI addresses a branch by `<bankId>-<branchId>`, and the branch
 * id alone is not unique across banks, so both are carried.
 */
final readonly class Branch
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $branchId,
        public string $bankId,
        public string $branchName,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            branchId: self::str($row, 'branchId', 'branchID', 'branch_code', 'branchCode', 'id') ?? '',
            // Branch rows often omit the parent bank because the caller already
            // scoped the request by bank; leaving it empty signals that.
            bankId: self::str($row, 'bankId', 'bankID', 'bank_code', 'bankCode') ?? '',
            branchName: self::str($row, 'branchName', 'branch_name', 'name', 'branch') ?? '',
            raw: $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'branchId' => $this->branchId,
            'bankId' => $this->bankId,
            'branchName' => $this->branchName,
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
