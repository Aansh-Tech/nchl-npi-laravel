<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Enums;

/**
 * Debit leg status. Shared by both core systems — the debit vocabulary is the
 * same whether the payment is routed through connectIPS or NCHL-IPS.
 *
 * @see https://doc.connectips.com/docs/NPI/NPI_Specification/handling_of_response_codes
 */
enum DebitState: string
{
    case Success = '000';
    case TimelyUnknown = '999';
    case Rejected = '1000';
    case BankUnreachable = '1001';
    case InProgress = 'ENTR';
    case Deferred = 'DEFER';
    case Unknown = '';

    public static function fromGateway(?string $value): self
    {
        $needle = strtoupper(trim((string) $value));

        return self::tryFrom($needle) ?? self::Unknown;
    }

    /**
     * A debit of 000 means the money left the debtor account. 999 means we do
     * not know yet — which is emphatically not the same as failure.
     */
    public function isDebited(): bool
    {
        return $this === self::Success;
    }

    public function isTimelyUnknown(): bool
    {
        return $this === self::TimelyUnknown;
    }

    public function isFailed(): bool
    {
        return $this === self::Rejected || $this === self::BankUnreachable;
    }

    public function isPending(): bool
    {
        return $this === self::InProgress || $this === self::Deferred;
    }
}
