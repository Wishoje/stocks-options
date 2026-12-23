<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class IntradayVolumeStore
{
    public const TABLE = 'intraday_option_volumes';

    public const WORKER = 'intraday_worker';

    public const RETRY_SECONDS = 5;

    /** Only the explicit default mode may use Laravel's default connection. */
    public static function connectionName(): ?string
    {
        return match (config('database.intraday_volume_connection')) {
            'default' => null,
            self::WORKER => config('database.connections.'.self::WORKER) !== null
                ? self::WORKER
                : throw new RuntimeException('Invalid or incomplete intraday worker settings.'),
            default => throw new RuntimeException('Invalid or stale intraday volume configuration.'),
        };
    }

    public static function connection(): Connection
    {
        return DB::connection(self::connectionName());
    }

    public static function hasTable(): bool
    {
        $exists = self::connection()->getSchemaBuilder()->hasTable(self::TABLE);
        if (! $exists && self::connectionName() === self::WORKER) {
            throw new RuntimeException('The intraday volume table is missing on intraday_worker.');
        }

        return $exists;
    }

    /** Keep existing keys in default mode. Both hosts share the worker namespace. */
    public static function cacheKey(string $key): string
    {
        return match (config('database.intraday_volume_connection')) {
            'default' => $key,
            self::WORKER => config('database.connections.'.self::WORKER) !== null
                ? $key.':'.self::WORKER
                : $key.':invalid',
            default => $key.':invalid',
        };
    }

    /** Only optional web reads may degrade. Never use this for ingestion or pruning. */
    public static function rememberRead(string $key, int $seconds, Closure $read): ?array
    {
        if (config('database.intraday_volume_connection') === 'default') {
            return Cache::remember($key, $seconds, $read);
        }

        // The web tunnel and worker login can fail independently. Reuse a
        // healthy hit first and back off locally without caching empty data.
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }
        $hostBackoff = 'intraday:volumes:unavailable:'.hash('sha256', (string) gethostname());
        $readBackoff = $hostBackoff.':'.hash('sha256', $key);
        if (Cache::has($hostBackoff) || Cache::has($readBackoff)) {
            return null;
        }
        $backoff = $hostBackoff;
        try {
            // Open the lazy socket separately. Once connected, a slow query
            // must not pause other symbols or other reads for this symbol.
            self::connection()->getPdo();
            $backoff = $readBackoff;
            $data = $read();
        } catch (RuntimeException $error) {
            // QueryException and PDOException may contain SQL or login details.
            Cache::put($backoff, true, self::RETRY_SECONDS);
            Log::warning('intraday.volume_read_unavailable', ['exception' => $error::class]);

            return null;
        }
        Cache::put($key, $data, $seconds);

        return $data;
    }
}
