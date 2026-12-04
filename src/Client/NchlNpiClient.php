<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Contracts\ReferenceStore;
use Aansh\NchlNpi\Data\AccessToken;
use Aansh\NchlNpi\Exceptions\AuthenticationException;
use Aansh\NchlNpi\Exceptions\DuplicateBatchException;
use Aansh\NchlNpi\Exceptions\FieldErrorException;
use Aansh\NchlNpi\Exceptions\NchlNpiException;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\JsonBody;
use Aansh\NchlNpi\Support\TokenString;
use Illuminate\Http\Client\Response;

/**
 * One instance per connection. Stateless beyond its collaborators, so it may be
 * resolved, cloned or pooled freely.
 *
 * This class owns the parts that every domain needs and that are easy to get
 * subtly wrong: bearer-token attachment with one retry on 401, response-code
 * interpretation, and the reference store that makes a double post impossible.
 * The domain sub-clients (payments, accounts, vpa, billers …) are thin on top.
 */
final class NchlNpiClient
{
    public function __construct(
        public readonly ConnectionConfig $config,
        public readonly HttpTransport $transport,
        public readonly TokenProvider $tokens,
        public readonly SignatureSigner $signer,
        public readonly ResponseDecoder $decoder,
        public readonly ReferenceStore $references,
    ) {}

    public function config(): ConnectionConfig
    {
        return $this->config;
    }

    /**
     * Signed POST: builds the token string, signs it, injects `token`, sends.
     *
     * The token string is derived from the same typed objects that produce the
     * JSON body, so the signed string and the sent bytes cannot drift.
     *
     * @param  array<string, mixed>  $body
     */
    public function postSigned(
        string $path,
        array $body,
        TokenString $tokenString,
        bool $idempotent = false,
    ): Response {
        $token = $this->signer->sign($this->config, $tokenString);

        $body['token'] = $token;

        return $this->post($path, $body, $idempotent);
    }

    /**
     * Unsigned POST, for the endpoints the specification leaves unsigned
     * (account validation, master data).
     *
     * @param  array<string, mixed>  $body
     */
    public function post(string $path, array $body, bool $idempotent = false): Response
    {
        return $this->send('POST', $path, $body, $idempotent);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function get(string $path, array $body = [], bool $idempotent = true): Response
    {
        return $this->send('GET', $path, $body, $idempotent);
    }

    /**
     * Send with a bearer token, minting one if needed and refreshing exactly
     * once if NPI answers 401.
     *
     * @param  array<string, mixed>  $body
     */
    private function send(string $method, string $path, array $body, bool $idempotent): Response
    {
        $url = $this->config->url($path);
        $encoded = JsonBody::encode($body);

        $response = $this->dispatch($method, $url, $encoded, $this->accessToken(), $idempotent);

        if ($response->status() === 401) {
            // The access token was rejected mid-flight. Mint a fresh one from the
            // stored refresh token and try once more; never loop.
            $response = $this->dispatch($method, $url, $encoded, $this->tokens->refresh($this->config), $idempotent);
        }

        return $response;
    }

    /**
     * Attach the bearer token and dispatch, refreshing once on a 401.
     */
    private function dispatch(string $method, string $url, string $encoded, AccessToken $token, bool $idempotent): Response
    {
        $headers = [
            'Authorization' => $token->authorizationHeader(),
            'Accept' => 'application/json',
        ];

        return $method === 'GET'
          ? $this->transport->get($this->config, $url, $headers, $idempotent)
          : $this->transport->post($this->config, $url, $encoded, $headers, $idempotent);
    }

    private function accessToken(): AccessToken
    {
        return $this->tokens->token($this->config);
    }

    /**
     * Decode and throw on failure. Domain clients use this when they only need
     * the payload.
     *
     * @return array<string, mixed>
     */
    public function decodeOrFail(Response $response, string $fallback = 'NPI request failed.'): array
    {
        $payload = $this->decoder->payload($response);

        $this->assertSuccess($response, $payload, $fallback);

        return $payload;
    }

    /**
     * Translate a failed response into the most specific exception available.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertSuccess(Response $response, array $payload, string $fallback = 'NPI request failed.'): void
    {
        $code = $this->decoder->code($payload);
        $message = $this->decoder->message($response, $fallback);
        $fieldErrors = $this->decoder->fieldErrors($payload);

        if ($response->status() === 401) {
            throw new AuthenticationException($message, 401);
        }

        // NPI's duplicate-batch signal is code 99 or HTTP 409.
        if ($code === '99' || $response->status() === 409) {
            throw new DuplicateBatchException($message, $response->status());
        }

        if ($fieldErrors !== [] || $code === 'E007') {
            throw new FieldErrorException($message, $response->status(), $fieldErrors);
        }

        if ($code === 'E003') {
            throw new AuthenticationException(
                'NPI rejected the request signature (E003 INVALID TOKEN). '.$message,
                $response->status(),
            );
        }

        if ($response->failed()) {
            throw new NchlNpiException($message, $response->status());
        }

        if (! $this->decoder->isSuccessCode($code)) {
            // Some success paths return a non-000 code alongside usable data.
            // Treat only clearly-failed codes as failures; the domain client
            // decides what to do with the rest.
            if ($code !== '') {
                throw new ValidationException($message, $response->status());
            }
        }
    }

    public function forget(): void
    {
        $this->tokens->forget($this->config);
        $this->signer->forget();
    }
}
