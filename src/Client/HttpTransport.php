<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Client;

use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Exceptions\TransportException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Owns HTTP concerns: timeouts, a narrow retry policy, and redacted debug logs.
 *
 * The retry policy is deliberately conservative. NPI posts money, so a retry is
 * only ever safe for reads — a retried postcipsbatch is a second debit. Callers
 * declare idempotency per call and the default is "no".
 */
final class HttpTransport
{
    /** Statuses worth retrying for a read: throttling and transient gateway errors. */
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    /**
     * @param  Closure(): Factory  $factoryFactory
     */
    public function __construct(
        private readonly Closure $factoryFactory,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param  array<string, string>  $headers
     */
    public function post(
        ConnectionConfig $config,
        string $url,
        string $body,
        array $headers,
        bool $idempotent = false,
        bool $form = false,
    ): Response {
        return $this->send($config, 'POST', $url, $body, $headers, $idempotent, $form);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function get(ConnectionConfig $config, string $url, array $headers, bool $idempotent = true): Response
    {
        return $this->send($config, 'GET', $url, null, $headers, $idempotent, false);
    }

    public function factory(): Factory
    {
        return ($this->factoryFactory)();
    }

    /**
     * A bare request for callers that need to shape their own body.
     *
     * @param  array<string, string>  $headers
     */
    public function pending(ConnectionConfig $config, array $headers, ?string $body = null): PendingRequest
    {
        $pending = $this->factory()
            ->withHeaders($headers)
            ->timeout($config->timeout)
            ->connectTimeout($config->connectTimeout);

        if ($body !== null) {
            $pending->withBody($body, 'application/json');
        }

        return $pending;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(
        ConnectionConfig $config,
        string $method,
        string $url,
        ?string $body,
        array $headers,
        bool $idempotent,
        bool $form,
    ): Response {
        $attempts = $idempotent ? max(1, $config->retryTimes) : 1;
        $startedAt = microtime(true);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $this->dispatch($config, $method, $url, $body, $headers, $form);
            } catch (ConnectionException $exception) {
                if ($attempt >= $attempts) {
                    throw new TransportException(
                        'Unable to reach NPI: '.$exception->getMessage(),
                        0,
                        $exception,
                    );
                }

                $this->backoff($config);

                continue;
            } catch (Throwable $exception) {
                throw new TransportException('NPI transport failed: '.$exception->getMessage(), 0, $exception);
            }

            if ($idempotent && $attempt < $attempts && in_array($response->status(), self::RETRYABLE_STATUSES, true)) {
                $this->backoff($config);

                continue;
            }

            $this->log($config, $method, $url, $response, $startedAt, $attempt);

            return $response;
        }

        throw new TransportException('NPI request failed.');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function dispatch(
        ConnectionConfig $config,
        string $method,
        string $url,
        ?string $body,
        array $headers,
        bool $form,
    ): Response {
        $pending = $this->factory()
            ->withHeaders($headers)
            ->timeout($config->timeout)
            ->connectTimeout($config->connectTimeout);

        if ($body !== null) {
            $pending->withBody($body, $form ? 'application/x-www-form-urlencoded' : 'application/json');
        }

        return $method === 'GET' ? $pending->get($url) : $pending->send($method, $url);
    }

    private function backoff(ConnectionConfig $config): void
    {
        if ($config->retrySleepMs > 0) {
            usleep($config->retrySleepMs * 1000);
        }
    }

    private function log(
        ConnectionConfig $config,
        string $method,
        string $url,
        Response $response,
        float $startedAt,
        int $attempt,
    ): void {
        if (! $config->debug) {
            return;
        }

        $this->logger->info('nchl-npi.request', [
            'connection' => $config->name,
            'method' => $method,
            'url' => $this->redactUrl($url),
            'status' => $response->status(),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'attempt' => $attempt,
            // Never log bodies: they carry tokens, account numbers and PII.
        ]);
    }

    private function redactUrl(string $url): string
    {
        return (string) preg_replace('/([?&](?:token|password|secret|authorization)=)[^&]*/i', '$1***', $url);
    }
}
