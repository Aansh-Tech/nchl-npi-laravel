<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\JsonBody;

/**
 * An OAuth2 token pair.
 *
 * NPI's flow is unusual: the password grant returns an access token *and* a
 * refresh token, but the specification tells integrators to discard that first
 * access token and immediately mint a fresh one from the refresh token. The
 * refresh token is therefore the durable credential and the access token is
 * short-lived (300s by default).
 */
final readonly class AccessToken
{
    public function __construct(
        public string $accessToken,
        public string $tokenType = 'bearer',
        public int $expiresIn = 0,
        public ?string $refreshToken = null,
        public int $refreshExpiresIn = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $refresh = $data['refresh_token'] ?? null;

        return new self(
            accessToken: self::string($data['access_token'] ?? $data['accessToken'] ?? ''),
            tokenType: self::string($data['token_type'] ?? $data['tokenType'] ?? 'bearer'),
            expiresIn: Cast::asInt($data['expires_in'] ?? $data['expiresIn'] ?? 0),
            refreshToken: $refresh === null || trim(Cast::asString($refresh)) === '' ? null : Cast::asString($refresh),
            refreshExpiresIn: Cast::asInt($data['refresh_expires_in'] ?? $data['refreshExpiresIn'] ?? 0),
        );
    }

    public function hasAccessToken(): bool
    {
        return trim($this->accessToken) !== '';
    }

    public function hasRefreshToken(): bool
    {
        return $this->refreshToken !== null && trim($this->refreshToken) !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => $this->tokenType,
            'expires_in' => $this->expiresIn,
            'refresh_token' => $this->refreshToken,
            'refresh_expires_in' => $this->refreshExpiresIn,
        ];
    }

    /**
     * The refresh token alone is what survives between access-token mints.
     *
     * @return array<string, mixed>
     */
    public function toRefreshCacheArray(): array
    {
        return [
            'refresh_token' => $this->refreshToken,
            'refresh_expires_in' => $this->refreshExpiresIn,
        ];
    }

    public function authorizationHeader(): string
    {
        $type = $this->tokenType === '' ? 'Bearer' : ucfirst($this->tokenType);

        return $type.' '.$this->accessToken;
    }

    /**
     * Redacted representation, safe for logs.
     *
     * @return array<string, mixed>
     */
    public function toLogArray(): array
    {
        return [
            'token_type' => $this->tokenType,
            'expires_in' => $this->expiresIn,
            'access_token' => self::mask($this->accessToken),
            'refresh_token' => $this->refreshToken === null ? null : self::mask($this->refreshToken),
        ];
    }

    public function toJson(): string
    {
        return JsonBody::encode($this->toCacheArray());
    }

    private static function mask(string $value): string
    {
        $length = strlen($value);

        if ($length <= 8) {
            return str_repeat('*', $length);
        }

        return substr($value, 0, 4).str_repeat('*', $length - 8).substr($value, -4);
    }

    private static function string(mixed $value): string
    {
        return $value === null ? '' : trim(Cast::asString($value));
    }
}
