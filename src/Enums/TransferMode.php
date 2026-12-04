<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Enums;

/**
 * NPI runs two core systems behind one interface. Which one a payment is routed
 * through changes the endpoint, the success codes and the token string format,
 * so the mode is threaded explicitly rather than inferred.
 */
enum TransferMode: string
{
    /** connectIPS e-Payment — real time, both legs complete in one session. */
    case RealTime = 'RT';

    /** NCHL-IPS / ACH — debit is instant, credit settles in batches. */
    case NonRealTime = 'NRT';

    public function isRealTime(): bool
    {
        return $this === self::RealTime;
    }

    public function label(): string
    {
        return match ($this) {
            self::RealTime => 'connectIPS Real-Time',
            self::NonRealTime => 'NCHL-IPS Non-Real-Time',
        };
    }

    /** Maximum transactions NPI accepts in a single batch. */
    public function maxBatchCount(): int
    {
        return match ($this) {
            self::RealTime => 1,
            self::NonRealTime => 10_000,
        };
    }

    /** Per-transaction ceiling in NPR, from the specification. */
    public function maxTransactionAmount(): string
    {
        return match ($this) {
            // 2 million off-us; 200 million on-us is a separate NCHL-IPS limit.
            self::RealTime => '2000000.00',
            self::NonRealTime => '200000000.00',
        };
    }

    public static function fromBoolean(bool $realTime): self
    {
        return $realTime ? self::RealTime : self::NonRealTime;
    }
}
