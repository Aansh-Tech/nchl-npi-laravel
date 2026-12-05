<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * One entry of the VPA participant directory.
 *
 * `code` is the identifier a caller passes as `bankId` when resolving a VPA:
 * a four-digit bank code, the literal `CONNECTIPS`, or a PSP code such as
 * `WAL-10-KHA-2`. It is a string for that reason — it is not always numeric.
 */
final readonly class VpaParticipant
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $name,
        public string $code,
        public string $type,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: Cast::asString($data['name'] ?? null),
            code: Cast::asString($data['code'] ?? null),
            type: strtoupper(Cast::asString($data['type'] ?? null)),
            raw: $data,
        );
    }

    public function isBank(): bool
    {
        return $this->type === 'BANK';
    }

    public function isCips(): bool
    {
        return $this->type === 'CIPS';
    }

    public function isPsp(): bool
    {
        return $this->type === 'PSP';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'code' => $this->code,
            'type' => $this->type,
        ];
    }
}
