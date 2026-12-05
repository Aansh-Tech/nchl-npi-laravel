<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Events;

use Aansh\NchlNpi\Data\R2pInbound;

/**
 * A request to pay arrived and was parsed. Fired after signature
 * verification, so a listener may trust the payload's contents.
 *
 * Named for the inbound message, not the money: nothing has moved yet.
 */
final readonly class R2pReceived
{
    public function __construct(
        public R2pInbound $inbound,
        public string $connection,
    ) {}
}
