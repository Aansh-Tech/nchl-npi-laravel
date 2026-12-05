<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * A NepalPay Tap (NFC) payment request (spec §4).
 *
 * Like VpaPayment this is a request object: the token string must be derived
 * from what the caller intends to send, not from what NPI echoed back. The
 * `instrument` is fixed at NFC_POS because this endpoint exists only for that
 * channel.
 */
final readonly class NfcPayment
{
    public function __construct(
        public string $acquirerId,
        public Money $amount,
        public Money $discountFee,
        public string $instructionId,
        public string $localTransactionDateTime,
        public string $merchantBillNo,
        public string $merchantCategoryCode,
        public string $merchantCity,
        public string $merchantName,
        public string $merchantPan,
        public string $merchantStatus,
        public string $narration,
        public string $nfcCode,
        public string $payerPanId,
        public string $storeLevel,
        public string $terminal,
        public Money $transactionFee,
        public string $instrument = 'NFC_POS',
    ) {}

    /**
     * The seven fields the signature covers, in the specification's order.
     *
     * The JSON body carries eighteen fields; only these seven (plus the user id
     * the domain appends last) are signed. Signing the body instead produces a
     * token NPI rejects with E003.
     *
     * Note the order is not the JSON order: nfcCode is signed second.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->instructionId,
            $this->nfcCode,
            $this->acquirerId,
            $this->amount,
            $this->merchantBillNo,
            $this->localTransactionDateTime,
            $this->merchantCategoryCode,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'acquirerId' => $this->acquirerId,
            'amount' => $this->amount,
            'discountFee' => $this->discountFee,
            'instructionId' => $this->instructionId,
            'instrument' => $this->instrument,
            'localTransactionDateTime' => $this->localTransactionDateTime,
            'merchantBillNo' => $this->merchantBillNo,
            'merchantCategoryCode' => $this->merchantCategoryCode,
            'merchantCity' => $this->merchantCity,
            'merchantName' => $this->merchantName,
            'merchantPan' => $this->merchantPan,
            'merchantStatus' => $this->merchantStatus,
            'narration' => $this->narration,
            'nfcCode' => $this->nfcCode,
            'payerPanId' => $this->payerPanId,
            'storeLevel' => $this->storeLevel,
            'terminal' => $this->terminal,
            'transactionFee' => $this->transactionFee,
        ];
    }
}
