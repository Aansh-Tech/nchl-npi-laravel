<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

/**
 * A member account registered against NPI, used as a destination for account
 * validation and as the source of a debit when whitelisted.
 *
 * `entryId` is NPI's surrogate row id and is unrelated to `accountId`, which is
 * the actual account number; both are strings because an account number can
 * carry leading zeroes or a non-numeric suffix.
 */
final readonly class MemberAccount
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public int|string $entryId,
        public string $bankId,
        public string $branchId,
        public string $accountName,
        public string $accountId,
        public string $bankName,
        public string $status,
        public ?string $createdAt,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $entry = $row['entryId'] ?? $row['entryID'] ?? $row['id'] ?? null;

        return new self(
            entryId: is_int($entry) || is_string($entry) ? $entry : 0,
            bankId: self::str($row, 'bankId', 'bankID', 'bank_code', 'bankCode') ?? '',
            branchId: self::str($row, 'branchId', 'branchID', 'branch_code', 'branchCode') ?? '',
            accountName: self::str($row, 'accountName', 'account_name', 'name') ?? '',
            accountId: self::str($row, 'accountId', 'accountID', 'account_number', 'accountNumber') ?? '',
            bankName: self::str($row, 'bankName', 'bank_name') ?? '',
            status: self::str($row, 'status', 'state') ?? '',
            // Kept verbatim: NPI has been seen emitting both `YYYY-MM-DD` and a
            // full timestamp, and the caller may need either.
            createdAt: self::str($row, 'createdAt', 'created_at', 'createdDate', 'createdOn'),
            raw: $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'entryId' => $this->entryId,
            'bankId' => $this->bankId,
            'branchId' => $this->branchId,
            'accountName' => $this->accountName,
            'accountId' => $this->accountId,
            'bankName' => $this->bankName,
            'status' => $this->status,
            'createdAt' => $this->createdAt,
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
