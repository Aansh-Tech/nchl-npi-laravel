<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Facades;

use Aansh\NchlNpi\Domain\Accounts;
use Aansh\NchlNpi\Domain\Billers;
use Aansh\NchlNpi\Domain\BillersGateway;
use Aansh\NchlNpi\Domain\Directory;
use Aansh\NchlNpi\Domain\Nfc;
use Aansh\NchlNpi\Domain\Payments;
use Aansh\NchlNpi\Domain\R2p;
use Aansh\NchlNpi\Domain\Reports;
use Aansh\NchlNpi\Domain\Settlement;
use Aansh\NchlNpi\Domain\Tokenization;
use Aansh\NchlNpi\Domain\Vpa;
use Aansh\NchlNpi\NchlNpiManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Payments payments(?string $connection = null)
 * @method static Accounts accounts(?string $connection = null)
 * @method static Reports reports(?string $connection = null)
 * @method static Directory directory(?string $connection = null)
 * @method static Billers billers(?string $connection = null)
 * @method static BillersGateway billersGateway(?string $connection = null)
 * @method static Vpa vpa(?string $connection = null)
 * @method static R2p r2p(?string $connection = null)
 * @method static Tokenization tokenization(?string $connection = null)
 * @method static Settlement settlement(?string $connection = null)
 * @method static Nfc nfc(?string $connection = null)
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
