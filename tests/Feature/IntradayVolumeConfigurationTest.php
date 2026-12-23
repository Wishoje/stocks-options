<?php

namespace Tests\Feature;

use App\Models\IntradayOptionVolume;
use App\Support\IntradayVolumeStore;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class IntradayVolumeConfigurationTest extends TestCase
{
    public function test_staged_settings_do_not_register_a_connection_or_change_the_default(): void
    {
        $database = $this->configuration(['INTRADAY_VOLUME_DB_CONNECTION' => 'default']);
        $this->assertArrayNotHasKey('intraday_worker', $database['connections']);
        $this->assertSame(DB::connection(), IntradayVolumeStore::connection());
        $this->assertSame(DB::connection(), (new IntradayOptionVolume)->getConnection());
        $this->assertSame('existing-key', IntradayVolumeStore::cacheKey('existing-key'));
    }

    public function test_worker_settings_are_independent_of_main_url_socket_and_credentials(): void
    {
        $database = $this->configuration();
        $this->assertSame('mysql', $database['default']);
        $worker = $database['connections']['intraday_worker'];
        $this->assertSame('mysql', $worker['driver']);
        $this->assertSame('10.1.2.3', $worker['host']);
        $this->assertSame('3310', $worker['port']);
        $this->assertSame(2, $worker['read_timeout']);
        $this->assertArrayNotHasKey('read_timeout', $database['connections']['mysql']);
        $this->assertSame('volume_test', $worker['database']);
        $this->assertSame('volume_fixture', $worker['username']);
        $this->assertNotSame($database['connections']['mysql']['password'], $worker['password']);
        $this->assertArrayNotHasKey('url', $worker);
        $this->assertArrayNotHasKey('unix_socket', $worker);
        $this->assertSame([], $worker['options']);
        $this->assertSame('+00:00', $worker['timezone']);
    }

    public function test_invalid_cached_selector_cannot_resolve_the_default(): void
    {
        config(['database.intraday_volume_connection' => '']);
        $this->expectException(RuntimeException::class);
        IntradayVolumeStore::connection();
    }

    public function test_missing_worker_connection_cannot_fall_back_to_web(): void
    {
        config(['database.intraday_volume_connection' => 'intraday_worker']);
        $this->expectException(RuntimeException::class);
        (new IntradayOptionVolume)->getConnection();
    }

    public function test_missing_worker_table_cannot_use_the_web_copy(): void
    {
        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:'];
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => $sqlite,
            'database.connections.intraday_worker' => $sqlite,
            'database.intraday_volume_connection' => 'intraday_worker',
        ]);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE intraday_option_volumes (id INTEGER PRIMARY KEY)');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing on intraday_worker');
        IntradayVolumeStore::hasTable();
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_opt_in_is_refused_only_when_accessing_volumes(string $key, string $value): void
    {
        $database = $this->configuration([$key => $value]);
        $this->assertArrayNotHasKey('intraday_worker', $database['connections']);
        config(['database.intraday_volume_connection' => $database['intraday_volume_connection']]);
        $this->assertSame('healthy:invalid', IntradayVolumeStore::cacheKey('healthy'));
        $this->expectException(RuntimeException::class);
        IntradayVolumeStore::connection();
    }

    public static function invalidSettings(): array
    {
        return [
            ['DB_CONNECTION', 'intraday_worker'],
            ['INTRADAY_VOLUME_DB_CONNECTION', ''],
            ['INTRADAY_VOLUME_DB_CONNECTION', 'false'],
            ['INTRADAY_VOLUME_DB_CONNECTION', 'null'],
            ['INTRADAY_VOLUME_DB_CONNECTION', 'mysql'],
            ['INTRADAY_VOLUME_DB_CONNECTION', 'intraday_wroker'],
            ['INTRADAY_VOLUME_DB_HOST', ''],
            ['INTRADAY_VOLUME_DB_HOST', '8.8.8.8'],
            ['INTRADAY_VOLUME_DB_HOST', '172.32.1.3'],
            ['INTRADAY_VOLUME_DB_PORT', ''],
            ['INTRADAY_VOLUME_DB_PORT', '0'],
            ['INTRADAY_VOLUME_DB_PORT', '65536'],
            ['INTRADAY_VOLUME_DB_READ_TIMEOUT', ''],
            ['INTRADAY_VOLUME_DB_READ_TIMEOUT', 'null'],
            ['INTRADAY_VOLUME_DB_READ_TIMEOUT', 'true'],
            ['INTRADAY_VOLUME_DB_READ_TIMEOUT', '0'],
            ['INTRADAY_VOLUME_DB_READ_TIMEOUT', '-1'],
            ['INTRADAY_VOLUME_DB_READ_TIMEOUT', '2.5'],
            ['INTRADAY_VOLUME_DB_READ_TIMEOUT', '31'],
            ['INTRADAY_VOLUME_DB_DATABASE', ''],
            ['INTRADAY_VOLUME_DB_DATABASE', 'url_main_test'],
            ['INTRADAY_VOLUME_DB_DATABASE', 'volume_test;host=localhost'],
            ['INTRADAY_VOLUME_DB_USERNAME', ' '],
            ['INTRADAY_VOLUME_DB_USERNAME', 'ROOT'],
            ['INTRADAY_VOLUME_DB_PASSWORD', ''],
            ['INTRADAY_VOLUME_DB_PASSWORD', 'null'],
            ['INTRADAY_VOLUME_DB_SSL_CA', 'missing-test-ca.pem'],
        ];
    }

    private function configuration(array $overrides = []): array
    {
        $values = $overrides + [
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => 'mysql://127.0.0.1:3333/url_main_test',
            'DB_PASSWORD' => bin2hex(random_bytes(16)),
            'DB_SOCKET' => '/fixture/main.sock',
            'MYSQL_ATTR_SSL_CA' => '/fixture/main.pem',
            'INTRADAY_VOLUME_DB_CONNECTION' => 'intraday_worker',
            'INTRADAY_VOLUME_DB_HOST' => '10.1.2.3',
            'INTRADAY_VOLUME_DB_PORT' => '3310',
            'INTRADAY_VOLUME_DB_READ_TIMEOUT' => '2',
            'INTRADAY_VOLUME_DB_DATABASE' => 'volume_test',
            'INTRADAY_VOLUME_DB_USERNAME' => 'volume_fixture',
            'INTRADAY_VOLUME_DB_PASSWORD' => bin2hex(random_bytes(16)),
            'INTRADAY_VOLUME_DB_SSL_CA' => 'null',
        ];
        $server = $_SERVER;
        $env = $_ENV;
        try {
            $_SERVER = $values + $_SERVER;
            $_ENV = $values + $_ENV;

            return require config_path('database.php');
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
        }
    }
}
