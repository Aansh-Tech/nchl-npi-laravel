<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * The answer to a posted net settlement file (spec §8).
 *
 * NSI settles on an "all or none" basis: a single rejected instruction fails the
 * whole file, nothing settles, and the file must be corrected and resubmitted
 * with a new message id. There is therefore no per-transaction outcome to model
 * here — only the file-level verdict and the field errors behind it.
 */
final readonly class SettlementResult
{
    /**
     * @param  list<array{field: string, message: string}>  $fieldErrors
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseDescription,
        public array $fieldErrors = [],
        public ?int $batchCount = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array{field: string, message: string}>  $fieldErrors
     */
    public static function fromArray(
        array $payload,
        string $responseCode,
        string $responseDescription,
        array $fieldErrors = [],
    ): self {
        $batch = Cast::asStringMap($payload['batchDetails'] ?? null);
        $count = $batch['batchCount'] ?? null;

        return new self(
            responseCode: $responseCode,
            responseDescription: $responseDescription,
            fieldErrors: $fieldErrors,
            batchCount: is_numeric($count) ? (int) $count : null,
            raw: $payload,
        );
    }

    /**
     * True only when NPI accepted the file. A rejected file is resubmitted whole
     * once the cause is fixed — never partially, and never under the same
     * message id.
     */
    public function isAccepted(): bool
    {
        return $this->responseCode === '000' && $this->fieldErrors === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseDescription' => $this->responseDescription,
            'fieldErrors' => $this->fieldErrors,
            'batchCount' => $this->batchCount,
        ];
    }
}
