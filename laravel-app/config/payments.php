<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Payment providers
    |--------------------------------------------------------------------------
    |
    | App\Payments\PaymentManager resolves the gateway per workspace: the
    | tenant's settings.payments.provider when set, otherwise `default`.
    | Only providers listed in `enabled` can be used or receive webhooks.
    |
    | Add a provider: implement App\Payments\Contracts\PaymentGateway, register it
    | with PaymentManager::extend('name', fn () => ...) in a service provider and
    | list it below. Webhooks arrive at POST /api/v1/payments/webhooks/{provider}.
    |
    */

    'default' => env('PAYMENT_PROVIDER', 'stripe'),

    'enabled' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYMENT_PROVIDERS_ENABLED', 'stripe'))))),

    'providers' => [

        'stripe' => [
            'secret' => env('STRIPE_SECRET'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
            'api_base' => env('STRIPE_API_BASE', 'https://api.stripe.com'),
            // Pin the API version the integration was written against (null = the account's default)
            'api_version' => env('STRIPE_API_VERSION'),
            'timeout' => (int) env('STRIPE_TIMEOUT', 15),
            // Accept webhook signatures at most this many seconds old (replay protection)
            'webhook_tolerance' => (int) env('STRIPE_WEBHOOK_TOLERANCE', 300),
            // Stripe Checkout sessions must live between 30 minutes and 24 hours
            'checkout_ttl_minutes' => max(30, min(1440, (int) env('STRIPE_CHECKOUT_TTL_MINUTES', 30))),
        ],

    ],

];
