<?php

return [
    /*
    | Active online payment provider for NEW checkouts.
    | nomod  = Nomod Hosted Checkout (production target)
    | mock   = simulated provider for local/staging tests (never charges)
    | stripe = legacy provider, kept only as a rollback path
    */
    // Auto: as soon as NOMOD_API_KEY is set, Nomod is used. PAYMENT_PROVIDER only overrides it.
    'provider' => env('PAYMENT_PROVIDER') ?: (env('NOMOD_API_KEY') ? 'nomod' : 'mock'),

    'currency' => env('PAYMENT_CURRENCY', 'AED'),

    // Where the hosted page sends the customer back. Defaults to APP_URL.
    'return_base_url' => env('PAYMENT_RETURN_BASE_URL'),

    // Deep link opened by the return page so the app resumes on its own screen.
    'app_deep_link' => env('PAYMENT_APP_DEEP_LINK', 'numbereight://payment-result'),

    'nomod' => [
        'base_url' => env('NOMOD_BASE_URL', 'https://api.nomod.com/v1'),
        'api_key' => env('NOMOD_API_KEY'),
        'webhook_secret' => env('NOMOD_WEBHOOK_SECRET'),
        'timeout' => (int) env('NOMOD_TIMEOUT', 15),
        // Max allowed clock skew for svix-timestamp (seconds), per Nomod docs.
        'webhook_tolerance' => 300,
    ],

    'mock' => [
        // The mock provider is refused in production no matter what PAYMENT_PROVIDER says.
        'allowed' => env('APP_ENV') !== 'production',
    ],
];
