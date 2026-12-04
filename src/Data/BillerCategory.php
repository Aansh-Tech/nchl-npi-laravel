<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * A node in the NPI-Billers browse tree: either a CATEGORY to drill into, or an
 * APP which is the ultimate biller.
 */
final readonly class BillerCategory
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $type,
        public string $code,
        public string $label,
        public string $logoUrl,
        public ?string $appId = null,
        public ?string $appGroup = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            type: strtoupper(Cast::asString($data['type'] ?? $data['category'] ?? null)),
            code: Cast::asString($data['code'] ?? null),
            label: Cast::asString($data['labelText'] ?? $data['label'] ?? null),
            logoUrl: Cast::asString($data['logoUrl'] ?? null),
            appId: Cast::asNullableString($data['appId'] ?? null),
            appGroup: Cast::asNullableString($data['appGroup'] ?? null),
            raw: $data,
        );
    }

    public function isCategory(): bool
    {
        return $this->type === 'CATEGORY';
    }

    public function isBiller(): bool
    {
        return $this->type === 'APP';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'code' => $this->code,
            'labelText' => $this->label,
            'logoUrl' => $this->logoUrl,
            'appId' => $this->appId,
            'appGroup' => $this->appGroup,
        ];
    }
}
