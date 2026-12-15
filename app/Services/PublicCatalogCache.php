<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Versioned, date-aware cache helper for public catalog queries.
 */
class PublicCatalogCache
{
    public const VERSION_KEY = 'catalog_cache_version';

    public const DEFAULT_TTL_SECONDS = 300;

    /**
     * Increment the catalog cache version so all prior catalog keys miss immediately
     * across any cache driver (database, file, array) without requiring cache tags.
     */
    public static function forgetCatalog(): void
    {
        Cache::forever(self::VERSION_KEY, self::version() + 1);
    }

    /**
     * Return the active monotonic catalog cache version.
     */
    public static function version(): int
    {
        return max(1, (int) Cache::get(self::VERSION_KEY, 1));
    }

    /**
     * Build a deterministic, version- and date-scoped cache key.
     *
     * @param  array<string, mixed>  $params
     */
    public static function buildKey(string $scope, array $params = [], ?CarbonInterface $date = null): string
    {
        $dateString = ($date ?? CarbonImmutable::today())->toDateString();
        ksort($params);

        return sprintf(
            'public_catalog:v%d:%s:%s:%s',
            self::version(),
            $dateString,
            $scope,
            md5(json_encode($params, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))
        );
    }

    /**
     * Retrieve or compute and store a cached catalog payload.
     *
     * @template TValue
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public function remember(
        string $scope,
        array $params,
        Closure $callback,
        ?CarbonInterface $date = null,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS
    ): mixed {
        $key = self::buildKey($scope, $params, $date);

        return Cache::remember($key, now()->addSeconds($ttlSeconds), $callback);
    }
}
