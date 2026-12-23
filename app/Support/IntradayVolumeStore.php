<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class IntradayVolumeStore
{
    public const TABLE = 'intraday_option_volumes';

    public const WORKER = 'intraday_worker';

    /** Only the explicit default mode may use Laravel's default connection. */
    public static function connectionName(): ?string
    {
        return match (config('database.intraday_volume_connection')) {
            'default' => null,
            self::WORKER => self::WORKER,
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
        return self::connectionName() === self::WORKER ? $key.':'.self::WORKER : $key;
    }
}
