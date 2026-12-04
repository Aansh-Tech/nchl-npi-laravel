<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Enums;

/**
 * Normalised outcome, folded from the debit and credit legs so callers have one
 * word to branch on. The raw codes remain available on TransferResult.
 */
enum PaymentState: string
{
    /** Debit and credit both good, or credit is treated as good. */
    case Completed = 'completed';

    /** Debit not yet done, or credit still moving through the ACH cycle. */
    case Pending = 'pending';

    /**
     * Debit or credit returned 999 (ISO timeout). The payment may or may not
     * have happened; it must be reconciled, never retried blindly.
     */
    case TimelyUnknown = 'timely_unknown';

    /** Debit 000 but credit rejected — NCHL raises a reversal. */
    case ReversalPending = 'reversal_pending';

    /** Debit failed, so nothing was sent. Safe to retry after fixing the cause. */
    case Failed = 'failed';

    /** NPI rejected the request before any money moved. */
    case Rejected = 'rejected';

    case Unknown = 'unknown';

    public function isSuccessful(): bool
    {
        return $this === self::Completed;
    }

    public function isFinal(): bool
    {
        return match ($this) {
            self::Completed, self::Failed, self::Rejected => true,
            default => false,
        };
    }

    /** Anything that must not be retried without human or reporting input. */
    public function requiresReconciliation(): bool
    {
        return $this === self::TimelyUnknown || $this === self::ReversalPending;
    }
}
