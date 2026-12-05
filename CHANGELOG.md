# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **VPA payments.** Participant discovery (bank / connectIPS / PSP), account
  lookup with masked beneficiary confirmation, payment, and reporting by date
  (90-day maximum, enforced locally) or by originator id. The account-lookup
  endpoint carries its signature in `requestToken` rather than `token`, which
  the domain handles.
- **NPI-Billers Gateway.** Iframe/webview landing URLs with all documented query
  parameters, JWS-then-JWE token encoding, `npiObject` decoding, and
  `confirmbillerpay` posting. The real-time confirm token includes the
  transaction id while the non-real-time form does not — both are asserted
  against the specification's own examples. The domain refuses to build a URL
  when the JWT claims and query parameters disagree.
- **Request to Pay.** Participant listing, request submission and payer payment,
  plus inbound webhook handling with NCHL signature verification.
- **E-mandate / tokenization.** Mandate authorisation (browser redirect), stage
  payment, request payment, cancellation, renewal and verification, including
  the T014/T015/T016 failure reasons and the documented rule that a credit
  timeout must be reconciled rather than re-requested.
- **Third-party net settlement.** `postbatch` with local validation of
  `batchCount`, `ctrlSum`, `totalDebit`, `totalCredit` and every `drCr` before
  the request is sent.
- **NFC / NepalPay Tap.** Create payment, void, transaction report and settled
  sessions.
- **Inbound webhook routes**, opt-in and off by default. `VerifyNchlSignature`
  re-derives NCHL's canonical signed string and fails closed: with no CA
  configured, every inbound message is rejected rather than trusted.
- `php run-gates.php` runs tests, PHPStan and Pint and reports true exit codes,
  because PowerShell renders PHPStan's stderr banner as a failure.

### Changed

- `NchlNpiManager::forget()` now drops memoised domains by connection prefix.
  It previously unset a key that was never set, so stale domain objects survived
  a credential refresh.
- The webhook signature middleware now strips `token` from the raw body as well
  as the request bag; the controllers re-read the raw body, so removing it from
  only one view left the signature reachable through the other.

### Known limits

- The Billers Gateway JWE requires NCHL's public certificate to be useful;
  without it the codec only round-trips locally.
- PHP's OAEP padding is fixed to SHA-1/MGF1-SHA1 with no way to select a digest,
  while the specification names `RSA-OAEP-256`. The header records the intended
  algorithm; a strict peer will reject the key wrap. The codec is an interface
  so phpseclib or `web-token/jwt-framework` can be substituted.
- The Billers gateway and `confirmbillerpay` use different certificates. The
  connection config holds one; the second is passed to `BillersGateway`.

### Notes

- OAuth2 authentication implementing NPI's documented two-step flow: a password
  grant seeds the refresh token, and a refresh grant mints the short-lived access
  token that is actually used. Access-token issuance is single-flighted through a
  cache lock, and a `400` on the refresh grant falls back to a full
  re-authentication.
- `SignatureSigner` and `KeyStore` for the PKCS#12 (`.pfx`/`.p12`) keystore NCHL
  issues. Signing is SHA256withRSA over the endpoint's canonical comma-joined
  token string, base64-encoded into the body's `token` field — not a hash of the
  JSON body.
- Account validation (`/api/validatebankaccount`), balance enquiry and account
  statement, including the specification's 80% name-match threshold for code
  `999`.
- Real-time (`/api/postcipsbatch`) and non-real-time
  (`/api/postnchlipsbatch`) transfers, with the batch-size and per-field digit
  limits enforced before any network call.
- Transaction reporting by date, batch id and instruction id across both core
  systems.
- Master data: CIPS and IPS bank lists, branch lists, charge slabs, debit caps,
  auto-release limits, and the account-validation / reversal-enabled bank lists.
- NPI-Billers: category browsing, app journey discovery, lodge bill, confirm
  bill, and creditor payment status.
- `TransferResult` keeps the debit and credit legs separate. A credit of `999`
  normalises to `timely_unknown` and reports `canRetry() === false`, so a timed-out
  credit can never trigger a second debit.
- Local duplicate-batch protection: a repeated `batchId` raises
  `DuplicateBatchException` before the request is sent, and NPI's own code `99`
  maps to the same exception. Clean debit rejections are deliberately _not_
  recorded, so a failed payment can be retried.
- `NchlNpiException` hierarchy covering configuration, authentication, transport,
  field-level validation (`E007`, with `toValidationArray()`), duplicates and
  malformed responses.
- `php artisan nchl-npi:test` walks configuration → keystore → credentials →
  authentication → one signed read, stopping at the first failure.
- Multiple named connections, each with its own token cache, lock and keystore.

### Notes

- The `postcipsbatch` token string follows the specification's only worked
  example (comma-delimited). Set `NCHL_NPI_TOKEN_SEMICOLON=true` if NCHL's
  sandbox answers `E003 INVALID TOKEN`, since the prose includes a stray `;`.
- No live NCHL sandbox was available during development. Every signed endpoint is
  asserted against the specification's literal example strings, and all behaviour
  is covered by fixtures; the first live run is expected to be
  `php artisan nchl-npi:test`.
