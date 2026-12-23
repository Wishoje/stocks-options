<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class IntradayWorkerBootTest extends TestCase
{
    #[DataProvider('invalidSettings')]
    public function test_bad_configuration_is_local_to_volume_requests_with_and_without_a_cache(array $changes): void
    {
        $this->probe($changes, false);
        $this->probe($changes, true);
    }

    public static function invalidSettings(): array
    {
        return [
            [['INTRADAY_VOLUME_DB_CONNECTION' => 'typo']],
            [['INTRADAY_VOLUME_DB_HOST' => '']],
            [['INTRADAY_VOLUME_DB_SSL_CA' => 'no-such-test-ca.pem']],
            [['INTRADAY_VOLUME_DB_READ_TIMEOUT' => '30s']],
        ];
    }

    public function test_local_worker_timeout_is_retained_with_and_without_config_cache(): void
    {
        foreach ([false, true] as $cached) {
            $result = $this->probe(['INTRADAY_VOLUME_DB_READ_TIMEOUT' => '30'], $cached, true);
            $this->assertSame(30, $result['read_timeout']);
        }
    }

    public function test_silent_loopback_socket_is_bounded_including_reconnect_and_restores_ini(): void
    {
        // Leave the TCP connections queued without sending a MySQL greeting.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        try {
            $port = explode(':', stream_socket_get_name($socket, false))[1];
            $result = $this->probe(['INTRADAY_VOLUME_DB_PORT' => $port], true, true);
            $this->assertSame(2, $result['read_timeout']);
            $this->assertGreaterThanOrEqual(1.8, $result['seconds']);
            $this->assertLessThan(6, $result['seconds']);
            $attempts = 0;
            while ($peer = @stream_socket_accept($socket, 0)) {
                fclose($peer);
                $attempts++;
            }
            $this->assertGreaterThanOrEqual(1, $attempts);
            $this->assertLessThanOrEqual(2, $attempts);
        } finally {
            fclose($socket);
        }
    }

    private function probe(array $changes, bool $cached, bool $registered = false): array
    {
        $cache = 'bootstrap/cache/worker-test-'.bin2hex(random_bytes(10)).'.php';
        $env = $changes + [
            'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $cache, 'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null',
            'INTRADAY_VOLUME_DB_CONNECTION' => 'intraday_worker',
            'INTRADAY_VOLUME_DB_HOST' => '127.0.0.1', 'INTRADAY_VOLUME_DB_PORT' => '1',
            'INTRADAY_VOLUME_DB_READ_TIMEOUT' => false,
            'INTRADAY_VOLUME_DB_DATABASE' => 'volume_test', 'INTRADAY_VOLUME_DB_USERNAME' => 'fixture',
            'INTRADAY_VOLUME_DB_PASSWORD' => bin2hex(random_bytes(16)), 'INTRADAY_VOLUME_DB_SSL_CA' => 'null',
        ];
        try {
            if ($cached) {
                (new Process([PHP_BINARY, 'artisan', 'config:cache', '--quiet'], base_path(), $env))->mustRun();
            }
            $process = new Process([PHP_BINARY, '-d', 'mysqlnd.net_read_timeout=10', 'tests/Support/IntradayWorkerProbe.php'], base_path(), $env);
            $process->setTimeout(10)->mustRun();
            $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($cached, $result['cached']);
            $this->assertSame($registered, $result['registered']);
            $this->assertSame(200, $result['health']);
            $this->assertSame(1, $result['main']);
            $this->assertTrue($result['restored']);
            $this->assertSame(503, $result['status']);
            $this->assertSame('unavailable', $result['result']);

            return $result;
        } finally {
            if (is_file(base_path($cache))) {
                unlink(base_path($cache));
            }
        }
    }
}
