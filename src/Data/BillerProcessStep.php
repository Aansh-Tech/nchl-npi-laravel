<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * One step in a biller's input sequence.
 */
final readonly class BillerProcessStep
{
    /**
     * @param  list<BillerField>  $requiredFields
     * @param  list<array{fieldName: string, mapField: string, fieldLabel: string}>  $responseMappings
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public int $sequence,
        public string $processUrl,
        public array $requiredFields = [],
        public array $responseMappings = [],
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $fields = [];

        foreach ((array) ($data['requiredFields'] ?? []) as $field) {
            if (is_array($field)) {
                $fields[] = BillerField::fromArray(Cast::asStringMap($field));
            }
        }

        $mappings = [];

        foreach ((array) ($data['responseFieldMapping'] ?? []) as $mapping) {
            if (! is_array($mapping)) {
                continue;
            }

            $mappings[] = [
                'fieldName' => Cast::asString($mapping['fieldName'] ?? $mapping['fieldname'] ?? null),
                'mapField' => Cast::asString($mapping['mapField'] ?? null),
                'fieldLabel' => Cast::asString($mapping['fieldLabel'] ?? null),
            ];
        }

        return new self(
            sequence: Cast::asInt($data['processSeq'] ?? null, 1),
            processUrl: Cast::asString($data['processUrl'] ?? null, 'default'),
            requiredFields: $fields,
            responseMappings: $mappings,
            raw: $data,
        );
    }

    /**
     * `default` means "submit this straight to lodge bill", per the spec.
     */
    public function isDefaultSubmission(): bool
    {
        return strtolower($this->processUrl) === 'default';
    }

    /**
     * `none` means "collect the data, do not call anything, move on".
     */
    public function skipsSubmission(): bool
    {
        return strtolower($this->processUrl) === 'none';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'processSeq' => $this->sequence,
            'processUrl' => $this->processUrl,
            'requiredFields' => array_map(static fn (BillerField $field): array => $field->toArray(), $this->requiredFields),
            'responseFieldMapping' => $this->responseMappings,
        ];
    }
}
