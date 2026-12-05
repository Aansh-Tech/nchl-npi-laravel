<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Data;

use Aansh\NchlNpi\Support\Money;
use Aansh\NchlNpi\Support\TokenString;

/**
 * The mandate the payer is asked to authorise on the tokenization gateway page
 * (specification §9.2.1).
 *
 * This is the one e-mandate step that is not an API call. The gateway is a
 * browser/webview page, so this object produces a form the caller posts or a
 * URL the caller opens — the package never sends it itself.
 */
final readonly class MandateAuthorisation
{
    /**
     * @param  string  $debitType  `F` fixed amount, `V` variable amount.
     * @param  string  $frequency  `1` daily … `7` as-and-when-presented.
     * @param  string  $mandateStartDate  `Y-m-d`.
     * @param  string  $mandateExpiryDate  `Y-m-d`.
     */
    public function __construct(
        public string $participantId,
        public string $identifier,
        public string $userIdentifier,
        public string $mobileNo,
        public string $email,
        public Money $amount,
        public string $debitType,
        public string $frequency,
        public string $mandateStartDate,
        public string $mandateExpiryDate,
        public ?bool $autoRenewal = null,
    ) {}

    /**
     * The gateway form fields, signature excluded — the domain adds `token`
     * after signing, because a value cannot sign itself.
     *
     * Everything is a string here: the gateway consumes urlencoded form data,
     * and http_build_query() would otherwise mangle a Money object.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        $form = [
            'participantId' => $this->participantId,
            'identifier' => $this->identifier,
            'userIdentifier' => $this->userIdentifier,
            'mobileNo' => $this->mobileNo,
            'email' => $this->email,
            'amount' => $this->amount->toTokenString(),
            'debitType' => $this->debitType,
            'frequency' => $this->frequency,
            'mandateStartDate' => $this->mandateStartDate,
            'mandateExpiryDate' => $this->mandateExpiryDate,
        ];

        // Optional: an absent flag must not be sent as an empty string, which the
        // gateway would read as "false" rather than "not specified".
        if ($this->autoRenewal !== null) {
            $form['autoRenewal'] = $this->autoRenewal ? 'Y' : 'N';
        }

        return $form;
    }

    /**
     * The ten signed fields, in the specification's order. Unlike every other
     * e-mandate string this one does *not* end with the NPI user id.
     */
    public function tokenSegment(): TokenString
    {
        return TokenString::of([
            $this->participantId,
            $this->identifier,
            $this->userIdentifier,
            $this->mobileNo,
            $this->email,
            $this->amount,
            $this->debitType,
            $this->frequency,
            $this->mandateStartDate,
            $this->mandateExpiryDate,
        ]);
    }
}
