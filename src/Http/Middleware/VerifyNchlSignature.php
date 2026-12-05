<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Http\Middleware;

use Aansh\NchlNpi\Contracts\InboundSignatureVerifier;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\TokenString;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects inbound NPI calls whose `token` does not verify.
 *
 * The signature is over NCHL's canonical field list, not over the JSON body, so
 * the string has to be re-derived from the decoded fields in the order the
 * endpoint defines. That order therefore has to be supplied: `$fields`.
 *
 * Each entry is either a bare field name or a `LABEL:field` pair, because the
 * inbound payer-response message is signed in the labelled
 * `REQUESTTOPAYID:<id>,...` form while the confirmation is a bare comma list.
 */
final class VerifyNchlSignature
{
    /**
     * @param  string  $fields  Comma-separated field names, in signing order.
     *                          Use `LABEL:field` for the labelled form.
     */
    public function __construct(
        private readonly InboundSignatureVerifier $verifier,
        private readonly string $fields,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Local development only: turning this off lets anyone post a payment
        // instruction, so it is never a production setting.
        if (Cast::asBool(config('nchl-npi.webhooks.verify', true)) === false) {
            return $next($request);
        }

        $payload = $this->payload($request);

        if ($payload === null) {
            return $this->reject();
        }

        $token = Cast::asString($payload['token'] ?? null);

        if ($token === '') {
            return $this->reject();
        }

        if (! $this->verifier->verify((string) $this->canonical($payload), $token)) {
            return $this->reject();
        }

        // Token verified. Drop it from both views of the payload: the request
        // bag, and the raw body the controller re-reads. Removing it from only
        // one of them would leave the signature reachable via the other.
        unset($payload['token']);
        $request->request->remove('token');
        $request->replace($payload);

        return $next($request);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function payload(Request $request): ?array
    {
        // The raw body is authoritative: a middleware earlier in the stack may
        // have rewritten the input bag, and the signature covers what was sent.
        $decoded = json_decode($request->getContent(), true);

        return is_array($decoded) ? Cast::asStringMap($decoded) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonical(array $payload): TokenString
    {
        $parts = [];

        foreach (explode(',', $this->fields) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            $pair = explode(':', $entry, 2);

            if (count($pair) === 2) {
                $parts[] = $pair[0].':'.Cast::asString($payload[$pair[1]] ?? null);

                continue;
            }

            $parts[] = Cast::asString($payload[$entry] ?? null);
        }

        return TokenString::of($parts);
    }

    /**
     * A single opaque body: telling a caller *why* verification failed would
     * help them forge the next attempt.
     */
    private function reject(): JsonResponse
    {
        return new JsonResponse(['status' => 'rejected'], 401);
    }
}
