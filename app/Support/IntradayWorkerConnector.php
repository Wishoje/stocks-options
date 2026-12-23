<?php

namespace App\Support;

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\MySqlConnection;
use PDO;
use RuntimeException;

final class IntradayWorkerConnector extends MySqlConnector
{
    private const CONNECT_TIMEOUT_SECONDS = 2;

    public static function make(array $config, string $name): MySqlConnection
    {
        $config['name'] = $name;

        // A fresh resolver is also used by Laravel's lost-connection retry.
        return new MySqlConnection(static fn () => (new self)->connect($config),
            $config['database'], $config['prefix'], $config);
    }

    public function createConnection($dsn, array $config, array $options): PDO
    {
        // mysqlnd copies this value into the socket when PDO opens it. The
        // connect timeout alone cannot bound a silent forwarded handshake.
        $readTimeout = $config['read_timeout'] ?? 2;
        $previous = extension_loaded('mysqlnd') && function_exists('ini_set')
            ? ini_set('mysqlnd.net_read_timeout', (string) $readTimeout)
            : false;
        if ($previous === false) {
            throw new RuntimeException('Intraday worker requires a configurable mysqlnd read timeout.');
        }
        try {
            // Do not multiply Laravel's one query retry by a connector retry.
            $options[PDO::ATTR_TIMEOUT] = self::CONNECT_TIMEOUT_SECONDS;

            return $this->createPdoConnection($dsn, $config['username'], $config['password'], $options);
        } finally {
            ini_set('mysqlnd.net_read_timeout', $previous);
        }
    }
}
