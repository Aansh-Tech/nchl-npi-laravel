<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * A field the biller requires, with NPI's own validation hints so the host app
 * can render and validate the input without hard-coding each biller.
 */
final readonly class BillerField
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $fieldName,
        public string $label,
        public string $fieldType,
        public ?string $dataType = null,
        public ?int $length = null,
        public bool $fixedLength = false,
        public ?string $additionalUrl = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $dataType = $data['dataType'] ?? null;
        $type = null;
        $length = null;
        $lengthType = null;

        if (is_array($dataType)) {
            $type = isset($dataType['type']) ? Cast::asString($dataType['type']) : null;
            $length = isset($dataType['length']) && is_numeric($dataType['length']) ? (int) $dataType['length'] : null;
            $lengthType = isset($dataType['lengthType']) ? Cast::asString($dataType['lengthType']) : null;
        } elseif (is_string($dataType)) {
            $type = $dataType;
        }

        return new self(
            fieldName: Cast::asString($data['fieldName'] ?? $data['fieldname'] ?? null),
            label: Cast::asString($data['fieldLabel'] ?? null),
            fieldType: strtoupper(Cast::asString($data['fieldType'] ?? 'TEXTFIELD', 'TEXTFIELD')),
            dataType: $type,
            length: $length,
            // 'F' means the value must be exactly this long, not merely at most.
            fixedLength: strtoupper(Cast::asString($lengthType)) === 'F',
            additionalUrl: isset($data['addnUrl']) ? Cast::asString($data['addnUrl']) : null,
            raw: $data,
        );
    }

    public function isOptionField(): bool
    {
        return $this->fieldType === 'OPTIONFIELD';
    }

    public function isReadOnly(): bool
    {
        return $this->fieldType === 'READONLYFIELD';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'fieldName' => $this->fieldName,
            'fieldLabel' => $this->label,
            'fieldType' => $this->fieldType,
            'dataType' => $this->dataType === null ? null : [
                'type' => $this->dataType,
                'length' => $this->length,
                'lengthType' => $this->fixedLength ? 'F' : 'V',
            ],
            'addnUrl' => $this->additionalUrl,
        ];
    }
}
