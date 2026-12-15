<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

test('redis infrastructure and bookboost config are wired for isolated testing', function () {
    expect(config('database.redis.client'))->toBe('predis')
        ->and((int) config('database.redis.default.database'))->toBe(1)
        ->and((int) config('database.redis.cache.database'))->toBe(2)
        ->and(config('database.redis.options.prefix'))->toBe('bookboost_test_')
        ->and(config('cache.default'))->toBe('redis')
        ->and(config('session.driver'))->toBe('redis')
        ->and(config('queue.default'))->toBe('sync');

    expect((string) Redis::connection()->ping())->toBe('PONG');

    $cacheKey = 'redis_infra_probe_'.uniqid('', true);

    try {
        Cache::store('redis')->put($cacheKey, 'bookboost-ok', 60);

        expect(Cache::store('redis')->get($cacheKey))->toBe('bookboost-ok');

        $cachePrefixedKey = config('cache.prefix').$cacheKey;

        expect((int) Redis::connection('cache')->exists($cachePrefixedKey))->toBe(1);
    } finally {
        Cache::store('redis')->forget($cacheKey);
    }

    expect(config('bookboost.rate_limits'))->toBe([
        'auth' => 20,
        'auth_ip' => 60,
        'public_forms' => 15,
        'public_forms_ip' => 60,
        'checkout' => 15,
    ])->and(config('bookboost.covers'))->toBe([
        'driver' => 'php',
        'x_accel_prefix' => '/_internal_covers',
        'public_max_age' => 86400,
    ]);
});
