<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\R2pParticipant;
use Aansh\NchlNpi\Data\R2pPaymentResult;
use Aansh\NchlNpi\Data\R2pRequest;
use Aansh\NchlNpi\Data\R2pRequestResult;
use Aansh\NchlNpi\Data\R2pResponse;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\R2pTokenStrings;

/**
 * NPI Request to Pay (R2P): a payee asks a payer, through NPI, to authorise a
 * collection.
 *
 * Three outbound calls, all signed. The flow is: raise the request (§9.1.2) →
 * NPI asks the payer, who answers via an inbound webhook → the payer agent
 * posts the financial instruction (§9.1.5). The outbound side lives here; the
 * inbound side is handled by R2pPayerController.
 */
final class R2p extends Domain
{
    private const PARTICIPANTS_PATH = 'r2p/v1/participants';

    private const REQUEST_PATH = 'r2p/v1/request';

    private const PAYMENT_PATH = 'r2p/v1/payment';

    /**
     * Which identifiers a participant accepts, so a payee can address it
     * correctly before raising a request.
     *
     * @return list<R2pParticipant>
     */
    public function participants(string $participantCode): array
    {
        $participantCode = trim($participantCode);

        if ($participantCode === '') {
            throw new ValidationException('A participant code is required to fetch R2P participants.');
        }

        $response = $this->client->postSigned(
            path: self::PARTICIPANTS_PATH,
            body: ['participantCode' => $participantCode],
            tokenString: R2pTokenStrings::participants($this->client->config->requireUserId()),
            // A lookup, so a retry cannot double-charge anything.
            idempotent: true,
        );

        $payload = $this->client->decodeOrFail($response, 'NPI participant lookup failed.');

        return array_map(
            static fn (array $row): R2pParticipant => R2pParticipant::fromArray($row),
            $this->participantRows($payload),
        );
    }

    /**
     * Raise a request to pay. No money moves: this creates the request the
     * payer is asked to approve.
     */
    public function request(R2pRequest $request): R2pRequestResult
    {
        $response = $this->client->postSigned(
            path: self::REQUEST_PATH,
            body: $request->toArray(),
            tokenString: R2pTokenStrings::request($request, $this->client->config->requireUserId()),
            // Creating a request twice would show the payer two prompts for the
            // same money, so this is not safe to replay.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        $this->client->assertSuccess($response, $payload, 'NPI rejected the request to pay.');

        return R2pRequestResult::fromArray(
            $payload,
            $this->client->decoder->code($payload),
            $this->client->decoder->message($response, ''),
        );
    }

    /**
     * Post the payer's financial answer, which is what actually moves money.
     */
    public function respond(R2pResponse $response): R2pPaymentResult
    {
        // Re-checked here because a wrong ID here debits the wrong actor, and
        // the cost of finding out from NPI is a round trip.
        if ($response->requestToPayId === '') {
            throw new ValidationException('An R2P payment requires the requestToPayId it answers.');
        }

        if ($response->status !== 'A' && $response->status !== 'R') {
            throw new ValidationException('An R2P payment status must be [A] accepted or [R] rejected.');
        }

        $sent = $this->client->postSigned(
            path: self::PAYMENT_PATH,
            body: $response->toArray(),
            tokenString: R2pTokenStrings::payment($response, $this->client->config->requireUserId()),
            // A replayed payment debits twice; never retry it.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($sent);

        $this->client->assertSuccess($sent, $payload, 'NPI rejected the R2P payment instruction.');

        // The acknowledgement nests statuses under `data` or answers flat; the
        // data class handles both.
        return R2pPaymentResult::fromArray($payload);
    }

    /**
     * The participants response nests the list one level deeper than the other
     * endpoints — `responseData.responseData[]` — so decoder->rows() alone
     * would hand back the envelope rather than the participants.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function participantRows(array $payload): array
    {
        $envelope = Cast::asStringMap($payload['responseData'] ?? null);

        if ($envelope !== [] && ! array_is_list($envelope)) {
            $inner = $envelope['responseData'] ?? null;

            if (is_array($inner)) {
                return Cast::asRowList($inner);
            }
        }

        return $this->client->decoder->rows($payload);
    }
}
