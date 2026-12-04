<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Config;

use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Exceptions\ConfigurationException;
use Aansh\NchlNpi\Support\Cast;

/**
 * One resolved NPI connection.
 *
 * Mirrors fonepay-laravel's ConnectionConfig, with three differences forced by
 * the NPI specification: PKCS#12 keystore material instead of bare PEM, OAuth2
 * client credentials alongside the API user, and the NPI user id that terminates
 * almost every signature string.
 */
final class ConnectionConfig
{
    public function __construct(
        public readonly string $name,
        // OAuth2 / API user
        public readonly ?string $clientId,
        public readonly ?string $clientSecret,
        public readonly ?string $username,
        public readonly ?string $password,
        public readonly ?string $userId,
        // Endpoint
        public readonly string $baseUrl,
        public readonly string $basePath,
        // Signing material
        public readonly ?string $pfxPath,
        public readonly ?string $pfxPassphrase,
        public readonly ?string $pfxContents,
        public readonly ?string $privateKey,
        public readonly ?string $caPath,
        public readonly bool $semicolonTerminator,
        // Transport
        public readonly float $timeout,
        public readonly float $connectTimeout,
        public readonly int $retryTimes,
        public readonly int $retrySleepMs,
        // Caching
        public readonly ?string $tokenCacheStore,
        public readonly int $accessTokenTtlMargin,
        public readonly ?string $referenceCacheStore,
        public readonly int $referenceTtl,
        public readonly int $masterDataCacheTtl,
        // Defaults
        public readonly TransferMode $defaultMode,
        public readonly ?string $debtorAgent,
        public readonly ?string $debtorBranch,
        public readonly ?string $debtorAccount,
        public readonly ?string $debtorName,
        public readonly bool $debug,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(string $name, array $config): self
    {
        return new self(
            name: $name,
            clientId: self::stringOrNull($config['client_id'] ?? null),
            clientSecret: self::stringOrNull($config['client_secret'] ?? null),
            username: self::stringOrNull($config['username'] ?? null),
            password: self::stringOrNull($config['password'] ?? null),
            userId: self::stringOrNull($config['user_id'] ?? null),
            baseUrl: rtrim(Cast::asString($config['base_url'] ?? null), '/'),
            basePath: trim(Cast::asString($config['base_path'] ?? null), '/'),
            pfxPath: self::stringOrNull($config['pfx_path'] ?? null),
            pfxPassphrase: self::stringOrNull($config['pfx_passphrase'] ?? null),
            pfxContents: self::stringOrNull($config['pfx'] ?? null),
            privateKey: self::stringOrNull($config['private_key'] ?? null),
            caPath: self::stringOrNull($config['ca_path'] ?? null),
            semicolonTerminator: Cast::asBool($config['semicolon_terminator'] ?? false),
            timeout: Cast::asFloat($config['timeout'] ?? 30.0),
            connectTimeout: Cast::asFloat($config['connect_timeout'] ?? 5.0),
            retryTimes: max(1, Cast::asInt($config['retry_times'] ?? 1)),
            retrySleepMs: max(0, Cast::asInt($config['retry_sleep_ms'] ?? 0)),
            tokenCacheStore: self::stringOrNull($config['token_cache_store'] ?? null),
            accessTokenTtlMargin: max(0, Cast::asInt($config['access_token_ttl_margin'] ?? 30)),
            referenceCacheStore: self::stringOrNull($config['reference_cache_store'] ?? null),
            referenceTtl: max(1, Cast::asInt($config['reference_ttl'] ?? 86_400)),
            masterDataCacheTtl: max(0, Cast::asInt($config['master_data_cache_ttl'] ?? 3600)),
            defaultMode: TransferMode::fromBoolean(Cast::asBool($config['real_time'] ?? true)),
            debtorAgent: self::stringOrNull($config['debtor_agent'] ?? null),
            debtorBranch: self::stringOrNull($config['debtor_branch'] ?? null),
            debtorAccount: self::stringOrNull($config['debtor_account'] ?? null),
            debtorName: self::stringOrNull($config['debtor_name'] ?? null),
            debug: Cast::asBool($config['debug'] ?? false),
        );
    }

    public function url(string $path = ''): string
    {
        $segments = array_filter([
            $this->baseUrl,
            $this->basePath,
            ltrim($path, '/'),
        ], static fn (string $segment): bool => $segment !== '');

        return implode('/', $segments);
    }

    /**
     * Stable key for caches and locks. Excludes the CA bundle, which is used to
     * verify inbound traffic only and does not affect identity.
     */
    public function fingerprint(): string
    {
        return hash('sha256', implode('|', [
            $this->name,
            (string) $this->clientId,
            (string) $this->username,
            (string) $this->userId,
            $this->baseUrl,
            $this->basePath,
        ]));
    }

    /**
     * Everything the token endpoint needs. Signing material is checked
     * separately by the signer so a read-only call can work without a keystore.
     */
    public function requireCredentials(): void
    {
        $this->requireBaseUrl();

        foreach (['client_id' => $this->clientId, 'client_secret' => $this->clientSecret] as $key => $value) {
            if ($value === null || $value === '') {
                throw new ConfigurationException("NPI connection [{$this->name}] is missing [{$key}].");
            }
        }

        foreach (['username' => $this->username, 'password' => $this->password] as $key => $value) {
            if ($value === null || $value === '') {
                throw new ConfigurationException("NPI connection [{$this->name}] is missing [{$key}].");
            }
        }
    }

    public function requireBaseUrl(): string
    {
        if ($this->baseUrl === '') {
            throw new ConfigurationException("NPI connection [{$this->name}] is missing [base_url].");
        }

        return $this->baseUrl;
    }

    /**
     * The NPI user id is the trailing element of nearly every token string, so
     * it is mandatory for anything that signs.
     */
    public function requireUserId(): string
    {
        if ($this->userId === null || $this->userId === '') {
            throw new ConfigurationException("NPI connection [{$this->name}] is missing [user_id].");
        }

        return $this->userId;
    }

    public function requireSigningMaterial(): void
    {
        $hasPfx = ($this->pfxPath !== null && $this->pfxPath !== '')
          || ($this->pfxContents !== null && $this->pfxContents !== '')
          || ($this->privateKey !== null && $this->privateKey !== '');

        if (! $hasPfx) {
            throw new ConfigurationException(sprintf(
                'NPI connection [%s] has no signing material: set [pfx_path], [pfx] or [private_key].',
                $this->name,
            ));
        }
    }

    public function requireDebtorAgent(): string
    {
        if ($this->debtorAgent === null || $this->debtorAgent === '') {
            throw new ConfigurationException("NPI connection [{$this->name}] is missing [debtor_agent].");
        }

        return $this->debtorAgent;
    }

    public function requireDebtorBranch(): string
    {
        if ($this->debtorBranch === null || $this->debtorBranch === '') {
            throw new ConfigurationException("NPI connection [{$this->name}] is missing [debtor_branch].");
        }

        return $this->debtorBranch;
    }

    public function requireDebtorAccount(): string
    {
        if ($this->debtorAccount === null || $this->debtorAccount === '') {
            throw new ConfigurationException("NPI connection [{$this->name}] is missing [debtor_account].");
        }

        return $this->debtorAccount;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim(Cast::asString($value));

        return $value === '' ? null : $value;
    }
}
