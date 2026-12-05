# Aansh NCHL NPI

A Laravel client for the **NCHL National Payment Interface (NPI)** — the single
API that fronts connectIPS e-Payment (real time) and NCHL-IPS (batch) in Nepal.

Built like its sibling `aansh/fonepay-laravel`: framework-agnostic (`illuminate/*`
only), typed failures, no secret defaults, and "the signed string is the sent
string".

## Requirements

|             |                                          |
| ----------- | ---------------------------------------- |
| PHP         | 8.3 or 8.4                               |
| Laravel     | 12 or 13                                 |
| ext-openssl | required (PKCS#12 keystore, RSA signing) |

Laravel 11 is not supported: it is end of life and its releases are blocked by
published security advisories.

## Why this package

- **The auth flow the spec actually describes.** NPI's password grant returns an
  access token _and_ a refresh token, then tells you to discard the access token
  and mint a fresh one from the refresh token. The cache therefore holds the
  **refresh** token. Getting this wrong is the most common NPI integration bug.
- **Signature strings, not body hashes.** NCHL re-derives a comma-joined field
  list from the request and verifies the RSA signature over _that string_. Each
  endpoint has its own field order. Every builder is asserted byte-for-byte
  against the specification's own worked examples.
- **`999` is not a failure.** A credit status of `999` means NPI does not know
  whether the money arrived. It maps to `timely_unknown`, never to `failed`, and
  `canRetry()` returns `false` so a retried debit cannot happen.
- **Duplicate batches are refused locally.** A repeat `batchId` raises before the
  network call, not after a second debit.
- **Exact money.** Amounts are `Money` (integer minor units). Never floats.
- **No secret defaults.** A missing credential throws a `ConfigurationException`
  before any network call.

## Installation

```bash
composer require aansh/nchl-npi-laravel
```

The service provider and the `NchlNpi` alias are auto-discovered.

```bash
php artisan vendor:publish --provider="Aansh\NchlNpi\NchlNpiServiceProvider" --tag=nchl-npi-config
```

## Configuration

NCHL issues every value below per environment; there is no public default.

```dotenv
NCHL_NPI_BASE_URL=https://npi.example.nchl.com.np
NCHL_NPI_CLIENT_ID=your-client-id
NCHL_NPI_CLIENT_SECRET=your-client-secret
NCHL_NPI_USERNAME=your-api-user
NCHL_NPI_PASSWORD=your-api-password
NCHL_NPI_USER_ID=YOURORG@999

NCHL_NPI_PFX_PATH=/secure/npi.p12
NCHL_NPI_PFX_PASSPHRASE=your-passphrase

# Whitelisted source account. NPI rejects a debit from anything else.
NCHL_NPI_DEBTOR_AGENT=0401
NCHL_NPI_DEBTOR_BRANCH=1
NCHL_NPI_DEBTOR_ACCOUNT=0010000000000018
NCHL_NPI_DEBTOR_NAME="Your Organisation"
```

`NCHL_NPI_PFX` accepts the raw PKCS#12 contents instead of a path, which is
useful when the keystore lives in a secret manager. `NCHL_NPI_PRIVATE_KEY` takes
a bare PEM and takes precedence over both.

### Verify the setup first

```bash
php artisan nchl-npi:test
```

It walks configuration → keystore → credentials → authentication → one signed
read, stopping at the first failure so the output names the exact broken
assumption. `--skip-network` checks only the local pieces.

If the signed read fails with `E003 INVALID TOKEN`, try
`NCHL_NPI_TOKEN_SEMICOLON=true`: the specification's prose puts a stray `;` after
the transaction amount in the `postcipsbatch` token string, while its only worked
example omits it. The default follows the example.

## Usage

### Account validation

Validate before you send money; it cuts the rejection rate.

```php
use Aansh\NchlNpi\Facades\NchlNpi;

$result = NchlNpi::accounts()->validate('0401', '001008004512', 'Test User');

if ($result->shouldProceed()) {
    // Exact match, or a 999 with a match percentage above the spec's 80% bar.
}
```

### Real-time transfer

```php
use Aansh\NchlNpi\Data\BatchDetail;
use Aansh\NchlNpi\Data\TransactionDetail;
use Aansh\NchlNpi\Support\Money;

$batch = new BatchDetail(
    batchId: 'INV-198706',
    batchAmount: Money::fromDecimal('200.25'),
    batchCount: 1,
    currency: 'NPR',
    categoryPurpose: 'ECPG',
    debtorAgent: '1701',
    debtorBranch: '1',
    debtorName: 'Test Technical Member',
    debtorAccount: '0010000000000018',
);

$transaction = new TransactionDetail(
    instructionId: 'INV-198706-1',
    endToEndId: 'Invoice 198706',
    amount: Money::fromDecimal('200.25'),
    creditorAgent: '9935',
    creditorBranch: '1',
    creditorName: 'Rojan Nepal',
    creditorAccount: '00100000000374',
);

$result = NchlNpi::payments()->postRealTime($batch, [$transaction]);

if ($result->isSettled()) {
    // Money arrived.
} elseif ($result->isTimelyUnknown()) {
    // Debit went through, credit timed out. Reconcile via reports().
    // Never re-post.
} elseif ($result->canRetry()) {
    // Nothing left the account; safe to fix the cause and try again.
}
```

Real-time batches accept exactly one transaction. Use
`postNonRealTime()` for up to 10,000, where the debit is instant and the credit
settles in the NCHL-IPS cycle.

### Reconciling a `999`

```php
$rows = NchlNpi::reports()->byInstructionId('INV-198706', 'INV-198706-1', realTime: true);

foreach ($rows as $row) {
    if ($row->needsReconciliation()) {
        // Still unknown. Poll later; do not re-post.
    }
}
```

### Billers

```php
$categories = NchlNpi::billers()->categories('ALL');
$journey    = NchlNpi::billers()->journey('GON-7-TVRS-1');

// The journey tells you which fields to collect and where to submit them.
$lodged = NchlNpi::billers()->lodge($batchId, $batchArray, $transactionArray);

// For services that determine the amount, confirm with the amount the
// creditor returned, not the one you sent.
$confirmed = NchlNpi::billers()->confirm($batchId, $batchArray, $transactionArray);

if ($confirmed->isConfirmed()) {
    // debit 000 and credit 000/999/DEFER
}

$status = NchlNpi::billers()->creditorStatus(instructionId: 'INV-1');
if ($status->isPending()) {
    // The creditor has not responded yet; poll rather than assume failure.
}
```

### Master data

```php
NchlNpi::directory()->banks(realTime: true);
NchlNpi::directory()->branches('0401');
NchlNpi::directory()->charges('MER-1-APP-3');
NchlNpi::directory()->debitCap();
NchlNpi::directory()->accountValidationBanks();
```

### Multiple connections

Every connection has its own token cache, lock and keystore.

```php
NchlNpi::connection('payroll')->payments()->postNonRealTime($batch, $txns);
```

### VPA

```php
$account = NchlNpi::vpa()->fetchAccount('VPA-116', '9855555555', '2501');

$result = NchlNpi::vpa()->pay(new VpaPayment(
    originatorUniqueId: 'VPA-116',
    vpa: $account->vpa,
    bankId: $account->bankId,
    requestIdentifier: $account->requestIdentifier,
    debtorAgent: '0401',
    debtorBranch: '53',
    debtorAccountId: '0530039999999999',
    debtorName: 'Raj Shrestha',
    amount: Money::fromDecimal('200'),
    remark: 'VPA payment',
));
```

The VPA account-fetch signature goes in `requestToken`, not `token` — one of the
specification's inconsistencies the domain handles for you.

### Billers Gateway (iframe / webview)

```php
$session = new GatewaySession(
    participantCode: 'himalayan',
    sessionId: 'himalayan_4e20a191-753d-4efa-90bf-f4f538d8a4ba',
    channel: 'web',
    landingPage: 'biller-form',
    billerCode: '24',
    txnType: 'RT',
);

$url = NchlNpi::billersGateway()->landingUrl($session);
```

`landingUrl()` refuses to build a URL when the JWT claims and the query
parameters disagree (the gateway's own error codes 900/901/902).

### Request to Pay

```php
$result = NchlNpi::r2p()->request($r2pRequest);

if ($result->wasReceived()) {
    // NPI holds the request; the payer agent decides.
}
```

Inbound payer messages land on the opt-in webhook route and dispatch
`R2pReceived`.

### E-mandate (direct debit)

```php
$authorised = NchlNpi::tokenization()->authorise($mandate);   // ['url' => ..., 'form' => ...]

$token  = NchlNpi::tokenization()->stagePayment($paymentRequest);
$result = NchlNpi::tokenization()->requestPayment(
    participantId: 'MOCO@999',
    token: $token,
    amount: Money::fromDecimal('10.00'),
    appId: 'GON-7-TVRS-1',
    authorizationToken: $otp,   // only when secondary authorisation was required
);
```

`authorise()` signs the mandate request and returns the form for you to POST —
it is a browser redirect flow, so the package deliberately makes no HTTP call.

### Settlement and NFC

```php
NchlNpi::settlement()->post($settlementBatch, $settlementTransactions);

NchlNpi::nfc()->createPayment($nfcPayment);
NchlNpi::nfc()->void($originalNfcTxnId, $issuerId, $amount, 'CUST', 'VOID-1');
```

`settlement()->post()` validates `batchCount`, `ctrlSum`, `totalDebit` and
`totalCredit` against the transaction list **before** any network call.

## Response codes

`PaymentState` folds the debit and credit legs into one word:

| Debit            | Credit                    | State              | Retry?                 |
| ---------------- | ------------------------- | ------------------ | ---------------------- |
| `000`            | `000` (RT) / `ACSC` (NRT) | `completed`        | —                      |
| `000`            | `999`                     | `timely_unknown`   | **no** — reconcile     |
| `000`            | `1000` / `RJCT`           | `reversal_pending` | **no** — NCHL reverses |
| `1000` / `1001`  | —                         | `failed`           | yes                    |
| `ENTR` / `DEFER` | —                         | `pending`          | no — wait              |

The raw codes stay available on `TransferResult::$debit` and `::$credit`.

Run gates with accurate exit codes

PowerShell turns any stderr output into a non-zero-looking error, and PHPStan
writes its config banner to stderr, so piping these commands directly is
misleading. `php run-gates.php` runs all three and reports real exit codes.

## What is implemented

Eleven domains, reachable from the facade, the manager, or
`NchlNpi::connection($name)->...`:

| Domain                 | Facade accessor         | Covers                                                    |
| ---------------------- | ----------------------- | --------------------------------------------------------- |
| `Payments`             | `payments()`            | `postcipsbatch`, `postnchlipsbatch`, transaction status    |
| `Accounts`             | `accounts()`            | validation, balance enquiry, account statement             |
| `Reports`              | `reports()`             | reporting by date, batch id, instruction id                |
| `Directory`            | `directory()`           | banks, branches, charges, debit caps, member accounts       |
| `Billers`              | `billers()`             | categories, app journey, lodge, confirm, creditor status    |
| `BillersGateway`       | `billersGateway()`      | iframe/webview session, JWS+JWE token, `confirmbillerpay`   |
| `Vpa`                  | `vpa()`                 | participants, fetch account, pay, VPA reporting             |
| `R2p`                  | `r2p()`                 | participants, request to pay, payer payment                 |
| `Tokenization`         | `tokenization()`        | e-mandate authorise, stage, request, cancel, renew, verify  |
| `Settlement`           | `settlement()`          | third-party net settlement (`/psosettlement/v1/postbatch`)   |
| `Nfc`                  | `nfc()`                 | NFC create, void, transaction report, settled sessions      |

Inbound NPI calls (Request-to-Pay, mandate cancellation) are handled by opt-in
routes, off by default:

```dotenv
NCHL_NPI_WEBHOOKS_ENABLED=true
NCHL_NPI_CA_PATH=/secure/nchlrootca_2022.crt
```

With webhooks enabled, `POST api/nchl-npi/r2p/payer` and
`POST api/nchl-npi/mandate/cancel` are registered behind
`VerifyNchlSignature`. That middleware re-derives NCHL's canonical signed
string from the payload and rejects anything that does not verify — it **fails
closed**, so an unconfigured CA means every inbound message is a 401 rather than
an instruction to move money.

## Known limits

The parts of the specification that cannot be completed without something from
NCHL, stated plainly:

- **Billers Gateway JWE needs NCHL's certificate.** JWE is asymmetric: the
  content key must be wrapped to NCHL's public key. `OpenSslGatewayTokenCodec`
  accepts a `$recipientPublicKeyPem` for exactly this. Until it is supplied the
  codec round-trips locally but cannot produce a token the gateway can open.
- **OAEP digest.** PHP's `OPENSSL_PKCS1_OAEP_PADDING` is fixed to SHA-1 with
  MGF1-SHA1 and exposes no parameter to choose the digest, while the spec names
  `RSA-OAEP-256`. The protected header records `RSA-OAEP-256`; a peer that
  enforces it will reject the key wrap. Swapping in phpseclib or
  `web-token/jwt-framework` is a constructor argument away, because the domain
  depends only on the `GatewayTokenCodec` interface.
- **Two certificate families.** The Billers gateway token is signed with the
  **NPI Billers** key, while `confirmbillerpay.do` uses the **NPI** key.
  `ConnectionConfig` holds one signing credential; the Billers key is passed to
  the `BillersGateway` constructor.
- **`NCHL_NPI_TOKEN_SEMICOLON`.** The specification prose puts a stray `;` after
  the transaction amount in the `postcipsbatch` token string; its only worked
example omits it. The default follows the example. Flip the flag if the sandbox
answers `E003 INVALID TOKEN`.
- **No live sandbox was available during development.** Every signed endpoint is
  asserted against the specification's literal example strings, and behaviour is
  covered by fixtures. The first live run is `php artisan nchl-npi:test`.

## Testing

```bash
composer test        # phpunit
composer lint        # pint --test
composer analyse     # phpstan, level max
```

The suite runs entirely against fixtures derived from the specification — no
network access and no sandbox credentials required. Test key material is
generated by `php tests/Fixtures/keys/generate.php`.

## Licence

MIT.
