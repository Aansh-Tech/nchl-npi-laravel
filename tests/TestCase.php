<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Tests;

use Aansh\NchlNpi\Facades\NchlNpi;
use Aansh\NchlNpi\NchlNpiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [NchlNpiServiceProvider::class];
    }

    /**
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'NchlNpi' => NchlNpi::class,
        ];
    }

    /**
     * Fills the default connection with values that satisfy every guard, so a
     * test only has to override what it actually exercises.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function configureConnection(array $overrides = [], ?string $name = 'default'): void
    {
        $base = [
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'username' => 'test-user',
            'password' => 'test-password',
            'user_id' => 'TESTUSER@999',
            'base_url' => 'https://npi.test',
            'base_path' => '',
            'private_key' => $this->fixturePrivateKey(),
            'timeout' => 5,
            'connect_timeout' => 2,
            'retry_times' => 1,
            'retry_sleep_ms' => 0,
            'debtor_agent' => '0401',
            'debtor_branch' => '1',
            'debtor_account' => '0010000000000018',
            'debtor_name' => 'Test Technical Member',
        ];

        config()->set("nchl-npi.connections.{$name}", array_merge($base, $overrides));
    }

    protected function fixturePrivateKey(): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/keys/private.pem');
    }
}
