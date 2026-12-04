<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * The creditor's own view of a bill payment, which can settle after NPI has
 * already reported success. `creditorPaymentDetail` is null while the creditor
 * has not yet responded.
 */
final readonly class CreditorStatus
{
    /**
     * @param  array<string, mixed>  $creditorPayment
     * @param  list<array<string, mixed>>  $transactions
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseMessage,
        public ?string $status = null,
        public ?string $description = null,
        public ?string $transactionDate = null,
        public ?string $creditorTransactionId = null,
        public array $creditorPayment = [],
        public array $transactions = [],
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload, string $responseCode, string $responseMessage): self
    {
        $data = is_array($payload['responseData'] ?? null) ? $payload['responseData'] : [];

        $detail = is_array($data['creditorPaymentDetail'] ?? null) ? Cast::asStringMap($data['creditorPaymentDetail']) : [];

        $transactions = [];

        foreach ((array) ($data['cipsTransactionResources'] ?? $data['nchlIpsTransactionResources'] ?? []) as $row) {
            if (is_array($row)) {
                $transactions[] = Cast::asStringMap($row);
            }
        }

        return new self(
            responseCode: $responseCode,
            responseMessage: $responseMessage,
            status: Cast::asNullableString($detail['status'] ?? null),
            description: Cast::asNullableString($detail['description'] ?? null),
            transactionDate: Cast::asNullableString($detail['txnDate'] ?? null),
            creditorTransactionId: Cast::asNullableString($detail['txnId'] ?? null),
            creditorPayment: $detail,
            transactions: $transactions,
            raw: $payload,
        );
    }

    /**
     * The creditor has not yet posted a status; the payment may still be fine.
     * Callers should poll rather than treat this as a failure.
     */
    public function isPending(): bool
    {
        return $this->creditorPayment === [];
    }

    public function isSuccessful(): bool
    {
        return strtoupper((string) $this->status) === 'SUCCESS';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
            'status' => $this->status,
            'description' => $this->description,
            'txnDate' => $this->transactionDate,
            'txnId' => $this->creditorTransactionId,
            'pending' => $this->isPending(),
            'transactions' => $this->transactions,
        ];
    }
}
