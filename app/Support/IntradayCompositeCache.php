<?php

namespace App\Support;

use App\Exceptions\UncachedIntradayResponse;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class IntradayCompositeCache
{
    public const STALE_SECONDS = 604800;

    public static function key(string $symbol, string $tradeDate): string
    {
        return IntradayVolumeStore::cacheKey("intraday:strikesComposite:{$symbol}:{$tradeDate}");
    }

    public static function repricedKey(string $symbol, string $tradeDate): string
    {
        return IntradayVolumeStore::cacheKey("intraday:repricedGex:{$symbol}:{$tradeDate}");
    }

    public static function remember(string $key, int|array $ttl, Closure $build, ?array $lock = null): array
    {
        if (config('database.intraday_volume_connection') === 'default') {
            return is_array($ttl)
                ? Cache::flexible($key, $ttl, $build, $lock)
                : Cache::remember($key, $ttl, $build);
        }

        $paused = self::pausedResponse($key);
        if ($paused !== null) {
            return $paused;
        }

        $complete = static function () use ($key, $ttl, $build): array {
            // A competing cold fill or a deferred refresh already queued
            // before the outage may have established the hold meanwhile.
            $paused = self::pausedResponse($key);
            if ($paused !== null) {
                throw new UncachedIntradayResponse($paused);
            }

            $payload = $build();
            if (($payload['iv_status'] ?? null) === 'unavailable') {
                $healthy = Cache::get($key);
                if ($healthy !== null) {
                    // Leave the original payload, creation time and expiry
                    // intact. Pause expensive main queries for one fresh window.
                    Cache::put($key.':iv-unavailable', true, is_array($ttl) ? $ttl[0] : $ttl);
                } else {
                    Cache::put($key.':iv-unavailable', $payload, IntradayVolumeStore::RETRY_SECONDS);
                }
                // Cache::flexible writes every returned value, including
                // during a deferred refresh. Abort the normal cache fill.
                throw new UncachedIntradayResponse($healthy ?? $payload);
            }

            return $payload;
        };

        // Laravel locks deferred refreshes but concurrent cold misses all
        // build synchronously. Give the first caller a bounded head start.
        $cold = null;
        if (! Cache::has($key)) {
            $cold = Cache::lock($key.':cold', 15);
            try {
                $cold->block(IntradayVolumeStore::RETRY_SECONDS);
            } catch (LockTimeoutException) {
                $cold = null;
            }
        }
        try {
            return is_array($ttl)
                ? Cache::flexible($key, $ttl, $complete, $lock)
                : Cache::remember($key, $ttl, $complete);
        } catch (UncachedIntradayResponse $response) {
            return $response->payload;
        } finally {
            $cold?->release();
        }
    }

    private static function pausedResponse(string $key): ?array
    {
        $hold = Cache::get($key.':iv-unavailable');
        if ($hold === null) {
            return null;
        }

        return Cache::get($key) ?? (is_array($hold) ? $hold : null);
    }

    public static function createdKey(string $cacheKey): string
    {
        return "illuminate:cache:flexible:created:{$cacheKey}";
    }

    public static function promoteLegacy(string $cacheKey, int $staleSeconds): void
    {
        $createdKey = self::createdKey($cacheKey);
        if (Cache::has($createdKey)) {
            return;
        }

        $cached = Cache::get($cacheKey);
        if ($cached === null) {
            return;
        }

        Cache::put($cacheKey, $cached, $staleSeconds);
        Cache::add($createdKey, now()->getTimestamp(), $staleSeconds);
    }

    public static function forgetUnready(string $cacheKey): void
    {
        Cache::forget($cacheKey);
        Cache::forget(self::createdKey($cacheKey));
    }

    public static function markPublished(string $symbol, string $tradeDate): void
    {
        $cacheKey = self::key($symbol, $tradeDate);
        $repriced = self::repricedKey($symbol, $tradeDate);
        Cache::forget($repriced);
        if (config('database.intraday_volume_connection') !== 'default') {
            Cache::forget($cacheKey.':iv-unavailable');
            Cache::forget($repriced.':iv-unavailable');
        }

        // Keep the last complete payload available to users. Moving only the
        // freshness marker back makes the next request serve it immediately
        // while one lock-protected deferred refresh rebuilds the cache.
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            Cache::put($cacheKey, $cached, self::STALE_SECONDS);
            Cache::put(self::createdKey($cacheKey), 0, self::STALE_SECONDS);
        }

        Cache::forget("intraday:resolvedTradeDate:{$symbol}:{$tradeDate}");
    }
}
