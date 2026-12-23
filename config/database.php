<?php

use App\Support\IntradayVolumeStore;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Str;

$config = [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    'intraday_volume_connection' => env('INTRADAY_VOLUME_DB_CONNECTION', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        // Queue transport only. Cache, locks, limiter and restart signals keep
        // using their existing connections during cutover and rollback.
        'queue' => [
            'url' => env('REDIS_QUEUE_URL'),
            'host' => env('REDIS_QUEUE_HOST', '127.0.0.1'),
            'username' => env('REDIS_QUEUE_USERNAME'),
            'password' => env('REDIS_QUEUE_PASSWORD'),
            'port' => env('REDIS_QUEUE_PORT', '6380'),
            'database' => env('REDIS_QUEUE_DB', '0'),
        ],

        'cache' => [
            // An inherited URL otherwise overrides an explicitly isolated host
            // or port. An explicit cache URL always takes precedence.
            'url' => env('REDIS_CACHE_URL',
                \Illuminate\Support\Env::getRepository()->has('REDIS_CACHE_HOST')
                || \Illuminate\Support\Env::getRepository()->has('REDIS_CACHE_PORT')
                || \Illuminate\Support\Env::getRepository()->has('REDIS_CACHE_USERNAME')
                || \Illuminate\Support\Env::getRepository()->has('REDIS_CACHE_PASSWORD')
                    ? null : env('REDIS_URL')),
            'host' => env('REDIS_CACHE_HOST', env('REDIS_HOST', '127.0.0.1')),
            'username' => env('REDIS_CACHE_USERNAME', env('REDIS_USERNAME')),
            'password' => env('REDIS_CACHE_PASSWORD', env('REDIS_PASSWORD')),
            'port' => env('REDIS_CACHE_PORT', env('REDIS_PORT', '6379')),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

        // Frozen legacy cache namespace for claims, counters and derived facts.
        // Do not inherit REDIS_CACHE_*: payload cache can move independently.
        'coordination' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_COORDINATION_DB', '1'),
        ],

    ],

];

// Keep an invalid selector intact but leave the worker unregistered. Only
// volume consumers should fail, never the application or config:cache.
if ($config['intraday_volume_connection'] !== IntradayVolumeStore::WORKER
    || $config['default'] === IntradayVolumeStore::WORKER
    || ! isset($config['connections'][$config['default']])) {
    return $config;
}

// Compare the effective schema, but never inherit DB_URL, DB_SOCKET or
// credentials. No omitted setting may connect to a local MySQL default.
$main = (new ConfigurationUrlParser)->parseConfiguration($config['connections'][$config['default']]);
$host = env('INTRADAY_VOLUME_DB_HOST');
$port = env('INTRADAY_VOLUME_DB_PORT');
$readTimeout = env('INTRADAY_VOLUME_DB_READ_TIMEOUT', '2');
$database = env('INTRADAY_VOLUME_DB_DATABASE');
$username = env('INTRADAY_VOLUME_DB_USERNAME');
$password = env('INTRADAY_VOLUME_DB_PASSWORD');
$ca = env('INTRADAY_VOLUME_DB_SSL_CA');
if (! is_string($host) || ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
    || ! preg_match('/^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|127\.)/', $host)
    || ! is_string($port) || ! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
    || ! is_string($readTimeout) || ! preg_match('/^([1-9]|[12][0-9]|30)$/D', $readTimeout)
    || ! is_string($database) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $database)
    || strcasecmp($database, $main['database']) === 0
    || ! is_string($username) || trim($username) === '' || strcasecmp(trim($username), 'root') === 0
    || ! is_string($password) || trim($password) === ''
    || ($ca !== null && (! is_string($ca) || str_contains($ca, '://') || ! @is_file($ca) || ! @is_readable($ca)
        || ! defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')))) {
    return $config;
}

$config['connections'][IntradayVolumeStore::WORKER] = [
    'driver' => 'mysql',
    'host' => $host,
    'port' => $port,
    'read_timeout' => (int) $readTimeout,
    'database' => $database,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'timezone' => '+00:00',
    'prefix' => '',
    'prefix_indexes' => true,
    'strict' => true,
    'engine' => null,
    'options' => $ca === null ? [] : [
        PDO::MYSQL_ATTR_SSL_CA => $ca,
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
    ],
];

return $config;
