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

    /*
    |--------------------------------------------------------------------------
    | Daily Promotional Email Campaign Configuration
    |--------------------------------------------------------------------------
    */

    'campaigns' => [
        'queue' => env('CAMPAIGN_QUEUE', 'campaigns'),
        'timezone' => env('CAMPAIGN_TIMEZONE', 'UTC'),
        'schedule_time' => env('CAMPAIGN_SCHEDULE_TIME', '00:00'),
        'chunk_size' => (int) env('CAMPAIGN_CHUNK_SIZE', 250),
        'rate_limit_per_second' => (int) env('CAMPAIGN_RATE_LIMIT_PER_SEC', 20),
        'rate_limit_throttle_enabled' => (bool) env('CAMPAIGN_THROTTLE_ENABLED', true),
        'default_test_limit' => (int) env('CAMPAIGN_DEFAULT_TEST_LIMIT', 10),
    ],

];
