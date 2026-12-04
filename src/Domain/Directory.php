<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Data\AutoReleaseLimit;
use Aansh\NchlNpi\Data\Bank;
use Aansh\NchlNpi\Data\Branch;
use Aansh\NchlNpi\Data\ChargeSlab;
use Aansh\NchlNpi\Data\DebitCap;
use Aansh\NchlNpi\Data\MemberAccount;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Illuminate\Http\Client\Response;

/**
 * Master data: the reference lists a member needs before it can address a
 * transfer.
 *
 * All of these are unsigned reads, but they still require a bearer token and are
 * therefore sent through the authenticated client. Every call is idempotent.
 */
final class Directory extends Domain
{
    // TODO(cache): master data changes at most daily. This package exposes no
    // cache to domain objects by design, so callers — or a later revision that
    // injects a cache keyed by `ConnectionConfig::fingerprint()` plus the method
    // and its arguments — should memoise these results for `masterDataCacheTtl`
    // seconds. Re-fetching the full bank list per request is wasteful, not
    // incorrect, so nothing here blocks on it.

    /**
     * @return list<Bank>
     */
    public function banks(bool $realTime = true): array
    {
        return $this->mapBanks(
            $this->read($realTime ? '/api/getcipsbanklist' : '/api/getbanklist'),
        );
    }

    /**
     * Branches for one bank, or for all banks when `$bankId` is null.
     *
     * @return list<Branch>
     */
    public function branches(?string $bankId = null, bool $realTime = true): array
    {
        $bankId = $bankId === null ? null : trim($bankId);

        if ($bankId === '') {
            // An empty string is almost certainly a bug at the call site, and NPI
            // would answer with a path of `.../branchlist/` which is a different
            // route. Treat it as "all banks" rather than sending it.
            $bankId = null;
        }

        $base = $realTime ? '/api/getcipsbranchlist' : '/api/getbranchlist';

        $path = $bankId === null
          ? $base
          : $base.'/'.rawurlencode($bankId);

        $rows = $this->read($path);

        return array_map(Branch::fromArray(...), $rows);
    }

    /**
     * The charge schedule for one application.
     *
     * @return list<ChargeSlab>
     */
    public function charges(string $appId): array
    {
        $appId = trim($appId);

        if ($appId === '') {
            throw new ValidationException('A charge list request requires a non-empty [appId].');
        }

        $rows = $this->read('/api/getcipschargelist/'.rawurlencode($appId));

        return array_map(ChargeSlab::fromArray(...), $rows);
    }

    /**
     * The member's debit cap and remaining headroom for the live session.
     *
     * @return list<DebitCap>
     */
    public function debitCap(): array
    {
        $rows = $this->read('/api/debit-cap/details');

        return array_map(DebitCap::fromArray(...), $rows);
    }

    /**
     * Auto-release limits configured for one bank.
     *
     * @return list<AutoReleaseLimit>
     */
    public function autoRelease(string $bankCode): array
    {
        $bankCode = trim($bankCode);

        if ($bankCode === '') {
            throw new ValidationException('An auto-release lookup requires a non-empty [bankCode].');
        }

        // This endpoint takes its filter in a body despite being a read, so it is
        // an unsigned POST rather than a query string.
        $response = $this->client->post('/api/tp/auto-release/details', ['bankCode' => $bankCode], idempotent: true);

        $rows = $this->rows($response);

        return array_map(AutoReleaseLimit::fromArray(...), $rows);
    }

    /**
     * Banks that support account-name validation.
     *
     * @return list<Bank>
     */
    public function accountValidationBanks(): array
    {
        return $this->mapBanks($this->read('/api/getacvalidationenabledbanklist'));
    }

    /**
     * Banks that support raising a reversal through NPI.
     *
     * @return list<Bank>
     */
    public function reversalEnabledBanks(): array
    {
        return $this->mapBanks($this->read('/api/getreversalenabledbanklist'));
    }

    /**
     * Member accounts registered against NPI.
     *
     * @return list<MemberAccount>
     */
    public function accounts(): array
    {
        $rows = $this->read('/api/bank-account/details');

        return array_map(MemberAccount::fromArray(...), $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(string $path): array
    {
        return $this->rows($this->client->get($path, idempotent: true));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Response $response): array
    {
        $payload = $this->client->decodeOrFail($response, 'NPI master data request failed.');

        return $this->client->decoder->rows($payload);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<Bank>
     */
    private function mapBanks(array $rows): array
    {
        return array_map(Bank::fromArray(...), $rows);
    }
}
