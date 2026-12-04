<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * The ISO-20022-shaped batch header that opens both postcipsbatch and
 * postnchlipsbatch. It is also the first half of the token string.
 */
final readonly class BatchDetail
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public string $batchId,
        public Money $batchAmount,
        public int $batchCount,
        public string $currency,
        public string $categoryPurpose,
        public string $debtorAgent,
        public string $debtorBranch,
        public string $debtorName,
        public string $debtorAccount,
        public ?string $debtorIdType = null,
        public ?string $debtorIdValue = null,
        public ?string $debtorAddress = null,
        public ?string $debtorPhone = null,
        public ?string $debtorMobile = null,
        public ?string $debtorEmail = null,
        public array $extra = [],
    ) {}

    /**
     * Validate against the limits the specification states for this mode, and
     * derive amount and count from the transactions where they disagree.
     *
     * @param  list<TransactionDetail>  $transactions
     */
    public function assertSupports(TransferMode $mode, array $transactions): void
    {
        if ($this->batchId === '' || strlen($this->batchId) > 20) {
            throw new ValidationException('batchId is required and limited to 20 characters.');
        }

        if (count($transactions) !== $this->batchCount) {
            throw new ValidationException(sprintf(
                'batchCount is [%d] but [%d] transactions were supplied.',
                $this->batchCount,
                count($transactions),
            ));
        }

        $max = $mode->maxBatchCount();

        if ($this->batchCount > $max) {
            throw new ValidationException(sprintf(
                '%s accepts at most %d transaction(s) per batch; [%d] were supplied.',
                $mode->label(),
                $max,
                $this->batchCount,
            ));
        }

        $this->batchAmount->assertFits(14, 'batchAmount');

        foreach ($transactions as $transaction) {
            $transaction->assertValid($mode);
        }
    }

    /**
     * The batch segment of the token string. Callers append the transaction
     * segments and the NPI user id.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->batchId,
            $this->debtorAgent,
            $this->debtorBranch,
            $this->debtorAccount,
            $this->batchAmount,
            $this->currency,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge([
            'batchId' => $this->batchId,
            'batchAmount' => $this->batchAmount,
            'batchCount' => $this->batchCount,
            'batchCrncy' => $this->currency,
            'categoryPurpose' => $this->categoryPurpose,
            'debtorAgent' => $this->debtorAgent,
            'debtorBranch' => $this->debtorBranch,
            'debtorName' => $this->debtorName,
            'debtorAccount' => $this->debtorAccount,
            'debtorIdType' => $this->debtorIdType,
            'debtorIdValue' => $this->debtorIdValue,
            'debtorAddress' => $this->debtorAddress,
            'debtorPhone' => $this->debtorPhone,
            'debtorMobile' => $this->debtorMobile,
            'debtorEmail' => $this->debtorEmail,
        ], $this->extra);
    }
}
