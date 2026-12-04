<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\AccountBalance;
use Aansh\NchlNpi\Data\AccountStatement;
use Aansh\NchlNpi\Data\AccountValidation;
use Aansh\NchlNpi\Exceptions\ConfigurationException;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Illuminate\Http\Client\Response;

/**
 * Account validation, balance and statement.
 *
 * None of these endpoints carry a `token` field — NCHL leaves them unsigned
 * because they move no money — so they go through the plain post path.
 */
final class Accounts extends Domain
{
    /**
     * NPI's own column limits, enforced here so an obviously invalid request
     * fails before it costs a round trip.
     */
    private const BANK_ID_LENGTH = 4;

    private const ACCOUNT_ID_LENGTH = 20;

    private const ACCOUNT_NAME_LENGTH = 140;

    private const DATE_LENGTH = 10;

    /**
     * Validate a creditor account before sending money to it.
     *
     * A 999 response means "exists, but the name differs" and a 523/503 means
     * the account is unusable. All three arrive on a 200 and are returned as
     * data; only a technical rejection throws.
     */
    public function validate(string $bankId, string $accountId, string $accountName): AccountValidation
    {
        $this->assertLength($bankId, self::BANK_ID_LENGTH, 'bankId');
        $this->assertLength($accountId, self::ACCOUNT_ID_LENGTH, 'accountId');
        $this->assertLength($accountName, self::ACCOUNT_NAME_LENGTH, 'accountName');

        return AccountValidation::fromArray(
            $this->payload(
                $this->client->post(
                    path: '/api/validatebankaccount',
                    body: [
                        'bankId' => $bankId,
                        'accountId' => $accountId,
                        'accountName' => $accountName,
                    ],
                    // Safe to retry: nothing is debited.
                    idempotent: true,
                ),
                'NPI could not validate the account.',
            ),
        );
    }

    /**
     * Balance of the whitelisted debtor account. The arguments default to the
     * connection's configured routing because in practice the only account a
     * technical member may enquire is its own whitelisted one.
     */
    public function balance(
        ?string $bankId = null,
        ?string $branchId = null,
        ?string $accountId = null,
    ): AccountBalance {
        $bankId ??= $this->client->config->debtorAgent;
        $branchId ??= $this->client->config->debtorBranch;
        $accountId ??= $this->client->config->debtorAccount;

        if ($bankId === null || $branchId === null || $accountId === null) {
            throw new ConfigurationException(sprintf(
                'NPI connection [%s] must define [debtor_agent], [debtor_branch] and [debtor_account] to enquire a balance, or the caller must pass all three.',
                $this->client->config->name,
            ));
        }

        return AccountBalance::fromArray(
            $this->payload(
                $this->client->post(
                    path: '/api/account/balance',
                    body: [
                        'bankId' => $bankId,
                        'branchId' => $branchId,
                        'accountId' => $accountId,
                    ],
                    idempotent: true,
                ),
                'NPI could not read the account balance.',
            ),
        );
    }

    /**
     * Statement for an arbitrary account. The permissible date range is the
     * bank's, not NPI's, so an out-of-range request fails at the bank and
     * surfaces as a normal NPI error.
     */
    public function statement(
        string $bankCode,
        string $fromDate,
        string $toDate,
        string $accountNumber,
    ): AccountStatement {
        $this->assertLength($bankCode, self::BANK_ID_LENGTH, 'bankCode');
        $this->assertLength($fromDate, self::DATE_LENGTH, 'fromDate');
        $this->assertLength($toDate, self::DATE_LENGTH, 'toDate');
        $this->assertLength($accountNumber, self::ACCOUNT_ID_LENGTH, 'accountNumber');

        return AccountStatement::fromArray(
            $this->payload(
                $this->client->post(
                    path: '/api/v1/ac-stmt',
                    body: [
                        'bankCode' => $bankCode,
                        'fromDate' => $fromDate,
                        'toDate' => $toDate,
                        'accountNumber' => $accountNumber,
                    ],
                    idempotent: true,
                ),
                'NPI could not fetch the account statement.',
            ),
        );
    }

    /**
     * Decode, then throw only on a technical rejection.
     *
     * These endpoints report account-level problems — 523 name mismatch, 503
     * account frozen, E010 unknown member — as ordinary response codes, and the
     * caller needs them as objects rather than exceptions. Codes beginning with
     * E, plus the duplicate 99, are request-level failures and go through the
     * client's typed exception factory.
     *
     * @return array<string, mixed>
     */
    private function payload(Response $response, string $fallback): array
    {
        $payload = $this->client->decoder->payload($response);
        $code = $this->accountResponseCode($payload);

        if ($response->failed() || $this->isTechnicalFailure($code)) {
            $this->client->assertSuccess($response, $payload, $fallback);
        }

        return $payload;
    }

    /**
     * /api/v1/ac-stmt prefixes its codes with `statementResponse`; the others
     * return a flat `responseCode` the shared decoder already finds.
     *
     * @param  array<string, mixed>  $payload
     */
    private function accountResponseCode(array $payload): string
    {
        $code = $this->client->decoder->code($payload);

        if ($code !== '') {
            return $code;
        }

        $value = $payload['statementResponseCode'] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function isTechnicalFailure(string $code): bool
    {
        if ($code === '') {
            return false;
        }

        return $code === '99' || str_starts_with(strtoupper($code), 'E');
    }

    private function assertLength(string $value, int $max, string $field): void
    {
        if ($value === '') {
            throw new ValidationException("[{$field}] is required.");
        }

        if (strlen($value) > $max) {
            throw new ValidationException("[{$field}] is limited to {$max} characters.");
        }
    }
}
