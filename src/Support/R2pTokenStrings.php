<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Support;

use Aansh\NchlNpi\Data\R2pRequest;
use Aansh\NchlNpi\Data\R2pResponse;

/**
 * Canonical token strings for the R2P endpoints (specification §9.1).
 *
 * NCHL re-derives each of these from the request fields and compares the
 * signature against its own composition, so the order is part of the contract,
 * not a detail. Two distinct shapes exist here:
 *
 *   1. the outbound money/participant calls, which are a bare comma list
 *      terminated by the NPI user id;
 *   2. the inbound payer-response message, which is a *labelled* list —
 *      `REQUESTTOPAYID:x,ORIGINATORUNIQUEID:y,...` — and must not be joined
 *      the same way, or every inbound message fails verification.
 */
final class R2pTokenStrings
{
    /**
     * §9.1.1 — the participant lookup signs the bare NPI user id and nothing
     * else, which is unusual enough to be worth stating once.
     */
    public static function participants(string $userId): TokenString
    {
        return TokenString::of([$userId]);
    }

    /**
     * §9.1.2 — request to pay:
     *
     *   originatorUniqueId, receiverParticipantCode, payeeIdentifierCode,
     *   payerIdentifierCode, creditorName, amount, canAmountVary, npiuserId
     */
    public static function request(R2pRequest $request, string $userId): TokenString
    {
        return $request->tokenSegment()->append($userId);
    }

    /**
     * §9.1.5 — the payer agent's financial answer:
     *
     *   requestToPayId, originatorUniqueId, status, debitBankAccount,
     *   debitBankCode, senderName, amount, amountVaryFlag, npiuserId
     */
    public static function payment(R2pResponse $response, string $userId): TokenString
    {
        return $response->tokenSegment()->append($userId);
    }

    /**
     * §9.1.3 — the labelled form NPI signs on the inbound payer message.
     *
     * The labels are upper case and the values are joined to them with a colon;
     * `responseMessage` is signed verbatim (it may contain commas, which is
     * precisely why the labelled form exists).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function payerResponse(array $payload): TokenString
    {
        return self::labelled('REQUESTTOPAYID', $payload, 'requestToPayId')
            ->join(self::labelled('ORIGINATORUNIQUEID', $payload, 'originatorUniqueId'))
            ->join(self::labelled('RESPONSECODE', $payload, 'responseCode'))
            ->join(self::labelled('RESPONSEMESSAGE', $payload, 'responseMessage'));
    }

    /**
     * §9.1.6 — the inbound confirmation, which uses the bare comma form (no
     * labels) and deliberately omits the timestamps NPI sends alongside it.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function confirmation(array $payload): TokenString
    {
        return TokenString::of([
            Cast::asString($payload['requestToPayId'] ?? null),
            Cast::asString($payload['originatorUniqueId'] ?? null),
            Cast::asString($payload['acceptedRejectedFlag'] ?? null),
            Cast::asString($payload['payBatchId'] ?? null),
            Cast::asString($payload['payTxnId'] ?? null),
            Cast::asString($payload['debitStatus'] ?? null),
            Cast::asString($payload['creditStatus'] ?? null),
            Cast::asString($payload['amount'] ?? null),
            Cast::asString($payload['senderName'] ?? null),
            Cast::asString($payload['payerMessage'] ?? null),
        ]);
    }

    /**
     * Build a single `LABEL:value` element. TokenString joins parts with
     * commas, so folding the label into the value keeps the labelled message a
     * normal comma-joined string once assembled.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function labelled(string $label, array $payload, string $key): TokenString
    {
        return TokenString::of([$label.':'.Cast::asString($payload[$key] ?? null)]);
    }
}
