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

## What is implemented

| Area                                                                     | Status  |
| ------------------------------------------------------------------------ | ------- |
| OAuth2 auth, PKCS#12 signing                                             | done    |
| Account validation, balance, statement                                   | done    |
| `postcipsbatch`, `postnchlipsbatch`, reporting                           | done    |
| Master data (banks, branches, charges, caps)                             | done    |
| Billers (categories, journey, lodge, confirm, creditor status)           | done    |
| VPA, Billers Gateway (JWS+JWE), R2P webhooks, e-mandate, settlement, NFC | planned |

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
