<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Enums;

/**
 * Credit leg status. The vocabulary differs per core system, which is the single
 * most common source of misreported outcomes in NPI integrations.
 *
 * Real time (connectIPS): 000 success · 999 ISO timeout, treat as possibly
 * credited · DEFER deferred success · ENTR in progress.
 *
 * Non real time (NCHL-IPS): ACTC accepted technical validation · ACSP settlement
 * in process · ACSC settled · RJCT rejected · GEN/SENT intermediate.
 *
 * A credit of 999 or DEFER counts as success — reporting it as a failure invites
 * a duplicate payment.
 */
enum CreditState: string
{
    // Real time.
    case Success = '000';
    case TimelyUnknown = '999';
    case Deferred = 'DEFER';

    // Non real time.
    case AcceptedTechnical = 'ACTC';
    case SettlementInProcess = 'ACSP';
    case Settled = 'ACSC';
    case Rejected = 'RJCT';
    case Generated = 'GEN';
    case Sent = 'SENT';

    // Shared.
    case InProgress = 'ENTR';
    case DebitFailed = '1000';
    case BankUnreachable = '1001';

    case Unknown = '';

    public static function fromGateway(?string $value): self
    {
        $needle = strtoupper(trim((string) $value));

        return self::tryFrom($needle) ?? self::Unknown;
    }

    /**
     * True when the beneficiary has been, or is treated as, paid. 999 is
     * inclusive on purpose: the money may well have landed.
     */
    public function isCredited(): bool
    {
        return match ($this) {
            self::Success, self::TimelyUnknown, self::Deferred, self::Settled => true,
            default => false,
        };
    }

    /** Only ACSC for NCHL-IPS, only 000 for connectIPS, reaches a final good state. */
    public function isFinal(): bool
    {
        return match ($this) {
            self::Success, self::Settled, self::Rejected, self::DebitFailed => true,
            default => false,
        };
    }

    public function needsReconciliation(): bool
    {
        return $this === self::TimelyUnknown;
    }

    public function isRejected(): bool
    {
        // RJCT is the NCHL-IPS rejection. 1000 is connectIPS's "credit rejected
        // as debit is rejected" — but NPI also returns it when a credit leg
        // fails outright, so it counts as a rejection either way.
        return $this === self::Rejected || $this === self::DebitFailed;
    }
}
