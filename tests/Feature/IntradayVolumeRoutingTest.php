<?php

namespace Tests\Feature;

use App\Http\Controllers\IntradayController;
use App\Http\Controllers\IntradayVolatilityController;
use App\Models\IntradayOptionVolume;
use App\Services\IntradayOptionVolumeIngestor;
use App\Support\IntradayCompositeCache;
use App\Support\Regression\MarketDataBaseline;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use Tests\MySqlTestCase;

class IntradayVolumeRoutingTest extends MySqlTestCase
{
    use RefreshDatabase;

    protected array $connectionsToTransact = ['intraday_worker'];

    protected function beforeRefreshingDatabase(): void
    {
        // Migrate the guarded disposable MySQL fixture, then use it as the
        // worker. No environment-provided worker connection is ever opened.
        config(['database.connections.intraday_worker' => config('database.connections.mysql')]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-22 16:00:00', 'UTC'));
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'database.intraday_volume_connection' => 'intraday_worker',
            'intraday_ingestion.bulk_enabled' => true,
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
    }

    public function test_both_writers_and_model_use_mysql_and_only_the_worker_transaction_wraps_the_upsert(): void
    {
        $writer = new IntradayOptionVolumeIngestor;
        $capture = now()->subMinutes(2);
        $worker = DB::connection('intraday_worker');
        $transactions = [];
        $worker->beforeExecuting(static function (string $sql) use ($worker, &$transactions): void {
            if (str_contains($sql, 'on duplicate key update')) {
                $transactions[] = [$worker->transactionLevel(), DB::transactionLevel()];
            }
        });
        $writer->ingestMany([$this->contract()], 'bulk', $capture);
        $this->assertSame([[2, 0]], $transactions); // The test owns the outer worker transaction.
        $original = IntradayOptionVolume::sole();
        $this->assertSame($worker, $original->getConnection());
        config(['intraday_ingestion.bulk_enabled' => false]);
        $writer->ingestMany([$this->contract()], 'legacy', $capture);
        $this->assertSame('legacy', $original->refresh()->request_id);
        $this->assertSame($original->id, $writer->ingest($this->contract(), 'single', $capture)->id);
        $this->assertSame('single', $worker->table('intraday_option_volumes')->sole()->request_id);
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('intraday_option_volumes'));
    }

    public function test_controller_volatility_index_and_baseline_ignore_the_web_schema_and_warm_cache(): void
    {
        (new IntradayOptionVolumeIngestor)->ingestMany([$this->contract()], 'worker', now()->subMinutes(2));
        $request = Request::create('/api/intraday/volatility', 'GET', ['symbol' => 'SPY']);
        $worker = DB::connection('intraday_worker');
        Cache::put('intraday-volatility:v1:'.hash('sha256', json_encode(['SPY', null, null])), ['status' => 'web']);
        Cache::put('intraday-volatility:index:'.hash('sha256', $worker->getDatabaseName()), 'web_only_index');
        Cache::put('intraday:ivByStrike:SPY:'.now()->format('YmdHi'), ['600' => 0.99]);
        $data = app(IntradayVolatilityController::class)->show($request)->getData(true);
        $this->assertSame('recorded', $data['status']);
        $this->assertSame('2026-12-22', $data['session']);
        $iv = (new ReflectionMethod(IntradayController::class, 'latestIvByStrike'))->invoke(app(IntradayController::class), 'SPY');
        $this->assertSame([0.25], array_values($iv));
        DB::statement('CREATE TABLE option_expirations (symbol TEXT, expiration_date TEXT)');
        DB::table('option_expirations')->insert(['symbol' => 'SPY', 'expiration_date' => '2026-12-24']);
        $baseline = (new MarketDataBaseline)->capture(['SPY'], '2026-12-22');
        $this->assertSame(12, $baseline['tables']['intraday_option_volumes']['sums']['volume']);
        $this->assertSame(1, $baseline['tables']['option_expirations']['row_count']);

        $repriced = IntradayCompositeCache::repricedKey('SPY', '2026-12-22');
        $this->assertNotSame('intraday:strikesComposite:SPY:2026-12-22', IntradayCompositeCache::key('SPY', '2026-12-22'));
        Cache::put('intraday:repricedGex:SPY:2026-12-22', 'web');
        Cache::put($repriced, 'worker');
        IntradayCompositeCache::markPublished('SPY', '2026-12-22');
        $this->assertFalse(Cache::has($repriced));
        $this->assertSame('web', Cache::get('intraday:repricedGex:SPY:2026-12-22'));
    }

    public function test_regular_prune_on_wednesday_keeps_tuesday_and_exact_cutoff_and_never_deletes_from_web(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 03:00:00', 'America/New_York')->utc());
        $writer = new IntradayOptionVolumeIngestor;
        $writer->ingest($this->contract(), 'expired', now()->subDay()->subSecond());
        $writer->ingest($this->contract(), 'boundary', now()->subDay());
        $writer->ingest($this->contract(), 'tuesday', Carbon::parse('2026-12-22 16:00:00', 'UTC'));
        $writer->ingest($this->contract(), 'older', now()->subDays(2));
        DB::statement('CREATE TABLE intraday_option_volumes (id INTEGER PRIMARY KEY, captured_at TEXT)');
        DB::table('intraday_option_volumes')->insert(['id' => 1, 'captured_at' => '2026-12-20 00:00:00']);
        Log::spy();
        $this->artisan('intraday:prune-option-volumes --sleep-ms=0')->expectsOutput('Deleted 2 rows total.')->assertSuccessful();
        $this->artisan('intraday:prune-option-volumes --sleep-ms=0')->expectsOutput('Deleted 0 rows total.')->assertSuccessful();
        foreach ([2, 0] as $count) {
            Log::shouldHaveReceived('info')->with('intraday.volume_prune.completed', [
                'target' => 'intraday_worker', 'cutoff_utc' => '2026-12-22T08:00:00+00:00', 'affected_rows' => $count,
            ])->once();
        }
        $this->assertSame(['boundary', 'tuesday'], IntradayOptionVolume::orderBy('id')->pluck('request_id')->all());
        $this->assertSame(1, DB::table('intraday_option_volumes')->count());
    }

    public function test_one_row_temporary_table_check_stays_in_the_selected_mysql_session(): void
    {
        $sessions = [];
        DB::listen(static function (QueryExecuted $query) use (&$sessions): void {
            if (str_contains($query->sql, 'gex_intraday_bench_')) {
                $sessions[] = $query->connectionName;
            }
        });
        $this->assertSame(0, Artisan::call('intraday:benchmark-writes', ['--rows' => 1, '--json' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['matches']);
        $this->assertSame(1, $report['phases']['insert']['bulk']['queries']);
        $this->assertSame(['intraday_worker'], array_unique($sessions));
        $this->assertSame(0, IntradayOptionVolume::count());
    }

    private function contract(): array
    {
        return [
            'underlying_asset' => ['ticker' => 'SPY'],
            'details' => [
                'ticker' => 'O:SPY261224C00600000', 'contract_type' => 'call',
                'expiration_date' => '2026-12-24', 'strike_price' => 600,
            ],
            'day' => ['volume' => 12],
            'implied_volatility' => 0.25,
            'greeks' => ['delta' => 0.5],
        ];
    }
}
