<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\NfcPayment;
use Aansh\NchlNpi\Data\NfcPaymentResult;
use Aansh\NchlNpi\Data\NfcRefund;
use Aansh\NchlNpi\Data\NfcTransaction;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * NepalPay Tap / NFC (spec §4): card-present payments tapped at a POS terminal.
 *
 * Only the create call is signed. The void call signs a *different* five-field
 * string and, unusually, omits the NPI user id; the three reporting calls are
 * unsigned bearer reads.
 *
 * The create response carries a debit and a credit status rather than a single
 * verdict, and a `DEFER` credit is a success — the payment settled later, which
 * is ordinary for card rails. Treating it as a failure is how a terminal charges
 * a card twice.
 */
final class Nfc extends Domain
{
    /**
     * The specification writes this path with a literal space between "create"
     * and "payment". It is preserved verbatim because NCHL routes on it; the URI
     * layer percent-encodes the space on the wire.
     */
    private const CREATE_PATH = 'api/v1/nfc/create payment';

    /**
     * The cancel endpoint is shared with NQR, which is why the body carries a
     * `network` discriminator and the response names its identifiers NQR.
     */
    private const VOID_PATH = 'nQR/v1/cancel';

    private const REPORT_PATH = 'api/v1/nfc/report';

    private const SETTLED_SESSION_PATH = 'api/v1/nfc/settledsession';

    private const SETTLED_SESSIONS_PATH = 'api/v1/nfc/settledsessions';

    /**
     * Charge a tapped card.
     *
     * Signed over `instructionId,nfcCode,acquirerId,amount,merchantBillNo,
     * localTransactionDateTime,merchantCategoryCode,userId`.
     */
    public function createPayment(NfcPayment $payment): NfcPaymentResult
    {
        if (trim($payment->instructionId) === '') {
            throw new ValidationException('An NFC payment requires a non-empty [instructionId].');
        }

        if (trim($payment->nfcCode) === '') {
            throw new ValidationException('An NFC payment requires the tapped [nfcCode].');
        }

        $tokenString = TokenString::of(
            [...$payment->tokenSegment()->parts(), $this->client->config->requireUserId()],
            $this->client->config->semicolonTerminator,
        );

        $response = $this->client->postSigned(
            path: self::CREATE_PATH,
            body: $payment->toArray(),
            tokenString: $tokenString,
            // A replayed tap debits the card twice.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);
        $code = $this->client->decoder->code($payload);

        if ($response->failed() || ($code !== '' && ! $this->client->decoder->isSuccessCode($code))) {
            // Throws the most specific exception for the payload; never returns.
            $this->client->assertSuccess($response, $payload, 'NPI rejected the NFC payment.');
        }

        return NfcPaymentResult::fromArray($payload);
    }

    /**
     * Cancel an NFC payment in full.
     *
     * Signed over `orgnNfcTxnId,issuerId,amount,refundReasonCode,instructionId`
     * — five fields, and the specification does not append the NPI user id here,
     * unlike every other signed endpoint in this package.
     */
    public function void(
        string $originalNfcTxnId,
        string $issuerId,
        Money $amount,
        string $refundReasonCode,
        string $instructionId,
        string $refundReasonMessage = '',
    ): NfcRefund {
        if (trim($originalNfcTxnId) === '') {
            throw new ValidationException('An NFC void requires the original [nfcTxnId].');
        }

        if (trim($instructionId) === '') {
            throw new ValidationException('An NFC void requires its own [instructionId].');
        }

        if ($amount->isZero()) {
            throw new ValidationException('An NFC void requires a non-zero [amount].');
        }

        $tokenString = TokenString::of([
            $originalNfcTxnId,
            $issuerId,
            $amount,
            $refundReasonCode,
            $instructionId,
        ], $this->client->config->semicolonTerminator);

        $response = $this->client->postSigned(
            path: self::VOID_PATH,
            body: [
                'issuerId' => $issuerId,
                'refundType' => 'FULL',
                'amount' => $amount,
                'instructionId' => $instructionId,
                'refundReasonCode' => $refundReasonCode,
                'refundReasonMessage' => $refundReasonMessage,
                'network' => 'NFC',
                'orgnNfcTxnId' => $originalNfcTxnId,
            ],
            tokenString: $tokenString,
            // A replayed cancel refunds twice.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        $this->client->assertSuccess($response, $payload, 'NPI rejected the NFC void.');

        return NfcRefund::fromArray($payload);
    }

    /**
     * The transactional report — the record a reconciliation job should trust.
     *
     * Unsigned, but bearer-authenticated and read-only, so it is safe to retry.
     *
     * @param  array<string, mixed>  $filter  Any of sessionSrlNo, instructionId,
     *                                        acquirerId, creditorId, issuerId,
     *                                        network, validationTraceId, nfcTxnId.
     * @return list<NfcTransaction>
     */
    public function report(array $filter = []): array
    {
        $response = $this->client->post(
            path: self::REPORT_PATH,
            body: $this->filterBody($filter, [
                'sessionSrlNo',
                'instructionId',
                'acquirerId',
                'creditorId',
                'issuerId',
                'network',
                'validationTraceId',
                'nfcTxnId',
            ]),
            idempotent: true,
        );

        $payload = $this->client->decodeOrFail($response, 'NPI NFC report request failed.');

        return $this->transactions($payload);
    }

    /**
     * One settled session.
     *
     * The endpoint requires the settlement date as well as the serial number, but
     * the caller supplies only the serial; today's date is sent, which is what a
     * terminal polling for its own session means. Pass an explicit date through
     * `settledSessions()` when reconciling an older session.
     *
     * @return list<NfcTransaction>
     */
    public function settledSession(string $sessionSerialNumber): array
    {
        $sessionSerialNumber = trim($sessionSerialNumber);

        if ($sessionSerialNumber === '') {
            throw new ValidationException('A settled session query requires a non-empty [sessionSrlNo].');
        }

        $response = $this->client->post(
            path: self::SETTLED_SESSION_PATH,
            body: [
                'sessionSrlNo' => $sessionSerialNumber,
                'dateSettled' => date('Y-m-d'),
            ],
            idempotent: true,
        );

        $payload = $this->client->decodeOrFail($response, 'NPI settled session request failed.');

        return $this->transactions($payload);
    }

    /**
     * Sessions settled inside a window.
     *
     * Unsigned and read-only.
     *
     * @param  array<string, mixed>  $filter  Any of sessionSrlNo, settlementDate,
     *                                        acquirerId, issuerId, dateSettled.
     * @return list<NfcTransaction>
     */
    public function settledSessions(array $filter = []): array
    {
        $response = $this->client->post(
            path: self::SETTLED_SESSIONS_PATH,
            body: $this->filterBody($filter, [
                'sessionSrlNo',
                'settlementDate',
                'acquirerId',
                'issuerId',
                'dateSettled',
            ]),
            idempotent: true,
        );

        $payload = $this->client->decodeOrFail($response, 'NPI settled sessions request failed.');

        return $this->transactions($payload);
    }

    /**
     * Keep only the keys the endpoint documents, emitting every one of them so
     * the body shape is stable whether or not the caller filtered on a field.
     *
     * @param  array<string, mixed>  $filter
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function filterBody(array $filter, array $allowed): array
    {
        $body = [];

        foreach ($allowed as $key) {
            $body[$key] = Cast::asString($filter[$key] ?? null);
        }

        return $body;
    }

    /**
     * The report endpoints answer with rows under `responseBody[]`; the decoder's
     * `rows()` already looks there and tolerates a single object.
     *
     * @param  array<string, mixed>  $payload
     * @return list<NfcTransaction>
     */
    private function transactions(array $payload): array
    {
        return array_map(
            static fn (array $row): NfcTransaction => NfcTransaction::fromArray($row),
            $this->client->decoder->rows($payload),
        );
    }
}
