<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Data\AccessToken;
use Aansh\NchlNpi\Exceptions\AuthenticationException;
use Aansh\NchlNpi\Exceptions\MalformedResponseException;
use Aansh\NchlNpi\Support\Cast;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Response;

/**
 * Custody of NPI credentials.
 *
 * NPI's documented flow is not the usual "cache the access token":
 *
 *   1. POST /oauth/token, grant_type=password  → access + refresh pair.
 *      The specification says to discard this access token.
 *   2. POST /oauth/token, grant_type=refresh_token → a fresh 300-second access
 *      token. This is the one used for API calls.
 *   3. On 401 the access token was rejected → mint again from the refresh token.
 *   4. On 400 the refresh token itself is dead → repeat step 1.
 *
 * So the durable credential is the *refresh* token, and that is what the cache
 * holds. Access tokens are cached separately with a short TTL and a safety
 * margin, and issuance is single-flighted through a cache lock so that a fan-out
 * of concurrent requests costs one login rather than one per request.
 */
final class TokenProvider
{
    public function __construct(
        private readonly HttpTransport $transport,
        private readonly ResponseDecoder $decoder,
        private readonly CacheFactory $cache,
    ) {}

    /**
     * A usable access token, minting or refreshing as required.
     */
    public function token(ConnectionConfig $config): AccessToken
    {
        $cached = $this->cachedAccessToken($config);

        if ($cached !== null) {
            return $cached;
        }

        return $this->withLock($config, function () use ($config): AccessToken {
            $cached = $this->cachedAccessToken($config);

            if ($cached !== null) {
                return $cached;
            }

            return $this->mint($config);
        });
    }

    /**
     * Force a new access token, e.g. after a 401. Reuses the stored refresh
     * token when possible and falls back to a full password grant when the
     * refresh token has expired.
     */
    public function refresh(ConnectionConfig $config): AccessToken
    {
        $this->forgetAccessToken($config);

        return $this->withLock($config, fn (): AccessToken => $this->mint($config));
    }

    /**
     * Perform the documented two-step: password grant to seed the refresh token,
     * then a refresh grant to obtain the token actually used.
     *
     * Public so a health check can force a clean re-authentication, but it takes
     * the lock itself. Internal callers use the lock-free variant below.
     */
    public function bootstrap(ConnectionConfig $config): AccessToken
    {
        return $this->withLock($config, fn (): AccessToken => $this->seedAndMint($config));
    }

    public function forget(ConnectionConfig $config): void
    {
        $repository = $this->repository($config);
        $repository->forget($this->accessKey($config));
        $repository->forget($this->refreshKey($config));
    }

    /**
     * Mint an access token, refreshing or re-authenticating as needed.
     *
     * Always called while already holding the connection's lock.
     */
    private function mint(ConnectionConfig $config): AccessToken
    {
        $refreshToken = $this->storedRefreshToken($config);

        if ($refreshToken === null) {
            // No refresh token yet: seed one, then mint from it.
            return $this->seedAndMint($config);
        }

        return $this->retryRefresh($config, $refreshToken);
    }

    /**
     * Try the refresh grant; on a 400 the refresh token is dead, so re-seed.
     */
    private function retryRefresh(ConnectionConfig $config, string $refreshToken): AccessToken
    {
        try {
            return $this->refreshGrant($config, $refreshToken);
        } catch (RefreshTokenExpired) {
            return $this->seedAndMint($config);
        }
    }

    /**
     * The full password-grant-then-refresh sequence, without touching the lock.
     *
     * Safe to call only from a path that already holds it — re-entering the same
     * lock would deadlock, which is exactly the trap this split avoids.
     */
    private function seedAndMint(ConnectionConfig $config): AccessToken
    {
        $seed = $this->passwordGrant($config);

        if (! $seed->hasRefreshToken()) {
            throw new MalformedResponseException(
                'NPI password grant returned no refresh token, so no usable access token can be minted.',
            );
        }

        $this->storeRefreshToken($config, $seed);

        return $this->refreshGrant($config, (string) $seed->refreshToken);
    }

    private function refreshGrant(ConnectionConfig $config, string $refreshToken): AccessToken
    {
        $response = $this->postToken($config, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);

        // 400 here means the refresh token is expired or invalid; the caller
        // must restart from the password grant.
        if ($response->status() === 400) {
            $this->forget($config);

            throw new RefreshTokenExpired($this->decoder->message($response, 'NPI refresh token rejected.'));
        }

        if ($response->failed()) {
            throw new AuthenticationException(
                'NPI refresh grant failed: '.$this->decoder->message($response, 'check client credentials.'),
                $response->status(),
            );
        }

        $payload = $this->decoder->payload($response);
        $token = AccessToken::fromArray($payload);

        if (! $token->hasAccessToken()) {
            throw new MalformedResponseException('NPI refresh grant returned no access token.', $response->status());
        }

        $this->storeAccessToken($config, $token);

        // A rotated refresh token is possible; keep the newest one.
        if ($token->hasRefreshToken()) {
            $this->storeRefreshToken($config, $token);
        }

        return $token;
    }

    private function passwordGrant(ConnectionConfig $config): AccessToken
    {
        $response = $this->postToken($config, [
            'grant_type' => 'password',
            'username' => (string) $config->username,
            'password' => (string) $config->password,
        ]);

        if ($response->failed()) {
            throw new AuthenticationException(
                'NPI authentication failed: '.$this->decoder->message($response, 'check username and password.'),
                $response->status(),
            );
        }

        $payload = $this->decoder->payload($response);
        $token = AccessToken::fromArray($payload);

        if (! $token->hasAccessToken() && ! $token->hasRefreshToken()) {
            throw new MalformedResponseException('NPI password grant returned no tokens.', $response->status());
        }

        return $token;
    }

    /**
     * @param  array<string, string>  $form
     */
    private function postToken(ConnectionConfig $config, array $form): Response
    {
        $config->requireCredentials();

        return $this->transport->post(
            config: $config,
            url: $config->url('oauth/token'),
            body: http_build_query($form),
            headers: [
                'Authorization' => 'Basic '.base64_encode($config->clientId.':'.$config->clientSecret),
                'Accept' => 'application/json',
            ],
            idempotent: true,
            form: true,
        );
    }

    private function withLock(ConnectionConfig $config, \Closure $callback): AccessToken
    {
        $repository = $this->repository($config);
        $store = $repository->getStore();

        if (! $store instanceof LockProvider) {
            return self::assertToken($callback());
        }

        return self::assertToken(
            $store->lock('nchl-npi:token:'.$config->fingerprint(), 60)->block(30, $callback),
        );
    }

    /**
     * The lock store and the callback both hand back `mixed`; every path through
     * here is expected to produce a token, so a stray value is a malformed result.
     */
    private static function assertToken(mixed $result): AccessToken
    {
        if (! $result instanceof AccessToken) {
            throw new MalformedResponseException('The NPI token lock returned an unexpected value.');
        }

        return $result;
    }

    private function cachedAccessToken(ConnectionConfig $config): ?AccessToken
    {
        $value = $this->repository($config)->get($this->accessKey($config));

        if (! is_array($value) || ! isset($value['access_token']) || ! is_string($value['access_token']) || $value['access_token'] === '') {
            return null;
        }

        return AccessToken::fromArray(Cast::asStringMap($value));
    }

    private function storeAccessToken(ConnectionConfig $config, AccessToken $token): void
    {
        $ttl = $token->expiresIn > 0
          ? max(0, $token->expiresIn - $config->accessTokenTtlMargin)
          : 0;

        if ($ttl > 0) {
            $this->repository($config)->put($this->accessKey($config), $token->toCacheArray(), $ttl);
        }
    }

    private function storedRefreshToken(ConnectionConfig $config): ?string
    {
        $value = $this->repository($config)->get($this->refreshKey($config));

        if (! is_array($value) || ! isset($value['refresh_token']) || ! is_string($value['refresh_token']) || $value['refresh_token'] === '') {
            return null;
        }

        return $value['refresh_token'];
    }

    private function storeRefreshToken(ConnectionConfig $config, AccessToken $token): void
    {
        if (! $token->hasRefreshToken()) {
            return;
        }

        // Refresh tokens live 12 hours by default; keep them for the documented
        // lifetime so a restart does not force a full re-authentication.
        $ttl = $token->refreshExpiresIn > 0 ? $token->refreshExpiresIn : 43_200;

        $this->repository($config)->put($this->refreshKey($config), $token->toRefreshCacheArray(), $ttl);
    }

    private function forgetAccessToken(ConnectionConfig $config): void
    {
        $this->repository($config)->forget($this->accessKey($config));
    }

    private function repository(ConnectionConfig $config): Repository
    {
        return $this->cache->store($config->tokenCacheStore);
    }

    private function accessKey(ConnectionConfig $config): string
    {
        return 'nchl-npi:access:'.$config->fingerprint();
    }

    private function refreshKey(ConnectionConfig $config): string
    {
        return 'nchl-npi:refresh:'.$config->fingerprint();
    }
}
