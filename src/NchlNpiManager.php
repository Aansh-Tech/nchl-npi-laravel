<?php

declare(strict_types=1);

namespace Aansh\NchlNpi;

use Aansh\NchlNpi\Client\HttpTransport;
use Aansh\NchlNpi\Client\NchlNpiClient;
use Aansh\NchlNpi\Client\ResponseDecoder;
use Aansh\NchlNpi\Client\SignatureSigner;
use Aansh\NchlNpi\Client\TokenProvider;
use Aansh\NchlNpi\Config\ConfigConnectionProvider;
use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Config\NpiBaseUrl;
use Aansh\NchlNpi\Contracts\ConnectionProvider;
use Aansh\NchlNpi\Contracts\ReferenceStore;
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
use Aansh\NchlNpi\Exceptions\ConfigurationException;
use Aansh\NchlNpi\Support\CacheReferenceStore;
use Aansh\NchlNpi\Support\Cast;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * Resolves an NchlNpiClient per named connection and caches it for the request.
 *
 * Same shape as fonepay-laravel's manager so the two packages feel identical to
 * use: client() / connection() / connections() / forget() / __call / config().
 *
 * @method Payments payments()
 * @method Accounts accounts()
 * @method Reports reports()
 * @method Directory directory()
 * @method Billers billers()
 * @method BillersGateway billersGateway()
 * @method Vpa vpa()
 * @method R2p r2p()
 * @method Tokenization tokenization()
 * @method Settlement settlement()
 * @method Nfc nfc()
 * @method ConnectionConfig config(?string $connection = null)
 */
final class NchlNpiManager
{
    /** @var array<string, NchlNpiClient> */
    private array $clients = [];

    /** @var array<string, object> */
    private array $domains = [];

    public function __construct(
        private readonly Container $container,
        private readonly CacheFactory $cache,
        private readonly LoggerInterface $logger,
        private readonly SignatureSigner $signer,
        private readonly ResponseDecoder $decoder,
        private readonly ?ReferenceStore $references = null,
    ) {}

    public function client(?string $connection = null): NchlNpiClient
    {
        $name = $connection ?? $this->defaultConnection();

        return $this->clients[$name] ??= $this->build($name);
    }

    public function connection(?string $connection = null): NchlNpiClient
    {
        return $this->client($connection);
    }

    public function defaultConnection(): string
    {
        return $this->connectionProvider()->defaultName();
    }

    /**
     * @return list<string>
     */
    public function connections(): array
    {
        return array_values(array_map(
            static fn (array $connection): string => $connection['name'],
            $this->connectionProvider()->all(),
        ));
    }

    public function forget(?string $connection = null): void
    {
        $name = $connection ?? $this->defaultConnection();
        $client = $this->clients[$name] ?? $this->build($name);

        $client->forget();
        $this->connectionProvider()->flush($name);

        unset($this->clients[$name]);

        // Domain objects are memoised under "<connection>|<class>", so they
        // have to be dropped by prefix rather than by connection name alone.
        foreach (array_keys($this->domains) as $key) {
            if (str_starts_with($key, $name.'|')) {
                unset($this->domains[$key]);
            }
        }
    }

    /**
     * Domain proxies resolve against the default connection.
     */
    public function payments(?string $connection = null): Payments
    {
        return $this->domain(Payments::class, $connection);
    }

    public function accounts(?string $connection = null): Accounts
    {
        return $this->domain(Accounts::class, $connection);
    }

    public function reports(?string $connection = null): Reports
    {
        return $this->domain(Reports::class, $connection);
    }

    public function directory(?string $connection = null): Directory
    {
        return $this->domain(Directory::class, $connection);
    }

    public function billers(?string $connection = null): Billers
    {
        return $this->domain(Billers::class, $connection);
    }

    public function billersGateway(?string $connection = null): BillersGateway
    {
        return $this->domain(BillersGateway::class, $connection);
    }

    public function vpa(?string $connection = null): Vpa
    {
        return $this->domain(Vpa::class, $connection);
    }

    public function r2p(?string $connection = null): R2p
    {
        return $this->domain(R2p::class, $connection);
    }

    public function tokenization(?string $connection = null): Tokenization
    {
        return $this->domain(Tokenization::class, $connection);
    }

    public function settlement(?string $connection = null): Settlement
    {
        return $this->domain(Settlement::class, $connection);
    }

    public function nfc(?string $connection = null): Nfc
    {
        return $this->domain(Nfc::class, $connection);
    }

    /**
     * Resolve a domain object for a connection, memoised per connection so
     * repeated calls inside one request are free.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function domain(string $class, ?string $connection = null): object
    {
        $client = $this->client($connection);
        $key = $client->config->name.'|'.$class;

        if (isset($this->domains[$key])) {
            /** @var T $cached */
            $cached = $this->domains[$key];

            return $cached;
        }

        /** @var T $domain */
        $domain = $this->container->make($class, ['client' => $client]);

        return $this->domains[$key] = $domain;
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->client()->{$method}(...$arguments);
    }

    /**
     * The resolved config. With no argument, the default connection's.
     */
    public function config(?string $connection = null): ConnectionConfig
    {
        return $this->client($connection)->config();
    }

    /**
     * @internal
     */
    public function resolveConfig(string $name): ConnectionConfig
    {
        $config = $this->connectionProvider()->find($name);

        if ($config === null) {
            $connections = config('nchl-npi.connections', []);
            $config = is_array($connections) ? ($connections[$name] ?? null) : null;
        }

        if (! is_array($config)) {
            throw new ConfigurationException("NPI connection [{$name}] is not configured.");
        }

        $config = Cast::asStringMap($config);

        NpiBaseUrl::validate(Cast::asString($config['base_url'] ?? null), $name);

        return ConnectionConfig::fromArray($name, $config);
    }

    private function connectionProvider(): ConnectionProvider
    {
        $providerClass = config('nchl-npi.provider');

        if (is_string($providerClass) && $providerClass !== '') {
            $provider = $this->container->make($providerClass);

            if (! $provider instanceof ConnectionProvider) {
                throw new ConfigurationException('The configured NPI provider must implement ConnectionProvider.');
            }

            return $provider;
        }

        $driver = config('nchl-npi.driver', 'config');

        if ($driver === 'config') {
            return $this->container->make(ConfigConnectionProvider::class);
        }

        if ($this->container->bound(ConnectionProvider::class)) {
            $provider = $this->container->make(ConnectionProvider::class);

            if ($provider instanceof ConnectionProvider) {
                return $provider;
            }
        }

        throw new ConfigurationException('The configured NPI connection provider is not available.');
    }

    private function build(string $name): NchlNpiClient
    {
        $config = $this->resolveConfig($name);

        $transport = new HttpTransport(
            factoryFactory: fn (): Factory => $this->httpFactory(),
            logger: $this->logger,
        );

        return new NchlNpiClient(
            config: $config,
            transport: $transport,
            tokens: new TokenProvider($transport, $this->decoder, $this->cache),
            signer: $this->signer,
            decoder: $this->decoder,
            references: $this->referenceStore($config),
        );
    }

    private function referenceStore(ConnectionConfig $config): ReferenceStore
    {
        if ($this->references !== null) {
            return $this->references;
        }

        return new CacheReferenceStore($this->cache, $config->referenceCacheStore);
    }

    private function httpFactory(): Factory
    {
        if ($this->container->bound(Factory::class)) {
            $factory = $this->container->make(Factory::class);

            if ($factory instanceof Factory) {
                return $factory;
            }
        }

        return new Factory;
    }
}
