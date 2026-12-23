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
use PDOException;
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
        $this->assertSame($original, ini_get('mysqlnd.net_read_timeout'));
        $this->assertSame(0, (int) DB::scalar('SELECT SLEEP(2.2)'));
        $this->assertSame(1, (int) $worker->scalar('SELECT 1'));
        $this->assertSame($original, ini_get('mysqlnd.net_read_timeout'));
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
