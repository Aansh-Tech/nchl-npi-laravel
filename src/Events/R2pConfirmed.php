<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Events;

use Aansh\NchlNpi\Data\R2pInbound;

/**
 * NPI confirmed the outcome of an R2P payment. This is the message that
 * reports whether the money actually moved.
 */
final readonly class R2pConfirmed
{
    public function __construct(
        public R2pInbound $confirmation,
        public string $connection,
    ) {}
}
