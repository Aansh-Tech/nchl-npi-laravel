<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\Money;

/**
 * The answer to a NepalPay Tap void (spec §4).
 *
 * The cancel endpoint is shared with NQR, hence the `refundNqrTxnId` naming and
 * the `network` discriminator on the request. `refundCancellationFlg` of `C`
 * means the original tap was cancelled outright rather than partially refunded.
 */
final readonly class NfcRefund
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseMessage,
        public string $refundType,
        public Money $amount,
        public string $instructionId,
        public string $refundReasonCode,
        public string $refundReasonMessage,
        public string $refundCancellationFlag,
        public string $refundNqrTransactionId,
        public string $originalNfcTransactionId,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            responseCode: Cast::asString($payload['responseCode'] ?? null),
            responseMessage: Cast::asString($payload['responseMessage'] ?? null),
            refundType: Cast::asString($payload['refundType'] ?? null),
            amount: self::money($payload['amount'] ?? null),
            instructionId: Cast::asString($payload['instructionId'] ?? null),
            refundReasonCode: Cast::asString($payload['refundReasonCode'] ?? null),
            refundReasonMessage: Cast::asString($payload['refundReasonMessage'] ?? null),
            refundCancellationFlag: Cast::asString($payload['refundCancellationFlg'] ?? null),
            refundNqrTransactionId: Cast::asString($payload['refundNQrTxnId'] ?? null),
            originalNfcTransactionId: Cast::asString($payload['orgnNfcTxnId'] ?? null),
            raw: $payload,
        );
    }

    /**
     * True when NPI accepted the cancellation. `refundCancellationFlg` of `C` is
     * the documented marker for a full cancel; a partial refund carries the
     * refund type instead.
     */
    public function isCancelled(): bool
    {
        return $this->responseCode === '000'
          && strtoupper($this->refundCancellationFlag) === 'C';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
            'refundType' => $this->refundType,
            'amount' => $this->amount->toDecimal(),
            'instructionId' => $this->instructionId,
            'refundReasonCode' => $this->refundReasonCode,
            'refundReasonMessage' => $this->refundReasonMessage,
            'refundCancellationFlg' => $this->refundCancellationFlag,
            'refundNQrTxnId' => $this->refundNqrTransactionId,
            'orgnNfcTxnId' => $this->originalNfcTransactionId,
        ];
    }

    private static function money(mixed $value): Money
    {
        if (is_int($value) || is_float($value)) {
            return Money::fromDecimal($value);
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return Money::fromDecimal(trim($value));
        }

        return Money::zero();
    }
}
