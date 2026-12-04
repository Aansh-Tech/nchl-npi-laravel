<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Client\NchlNpiClient;

/**
 * Base for the domain sub-clients.
 *
 * They hold no state of their own — only a reference to the connection-scoped
 * client — so they are safe to pool, clone or resolve repeatedly.
 */
abstract class Domain
{
    public function __construct(
        protected readonly NchlNpiClient $client,
    ) {}

    public function client(): NchlNpiClient
    {
        return $this->client;
    }
}
