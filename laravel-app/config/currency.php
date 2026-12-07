<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Base currency
    |--------------------------------------------------------------------------
    |
    | Every amount is also stored in this currency (orders.base_total_cents,
    | payments.base_amount_cents, ...) so reports can add up amounts that were
    | charged in different currencies. Exchange rates are fetched against it.
    |
    | Deliberately not an env value: the base_* columns already hold EUR amounts,
    | so changing it requires a data migration, not a config flip.
    |
    */

    'base' => 'EUR',

    /*
    |--------------------------------------------------------------------------
    | Supported currencies
    |--------------------------------------------------------------------------
    |
    | ISO 4217 code => number of minor-unit digits (decimals). Amounts are always
    | stored as integers in minor units: 12.50 EUR = 1250, 1500 JPY = 1500,
    | 1.250 KWD = 1250. The frontend formats with exactly these decimals.
    |
    | Only currencies Stripe can charge without special handling are listed, plus the
    | three-decimal ones (KWD, BHD), whose amounts the Stripe gateway rounds to a multiple of 10.
    |
    */

    'supported' => [
        'EUR' => 2,
        'USD' => 2,
        'GBP' => 2,
        'CHF' => 2,
        'CAD' => 2,
        'AUD' => 2,
        'SEK' => 2,
        'NOK' => 2,
        'DKK' => 2,
        'PLN' => 2,
        'CZK' => 2,
        'RON' => 2,
        'TRY' => 2,
        'JPY' => 0,
        'KRW' => 0,
        'KWD' => 3,
        'BHD' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Exchange rates
    |--------------------------------------------------------------------------
    |
    | Fetched from exchangerate-api.com (v6) by App\Jobs\FetchExchangeRates every
    | hour (routes/console.php). A failed fetch is retried after `backoff` seconds
    | (1 minute, 1 hour, 2 hours, then daily) up to `tries` attempts in total.
    |
    | A failed fetch never touches the stored rates: conversions keep using the last
    | rates fetched successfully (App\Currency\ExchangeRateRepository reads them from
    | Redis, then the database, then a last-known copy in Redis). Rates older than
    | `stale_after_hours` are flagged stale (API, logs) but still used. Set
    | `max_age_hours` only to refuse conversions (503) past a hard limit instead.
    |
    */

    'exchange_rates' => [
        'provider' => 'exchangerate-api',
        'url' => env('EXCHANGE_RATE_API_URL', 'https://v6.exchangerate-api.com/v6'),
        'key' => env('EXCHANGE_RATE_API_KEY'),
        'timeout' => (int) env('EXCHANGE_RATE_API_TIMEOUT', 10),

        'tries' => (int) env('EXCHANGE_RATE_FETCH_TRIES', 7),
        'backoff' => [60, 3600, 7200, 86400],

        // A retry finding rates fetched within this window (by a newer run) stops early
        'fresh_minutes' => 50,
        'stale_after_hours' => (int) env('EXCHANGE_RATE_STALE_AFTER_HOURS', 48),
        // null / 0: no limit, the last known rates are always used
        'max_age_hours' => ((int) env('EXCHANGE_RATE_MAX_AGE_HOURS', 0)) ?: null,

        // Cache store for the rates (null: the default store, Redis when deployed)
        'cache_store' => env('EXCHANGE_RATE_CACHE_STORE'),
        // Versioned: bump when the cached shape or expiry policy changes (v1 never expired)
        'cache_key' => 'exchange-rates:v2:snapshot',
        // Longer than the fetch interval; bounds how long a lost cache update can linger
        'cache_ttl_minutes' => 120,
    ],

];
