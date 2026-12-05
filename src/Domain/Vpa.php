<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\VpaAccount;
use Aansh\NchlNpi\Data\VpaParticipant;
use Aansh\NchlNpi\Data\VpaPayment;
use Aansh\NchlNpi\Data\VpaPaymentResult;
use Aansh\NchlNpi\Data\VpaRepository;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\TokenString;
use DateTimeImmutable;
use DateTimeZone;

/**
 * NPI VPA: paying a virtual payment address (a wallet id, a mobile number, a
 * CIPS handle) instead of a bank account.
 *
 * Two of the five calls are signed, and they sign *different* field lists:
 * the account lookup terminates in bankId, the payment terminates in amount.
 * Neither string includes the response-only identifiers, so the token is built
 * from the request objects rather than from the JSON body.
 *
 * The payment response carries no response code on success — only a debit and a
 * credit status — so `pay()` must not treat a missing code as a failure.
 */
final class Vpa extends Domain
{
    private const PARTICIPANTS_PATH = '/vpa/detail';

    private const ACCOUNT_PATH = '/vpa/account/detail';

    private const PAY_PATH = '/vpa/paywithvpa';

    private const REPORT_BY_DATE_PATH = '/vpa/transaction/detail';

    private const REPORT_BY_ID_PATH = '/vpa/transactiondetailbyid';

    /** NPI rejects a VPA date report wider than a quarter. */
    private const MAX_REPORT_SPAN_DAYS = 90;

    /**
     * The participants a VPA may be resolved against: banks, the CIPS switch
     * itself, and payment service providers.
     *
     * @return list<VpaParticipant>
     */
    public function participants(string $type = 'ALL'): array
    {
        $type = strtoupper(trim($type));

        $response = $this->client->post(
            path: self::PARTICIPANTS_PATH,
            body: ['type' => $type === '' ? 'ALL' : $type],
            idempotent: true,
        );

        $payload = $this->client->decodeOrFail($response, 'NPI VPA participant request failed.');

        return array_map(VpaParticipant::fromArray(...), $this->client->decoder->rows($payload));
    }

    /**
     * Resolve a VPA to the masked account behind it before moving money.
     */
    public function fetchAccount(string $originatorUniqueId, string $vpa, string $bankId): VpaAccount
    {
        $tokenString = TokenString::of([
            $originatorUniqueId,
            $vpa,
            $bankId,
            $this->client->config->requireUserId(),
        ], $this->client->config->semicolonTerminator);

        // This endpoint names its signature field `requestToken`, so the shared
        // postSigned() helper — which always injects `token` — cannot be used:
        // NPI would ignore the signature and answer E003.
        $signature = $this->client->signer->sign($this->client->config, $tokenString);

        $response = $this->client->post(
            path: self::ACCOUNT_PATH,
            body: [
                'originatorUniqueId' => $originatorUniqueId,
                'vpa' => $vpa,
                'bankId' => $bankId,
                'requestToken' => $signature,
            ],
            idempotent: true,
        );

        $payload = $this->client->decodeOrFail($response, 'NPI VPA account detail request failed.');

        return VpaAccount::fromArray(
            $this->client->decoder->section($payload, 'responseData'),
            $this->client->decoder->code($payload),
        );
    }

    /**
     * Pay a VPA from the configured debtor account.
     *
     * A success response has no response code at all — the outcome is the
     * debit/credit pair — so only a failed transport or a non-empty non-000 code
     * is treated as an error here. A credit of 999 must reach the caller.
     */
    public function pay(VpaPayment $payment): VpaPaymentResult
    {
        // The terminator belongs at the very end of the string, so the user id
        // is appended to the raw parts before TokenString applies it.
        $tokenString = TokenString::of(
            [...$payment->tokenSegment()->parts(), $this->client->config->requireUserId()],
            $this->client->config->semicolonTerminator,
        );

        $response = $this->client->postSigned(
            path: self::PAY_PATH,
            body: $payment->toArray(),
            tokenString: $tokenString,
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);
        $code = $this->client->decoder->code($payload);

        if ($response->failed() || ($code !== '' && ! $this->client->decoder->isSuccessCode($code))) {
            // Throws the most specific exception for the payload; never returns.
            $this->client->assertSuccess($response, $payload, 'NPI rejected the VPA payment.');
        }

        return VpaPaymentResult::fromArray($payload);
    }

    /**
     * Every VPA transaction in a date window, inclusive at both ends.
     *
     * @return list<VpaRepository>
     */
    public function reportByDate(string $fromDate, string $toDate): array
    {
        $from = $this->assertDate($fromDate, 'fromDate');
        $to = $this->assertDate($toDate, 'toDate');

        if ($from > $to) {
            throw new ValidationException("VPA report range start [{$fromDate}] is after its end [{$toDate}].");
        }

        $span = (int) $from->diff($to)->days;

        if ($span > self::MAX_REPORT_SPAN_DAYS) {
            throw new ValidationException(sprintf(
                'A VPA report may span at most %d days; [%s] to [%s] spans %d.',
                self::MAX_REPORT_SPAN_DAYS,
                $fromDate,
                $toDate,
                $span,
            ));
        }

        $response = $this->client->post(
            path: self::REPORT_BY_DATE_PATH,
            body: ['fromDate' => $fromDate, 'toDate' => $toDate],
            idempotent: true,
        );

        $payload = $this->client->decodeOrFail($response, 'NPI VPA transaction report request failed.');

        return array_map(VpaRepository::fromArray(...), $this->reportRows($payload));
    }

    /**
     * The VPA transaction carrying one originator id.
     *
     * "Transaction Not Found" (E007) is the documented answer for an id NPI has
     * no record of, which is an ordinary empty result rather than an error.
     */
    public function reportByOriginator(string $originatorUniqueId): ?VpaRepository
    {
        $originatorUniqueId = trim($originatorUniqueId);

        if ($originatorUniqueId === '') {
            throw new ValidationException('A VPA transaction lookup requires a non-empty [originatorUniqueId].');
        }

        $response = $this->client->post(
            path: self::REPORT_BY_ID_PATH,
            body: ['originatorUniqueId' => $originatorUniqueId],
            idempotent: true,
        );

        $payload = $this->client->decoder->payload($response);
        $code = $this->client->decoder->code($payload);
        $message = $this->client->decoder->message($response, '');

        if ($this->isTransactionNotFound($code, $message)) {
            return null;
        }

        $this->client->assertSuccess($response, $payload, 'NPI VPA transaction lookup failed.');

        $data = $this->client->decoder->section($payload, 'responseData');

        return $data === [] ? null : VpaRepository::fromArray($data);
    }

    /**
     * The by-date report nests its rows one level deeper than every other VPA
     * endpoint: `responseData` holds paging metadata beside a `data` list.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function reportRows(array $payload): array
    {
        $data = $payload['responseData'] ?? $payload['data'] ?? null;

        if (is_array($data) && ! array_is_list($data)) {
            $rows = $data['data'] ?? null;

            if (is_array($rows)) {
                return Cast::asRowList($rows);
            }
        }

        return $this->client->decoder->rows($payload);
    }

    private function isTransactionNotFound(string $code, string $message): bool
    {
        if (strtoupper($code) === 'E007' || $code === '404') {
            return true;
        }

        return stripos($message, 'transaction not found') !== false;
    }

    private function assertDate(string $value, string $field): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        // createFromFormat is lenient about overflow (2026-02-30 becomes 03-02),
        // so the round-trip check is what actually enforces a real calendar date.
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new ValidationException("VPA reporting expects [{$field}] as a valid YYYY-MM-DD date; got [{$value}].");
        }

        return $parsed;
    }
}
