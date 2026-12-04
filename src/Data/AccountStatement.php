<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;

/**
 * Account statement from /api/v1/ac-stmt.
 *
 * This endpoint alone uses the `statementResponse*` prefix and buries the
 * account under `statementResponseData`; everything else in NPI uses
 * `responseCode` / `data`. The mapping here absorbs that difference so callers
 * see one shape.
 */
final readonly class AccountStatement
{
    /**
     * @param  list<StatementLine>  $statements
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $accountNumber,
        public string $accountName,
        public string $branchName,
        public string $accountType,
        public ?Money $balance,
        public ?float $interestRate,
        public string $accountStatus,
        public string $currency,
        public string $bankName,
        public string $bankId,
        public string $startDate,
        public string $endDate,
        public array $statements,
        public string $responseCode,
        public string $responseStatus,
        public string $responseMessage,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $account = self::account($data);

        return new self(
            accountNumber: self::string($account, 'accountNumber'),
            accountName: self::string($account, 'accountName'),
            branchName: self::string($account, 'branchName'),
            accountType: self::string($account, 'accountType'),
            balance: self::money($account, 'accountBalance', 'balance'),
            interestRate: self::float($account, 'interestRate'),
            accountStatus: self::string($account, 'accountStatus'),
            currency: self::string($account, 'currency'),
            // Banks that do not populate this return null; the envelope keeps
            // the bank code, so the field is a convenience only.
            bankName: self::string($account, 'bankName'),
            bankId: self::string($account, 'bankId'),
            startDate: self::string($account, 'startDate'),
            endDate: self::string($account, 'endDate'),
            statements: self::statementLines($account),
            responseCode: self::string($data, 'statementResponseCode', 'responseCode'),
            responseStatus: self::string($data, 'statementResponseStatus', 'responseStatus'),
            responseMessage: self::string($data, 'statementResponseMessage', 'responseMessage'),
            raw: $data,
        );
    }

    /**
     * A statement succeeded when the service said so and handed back rows.
     * Banks may answer 200 with an empty list for a quiet period, which is a
     * success, not a failure.
     */
    public function isSuccessful(): bool
    {
        return $this->responseCode === '000' || $this->responseCode === '200';
    }

    /**
     * @return list<StatementLine>
     */
    public function lines(): array
    {
        return $this->statements;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'accountNumber' => $this->accountNumber,
            'accountName' => $this->accountName,
            'branchName' => $this->branchName,
            'accountType' => $this->accountType,
            'accountBalance' => $this->balance?->toDecimal(),
            'interestRate' => $this->interestRate,
            'accountStatus' => $this->accountStatus,
            'currency' => $this->currency,
            'bankName' => $this->bankName,
            'bankId' => $this->bankId,
            'startDate' => $this->startDate,
            'endDate' => $this->endDate,
            'statements' => array_map(
                static fn (StatementLine $line): array => $line->toArray(),
                $this->statements,
            ),
            'responseCode' => $this->responseCode,
            'responseStatus' => $this->responseStatus,
            'responseMessage' => $this->responseMessage,
        ];
    }

    /**
     * Account-level block, from `statementResponseData` where present.
     *
     * Rebuilt key by key rather than returned as-is so the type is genuinely
     * string-keyed; a PHP array can hold integer keys that would break the
     * `array<string, mixed>` contract the rest of this class relies on.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function account(array $data): array
    {
        foreach (['statementResponseData', 'data', 'responseData', 'account'] as $key) {
            $value = $data[$key] ?? null;

            if (is_array($value)) {
                return self::stringKeyed($value);
            }
        }

        return $data;
    }

    /**
     * @param  array<mixed, mixed>  $value
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $value): array
    {
        $normalised = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $normalised[$key] = $item;
            }
        }

        return $normalised;
    }

    /**
     * @param  array<string, mixed>  $account
     * @return list<StatementLine>
     */
    private static function statementLines(array $account): array
    {
        $rows = $account['statements'] ?? null;

        if (! is_array($rows)) {
            return [];
        }

        $lines = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $lines[] = StatementLine::fromArray(self::stringKeyed($row));
            }
        }

        return $lines;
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
    private static function float(array $data, string $key): ?float
    {
        $value = $data[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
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
