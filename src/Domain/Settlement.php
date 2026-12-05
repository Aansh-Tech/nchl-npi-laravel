<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\SettlementBatch;
use Aansh\NchlNpi\Data\SettlementResult;
use Aansh\NchlNpi\Data\SettlementTransaction;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * Third-party net settlement (spec §8): filing a batch of interbank
 * debit/credit instructions for NSI to settle.
 *
 * NSI settles on an "all or none" basis. A single instruction that any BFI
 * rejects fails the whole file: nothing settles, NPI answers with field errors,
 * and the corrected file must be resubmitted under a new message id. There is
 * therefore no partial-success state to model, which is why the result is a
 * single file-level verdict.
 *
 * The batch totals NPI re-derives server-side (batch count, control sum, debit
 * and credit totals) are checked locally first: NPI's E007 tells the caller far
 * less than we already know, and a local check costs no round trip.
 */
final class Settlement extends Domain
{
    private const PATH = 'psosettlement/v1/postbatch';

    /**
     * File a settlement batch.
     *
     * The token string is the batch segment, then each transaction segment in
     * order, then the NPI user id:
     *
     *   msgId,batchCount,ctrlSum,totalDebit,totalCredit,settlementDate,currencyCode
     *     [,instructionId,endToEndId,amount,bankId,txnId,drCr]  (per transaction)
     *     ,userId
     *
     * @param  list<SettlementTransaction>  $transactions
     */
    public function post(SettlementBatch $batch, array $transactions): SettlementResult
    {
        // Local validation runs before any network call: these are exactly the
        // invariants NPI validates server-side, so a local failure is strictly
        // cheaper and strictly clearer than an E007 round trip.
        $this->assertConsistent($batch, $transactions);

        $response = $this->client->postSigned(
            path: self::PATH,
            body: [
                'batchDetails' => $batch->toArray(),
                'transactionDetailsList' => array_map(
                    static fn (SettlementTransaction $transaction): array => $transaction->toArray(),
                    $transactions,
                ),
            ],
            tokenString: $this->tokenString($batch, $transactions),
            // A settlement file carries money, so a replay is a duplicate
            // settlement. Never retried.
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        $code = $this->client->decoder->code($payload);
        $description = $this->client->decoder->message($response, 'NPI did not process the settlement batch.');
        $fieldErrors = $this->client->decoder->fieldErrors($payload);

        // The settle endpoint puts its verdict in `responseResult`, but a
        // transport failure can still arrive flat, so the shared assertion picks
        // the most specific exception for either shape.
        if ($response->failed() || $fieldErrors !== [] || $code === 'E007') {
            $this->client->assertSuccess($response, $payload, 'NPI rejected the settlement batch.');
        }

        if (! $this->client->decoder->isSuccessCode($code)) {
            // A non-success code with no field errors is still a rejected file;
            // surface it rather than returning a result that looks accepted.
            $this->client->assertSuccess($response, $payload, 'NPI rejected the settlement batch.');
        }

        return SettlementResult::fromArray($payload, $code, $description, $fieldErrors);
    }

    /**
     * The batch segment first, then one segment per transaction, then the NPI
     * user id. Built from the typed objects, so the signed string cannot drift
     * from the JSON that is sent.
     *
     * @param  list<SettlementTransaction>  $transactions
     */
    private function tokenString(SettlementBatch $batch, array $transactions): TokenString
    {
        $token = $batch->tokenSegment();

        foreach ($transactions as $transaction) {
            $token = $token->join($transaction->tokenSegment());
        }

        return $token->append($this->client->config->requireUserId());
    }

    /**
     * Reject a file whose header disagrees with its instructions, or whose
     * direction codes are not the documented two.
     *
     * @param  list<SettlementTransaction>  $transactions
     */
    private function assertConsistent(SettlementBatch $batch, array $transactions): void
    {
        if ($transactions === []) {
            throw new ValidationException('A settlement file requires at least one transaction.');
        }

        if ($batch->batchCount !== count($transactions)) {
            throw new ValidationException(sprintf(
                'batchCount is [%d] but [%d] transaction(s) were supplied.',
                $batch->batchCount,
                count($transactions),
            ));
        }

        $sum = Money::zero();
        $debit = Money::zero();
        $credit = Money::zero();

        foreach ($transactions as $transaction) {
            if (! $transaction->isDebit() && ! $transaction->isCredit()) {
                throw new ValidationException(sprintf(
                    'Transaction [%s] has drCr [%s]; NPI accepts only DR or CR.',
                    $transaction->instructionId,
                    $transaction->drCr,
                ));
            }

            // Normalise to the batch scale before summing. Money carries its own
            // scale, so adding raw minor units across differently-scaled values
            // would be wrong by a power of ten; re-parsing the decimal at scale 2
            // is exact for every NPI amount and fails loudly above 2 decimals.
            $one = Money::fromDecimal($transaction->amount->toDecimal());

            $sum = Money::fromMinor($sum->minor() + $one->minor(), $sum->scale());

            // Rebuilt rather than mutated: Money is immutable and its minor units
            // are the only exact representation.
            if ($transaction->isDebit()) {
                $debit = Money::fromMinor($debit->minor() + $one->minor(), $debit->scale());
            } else {
                $credit = Money::fromMinor($credit->minor() + $one->minor(), $credit->scale());
            }
        }

        if (! $batch->controlSum->equals($sum)) {
            throw new ValidationException(sprintf(
                'ctrlSum [%s] does not equal the sum of transaction amounts [%s].',
                $batch->controlSum->toDecimal(),
                $sum->toDecimal(),
            ));
        }

        if (! $batch->totalDebit->equals($debit)) {
            throw new ValidationException(sprintf(
                'totalDebit [%s] does not equal the sum of DR transactions [%s].',
                $batch->totalDebit->toDecimal(),
                $debit->toDecimal(),
            ));
        }

        if (! $batch->totalCredit->equals($credit)) {
            throw new ValidationException(sprintf(
                'totalCredit [%s] does not equal the sum of CR transactions [%s].',
                $batch->totalCredit->toDecimal(),
                $credit->toDecimal(),
            ));
        }
    }
}
