<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Http\Controllers;

use Aansh\NchlNpi\Data\R2pInbound;
use Aansh\NchlNpi\Events\R2pReceived;
use Aansh\NchlNpi\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

/**
 * Receives the inbound request-to-pay message (specification §9.1.3).
 *
 * This endpoint deliberately does not move money or decide anything: it
 * acknowledges receipt, hands the parsed message to the application as an
 * event, and returns. Whether to accept is the member's decision, taken in a
 * listener and then posted back through R2p::respond().
 *
 * It is expected to sit behind VerifyNchlSignature. It re-reads the raw body
 * because the signature covers those bytes, not the mutated input bag.
 */
final class R2pPayerController
{
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        $inbound = R2pInbound::fromArray($payload);

        Event::dispatch(new R2pReceived(
            inbound: $inbound,
            connection: $this->connection(),
        ));

        // NPI treats this as the payer's acknowledgement of the *message*, not
        // of the payment: the accept/reject decision travels in the §9.1.5
        // payment call, so this answer must not encode a decision.
        return new JsonResponse([
            'timeStamp' => date('Y-m-d H:i:s'),
            'responseCode' => '200',
            'responseMessage' => 'Received Successfully',
            'requestToPayId' => $inbound->requestToPayId,
            'originatorUniqueId' => $inbound->originatorUniqueId,
            'token' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        $decoded = json_decode($request->getContent(), true);

        if (is_array($decoded)) {
            return Cast::asStringMap($decoded);
        }

        return Cast::asStringMap($request->all());
    }

    /**
     * Which connection received the message, so a multi-connection app routes
     * the event to the right participant.
     */
    private function connection(): string
    {
        return Cast::asString(config('nchl-npi.default', 'default'), 'default');
    }
}
