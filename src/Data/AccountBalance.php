<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;

/**
 * Balance of the whitelisted debtor account, from /api/account/balance.
 *
 * The response is flat rather than enveloped, and names the balances `totalBal`
 * / `availBal` while the parameter table calls them totalBalance and
 * availableBalance — both spellings are accepted.
 */
final readonly class AccountBalance
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $bankId,
        public string $branchId,
        public string $accountId,
        public string $currency,
        public ?Money $totalBalance,
        public ?Money $availableBalance,
        public string $availableBalanceType,
        public string $ledgerBalanceType,
        public string $responseCode,
        public string $responseMessage,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            bankId: self::string($data, 'bankId'),
            branchId: self::string($data, 'branchId'),
            accountId: self::string($data, 'accountId'),
            currency: self::string($data, 'currency'),
            totalBalance: self::money($data, 'totalBal', 'totalBalance'),
            availableBalance: self::money($data, 'availBal', 'availableBalance'),
            // `ab` = available balance, `lb` = ledger balance; CR or DR.
            availableBalanceType: self::string($data, 'abPartTranType', 'availableBalanceType'),
            ledgerBalanceType: self::string($data, 'lbPartTranType', 'ledgerBalanceType'),
            responseCode: self::string($data, 'responseCode'),
            responseMessage: self::string($data, 'responseMessage'),
            raw: $data,
        );
    }

    public function isSuccessful(): bool
    {
        return $this->responseCode === '000';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bankId' => $this->bankId,
            'branchId' => $this->branchId,
            'accountId' => $this->accountId,
            'currency' => $this->currency,
            'totalBal' => $this->totalBalance?->toDecimal(),
            'availBal' => $this->availableBalance?->toDecimal(),
            'abPartTranType' => $this->availableBalanceType,
            'lbPartTranType' => $this->ledgerBalanceType,
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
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
