<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Console;

use Aansh\NchlNpi\Client\KeyStore;
use Aansh\NchlNpi\NchlNpiManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * The first command to run when NCHL issues credentials.
 *
 * It walks the dependency chain one step at a time and stops at the first
 * failure, so the output names the exact assumption that broke rather than
 * surfacing a generic transport error.
 */
final class TestConnectionCommand extends Command
{
    protected $signature = 'nchl-npi:test
                            {--connection= : Connection name, defaults to the configured default}
                            {--skip-network : Only validate configuration and keystore}';

    protected $description = 'Verify NPI configuration, keystore and authentication';

    public function handle(NchlNpiManager $manager, KeyStore $keys): int
    {
        $connection = $this->option('connection');
        $name = is_string($connection) && $connection !== '' ? $connection : $manager->defaultConnection();

        $this->line("Connection: <info>{$name}</info>");

        try {
            $config = $manager->resolveConfig($name);
        } catch (Throwable $exception) {
            return $this->fail3('Configuration', $exception);
        }

        $this->ok('Configuration', sprintf('base_url=%s', $config->baseUrl));

        // Keystore before network: a bad passphrase is the most common setup
        // error and it is cheap to detect locally.
        try {
            $keys->privateKey($config);
            $keys->publicKeyFromPrivate($config);
        } catch (Throwable $exception) {
            return $this->fail3('Keystore', $exception);
        }

        $this->ok('Keystore', 'PKCS#12 opened and private key parsed');

        try {
            $config->requireCredentials();
            $config->requireUserId();
        } catch (Throwable $exception) {
            return $this->fail3('Credentials', $exception);
        }

        $this->ok('Credentials', 'client id, user and NPI user id present');

        if ($this->option('skip-network')) {
            $this->newLine();
            $this->info('Network checks skipped.');

            return self::SUCCESS;
        }

        try {
            $token = $manager->client($name)->tokens->token($config);
        } catch (Throwable $exception) {
            return $this->fail3('Authentication', $exception);
        }

        $this->ok('Authentication', sprintf('access token minted, expires in %ds', $token->expiresIn));

        // One signed read proves the signature string is right, not just auth.
        try {
            $banks = $manager->directory()->banks(realTime: true);
        } catch (Throwable $exception) {
            return $this->fail3('Master data', $exception);
        }

        $this->ok('Master data', sprintf('%d banks returned', count($banks)));

        $this->newLine();
        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    private function ok(string $step, string $detail): void
    {
        $this->line(sprintf('  <fg=green>PASS</>  %-16s %s', $step, $detail));
    }

    private function fail3(string $step, Throwable $exception, string $hint = ''): int
    {
        $this->line(sprintf('  <fg=red>FAIL</>  %-16s %s', $step, $exception->getMessage()));

        if ($hint !== '') {
            $this->newLine();
            $this->warn($hint);
        }

        return self::FAILURE;
    }
}
