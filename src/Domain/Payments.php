<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\BatchDetail;
use Aansh\NchlNpi\Data\TransactionDetail;
use Aansh\NchlNpi\Data\TransferResult;
use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Exceptions\DuplicateBatchException;
use Aansh\NchlNpi\Support\TokenString;

/**
 * Fund transfers through both core systems, plus the reporting lookup that
 * settles a payment the post response left open.
 *
 * The two post endpoints differ only in the JSON keys they use and in the
 * limits they enforce, so they share one implementation and the mode is the
 * only branch.
 */
final class Payments extends Domain
{
    private const REAL_TIME_PATH = '/api/postcipsbatch';

    private const NON_REAL_TIME_PATH = '/api/postnchlipsbatch';

    private const REAL_TIME_STATUS_PATH = '/api/getcipstxnbyinstructionid';

    private const NON_REAL_TIME_STATUS_PATH = '/api/getnchlipstxnlistbyinstructionid';

    /**
     * @param  list<TransactionDetail>  $transactions
     */
    public function postRealTime(BatchDetail $batch, array $transactions): TransferResult
    {
        return $this->post(
            mode: TransferMode::RealTime,
            batch: $batch,
            transactions: $transactions,
        );
    }

    /**
     * @param  list<TransactionDetail>  $transactions
     */
    public function postNonRealTime(BatchDetail $batch, array $transactions): TransferResult
    {
        return $this->post(
            mode: TransferMode::NonRealTime,
            batch: $batch,
            transactions: $transactions,
        );
    }

    /**
     * @param  list<TransactionDetail>  $transactions
     */
    public function post(TransferMode $mode, BatchDetail $batch, array $transactions): TransferResult
    {
        // Reject an over-sized or malformed batch locally: NPI answering E007
        // costs a round trip and tells the caller far less than we already know.
        $batch->assertSupports($mode, $transactions);

        $referenceKey = $this->referenceKey($mode, $batch->batchId);

        $this->assertNotAlreadyPosted($referenceKey, $batch->batchId, $transactions);

        $response = $this->client->postSigned(
            path: $mode->isRealTime() ? self::REAL_TIME_PATH : self::NON_REAL_TIME_PATH,
            body: $this->body($mode, $batch, $transactions),
            tokenString: $this->tokenString($batch, $transactions),
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        $code = $this->responseCode($payload, $mode);
        $message = $this->client->decoder->message($response, 'NPI did not process the batch.');
        $fieldErrors = $this->client->decoder->fieldErrors($payload);

        if ($response->failed() || $fieldErrors !== [] || $this->isTechnicalFailure($code)) {
            // Throws the most specific exception for the payload; never returns.
            $this->client->assertSuccess($response, $payload, 'NPI did not process the batch.');
        }

        $result = TransferResult::fromArray($payload, $mode, $code, $message, $fieldErrors);

        // Record only when the debit may have taken money. A clean rejection (1000
        // or 1001) means nothing left the account, so the caller is entitled to fix
        // the cause and post again; recording it would lock them out. A 999 timeout
        // is the opposite case and must be recorded, because the money may well have
        // moved and a second post would debit twice.
        if (! $result->canRetry()) {
            $this->client->references->put(
                key: $referenceKey,
                value: [
                    'batchId' => $batch->batchId,
                    'mode' => $mode->value,
                    'instructionIds' => array_map(
                        static fn (TransactionDetail $transaction): string => $transaction->instructionId,
                        $transactions,
                    ),
                    'amount' => $batch->batchAmount->toDecimal(),
                    'posted_at' => time(),
                ],
                ttl: $this->client->config->referenceTtl,
            );
        }

        return $result;
    }

    /**
     * The transaction as NPI's reporting API currently sees it. This is the
     * only way to turn a timely-unknown credit (999) into a final answer.
     *
     * @return array<string, mixed>
     */
    public function status(string $batchId, string $instructionId, bool $realTime): array
    {
        return $this->client->decodeOrFail(
            $this->client->post(
                path: $realTime ? self::REAL_TIME_STATUS_PATH : self::NON_REAL_TIME_STATUS_PATH,
                body: [
                    'batchId' => $batchId,
                    'instructionId' => $instructionId,
                ],
                idempotent: true,
            ),
            'NPI returned no status for this instruction.',
        );
    }

    /**
     * Drop a locally recorded post, so the same batch id may be sent again
     * after the caller has established that nothing moved.
     */
    public function forget(string $key): void
    {
        $this->client->references->forget($key);
    }

    /**
     * The batch segment first, then one segment per transaction, then the NPI
     * user id. Built from the typed values rather than the JSON so the signed
     * string cannot drift from the bytes that are sent.
     *
     * @param  list<TransactionDetail>  $transactions
     */
    private function tokenString(BatchDetail $batch, array $transactions): TokenString
    {
        $token = $batch->tokenSegment();

        foreach ($transactions as $transaction) {
            $token = $token->join($transaction->tokenSegment());
        }

        return $token->append($this->client->config->requireUserId());
    }

    /**
     * @param  list<TransactionDetail>  $transactions
     * @return array<string, mixed>
     */
    private function body(TransferMode $mode, BatchDetail $batch, array $transactions): array
    {
        // array_map over a list yields a list, so the JSON encoder emits an array
        // for the transaction block without any further reindexing.
        $details = array_map(
            static fn (TransactionDetail $transaction): array => $transaction->toArray(),
            $transactions,
        );

        return $mode->isRealTime()
          ? [
              'cipsBatchDetail' => $batch->toArray(),
              'cipsTransactionDetailList' => $details,
          ]
          : [
              'nchlIpsBatchDetail' => $batch->toArray(),
              'nchlIpsTransactionDetailList' => $details,
          ];
    }

    /**
     * postcipsbatch and postnchlipsbatch put the debit outcome inside the batch
     * block rather than at the top level, so the decoder alone finds nothing.
     *
     * @param  array<string, mixed>  $payload
     */
    private function responseCode(array $payload, TransferMode $mode): string
    {
        $code = $this->client->decoder->code($payload);

        if ($code !== '') {
            return $code;
        }

        // The NCHL-IPS example in the specification echoes the CIPS key names.
        $keys = $mode->isRealTime()
          ? ['cipsBatchResponse', 'nchlIpsBatchResponse']
          : ['nchlIpsBatchResponse', 'cipsBatchResponse'];

        foreach ($keys as $key) {
            $block = $payload[$key] ?? null;

            if (! is_array($block)) {
                continue;
            }

            $value = $block['responseCode'] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * Only request-level rejections become exceptions here.
     *
     * Everything else is a payment outcome and must reach the caller as a
     * TransferResult, however bad it looks: debit 999 is an ISO timeout whose
     * money may already have moved, and 1000 / 1001 / 907 / 114 are bank debit
     * failures the caller retries after fixing the cause. Deciding by denylist
     * rather than allowlist matters because NCHL's ISO return reasons are an open
     * vocabulary — a code we have never seen is still a business answer, not a
     * transport fault, and throwing on it is how integrations re-post a payment
     * that already left the account.
     *
     * E-series codes (E003 bad signature, E007 field errors) and 99 (duplicate
     * batch) are the only request-level rejections.
     */
    private function isTechnicalFailure(string $code): bool
    {
        if ($code === '') {
            return false;
        }

        return $code === '99' || str_starts_with(strtoupper($code), 'E');
    }

    /**
     * Refuse a repeat of the same batch before it can debit a second time.
     *
     * @param  list<TransactionDetail>  $transactions
     */
    private function assertNotAlreadyPosted(string $key, string $batchId, array $transactions): void
    {
        $existing = $this->client->references->get($key);

        if ($existing === null) {
            return;
        }

        $recordedBatchId = $existing['batchId'] ?? null;

        if (! is_scalar($recordedBatchId) || (string) $recordedBatchId !== $batchId) {
            return;
        }

        $recorded = $existing['instructionIds'] ?? null;

        if (! is_array($recorded)) {
            return;
        }

        $posted = [];
        foreach ($recorded as $instructionId) {
            if (is_scalar($instructionId)) {
                $posted[] = (string) $instructionId;
            }
        }

        $candidate = array_map(
            static fn (TransactionDetail $transaction): string => $transaction->instructionId,
            $transactions,
        );

        sort($posted);
        sort($candidate);

        if ($posted !== $candidate) {
            return;
        }

        throw new DuplicateBatchException(sprintf(
            'Batch [%s] with %d instruction(s) was already posted on this connection; refusing to debit twice.',
            $batchId,
            count($transactions),
        ));
    }

    private function referenceKey(TransferMode $mode, string $batchId): string
    {
        return 'nchl-npi:posted:'.$mode->value.':'.$batchId;
    }
}
