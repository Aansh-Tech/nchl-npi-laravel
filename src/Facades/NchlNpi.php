<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Facades;

use Aansh\NchlNpi\Domain\Accounts;
use Aansh\NchlNpi\Domain\Billers;
use Aansh\NchlNpi\Domain\Directory;
use Aansh\NchlNpi\Domain\Payments;
use Aansh\NchlNpi\Domain\Reports;
use Aansh\NchlNpi\NchlNpiManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Payments payments(?string $connection = null)
 * @method static Accounts accounts(?string $connection = null)
 * @method static Reports reports(?string $connection = null)
 * @method static Directory directory(?string $connection = null)
 * @method static Billers billers(?string $connection = null)
 * @method static \Aansh\NchlNpi\Client\NchlNpiClient client(?string $connection = null)
 * @method static \Aansh\NchlNpi\Client\NchlNpiClient connection(?string $connection = null)
 * @method static \Aansh\NchlNpi\Config\ConnectionConfig config(?string $connection = null)
 * @method static list<string> connections()
 * @method static void forget(?string $connection = null)
 *
 * @see NchlNpiManager
 */
final class NchlNpi extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'nchl-npi';
    }
}
