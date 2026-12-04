<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default connection
    |--------------------------------------------------------------------------
    |
    | The connection resolved by NchlNpi::connection() when none is named. Any
    | number of named connections may exist, one per participant or debtor
    | account.
    |
    */

    'default' => env('NCHL_NPI_CONNECTION', 'default'),

    'driver' => env('NCHL_NPI_DRIVER', 'config'),

    'provider' => null,

    'database' => [
        'cache_ttl' => (int) env('NCHL_NPI_DATABASE_CACHE_TTL', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections
    |--------------------------------------------------------------------------
    |
    | Every credential is read from the environment. The package ships no
    | defaults for secrets and throws a ConfigurationException when a required
    | value is missing, before any network call is made.
    |
    */

    'connections' => [

        'default' => [

            // OAuth2 client credentials, supplied by NCHL.
            'client_id' => env('NCHL_NPI_CLIENT_ID'),
            'client_secret' => env('NCHL_NPI_CLIENT_SECRET'),

            // API user, supplied by NCHL.
            'username' => env('NCHL_NPI_USERNAME'),
            'password' => env('NCHL_NPI_PASSWORD'),

            // Trailing element of nearly every signature string.
            'user_id' => env('NCHL_NPI_USER_ID'),

            // NCHL issues these per environment; there is no public default.
            'base_url' => env('NCHL_NPI_BASE_URL', ''),
            'base_path' => env('NCHL_NPI_BASE_PATH', ''),

            /*
             * Signing material. NCHL issues a PKCS#12 bundle (.pfx/.p12).
             * `pfx` may hold the raw bundle contents instead of a path, which
             * is useful when it lives in a secret manager. `private_key`
             * accepts a bare PEM and takes precedence over both.
             */
            'pfx_path' => env('NCHL_NPI_PFX_PATH'),
            'pfx_passphrase' => env('NCHL_NPI_PFX_PASSPHRASE'),
            'pfx' => env('NCHL_NPI_PFX'),
            'private_key' => env('NCHL_NPI_PRIVATE_KEY'),

            // NCHL root + issuer CA, used to verify inbound payloads only.
            'ca_path' => env('NCHL_NPI_CA_PATH'),

            /*
             * The specification prose puts a stray ';' after the transaction
             * amount in the postcipsbatch token string, but the only fully
             * worked example in the documentation is comma-delimited with no
             * terminator. Default to the worked example; flip this to true if
             * the sandbox answers E003 INVALID TOKEN.
             */
            'semicolon_terminator' => (bool) env('NCHL_NPI_TOKEN_SEMICOLON', false),

            'timeout' => (float) env('NCHL_NPI_TIMEOUT', 30),
            'connect_timeout' => (float) env('NCHL_NPI_CONNECT_TIMEOUT', 5),

            // Attempts for idempotent calls only. Never applied to a transfer.
            'retry_times' => (int) env('NCHL_NPI_RETRY_TIMES', 2),
            'retry_sleep_ms' => (int) env('NCHL_NPI_RETRY_SLEEP_MS', 200),

            'token_cache_store' => env('NCHL_NPI_TOKEN_CACHE_STORE'),
            'access_token_ttl_margin' => (int) env('NCHL_NPI_TOKEN_TTL_MARGIN', 30),

            'reference_cache_store' => env('NCHL_NPI_REFERENCE_CACHE_STORE'),
            'reference_ttl' => (int) env('NCHL_NPI_REFERENCE_TTL', 86400),

            'master_data_cache_ttl' => (int) env('NCHL_NPI_MASTER_DATA_CACHE_TTL', 3600),

            // Default routing when a caller does not name a mode.
            'real_time' => (bool) env('NCHL_NPI_REAL_TIME', true),

            /*
             * The technical member's whitelisted source account. Every transfer
             * debits this unless the batch overrides it; NPI rejects a debit
             * from an account that was not whitelisted by the member's bank.
             */
            'debtor_agent' => env('NCHL_NPI_DEBTOR_AGENT'),
            'debtor_branch' => env('NCHL_NPI_DEBTOR_BRANCH'),
            'debtor_account' => env('NCHL_NPI_DEBTOR_ACCOUNT'),
            'debtor_name' => env('NCHL_NPI_DEBTOR_NAME'),

            'debug' => (bool) env('NCHL_NPI_DEBUG', false),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Inbound endpoints
    |--------------------------------------------------------------------------
    |
    | NPI calls *into* a member for Request-to-Pay and mandate cancellation.
    | These routes are opt-in and verify NCHL's signature before dispatching
    | anything, because they trigger money movement.
    |
    */

    'webhooks' => [

        'enabled' => (bool) env('NCHL_NPI_WEBHOOKS_ENABLED', false),
        'prefix' => env('NCHL_NPI_WEBHOOK_PREFIX', 'api/nchl-npi'),
        'middleware' => array_values(array_filter(explode(',', (string) env('NCHL_NPI_WEBHOOK_MIDDLEWARE', 'api')))),

        'r2p_payer' => env('NCHL_NPI_WEBHOOK_R2P_PAYER', 'r2p/payer'),
        'r2p_payee' => env('NCHL_NPI_WEBHOOK_R2P_PAYEE', 'r2p/payee'),
        'mandate_cancel' => env('NCHL_NPI_WEBHOOK_MANDATE_CANCEL', 'mandate/cancel'),

        /*
         * Verification is on by default. Turning it off would let anyone post a
         * payment instruction, so it exists only for local development.
         */
        'verify' => (bool) env('NCHL_NPI_WEBHOOK_VERIFY', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Response code mapping
    |--------------------------------------------------------------------------
    |
    | Raw NPI codes mapped onto the package enums. The defaults follow the
    | specification's response-code tables; override per connection only if NCHL
    | documents a deviation for your participant.
    |
    */

    'states' => [

        // Debit leg.
        'debit' => [
            'debited' => ['000'],
            'timely_unknown' => ['999'],
            'rejected' => ['1000'],
            'unreachable' => ['1001'],
            'pending' => ['ENTR', 'DEFER'],
        ],

        // Credit leg, real time.
        'credit_rt' => [
            'credited' => ['000', '999', 'DEFER'],
            'pending' => ['ENTR'],
            'rejected' => ['1000'],
            'unreachable' => ['1001'],
        ],

        // Credit leg, non real time.
        'credit_nrt' => [
            'credited' => ['ACSC'],
            'pending' => ['ACTC', 'ACSP', 'GEN', 'SENT', 'ENTR'],
            'rejected' => ['RJCT'],
        ],
    ],

];
