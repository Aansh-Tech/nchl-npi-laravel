<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

/**
 * The result of /api/validatebankaccount.
 *
 * NPI answers "account exists" separately from "the name you sent matches the
 * name on the account", and a partial name match is still a green light above
 * a documented threshold — so this is not a boolean.
 */
final readonly class AccountValidation
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $bankId,
        public string $branchId,
        public string $accountId,
        public ?string $accountName,
        public string $currency,
        public string $responseCode,
        public string $responseMessage,
        public int $matchPercentage,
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
            // Documented as conditional: banks that do not disclose the name
            // return null rather than omitting the field.
            accountName: self::nullableString($data, 'accountName'),
            currency: self::string($data, 'currency'),
            responseCode: self::string($data, 'responseCode'),
            responseMessage: self::string($data, 'responseMessage'),
            // The published sample response misspells this as `matchPercentate`;
            // the parameter table spells it correctly. Accept both.
            matchPercentage: self::percentage($data),
            raw: $data,
        );
    }

    /** Account exists and the supplied name matched exactly. */
    public function isExactMatch(): bool
    {
        return $this->responseCode === '000';
    }

    /**
     * Account exists but the name differs; the percentage decides whether the
     * difference is acceptable.
     */
    public function isPartialMatch(): bool
    {
        return $this->responseCode === '999';
    }

    /**
     * True when the payment may be sent.
     *
     * The > 80 threshold is not ours: NPI's account-validation response-code
     * table states that a 999 must be processed only when the match percentage
     * is greater than 80, and stopped otherwise.
     */
    public function shouldProceed(): bool
    {
        if ($this->isExactMatch()) {
            return true;
        }

        return $this->isPartialMatch() && $this->matchPercentage > 80;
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
            'accountName' => $this->accountName,
            'currency' => $this->currency,
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
            'matchPercentage' => $this->matchPercentage,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function percentage(array $data): int
    {
        foreach (['matchPercentage', 'matchPercentate', 'matchPercent'] as $key) {
            $value = $data[$key] ?? null;

            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return 0;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function string(array $data, string $key): string
    {
        return self::nullableString($data, $key) ?? '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function nullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
