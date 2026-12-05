<?php

declare(strict_types=1);

namespace Aansh\NchlNpi\Domain;

use Aansh\NchlNpi\Client\KeyStore;
use Aansh\NchlNpi\Client\NchlNpiClient;
use Aansh\NchlNpi\Client\OpenSslGatewayTokenCodec;
use Aansh\NchlNpi\Config\ConnectionConfig;
use Aansh\NchlNpi\Contracts\GatewayTokenCodec;
use Aansh\NchlNpi\Data\BillerLodgeResult;
use Aansh\NchlNpi\Data\GatewayMessage;
use Aansh\NchlNpi\Data\GatewaySession;
use Aansh\NchlNpi\Exceptions\ValidationException;
use Aansh\NchlNpi\Support\Cast;
use Aansh\NchlNpi\Support\TokenString;
use JsonException;

/**
 * NPI Billers **Gateway** v2 — the embeddable biller directory (§4 of the
 * specification).
 *
 * This is not an API endpoint in the usual sense. The host app never calls the
 * gateway directly: it builds a landing URL, shows it in an iframe (web) or a
 * webview (mobile), and the gateway drives the bill selection inside its own
 * page. Communication back to the host happens through `postMessage` envelopes,
 * and the money movement only happens once the host app posts the confirm call
 * itself. So the lifecycle is:
 *
 *   landingUrl(session)  ->  [iframe: user picks + confirms]  ->  decodeMessage()
 *   -> decodeNpiObject() ->  confirm()  ->  BillerLodgeResult
 *
 * ## The token
 *
 * The `token` query parameter is a JWT that is JWS-signed and then JWE-encrypted
 * (§4.4). Signing proves who minted the session; encryption stops the claims
 * (participant, session, debtor bank) being read or replayed by the page's
 * neighbours. The gateway cross-checks the claims against the query string and
 * answers 900/901/902 when they disagree, which `landingUrl()` reproduces
 * locally so a wiring mistake surfaces as an exception rather than as a blank
 * iframe.
 *
 * ## Key-material gap (deliberate, temporary)
 *
 * The specification states that the *confirm* call (§4.7) is signed with the
 * **NPI** key, which is a different certificate from the **NPI Billers** key
 * that mints the gateway token. `ConnectionConfig` only carries one signing
 * credential today, so:
 *
 *   - `confirm()` signs with the connection's key, which is the correct
 *     behaviour — that key *is* the NPI key.
 *   - The gateway token is signed by `$codec`, which is built from
 *     `$billersPrivateKeyPem` when it is supplied and otherwise falls back to the
 *     connection's key. Pass the Billers key here until `ConnectionConfig` grows
 *     `billers_private_key` / `billers_pfx_path`; a PFX-based Billers keystore
 *     can be plugged in today by injecting a fully-built `GatewayTokenCodec`.
 *
 * Nothing in this class writes to the connection config; the gap is contained
 * to the constructor so the fix is a one-line change at the call site later.
 */
final class BillersGateway extends Domain
{
    private ?GatewayTokenCodec $codec;

    /**
     * @param  GatewayTokenCodec|null  $codec  Pre-built codec (e.g. backed by a PFX Billers
     *                                         keystore, phpseclib, or an HSM). When omitted one
     *                                         is built over `$billersPrivateKeyPem`.
     * @param  string|null  $billersPrivateKeyPem  PEM contents of the **NPI Billers** key. Falls
     *                                             back to the connection's key when null.
     * @param  string|null  $recipientPublicKeyPem  NCHL's public key for JWE. Without it the
     *                                              codec can only encrypt to itself.
     */
    public function __construct(
        NchlNpiClient $client,
        ?GatewayTokenCodec $codec = null,
        private readonly ?string $billersPrivateKeyPem = null,
        private readonly ?string $recipientPublicKeyPem = null,
    ) {
        parent::__construct($client);

        $this->codec = $codec;
    }

    /**
     * Build the iframe/webview source URL (§4.2–4.3).
     *
     * Validation happens *before* the URL is assembled: an invalid session would
     * otherwise produce a page that fails inside the iframe, where the host app
     * cannot see the reason.
     *
     * The claim cross-check is the part worth reading. Both the claims and the
     * query string are derived from `$session`, so under the default codec they
     * cannot disagree — the check exists because the codec is replaceable, and a
     * codec (or a signing key mismatch) that silently drops or rewrites
     * `participant_code`, `session_id` or `channel` would hand the user a session
     * mis-attributed to someone else. Comparing the round-tripped claims to the
     * query string is the cheapest place to catch that.
     *
     * @throws ValidationException on §4.5 validation or claim mismatch (900/901/902)
     */
    public function landingUrl(GatewaySession $session): string
    {
        $session->assertValid();
        $session->assertSessionIdFormat();

        $token = $this->codec()->encode($session->payload());

        $this->assertClaimsMatch($this->codec()->decode($token), $session->queryParameters());

        $query = $session->queryString(['token' => $token]);

        return $this->client->config->url('billers').'?'.$query;
    }

    /**
     * Parse a `postMessage` envelope from the gateway (§4.6).
     *
     * @throws ValidationException when the payload is not a gateway message
     */
    public function decodeMessage(string $rawJson): GatewayMessage
    {
        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ValidationException(
                'The gateway message is not valid JSON: '.$exception->getMessage(),
                0,
                $exception,
            );
        }

        if (! is_array($decoded)) {
            throw new ValidationException('The gateway message must be a JSON object.');
        }

        return GatewayMessage::fromArray(Cast::asStringMap($decoded));
    }

    /**
     * Decrypt and verify the `npiObject` carried by a `submit_form_payload`
     * message. Same JWE-then-JWS order as the token in the landing URL.
     *
     * @return array<string, mixed>
     */
    public function decodeNpiObject(string $encoded): array
    {
        return $this->codec()->decode($encoded);
    }

    /**
     * Post the payment after the user has authorised it (§4.7).
     *
     * The `npiObject` already carries the batch and transaction blocks the
     * gateway built, so they are echoed back rather than rebuilt — NCHL matches
     * them against the session. `$debit` is merged into the batch block because
     * the debtor details are the host app's, not the gateway's.
     *
     * Real-time vs non-real-time is inferred from which block the `npiObject`
     * carries (`cips*` is RT, `nchlIps*` is NRT) instead of being a parameter:
     * taking it as an argument would let a caller send an RT body to the NRT
     * endpoint, which NCHL answers with an unhelpful validation failure.
     *
     * @param  array<string, mixed>  $npiObject
     * @param  array<string, mixed>  $debit  debtor fields merged into the batch block
     * @param  array{userId?: string}  $tokenKeyMaterial  optional `userId` override for the token
     *                                                    string, for when the Billers credential
     *                                                    set uses a different NPI user than the
     *                                                    connection's `user_id`
     */
    public function confirm(array $npiObject, array $debit, array $tokenKeyMaterial = []): BillerLodgeResult
    {
        // The block names the gateway used tell us which rail this is. Preferring
        // the cips block when both are present is defensive: the gateway never
        // sends both, but a caller merging two objects might.
        $realTime = isset($npiObject['cipsTransactionDetail'])
          || ! isset($npiObject['nchlIpsTransactionDetail']);

        $batchKey = $realTime ? 'cipsBatchDetail' : 'nchlIpsBatchDetail';
        $transactionKey = $realTime ? 'cipsTransactionDetail' : 'nchlIpsTransactionDetail';

        $batch = Cast::asStringMap($npiObject[$batchKey] ?? null);
        $transaction = Cast::asStringMap($npiObject[$transactionKey] ?? null);

        if ($batch === [] || $transaction === []) {
            throw new ValidationException(sprintf(
                'The gateway npiObject must contain [%s] and [%s] to be confirmed.',
                $batchKey,
                $transactionKey,
            ));
        }

        $batch = array_merge($batch, $debit);

        $userId = Cast::asNullableString($tokenKeyMaterial['userId'] ?? null);

        $response = $this->client->postSigned(
            path: $realTime
              ? 'api/npibiller/confirmbillerpay.do'
              : 'api/npibiller/ips/confirmbillerpay.do',
            body: [
                $batchKey => $batch,
                $transactionKey => $transaction,
            ],
            tokenString: $this->buildTokenString($batch, $transaction, $realTime, $userId),
            idempotent: false,
        );

        $payload = $this->client->decoder->payload($response);

        $this->client->assertSuccess($response, $payload, 'NPI rejected the gateway confirm biller payment.');

        return BillerLodgeResult::fromArray(
            $payload,
            $this->client->decoder->code($payload),
            $this->client->decoder->message($response, ''),
            $this->client->decoder->fieldErrors($payload),
        );
    }

    /**
     * The gateway's confirm token string (§4.7). Note it is **not** the plain
     * Billers string: the real-time form carries the transaction `id` as its
     * first transaction field and the currencies/amounts come from the batch
     * block the gateway returned.
     *
     *   RT : batchId, debtorAgent, debtorBranch, debtorAccount, batchAmount, currency,
     *        id, instructionId, endToEndId, appId, refId, amount, userId
     *   NRT: batchId, debtorAgent, debtorBranch, debtorAccount, batchAmount, currency,
     *        instructionId, appId, refId, userId
     *
     * The asymmetry is in the specification and is reproduced verbatim: the NRT
     * worked example `NPIBG-128,0401,1,01000000001,100,NPR,NRT-128,MER-1544-APP-1,9800000000,BILLER@999`
     * has no transaction id anywhere.
     *
     * @param  array<string, mixed>  $batch
     * @param  array<string, mixed>  $transaction
     */
    public function confirmTokenString(array $batch, array $transaction, bool $realTime): TokenString
    {
        return $this->buildTokenString($batch, $transaction, $realTime, null);
    }

    /**
     * @param  array<string, mixed>  $batch
     * @param  array<string, mixed>  $transaction
     */
    private function buildTokenString(
        array $batch,
        array $transaction,
        bool $realTime,
        ?string $userId,
    ): TokenString {
        // Values arrive as `mixed` out of caller-supplied arrays, so stringify
        // them with the same rules TokenString::of() applies — exactly as
        // Billers::lodgeTokenString() does, so both domains agree byte for byte.
        $batchParts = array_map(TokenString::stringify(...), [
            $batch['batchId'] ?? '',
            $batch['debtorAgent'] ?? '',
            $batch['debtorBranch'] ?? '',
            $batch['debtorAccount'] ?? '',
            $batch['batchAmount'] ?? '',
            // The Billers envelope calls the currency `batchCrncy`; the gateway
            // documentation calls it `currency`. Accept either, because the two
            // sections of the same document disagree.
            $batch['batchCrncy'] ?? $batch['currency'] ?? 'NPR',
        ]);

        // The RT form prepends the transaction `id` and appends `amount`; the NRT
        // form has neither. Reproduced verbatim — see the method docblock.
        $transactionParts = array_map(TokenString::stringify(...), $realTime
          ? [
              $transaction['id'] ?? '',
              $transaction['instructionId'] ?? '',
              $transaction['endToEndId'] ?? '',
              $transaction['appId'] ?? '',
              $transaction['refId'] ?? '',
              $transaction['amount'] ?? '',
          ]
          : [
              $transaction['instructionId'] ?? '',
              $transaction['appId'] ?? '',
              $transaction['refId'] ?? '',
          ]);

        $parts = [
            ...$batchParts,
            ...$transactionParts,
            TokenString::stringify($userId ?? $this->client->config->requireUserId()),
        ];

        // TokenString::of() joins positionally and keeps empty parts, which is
        // what NCHL re-derives server-side.
        return TokenString::of($parts, $this->client->config->semicolonTerminator);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, string>  $query
     *
     * @throws ValidationException
     */
    private function assertClaimsMatch(array $claims, array $query): void
    {
        // Codes and wording follow §4.5 so the message can be pasted straight
        // into a support ticket.
        foreach (
            [
                'participant_code' => 900,
                'session_id' => 901,
                'channel' => 902,
            ] as $claim => $code
        ) {
            if (Cast::asString($claims[$claim] ?? null) !== ($query[$claim] ?? '')) {
                throw new ValidationException(sprintf(
                    '%d: %s mismatch — token says [%s], query string says [%s]',
                    $code,
                    $claim,
                    Cast::asString($claims[$claim] ?? null),
                    $query[$claim] ?? '',
                ));
            }
        }
    }

    private function codec(): GatewayTokenCodec
    {
        return $this->codec ??= new OpenSslGatewayTokenCodec(
            keys: new KeyStore,
            config: $this->signingConfig(),
            recipientPublicKeyPem: $this->recipientPublicKeyPem,
        );
    }

    /**
     * A signing-only view of the connection.
     *
     * When the caller supplied the NPI Billers key it replaces the connection's
     * key for token minting only; the rest of the connection (name for error
     * messages, base URL) is reused so behaviour elsewhere is unchanged. When no
     * Billers key was supplied the connection's own key is used as-is, which is
     * the documented fallback described in the class docblock.
     */
    private function signingConfig(): ConnectionConfig
    {
        if ($this->billersPrivateKeyPem === null) {
            return $this->client->config;
        }

        return ConnectionConfig::fromArray(
            name: $this->client->config->name.'#billers',
            config: [
                'base_url' => $this->client->config->baseUrl,
                'private_key' => $this->billersPrivateKeyPem,
            ],
        );
    }
}
