<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting Thresholds (requests per minute)
    |--------------------------------------------------------------------------
    */

    'rate_limits' => [
        'auth' => (int) env('RATE_LIMIT_AUTH', 20),
        'auth_ip' => (int) env('RATE_LIMIT_AUTH_IP', 60),
        'public_forms' => (int) env('RATE_LIMIT_PUBLIC_FORMS', 15),
        'public_forms_ip' => (int) env('RATE_LIMIT_PUBLIC_FORMS_IP', 60),
        'checkout' => (int) env('RATE_LIMIT_CHECKOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Book Cover Serving Configuration
    |--------------------------------------------------------------------------
    */

    'covers' => [
        'driver' => env('COVER_SERVE_DRIVER', 'php'),
        'x_accel_prefix' => env('COVER_X_ACCEL_PREFIX', '/_internal_covers'),
        'public_max_age' => (int) env('COVER_PUBLIC_MAX_AGE', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Promotion Checkout Configuration
    |--------------------------------------------------------------------------
    */

    'promotions' => [
        'pending_checkout_ttl_minutes' => (int) env('PENDING_CHECKOUT_TTL_MINUTES', 30),
    ],

];
