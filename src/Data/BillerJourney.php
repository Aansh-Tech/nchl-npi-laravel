<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Cast;

/**
 * How to collect input for a biller.
 *
 * `processUrl` of `default` submits straight to lodge bill; `none` captures data
 * and moves to the next process without a network call; anything else is a
 * creditor endpoint to post the accumulated payload to.
 */
final readonly class BillerJourney
{
    /**
     * @param  list<BillerProcessStep>  $steps
     * @param  list<array{fieldName: string, mapField: string, fieldLabel: string}>  $billPayParameters
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $responseCode,
        public string $responseMessage,
        public int $totalProcessSteps,
        public array $steps = [],
        public array $billPayParameters = [],
        public ?string $appId = null,
        public ?string $appGroup = null,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $steps = [];

        foreach ((array) ($data['data'] ?? []) as $step) {
            if (is_array($step)) {
                $steps[] = BillerProcessStep::fromArray(Cast::asStringMap($step));
            }
        }

        $parameters = [];

        foreach ((array) ($data['addnBillPayParameter'] ?? []) as $parameter) {
            if (! is_array($parameter)) {
                continue;
            }

            $parameters[] = [
                'fieldName' => Cast::asString($parameter['fieldname'] ?? $parameter['fieldName'] ?? null),
                'mapField' => Cast::asString($parameter['mapField'] ?? null),
                'fieldLabel' => Cast::asString($parameter['fieldLabel'] ?? null),
            ];
        }

        return new self(
            responseCode: Cast::asString($data['responseCode'] ?? null),
            responseMessage: Cast::asString($data['responseMessage'] ?? null),
            totalProcessSteps: Cast::asInt($data['totalProcessSeq'] ?? null, count($steps)),
            steps: $steps,
            billPayParameters: $parameters,
            appId: isset($data['appId']) ? Cast::asString($data['appId']) : null,
            appGroup: isset($data['appGroup']) ? Cast::asString($data['appGroup']) : null,
            raw: $data,
        );
    }

    public function isSuccessful(): bool
    {
        return $this->responseCode === '000';
    }

    /**
     * A single-step journey needs no intermediate creditor calls: the collected
     * fields go straight into lodge bill.
     */
    public function isDirectPayment(): bool
    {
        return $this->totalProcessSteps <= 1
          && $this->steps !== []
          && $this->steps[0]->isDefaultSubmission();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'responseCode' => $this->responseCode,
            'responseMessage' => $this->responseMessage,
            'totalProcessSeq' => $this->totalProcessSteps,
            'data' => array_map(static fn (BillerProcessStep $step): array => $step->toArray(), $this->steps),
            'addnBillPayParameter' => $this->billPayParameters,
            'appId' => $this->appId,
            'appGroup' => $this->appGroup,
        ];
    }
}
