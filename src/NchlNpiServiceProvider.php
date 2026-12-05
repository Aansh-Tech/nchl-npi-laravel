<?php

declare(strict_types=1);

namespace Aansh\NchlNpi;

use Aansh\NchlNpi\Client\CaSignatureVerifier;
use Aansh\NchlNpi\Client\KeyStore;
use Aansh\NchlNpi\Client\ResponseDecoder;
use Aansh\NchlNpi\Client\SignatureSigner;
use Aansh\NchlNpi\Console\TestConnectionCommand;
use Aansh\NchlNpi\Contracts\InboundSignatureVerifier;
use Aansh\NchlNpi\Contracts\ReferenceStore;
use Aansh\NchlNpi\Http\Controllers\MandateCancellationController;
use Aansh\NchlNpi\Http\Controllers\R2pPayerController;
use Aansh\NchlNpi\Http\Middleware\VerifyNchlSignature;
use Aansh\NchlNpi\Support\Cast;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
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

        // Inbound traffic is signed by NCHL, so verification uses the CA bundle
        // rather than the member's own keystore.
        $this->app->bind(InboundSignatureVerifier::class, function (Application $app): CaSignatureVerifier {
            $manager = $app->make(NchlNpiManager::class);

            return new CaSignatureVerifier(
                config: $manager->resolveConfig($manager->defaultConnection()),
                keys: $app->make(KeyStore::class),
                signer: $app->make(SignatureSigner::class),
            );
        });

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

        if (Cast::asBool(config('nchl-npi.webhooks.enabled', false))) {
            $this->registerWebhookRoutes();
        }
    }

    /**
     * NPI calls *into* a member for Request-to-Pay and mandate cancellation.
     * These routes are opt-in and verify NCHL's signature before anything is
     * dispatched, because they can trigger money movement.
     */
    private function registerWebhookRoutes(): void
    {
        $prefix = trim(Cast::asString(config('nchl-npi.webhooks.prefix', 'api/nchl-npi')), '/');
        $middleware = config('nchl-npi.webhooks.middleware', ['api']);
        $middleware = is_array($middleware) ? $middleware : ['api'];

        Route::middleware($middleware)
            ->prefix($prefix)
            ->group(function (): void {
                // Each route carries its own canonical field list, because the
                // signature covers a comma-joined string NCHL re-derives from
                // the payload — not the JSON body.
                //
                // The middleware is passed as a resolved instance inside an array:
                // Laravel runs object middleware happily, but Route::middleware()
                // only narrows to array|string in its signature.
                Route::post(
                    trim(Cast::asString(config('nchl-npi.webhooks.r2p_payer', 'r2p/payer')), '/'),
                    R2pPayerController::class,
                )
                    ->middleware([$this->signatureMiddleware(
                        'REQUESTTOPAYID:requestToPayId,ORIGINATORUNIQUEID:originatorUniqueId,'
                          .'RESPONSECODE:responseCode,RESPONSEMESSAGE:responseMessage',
                    )])
                    ->name('nchl-npi.webhook.r2p-payer');

                Route::post(
                    trim(Cast::asString(config('nchl-npi.webhooks.mandate_cancel', 'mandate/cancel')), '/'),
                    MandateCancellationController::class,
                )
                    ->middleware([$this->signatureMiddleware(
                        'participantId,identifier,userIdentifier,mobileNo,email,amount,debitType,mandateToken,mandateTokenType',
                    )])
                    ->name('nchl-npi.webhook.mandate-cancel');
            });
    }

    private function signatureMiddleware(string $fields): VerifyNchlSignature
    {
        return new VerifyNchlSignature(
            verifier: $this->app->make(InboundSignatureVerifier::class),
            fields: $fields,
        );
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
