# Plan — `aansh/nchl-npi-laravel`

A Laravel package for **NCHL NPI (National Payment Interface)**, architected like
`aansh/fonepay-laravel`: same seams, same testing posture, same "no secret defaults,
typed failures, signed-bytes-are-sent-bytes" philosophy — with the three differences
that NPI genuinely forces (refresh-token auth, per-endpoint signature strings,
debit/credit state pairs).

---

## 0. Status

**All phases are implemented.** This document is kept as the design record, not
as a to-do list — see the table below for what exists.

| Phase  | Content                                                                                                                     | State                |
| ------ | --------------------------------------------------------------------------------------------------------------------------- | -------------------- |
| **P0** | Skeleton: config, transport, `KeyStore` (PKCS#12), `SignatureSigner`, `TokenProvider`, exceptions, `Money`, `nchl-npi:test` | **done**             |
| **P1** | Account validation / balance / statement, `postcipsbatch`, `postnchlipsbatch`, reporting, master data                       | **done**             |
| **P2** | VPA (participants, fetch account, pay, reporting)                                                                           | **done**             |
| **P3** | Billers: categories, app journey, lodge, confirm, creditor status                                                           | **done**             |
| **P4** | Billers Gateway v2 (JWS+JWE token, `npiObject`, `confirmbillerpay`)                                                         | **done**, see limits |
| **P5** | Inbound R2P webhooks + NCHL signature-verification middleware                                                               | **done**             |
| **P6** | E-mandate tokenization, net settlement, NFC, account statement                                                              | **done**             |

Current gates: 141 tests, PHPStan level max clean, Pint clean, CI green across
PHP 8.3/8.4 × Laravel 12/13.

Four things carried forward from the build that are worth remembering:

1. **No NCHL sandbox was available.** Every signed endpoint is asserted against a
   literal string from the specification, and all behaviour is covered by fixtures.
   The first live run is `php artisan nchl-npi:test`.
2. **The `postcipsbatch` token terminator is unresolved.** The specification prose
   puts a stray `;` after the transaction amount; its only worked example omits it.
   The default follows the example, and `NCHL_NPI_TOKEN_SEMICOLON=true` flips it.
3. **The Billers Gateway JWE needs NCHL's certificate.** JWE is asymmetric, so the
   content key must be wrapped to NCHL's public key. The codec accepts one and
   round-trips locally without it, but cannot mint a token the gateway can open.
4. **PHP cannot do OAEP-256.** `OPENSSL_PKCS1_OAEP_PADDING` is fixed to
   SHA-1/MGF1-SHA1 with no digest parameter, while the specification names
   `RSA-OAEP-256`. `GatewayTokenCodec` is an interface so a real JWT library can be
   substituted without touching the domain.

---

## 1. Source material reviewed

| Doc section                                                                  | URL                                                           | Drives                  |
| ---------------------------------------------------------------------------- | ------------------------------------------------------------- | ----------------------- |
| Intro / NPI overview                                                         | `/docs/intro`, `/docs/category/-1-national-payment-interface` | Scope                   |
| 1.1–1.3 Introduction, objectives                                             | `/NPI/NPI_Specification/introduction`                         | Scope                   |
| 2 Architecture (L2 VPN, block+network diagrams)                              | `/NPI/NPI_Specification/high_level_architecture`              | Transport assumptions   |
| 3 Sample use cases                                                           | `/NPI/NPI_Specification/use_cases`                            | Personas                |
| 4 Security (VPN, IP whitelist, OAuth, account whitelisting, message signing) | `/NPI/NPI_Specification/security_features`                    | Auth + signing          |
| 5.1 Token access control (`/oauth/token`, password + refresh_token)          | `/NPI/NPI_Specification/api_specifications`                   | `TokenProvider`         |
| 5.2 Digital signature (PFX, SHA256withRSA, base64, `token` tag)              | same                                                          | `SignatureSigner`       |
| 5.3 Account validation `/api/validatebankaccount`                            | same                                                          | `Accounts`              |
| 5.4.1 Real-time `/api/postcipsbatch`                                         | same                                                          | `Payments`              |
| 5.4.2 Non-real-time `/api/postnchlipsbatch`                                  | same                                                          | `Payments`              |
| 5.5 Reporting APIs (by date / batch / instruction)                           | same                                                          | `Reports`               |
| 5.6 Other APIs (banks, branches, charges, balance, statement, caps)          | same                                                          | `Directory`, `Accounts` |
| 6 Response codes + debit/credit status tables                                | `/NPI/NPI_Specification/handling_of_response_codes`           | `PaymentState`          |
| 7 VPA participants/account/pay/reporting                                     | `/NPI/NPI_Specification/vpa_based_payment`, `/NPI/Vpa/*`      | `Vpa`                   |
| 8 Third-party net settlement `/psosettlement/v1/postbatch`                   | `/NPI/NPI_Specification/third_party_net_settlement`           | `Settlement`            |
| 9.1 Event-based R2P                                                          | `/NPI/NPI_Specification/request_to_pay`                       | `R2p`                   |
| 9.2 E-mandate / tokenization                                                 | same                                                          | `Tokenization`          |
| Billers: security, lodge, confirm, status, lodge-response map                | `/NPI/NPI-Billers-Integration-Specifications/*`               | `Billers`               |
| Billers Gateway v2: iframe/webview, JWS+JWE, confirm posting                 | `/NPI/NPI_Billers_Integration_Specificationsv2/*`             | `BillersGateway`        |
| NFC create/void/report/session                                               | `/NPI/nfc/nfc Payment API Documen`                            | `Nfc`                   |

---

## 2. Where NPI differs from Fonepay (the whole point of the plan)

| Concern      | Fonepay                                 | NPI                                                                                                                                     | Consequence                                                                                                                               |
| ------------ | --------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| Auth         | single merchant token, `login` endpoint | `password` grant → **access + refresh pair**; doc says _do not use_ the access token from step 1, mint a new one from the refresh token | `TokenProvider` stores **refresh** token, derives short-lived access tokens (300s), handles `401` → re-mint, `400` → re-do password grant |
| Signature    | `Signature(body)` header over raw JSON  | **field-concatenated token string**, different per endpoint, inserted as body `"token"`                                                 | one `TokenString` builder per endpoint + one signer; the old signer shape does not survive                                                |
| Key material | PEM (private + public)                  | **`.pfx` / `.p12` + password** for signing; NCHL CA chain for verification                                                              | `openssl_pkcs12_read()`; `KeyStore` abstraction                                                                                           |
| Result model | one `paymentStatus` string              | `responseResult.responseCode` + `debitStatus` + `creditStatus`, and success is _credit ∈ {000, 999, DEFER}_ (RT) or `ACSC` (NRT)        | `TransferResult` with two state facets; `999` must never be reported as failure                                                           |
| Money        | `Money` minor units                     | `BigDecimal(14,2)` batch / `(13,2)` txn                                                                                                 | reuse `Money`, add scale guard per field                                                                                                  |
| Idempotency  | `referenceLabel`, 409 on duplicate      | `batchId` / `instructionId` / `endToEndId`, code `99` duplicate batch                                                                   | `ReferenceStore` keyed by batch+instruction                                                                                               |
| Surface      | 4 operations                            | ~50 endpoints across 8 domains                                                                                                          | sub-clients, phased delivery                                                                                                              |

---

## 3. Package identity

```
composer require aansh/nchl-npi-laravel
namespace  Aansh\NchlNpi
facade     NchlNpi
config     config/nchl-npi.php            # env prefix NCHL_NPI_
migration  nchl_npi_connections
```

Directory is `nchl-npi-laravel/`. The `Nchl` prefix keeps the vendor-neutral
"National Payment Interface" wording out of the class names — NPI could in principle be
fronted by another operator later — and matches the naming already used for the
`nchlrootca_2022.crt` / `nchlissuerca_2022.crt` CA files the documentation ships with.

Same requirements block as fonepay-laravel: PHP 8.3+, Laravel 12/13, `illuminate/*`
only, `psr/log`. Dev: pint, phpstan 2, phpunit 11–13, testbench 10/11.

---

## 4. Directory tree

```
src/
  NchlNpiManager.php                 per-connection client cache, __call proxy, config()
  NchlNpiServiceProvider.php         config merge, singletons, routes, command publish
  Facades/NchlNpi.php

  Client/
    NchlNpiClient.php                connection-scoped root; exposes sub-clients
    HttpTransport.php                timeouts, retry policy, debug logging (ports as-is)
    ResponseDecoder.php              JSON guard + message extraction (extended for NPI envelopes)
    TokenProvider.php                refresh-token custody + single-flight lock  ← rewritten
    SignatureSigner.php              SHA256withRSA over a token string          ← reshaped
    KeyStore.php                     .pfx/.p12 + password → OpenSSL key, NCHL CA verify
    TokenStringBuilder.php           comma-join contract shared by all builders

  Client/Operations/
    Payments/       CipsBatchPost, NchlIpsBatchPost, TokenStrings
    Accounts/       ValidateBankAccount, BalanceEnquiry, AccountStatement
    Reports/        ByDate, ByBatchId, ByInstructionId
    Directory/      BankList, BranchList, ChargeList, DebitCap, AutoRelease
    Vpa/            ParticipantList, FetchAccountDetail, PayWithVpa, VpaReport
    Billers/        Categories, AppJourney, LodgeBill, ConfirmBill, CreditorStatus
    BillersGateway/ GatewayToken (JWS+JWE), DecodeNpiObject, ConfirmBillerPay
    R2p/            Participants, RequestToPay, PayerResponse, Payment, Confirmation
    Tokenization/   StagePayment, RequestPayment, Cancel, Renew, Verify
    Settlement/     PostBatch
    Nfc/            CreatePayment, Void, Report, SettledSessions

  Config/
    ConnectionConfig.php             extends fonepay's shape with pfx + refresh settings
    ConfigConnectionProvider.php     copied, adapted
    DatabaseConnectionProvider.php   copied, adapted
    NpiBaseUrl.php                   validates https + allowed hosts

  Contracts/
    ConnectionProvider.php           identical
    ReferenceStore.php               identical
    KeyStoreContract.php             new
    GatewayTokenCodec.php            new (JWS/JWE for Billers Gateway)

  Data/
    AccessToken.php                  + refreshToken, refreshExpiry
    BatchDetail.php  TransactionDetail.php
    TransferResult.php               debit+credit facets, isSettled(), isTimelyUnknown()
    AccountValidation.php  AccountBalance.php  AccountStatement.php
    Bank.php  Branch.php  ChargeSlab.php
    VpaParticipant.php  VpaAccount.php  VpaPayment.php
    BillerCategory.php  BillerJourney.php  BillerBill.php
    MandateToken.php  PaymentToken.php  R2pRequest.php
    SettlementBatch.php  NfcPayment.php

  Enums/
    TransferMode.php     RT | NRT
    DebitState.php       000/999/1000/1001/ENTR
    CreditState.php      000/999/DEFER/ENTR (RT) · ACTC/ACSP/ACSC/RJCT/GEN/SENT (NRT)
    CategoryPurpose.php  ECPG, RTPS, CUST, GREV, SSFC, SALA, SALC, SUPP, GOVT…
    PaymentState.php     normalised: completed | pending | timely_unknown | failed | rejected

  Events/
    PaymentPosted.php  PaymentSettled.php  AccountValidated.php
    CreditorStatusReceived.php  MandateCancelled.php  R2pReceived.php

  Exceptions/
    NchlNpiException.php (base)
    AuthenticationException.php  TokenExpiredException.php
    ConfigurationException.php  KeyStoreException.php  MalformedSignatureException.php
    TransportException.php  MalformedResponseException.php
    ValidationException.php  FieldErrorException.php
    DuplicateBatchException.php  InvalidAccountException.php
    TransferRejectedException.php  DebitFailedException.php
    CreditorStatusUnavailable.php

  Http/
    Controllers/  R2pPayerController.php  R2pPayeeController.php  MandateCancellationController.php
    Middleware/   VerifyNchlSignature.php

  Console/
    TestConnectionCommand.php        auth + one master-data call
    ValidateAccountCommand.php
    PostTransferCommand.php          dry-run: builds + signs, prints token string

  Support/
    Money.php  JsonBody.php  TokenString.php  Mask.php  ReferenceLabel.php  CacheReferenceStore.php

config/nchl-npi.php
database/migrations/2026_12_04_000000_create_nchl_npi_connections_table.php
tests/{Unit,Feature,Fixtures}/
```

---

## 5. Core designs

### 5.1 Token custody (the gotcha)

```
password grant  →  access(300s) + refresh(12h)      [access token discarded per spec]
refresh grant   →  access(300s)                      [this is the usable token]
```

- Cache holds the **refresh token**, not the access token.
- Access token cached separately with `ttl = expiresIn - margin`.
- `401` from any call → mint once, retry once (single-flight via cache lock).
- `400` on refresh → fall back to a full password grant, cache the new refresh token.
- Mirrors fonepay's `withLock()` so a fan-out of concurrent requests costs one login.

### 5.2 Signature — the highest-risk area

Each endpoint's token string is a distinct comma-joined field list. Examples from the doc:

```
postcipsbatch   : <batchId>,<debtorAgent>,<debtorBranch>,<debtorAccount>,<batchAmount>,<NPR>,
                  <instructionId>,<creditorAgent>,<creditorBranch>,<creditorAccount>,<amount>,<userId>
confirmbillerpay: NPIBG-128,0401,1,01000000001,100,NPR,NRT-128,MER-1544-APP-1,9800000000,BILLER@999
vpa fetch acct  : <originatorUniqueId>,<vpa>,<bankId>,<userId>
vpa pay         : <originatorUniqueId>,<requestIdentifier>,<vpa>,<bankId>,<debtorAgent>,
                  <debtorBranch>,<debtorAccountId>,<amount>,<userId>
r2p request     : <originatorUniqueId>,<receiverParticipantCode>,<payeeIdentifierCode>,
                  <payerIdentifierCode>,<creditorName>,<amount>,<canAmountVary>,<npiuserId>
```

Design rules:

1. **One builder class per endpoint** in `Client/Operations/*`. No generic
   "concat everything" helper — the field orderings differ in substance (postcipsbatch
   has no `id`; the Billers-gateway RT confirm string _does_), and a generic builder
   would silently produce wrong tokens.
2. `TokenString` is an immutable value object; `->sign($keyStore)` returns base64 RSA
   signature. The signed string is asserted in tests against the doc's literal examples.
3. **`token` is only added to endpoints that ask for it.** `validatebankaccount`,
   `getbanklist`, `getbranchlist`, `balance` etc. carry no `token` field — the
   endpoint registry records `signed: true|false`.
4. **Signed string ≠ sent bytes.** NCHL re-derives the string server-side, so the
   canonical string is built from the _typed_ request objects, and the same objects
   produce the JSON. One source of truth prevents drift.
5. `openssl_pkcs12_read()` + password → private key; NCHL root/issuer CA bundled for
   verifying inbound payloads (`R2p`, mandate cancellation, Billers gateway).

Acceptance: for every signed endpoint there is a fixture `(request → expected token
string)` taken from the documentation and asserted byte-for-byte.

### 5.3 Result model

```php
TransferResult {
    string $batchId; string $instructionId;
    DebitState $debit;  CreditState $credit;
    PaymentState $state;            // normalised
    Money $amount; ?Money $charge;
    bool $isSettled();              // RT: credit 000 · NRT: ACSC
    bool $isTimelyUnknown();        // credit 999 — reconcile, do NOT re-post
    bool $isDebitRejected();
    ?array $fieldErrors;
}
```

Mapping table lives in `config/nchl-npi.php` (`states`), exactly like fonepay's
`paymentState` map, so a member can override without a code change. `999` maps to
`timely_unknown`, never to `failed` — this is called out explicitly in the doc and is
the most common integration bug.

### 5.4 Transport

Ported from fonepay verbatim, with three additions:

- retry only on `429/502/503/504` + connection errors, and only when `idempotent`
  (`postcipsbatch` is **not** retried — a retry is a second debit);
- `503`+`E007` are treated as business responses, not transport failures;
- request/response debug logging redacts `token`, `username`, `password`, account numbers.

### 5.5 Config

```dotenv
NCHL_NPI_CONNECTION=default
NCHL_NPI_BASE_URL=https://<nchl-host>
NCHL_NPI_CLIENT_ID=...
NCHL_NPI_CLIENT_SECRET=...
NCHL_NPI_USERNAME=...
NCHL_NPI_PASSWORD=...
NCHL_NPI_USER_ID=NPIUSER@999     # trailing element of every token string
NCHL_NPI_PFX_PATH=/secure/keystore.pfx
NCHL_NPI_PFX_PASSPHRASE=...
NCHL_NPI_CA_PATH=/secure/nchlrootca_2022.crt

NCHL_NPI_DEFAULT_DEBTOR_AGENT=0401
NCHL_NPI_DEFAULT_DEBTOR_BRANCH=1
NCHL_NPI_DEFAULT_DEBTOR_ACCOUNT=...
NCHL_NPI_TOKEN_CACHE_STORE=
NCHL_NPI_REFERENCE_CACHE_STORE=
NCHL_NPI_DEBUG=false
```

### 5.6 Public API

```php
NchlNpi::accounts()->validate('0401', '0010...', 'Test User');
NchlNpi::accounts()->balance();

NchlNpi::payments()->postRealTime($batch, [$txn]);          // postcipsbatch
NchlNpi::payments()->postNonRealTime($batch, [...$txns]);   // postnchlipsbatch
NchlNpi::payments()->status($batchId, $instructionId, realTime: true);

NchlNpi::reports()->byDate($from, $to, realTime: true);
NchlNpi::directory()->banks(realTime: true);
NchlNpi::vpa()->pay($vpaPayment);
NchlNpi::billers()->lodge($bill);  NchlNpi::billers()->confirm($bill);

NchlNpi::connection('payroll')->payments()->postNonRealTime($batch, $txns);
```

`NchlNpiManager` keeps fonepay's shape (`client()`, `connection()`, `connections()`,
`forget()`, `__call`, `config()`) and adds `resolveConfig()` unchanged. Sub-clients are
thin, share transport/token/signer, and hold no state — so they pool and clone freely.

### 5.7 Idempotency

`ReferenceStore` (cache-backed, same as fonepay) records
`mode:batchId:instructionId → request fingerprint`. A repeat within TTL raises
`DuplicateBatchException` **before** the network call, and a code `99` response is
mapped to the same exception. This is the NPI equivalent of fonepay's
`DuplicateReferenceLabelException` / 409 handling.

---

## 6. Phasing

| Phase        | Content                                                                                                                                                                    | Exit criteria                                                                                   |
| ------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------- |
| **P0**       | Skeleton: composer, provider, config, `ConnectionConfig`, transport, decoder, exceptions, `Money`, `KeyStore`, `SignatureSigner`, `TokenProvider`, `TestConnectionCommand` | password→refresh→access cycle verified against sandbox; PFX loads; `pint` + `phpstan max` green |
| **P1 (MVP)** | Account validation, `postcipsbatch`, `postnchlipsbatch`, reporting by date/batch/instruction, bank/branch/charge lists, balance enquiry                                    | an RT and an NRT transfer posted end-to-end; every token string unit-tested against the doc     |
| **P2**       | VPA (participants, fetch account, pay, reporting)                                                                                                                          | VPA transfer + masked-name confirmation flow                                                    |
| **P3**       | Billers API (categories, app journey, lodge, confirm, creditor status, per-service response map)                                                                           | Traffic-fine sample from the doc reproduces lodge → confirm → status                            |
| **P4**       | Inbound R2P webhooks (payer/payee/mandate-cancel) + NCHL signature verification middleware                                                                                 | forged payload rejected; valid payload maps to typed events                                     |
| **P5**       | Billers Gateway v2 (JWS+JWE token, `npiObject` decode, `confirmbillerpay`)                                                                                                 | iframe params generated; signed/encrypted token verifies                                        |
| **P6**       | E-mandate tokenization, net settlement, NFC, account statement                                                                                                             | each behind its own sub-client, opt-in                                                          |

Rationale for the split: P0–P1 is the 20% that every member needs and covers 100% of
the signature surface that is easy to get wrong. P2–P6 are independently shippable and
each has a small, isolated blast radius.

---

## 7. Tests

```
tests/Unit/
  TokenStrings/        one test per builder against literal doc strings
  MoneyTest, SignatureSignerTest (PFX fixture), KeyStoreTest
  CreditStateTest      RT vs NRT tables: 000/999/DEFER/ENTR/ACSC/RJCT
  ResponseDecoderTest  responseResult | {responseCode,responseMessage,data} | fieldErrors
tests/Feature/
  AuthFlowTest         password→refresh→access, 401 re-mint, 400 re-grant, lock single-flight
  PostCipsBatchTest    Http::fake success / debit-rejected / credit-999 / duplicate-99
  PostNchlIpsTest      10,000-txn batch guard, ENTR → ACSC progression
  AccountValidationTest 000 / 999(>80%) / 999(<80%) / 523 / 503
  MasterDataTest       caching + ttl, no-op on ttl=0
  IdempotencyTest      duplicate raises before network
  WebhookTest          signature verify, forged payload 401
tests/Fixtures/        doc JSON samples, keystore.pfx, NCHL CA
```

Gate: `phpunit` green, `pint --test` clean, `phpstan analyse --level max` clean,
and at least one live sandbox smoke test recorded in `CHANGELOG.md`.

---

## 8. Decisions (settled 2026-12-04)

| #   | Question                     | Decision                                                                     | Consequence                                                                                       |
| --- | ---------------------------- | ---------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- |
| 1   | Package name                 | `aansh/nchl-npi-laravel`, `Aansh\NchlNpi`                                    | §3 identity                                                                                       |
| 2   | Sandbox access               | **None yet** — build against fixtures, validate when NCHL issues credentials | every endpoint needs a doc-derived JSON fixture; no test may require the network                  |
| 3   | `postcipsbatch` trailing `;` | **Config flag**, default comma-only                                          | `signature.semicolon_terminator => false`; flip to `true` if sandbox returns `E003 INVALID TOKEN` |
| 4   | Laravel 11                   | **Excluded** — 12/13 only, matching fonepay-laravel                          | composer constraint + CI matrix                                                                   |
| 5   | Surfaces                     | **All of them** — P1→P6 all queued                                           | phase order below                                                                                 |
| 6   | Account statement            | **Keep, P6**                                                                 | opt-in sub-client, no guarantee of per-bank availability                                          |

### Consequence of "no sandbox"

Because nothing can be verified against a live host, three rules become load-bearing:

1. **Signature strings are the primary test surface.** Every signed endpoint gets a
   fixture asserting the exact pre-signing string against the documentation's literal
   example. Signing is verified by round-trip: sign → verify with the matching public key.
2. **Response fixtures are the only contract.** Each endpoint ships `tests/Fixtures/`
   JSON taken verbatim from the docs, covering success, debit-rejected, credit-`999`,
   and `E007`-field-error shapes.
3. **`TestConnectionCommand` is the first real call.** When credentials arrive, one
   command walks auth → master data → account validation and reports exactly which
   assumption broke.

### Revised phase order

| Phase  | Content                                                                                  | Blocked on                  |
| ------ | ---------------------------------------------------------------------------------------- | --------------------------- |
| **P0** | Skeleton, config, transport, `KeyStore`, `SignatureSigner`, `TokenProvider`              | —                           |
| **P1** | Account validation, `postcipsbatch`, `postnchlipsbatch`, reporting, master data, balance | —                           |
| **P2** | VPA (participants, fetch account, pay, reporting)                                        | —                           |
| **P3** | Billers (categories, app journey, lodge, confirm, creditor status)                       | —                           |
| **P4** | Billers Gateway v2 (JWS+JWE, `npiObject`, `confirmbillerpay`)                            | P3 (shares biller payloads) |
| **P5** | Inbound R2P webhooks + signature-verification middleware                                 | P0 (needs CA chain)         |
| **P6** | E-mandate tokenization, net settlement, NFC, account statement                           | —                           |

P4 moved ahead of the old P4/P5 split because the Billers Gateway reuses the P3
payloads, and the R2P webhooks are the only phase that needs inbound CA verification
rather than the outbound PFX.
