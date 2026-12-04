<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\BillerCategory;
use Aansh\NchlNpi\Data\BillerJourney;
use Aansh\NchlNpi\Data\BillerLodgeResult;
use Aansh\NchlNpi\Data\CreditorStatus;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\TokenString;

/**
 * NPI-Billers: the unified service-payment gateway (government, insurance,
 * traffic fines, EPF, utilities…).
 *
 * The journey is three calls: browse categories → lodge the bill so the creditor
 * validates it → confirm the bill to move money. Confirmation reuses the exact
 * payload the lodge returned, so the two are modelled together.
 */
final class Billers extends Domain
{
    /**
     * Browse categories, sub-categories or billers.
     *
     * `$category` of 'ALL' lists everything; a category code drills in; an app
     * code resolves to that biller.
     *
     * @return list<BillerCategory>
     */
    public function categories(string $category = 'ALL'): array
    {
        $response = $this->client->post('billers/v2/categories', [
            'category' => $category === '' ? 'ALL' : $category,
        ], idempotent: true);

        $payload = $this->client->decodeOrFail($response, 'NPI biller categories request failed.');

        return array_map(
            static fn (array $row): BillerCategory => BillerCategory::fromArray($row),
            $this->client->decoder->rows($payload),
        );
    }

    /**
     * Ask NPI what fields a given biller needs, and how to submit them.
     *
     * The response drives the UI: a list of processes, each with required
     * fields and a `processUrl` to post to. A `processUrl` of `default` means
     * submit straight to lodge bill.
     */
    public function journey(string $appCode): BillerJourney
    {
        if (trim($appCode) === '') {
            throw new ValidationException('An app code is required to fetch a biller journey.');
        }

        $response = $this->client->post('billers/v2/appjourneydetails', [
            'appCode' => $appCode,
        ], idempotent: true);

        $payload = $this->client->decodeOrFail($response, 'NPI biller journey request failed.');

        return BillerJourney::fromArray($payload);
    }

    /**
     * Lodge the bill so the creditor validates it. No money moves here.
     *
     * This call is signed, and the token string is the short form the billers
     * specification defines: batch fields, then instruction/app/ref, then the
     * NPI user id.
     *
     * @param  array<string, mixed>  $batch
     * @param  array<string, mixed>  $transaction
     */
    public function lodge(
        string $batchId,
        array $batch,
        array $transaction,
        bool $realTime = true,
    ): BillerLodgeResult {
        $path = $realTime
          ? 'api/billpayment/lodgebillpay.do'
          : 'ips/billpayment/lodgebillpay.do';

        $body = $realTime
          ? ['cipsBatchDetail' => $batch, 'cipsTransactionDetail' => $transaction]
          : ['nchlIpsBatchDetail' => $batch, 'nchlIpsTransactionDetail' => $transaction];

        $response = $this->client->postSigned(
            path: $path,
            body: $body,
            tokenString: $this->lodgeTokenString($batch, $transaction),
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        $this->client->assertSuccess($response, $payload, 'NPI rejected the lodge bill request.');

        return BillerLodgeResult::fromArray(
            $payload,
            $this->client->decoder->code($payload),
            $this->client->decoder->message($response, ''),
            $this->client->decoder->fieldErrors($payload),
        );
    }

    /**
     * Confirm the lodged bill, moving the money.
     *
     * The amount must be the one the creditor returned from lodge when the
     * service determines the amount server-side; passing the lodgement amount
     * again is the documented cause of a failed confirmation.
     *
     * @param  array<string, mixed>  $batch
     * @param  array<string, mixed>  $transaction
     */
    public function confirm(
        string $batchId,
        array $batch,
        array $transaction,
        bool $realTime = true,
    ): BillerLodgeResult {
        $path = $realTime
          ? 'api/billpayment/confirmbillpay.do'
          : 'ips/billpayment/confirmbillpay.do';

        $body = $realTime
          ? ['cipsBatchDetail' => $batch, 'cipsTransactionDetail' => $transaction]
          : ['nchlIpsBatchDetail' => $batch, 'nchlIpsTransactionDetail' => $transaction];

        $response = $this->client->postSigned(
            path: $path,
            body: $body,
            tokenString: $this->lodgeTokenString($batch, $transaction),
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        $this->client->assertSuccess($response, $payload, 'NPI rejected the confirm bill request.');

        return BillerLodgeResult::fromArray(
            $payload,
            $this->client->decoder->code($payload),
            $this->client->decoder->message($response, ''),
            $this->client->decoder->fieldErrors($payload),
        );
    }

    /**
     * The creditor's own settlement status, which can lag NPI's debit/credit
     * status. Only query this once debit is 000 and credit is 000/DEFER/999/ACSC.
     */
    public function creditorStatus(
        ?string $instructionId = null,
        ?string $batchId = null,
        ?string $transactionId = null,
        bool $realTime = true,
    ): CreditorStatus {
        if ($instructionId === null && $batchId === null && $transactionId === null) {
            // The API answers E001 when every search parameter is empty, so fail
            // here with a clearer message instead of a round trip.
            throw new ValidationException(
                'Provide at least one of instructionId, batchId or transactionId to query a creditor payment status.'
            );
        }

        $response = $this->client->post('api/v1/query-transaction', [
            'instructionId' => (string) $instructionId,
            'batchId' => (string) $batchId,
            'transactionId' => (string) $transactionId,
            'realTime' => $realTime,
        ], idempotent: true);

        $payload = $this->client->decoder->payload($response);

        $this->client->assertSuccess($response, $payload, 'NPI creditor status request failed.');

        return CreditorStatus::fromArray(
            $payload,
            $this->client->decoder->code($payload),
            $this->client->decoder->message($response, ''),
        );
    }

    /**
     * The billers token string:
     *
     *   batchId, debtorAgent, debtorBranch, debtorAccount, batchAmount, currency,
     *   instructionId, appId, refId, userId
     *
     * Confirmed against the specification's own worked example
     * `NPIBG-128,0401,1,01000000001,100,NPR,NRT-128,MER-1544-APP-1,9800000000,BILLER@999`.
     *
     * @param  array<string, mixed>  $batch
     * @param  array<string, mixed>  $transaction
     */
    private function lodgeTokenString(array $batch, array $transaction): TokenString
    {
        // Values come out of caller-supplied detail arrays, so they are `mixed`;
        // stringify them here using the same rules TokenString::of() applies so the
        // composed string is identical.
        $parts = array_map(TokenString::stringify(...), [
            $batch['batchId'] ?? '',
            $batch['debtorAgent'] ?? '',
            $batch['debtorBranch'] ?? '',
            $batch['debtorAccount'] ?? '',
            $batch['batchAmount'] ?? '',
            $batch['batchCrncy'] ?? 'NPR',
            $transaction['instructionId'] ?? '',
            $transaction['appId'] ?? '',
            $transaction['refId'] ?? '',
            $this->client->config->requireUserId(),
        ]);

        return TokenString::of($parts, $this->client->config->semicolonTerminator);
    }
}
