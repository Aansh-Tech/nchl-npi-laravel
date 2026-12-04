<?php

declare(strict_types=1);

namespace Aansh\NchlNpi;

use Aansh\NchlNpi\Client\KeyStore;
use Aansh\NchlNpi\Client\ResponseDecoder;
use Aansh\NchlNpi\Client\SignatureSigner;
use Aansh\NchlNpi\Console\TestConnectionCommand;
use Aansh\NchlNpi\Contracts\ReferenceStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

final class NchlNpiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nchl-npi.php', 'nchl-npi');

        $this->app->singleton(KeyStore::class);
        $this->app->singleton(ResponseDecoder::class);

        $this->app->singleton(SignatureSigner::class, fn (Application $app): SignatureSigner => new SignatureSigner(
            $app->make(KeyStore::class),
        ));

        $this->app->singleton(NchlNpiManager::class, function (Application $app): NchlNpiManager {
            $cache = $app->make('cache');

            if (! $cache instanceof CacheFactory) {
                throw new \RuntimeException('The [cache] binding must resolve to a cache factory.');
            }

            return new NchlNpiManager(
                container: $app,
                cache: $cache,
                logger: $this->resolveLogger($app),
                signer: $app->make(SignatureSigner::class),
                decoder: $app->make(ResponseDecoder::class),
                references: $app->bound(ReferenceStore::class) ? $app->make(ReferenceStore::class) : null,
            );
        });

        $this->app->alias(NchlNpiManager::class, 'nchl-npi');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/nchl-npi.php' => $this->app->basePath('config/nchl-npi.php'),
        ], 'nchl-npi-config');

        if ($this->app->runningInConsole()) {
            $this->commands([TestConnectionCommand::class]);
        }
    }

    private function resolveLogger(Application $app): LoggerInterface
    {
        if ($app->bound(LoggerInterface::class)) {
            $logger = $app->make(LoggerInterface::class);

            if ($logger instanceof LoggerInterface) {
                return $logger;
            }
        }

        // 'log' is always bound by the framework and resolves to a logger manager
        // that implements the PSR contract.
        $logger = $app->make('log');

        if (! $logger instanceof LoggerInterface) {
            throw new \RuntimeException('The [log] binding must resolve to a PSR-3 logger.');
        }

        return $logger;
    }
}
