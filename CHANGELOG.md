# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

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
  maps to the same exception. Clean debit rejections are deliberately *not*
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
