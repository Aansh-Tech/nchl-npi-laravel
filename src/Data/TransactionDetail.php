<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Enums\TransferMode;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * One credit leg. The token segment varies by mode:
 *
 *   RT  : instructionId, creditorAgent, creditorBranch, creditorAccount, amount
 *   NRT : instructionId, creditorAgent, creditorBranch, creditorAccount, amount
 *
 * They are identical here; the difference is only in how many transactions a
 * batch may hold. Kept as a method anyway so a future deviation is local.
 */
final readonly class TransactionDetail
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public string $instructionId,
        public string $endToEndId,
        public Money $amount,
        public string $creditorAgent,
        public string $creditorBranch,
        public string $creditorName,
        public string $creditorAccount,
        public ?string $purpose = null,
        public ?string $creditorIdType = null,
        public ?string $creditorIdValue = null,
        public ?string $creditorAddress = null,
        public ?string $creditorPhone = null,
        public ?string $creditorMobile = null,
        public ?string $creditorEmail = null,
        public ?string $addenda1 = null,
        public ?string $addenda2 = null,
        public ?string $addenda3 = null,
        public ?string $addenda4 = null,
        public ?string $freeCode1 = null,
        public ?string $freeCode2 = null,
        public ?string $freeText1 = null,
        public ?string $freeText2 = null,
        public ?string $remarks = null,
        public array $extra = [],
    ) {}

    public function assertValid(TransferMode $mode): void
    {
        if ($this->instructionId === '' || strlen($this->instructionId) > 30) {
            throw new ValidationException('instructionId is required and limited to 30 characters.');
        }

        if ($this->endToEndId === '' || strlen($this->endToEndId) > 30) {
            throw new ValidationException('endToEndId is required and limited to 30 characters.');
        }

        if ($this->creditorAccount === '') {
            throw new ValidationException('creditorAccount is required.');
        }

        if ($this->creditorAgent === '' || strlen($this->creditorAgent) > 4) {
            throw new ValidationException('creditorAgent is required and limited to 4 characters.');
        }

        if ($this->amount->isZero()) {
            throw new ValidationException('A transfer amount must be greater than zero.');
        }

        $this->amount->assertFits(13, 'amount');
    }

    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->instructionId,
            $this->creditorAgent,
            $this->creditorBranch,
            $this->creditorAccount,
            $this->amount,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge([
            'instructionId' => $this->instructionId,
            'endToEndId' => $this->endToEndId,
            'amount' => $this->amount,
            'purpose' => $this->purpose,
            'creditorAgent' => $this->creditorAgent,
            'creditorBranch' => $this->creditorBranch,
            'creditorName' => $this->creditorName,
            'creditorAccount' => $this->creditorAccount,
            'creditorIdType' => $this->creditorIdType,
            'creditorIdValue' => $this->creditorIdValue,
            'creditorAddress' => $this->creditorAddress,
            'creditorPhone' => $this->creditorPhone,
            'creditorMobile' => $this->creditorMobile,
            'creditorEmail' => $this->creditorEmail,
            'addenda1' => $this->addenda1,
            'addenda2' => $this->addenda2,
            'addenda3' => $this->addenda3,
            'addenda4' => $this->addenda4,
            'freeCode1' => $this->freeCode1,
            'freeCode2' => $this->freeCode2,
            'freeText1' => $this->freeText1,
            'freeText2' => $this->freeText2,
            'remarks' => $this->remarks,
        ], $this->extra);
    }
}
