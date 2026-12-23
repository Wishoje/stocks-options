<?php

namespace Tests\Feature;

use App\Http\Controllers\IntradayVolatilityController;
use App\Services\IntradayOptionVolumeIngestor;
use App\Support\IntradayVolumeStore;
use App\Support\IntradayWorkerConnector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use PDOStatement;
use Tests\MySqlTestCase;

class IntradayWorkerConnectionTest extends MySqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Bind the production connector to a second session on the guarded
        // MySQL fixture. No deployed worker credentials or tables are used.
        config([
            'database.intraday_volume_connection' => 'intraday_worker',
            'database.connections.intraday_worker' => config('database.connections.mysql'),
            'cache.default' => 'array',
        ]);
        DB::extend('intraday_worker', [IntradayWorkerConnector::class, 'make']);
        DB::connection()->beforeExecuting(function (string $sql): void {
            $this->assertStringNotContainsString('intraday_option_volumes', $sql);
        });
    }

    public function test_established_read_timeout_bounds_the_retry_and_leaves_main_and_ini_alone(): void
    {
        $original = ini_get('mysqlnd.net_read_timeout');
        $worker = IntradayVolumeStore::connection();
        $first = $worker->getPdo();
        $this->assertSame($original, ini_get('mysqlnd.net_read_timeout'));
        $started = hrtime(true);
        $result = IntradayVolumeStore::rememberRead('blocked', 120, fn () => $worker->select('SELECT SLEEP(7)'));
        $seconds = (hrtime(true) - $started) / 1e9;
        $this->assertNull($result);
        $this->assertFalse(Cache::has('blocked'));
        $this->assertNotSame($first, $worker->getRawPdo());
        $this->assertGreaterThanOrEqual(3.5, $seconds);
        $this->assertLessThan(6.5, $seconds);
        $this->assertNull(IntradayVolumeStore::rememberRead('blocked', 120, fn () => $this->fail('Retry was not throttled')));
        $this->assertSame([1], IntradayVolumeStore::rememberRead('other', 120, fn () => [(int) $worker->scalar('SELECT 1')]));
        $this->travel(6)->seconds();
        $this->assertSame([2], IntradayVolumeStore::rememberRead('blocked', 120, fn () => [2]));
        $this->assertSame($original, ini_get('mysqlnd.net_read_timeout'));
        $this->assertSame(0, (int) DB::scalar('SELECT SLEEP(2.2)'));
        $this->assertSame(1, (int) $worker->scalar('SELECT 1'));
        $this->assertSame($original, ini_get('mysqlnd.net_read_timeout'));
    }

    public function test_local_worker_completes_a_read_longer_than_the_web_timeout_without_reconnecting(): void
    {
        config(['database.connections.intraday_worker.read_timeout' => 30]);
        $before = ini_get('mysqlnd.net_read_timeout');
        $worker = IntradayVolumeStore::connection();
        $pdo = $worker->getPdo();
        $this->assertSame($before, ini_get('mysqlnd.net_read_timeout'));
        $started = hrtime(true);
        $this->assertSame(0, (int) $worker->scalar('SELECT SLEEP(2.5)'));
        $this->assertGreaterThan(2, (hrtime(true) - $started) / 1e9);
        $this->assertSame($pdo, $worker->getRawPdo());
        $this->assertSame($before, ini_get('mysqlnd.net_read_timeout'));
    }

    public function test_prune_does_not_replay_a_delete_after_a_lost_acknowledgement_or_log_success(): void
    {
        $worker = IntradayVolumeStore::connection();
        $worker->statement('CREATE TEMPORARY TABLE intraday_option_volumes (id INT PRIMARY KEY, captured_at TIMESTAMP) ENGINE=InnoDB');
        $worker->table('intraday_option_volumes')->insert(['id' => 1, 'captured_at' => now()->subDays(2)]);
        $worker->getPdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [LostDeleteAcknowledgement::class]);
        $worker->setReconnector(fn () => $this->fail('A lost DELETE acknowledgement must not trigger a reconnect and replay.'));
        Log::spy();
        try {
            Artisan::call('intraday:prune-option-volumes');
            $this->fail('The ambiguous delete must fail the prune.');
        } catch (PDOException $error) {
            $this->assertStringContainsString('MySQL server has gone away', $error->getMessage());
        }
        $this->assertSame(1, $worker->table('intraday_option_volumes')->count());
        Log::shouldNotHaveReceived('info', ['intraday.volume_prune.completed', \Mockery::any()]);
    }

    public function test_bad_login_degrades_optional_reads_but_both_writers_and_prune_fail_closed(): void
    {
        $original = ini_get('mysqlnd.net_read_timeout');
        config(['database.connections.intraday_worker.username' => 'fixture_'.bin2hex(random_bytes(8))]);
        $request = Request::create('/api/intraday/volatility', 'GET', ['symbol' => 'SPY']);
        $response = app(IntradayVolatilityController::class)->show($request);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('unavailable', $response->getData(true)['status']);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertNull(IntradayVolumeStore::rememberRead('unrelated', 60, fn () => $this->fail('Login failures should back off across keys')));
        $this->assertSame($original, ini_get('mysqlnd.net_read_timeout'));

        $contract = [
            'underlying_asset' => ['ticker' => 'SPY'],
            'details' => ['ticker' => 'FIXTURE', 'contract_type' => 'call',
                'expiration_date' => '2026-12-24', 'strike_price' => 600],
        ];
        $writer = new IntradayOptionVolumeIngestor;
        foreach ([
            fn () => $writer->ingestMany([$contract], 'bulk', now()),
            fn () => $writer->ingest($contract, 'single', now()),
            fn () => Artisan::call('intraday:prune-option-volumes'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A failed login must stop this operation.');
            } catch (PDOException $error) {
                $this->assertSame(1045, $error->errorInfo[1]);
            }
            $this->assertSame($original, ini_get('mysqlnd.net_read_timeout'));
        }
    }
}

/** Lose only the reply, after MySQL executed the statement on the test session. */
final class LostDeleteAcknowledgement extends PDOStatement
{
    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        if (str_starts_with(strtolower($this->queryString), 'delete ')) {
            throw new PDOException('MySQL server has gone away');
        }

        return $result;
    }
}
