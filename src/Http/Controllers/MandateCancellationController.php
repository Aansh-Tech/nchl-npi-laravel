<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Http\Controllers;

use Aansh\NchlNpi\Events\MandateCancelled;
use Aansh\NchlNpi\NchlNpiManager;
use Aansh\NchlNpi\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

/**
 * Receives NPI's inbound e-mandate cancellation notification (§9.2.7).
 *
 * NPI expects the member to acknowledge the message with a signature of its own
 * over `identifier,participantId,entryId`. The acknowledgement is not optional:
 * NPI retries an unacknowledged cancellation, so a failure to answer produces a
 * duplicate stream of notifications rather than a lost one.
 *
 * It is expected to sit behind VerifyNchlSignature with the §9.2.7 field list,
 * and it re-reads the raw body because the signature covers those bytes.
 */
final class MandateCancellationController
{
    public function __construct(
        private readonly NchlNpiManager $manager,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // Parsing throws when `entryId` or `participantId` is missing: without
        // them the acknowledgement string is incomplete, so NPI would receive a
        // signature over the wrong values instead of a clear rejection.
        $cancellation = MandateCancelled::fromArray($this->payload($request), $this->connection());

        $client = $this->manager->client($cancellation->connection);

        // Signed with the member's own key: this is an outbound proof to NPI that
        // the notification reached the right participant, not a verification of
        // NPI's request (which is the middleware's job).
        $signature = $client->signer->sign(
            $client->config,
            $cancellation->acknowledgementSegment(),
        );

        Event::dispatch($cancellation);

        // The exact shape the specification documents, including the signed
        // `data.token`. `error` stays an empty array rather than an object so the
        // JSON encoder does not turn it into `{}`.
        return new JsonResponse([
            'responseCode' => '000',
            'responseMessage' => 'SUCCESS',
            'data' => [
                'identifier' => $cancellation->identifier,
                'participantId' => $cancellation->participantId,
                'entryId' => $cancellation->entryId,
                'token' => $signature,
            ],
            'error' => [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        // The raw body is authoritative: the signature covers the bytes as sent,
        // and a middleware earlier in the stack may have mutated the input bag.
        $decoded = json_decode($request->getContent(), true);

        if (is_array($decoded)) {
            return Cast::asStringMap($decoded);
        }

        return Cast::asStringMap($request->all());
    }

    /**
     * Which connection received the notification, so a multi-connection app
     * signs with the right key.
     */
    private function connection(): string
    {
        return Cast::asString(config('nchl-npi.default', 'default'), 'default');
    }
}
