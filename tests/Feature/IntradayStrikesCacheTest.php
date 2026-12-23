<?php

namespace Tests\Feature;

use App\Support\IntradayCompositeCache;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;
use Tests\Support\MarketDataScenario;

class IntradayStrikesCacheTest extends MySqlTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(MarketDataScenario::NOW, 'America/New_York'));
        Cache::flush();
        $scenario = MarketDataScenario::seed();
        // Keep access valid while the cache test advances through the weekend.
        $scenario['user']->forceFill(['trial_ends_at' => now()->addWeeks(2)])->save();
        $this->actingAs($scenario['user']);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_deploy_preserves_a_warm_legacy_payload_without_a_blocking_rebuild(): void
    {
        $cacheKey = $this->cacheKey();
        $legacy = [
            'open' => false,
            'asof' => '2026-03-18 20:55:00',
            'stale_seconds' => 300,
            'totals' => [
                'call_vol' => 123,
                'put_vol' => 456,
                'pcr_vol' => 3.707,
                'premium' => 789,
            ],
            'items' => [['strike' => 100]],
        ];
        Cache::put($cacheKey, $legacy, 90);

        $response = $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk();

        $this->assertSame($legacy, $response->json());
        $this->assertSame($legacy, Cache::get($cacheKey));
        $this->assertSame(
            now()->getTimestamp(),
            Cache::get(IntradayCompositeCache::createdKey($cacheKey))
        );
    }

    public function test_failed_iv_preserves_strike_totals_and_never_replaces_a_healthy_cache(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-18 15:00:00', 'America/New_York'));
        config([
            'database.intraday_volume_connection' => 'intraday_worker',
            'database.connections.intraday_worker' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        $key = $this->cacheKey();
        $repriced = IntradayCompositeCache::repricedKey('SPY', MarketDataScenario::DATE);
        $url = '/api/intraday/strikes?symbol=SPY';
        $this->getJson($url)->assertOk()->assertJsonPath('iv_status', 'unavailable')
            ->assertJsonPath('totals.call_vol', 100)->assertJsonStructure(['items' => [['net_gex_live', 'net_gex_delta']]]);
        $this->getJson('/api/intraday/repriced-gex-by-strike?symbol=SPY')
            ->assertOk()->assertJsonPath('iv_status', 'unavailable')->assertJsonStructure(['items']);
        $this->assertFalse(Cache::has($key));
        $this->assertFalse(Cache::has(IntradayCompositeCache::createdKey($key)));
        $this->assertFalse(Cache::has($repriced));

        $healthy = ['asof' => '2026-03-18 18:50:00', 'totals' => ['call_vol' => 77], 'items' => []];
        Cache::put($key, $healthy, 3600);
        Cache::put(IntradayCompositeCache::createdKey($key), 0, 3600);
        $this->getJson($url)->assertOk()->assertJsonPath('totals.call_vol', 77);
        $this->assertSame($healthy, Cache::get($key));
        $this->assertSame(0, Cache::get(IntradayCompositeCache::createdKey($key)));

        DB::connection('intraday_worker')->statement('CREATE TABLE intraday_option_volumes (symbol TEXT, strike_price REAL, captured_at TEXT, implied_volatility REAL)');
        Carbon::setTestNow(now()->addSeconds(6));
        $this->getJson($url)->assertOk()->assertJsonPath('totals.call_vol', 77);
        $this->assertSame(100, Cache::get($key)['totals']['call_vol']);
        $this->assertArrayNotHasKey('iv_status', Cache::get($key));
    }

    public function test_market_hours_serves_stale_immediately_and_only_the_lock_owner_refreshes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-18 15:00:00', 'America/New_York'));
        Cache::flush();

        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 100);

        $this->setSpyCallVolumePerStrike(100);
        Carbon::setTestNow(Carbon::parse('2026-03-18 15:01:31', 'America/New_York'));

        $cacheKey = $this->cacheKey();
        $refreshLock = Cache::lock(
            "illuminate:cache:flexible:lock:{$cacheKey}",
            300
        );
        $this->assertTrue($refreshLock->get());

        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 100);
        $this->assertSame(100, Cache::get($cacheKey)['totals']['call_vol']);

        $refreshLock->release();

        // The stale response is returned before Laravel executes the deferred
        // rebuild during response termination.
        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 100);
        $this->assertSame(200, Cache::get($cacheKey)['totals']['call_vol']);

        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 200);
    }

    public function test_outage_bounds_cold_and_deferred_rebuilds_without_resetting_the_snapshot_age(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-18 15:00:00', 'America/New_York'));
        config([
            'database.intraday_volume_connection' => 'intraday_worker',
            'database.connections.intraday_worker' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        $key = $this->cacheKey();
        $url = '/api/intraday/strikes?symbol=SPY';
        DB::table('option_live_counters')->where('symbol', 'SPY')->update(['asof' => '2026-03-18 18:50:00']);
        $builds = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$builds): void {
            if (str_contains($sql, 'SUM(volume) as vol')) {
                $builds++;
            }
        });

        $cold = $this->getJson($url)->assertOk()->assertJsonPath('iv_status', 'unavailable');
        $this->assertTrue($cold->headers->hasCacheControlDirective('no-store'));
        Carbon::setTestNow(now()->addSeconds(2));
        $again = $this->getJson($url)->assertOk()->assertJsonPath('iv_status', 'unavailable');
        $this->assertTrue($again->headers->hasCacheControlDirective('no-store'));
        $this->assertSame(1, $builds);
        $this->assertFalse(Cache::has($key));
        $this->assertFalse(Cache::has(IntradayCompositeCache::createdKey($key)));

        IntradayCompositeCache::markPublished('SPY', MarketDataScenario::DATE);
        $this->setSpyCallVolumePerStrike(100);
        $this->getJson($url)->assertOk()->assertJsonPath('totals.call_vol', 200);
        $this->assertSame(2, $builds);
        $worker = DB::connection('intraday_worker');
        $create = 'CREATE TABLE intraday_option_volumes (symbol TEXT, strike_price REAL, captured_at TEXT, implied_volatility REAL)';
        $worker->statement($create);
        Carbon::setTestNow(now()->addSeconds(6));
        $this->getJson($url)->assertOk()->assertJsonMissingPath('iv_status');
        $this->assertSame(3, $builds);
        $healthy = Cache::get($key);
        $created = Cache::get(IntradayCompositeCache::createdKey($key));
        DB::purge('intraday_worker');
        $this->setSpyCallVolumePerStrike(150);
        Carbon::setTestNow(now()->addSeconds(91));
        $stale = $this->getJson($url)->assertOk()->assertJsonPath('totals.call_vol', 200);
        $this->assertSame(4, $builds);
        Carbon::setTestNow(now()->addSeconds(7));
        $this->getJson($url)->assertOk()->assertJsonPath('totals.call_vol', 200)
            ->assertJsonPath('stale_seconds', $stale->json('stale_seconds') + 7);
        $this->assertSame(4, $builds);
        $this->assertSame($healthy, Cache::get($key));
        $this->assertSame($created, Cache::get(IntradayCompositeCache::createdKey($key)));

        DB::connection('intraday_worker')->statement($create);
        Carbon::setTestNow(now()->addSeconds(84));
        $this->getJson($url)->assertOk()->assertJsonPath('totals.call_vol', 200);
        $this->getJson($url)->assertOk()->assertJsonPath('totals.call_vol', 300);
        $this->assertSame(5, $builds);
    }

    public function test_publication_clears_both_degraded_repriced_and_stale_composite_holds(): void
    {
        config(['database.intraday_volume_connection' => 'intraday_worker',
            'database.connections.intraday_worker' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $repriced = IntradayCompositeCache::repricedKey('SPY', MarketDataScenario::DATE);
        $key = $this->cacheKey();
        $bad = ['items' => [], 'iv_status' => 'unavailable'];
        $good = ['items' => [['strike' => 100]], 'asof' => '2026-03-18 20:55:00'];
        $this->assertSame($bad, IntradayCompositeCache::remember($repriced, 90, fn () => $bad));
        $this->assertSame($bad, IntradayCompositeCache::remember($repriced, 90, fn () => $this->fail('Repriced outage rebuilt twice')));
        $this->assertFalse(Cache::has($repriced));
        Cache::put($key, $good, 3600);
        Cache::put(IntradayCompositeCache::createdKey($key), 0, 3600);
        $this->assertSame($good, IntradayCompositeCache::remember($key, [90, 3600], fn () => $bad));
        app(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
        IntradayCompositeCache::markPublished('SPY', MarketDataScenario::DATE);
        $this->assertSame($good, IntradayCompositeCache::remember($repriced, 90, fn () => $good));
        $new = ['items' => [['strike' => 200]], 'asof' => '2026-03-18 20:56:00'];
        $this->assertSame($good, IntradayCompositeCache::remember($key, [90, 3600], fn () => $new));
        app(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
        $this->assertSame($new, Cache::get($key));
    }

    public function test_closed_market_payload_stays_fresh_for_fifteen_minutes_then_refreshes_deferred(): void
    {
        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 100);

        $this->setSpyCallVolumePerStrike(100);
        Carbon::setTestNow(Carbon::parse(MarketDataScenario::NOW, 'America/New_York')->addMinutes(5));

        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 100);
        $this->assertSame(100, Cache::get($this->cacheKey())['totals']['call_vol']);

        Carbon::setTestNow(
            Carbon::parse(MarketDataScenario::NOW, 'America/New_York')->addSeconds(901)
        );

        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 100);
        $this->assertSame(200, Cache::get($this->cacheKey())['totals']['call_vol']);

        $this->setSpyCallVolumePerStrike(150);
        Carbon::setTestNow(Carbon::parse('2026-03-23 08:00:00', 'America/New_York'));

        $refreshLock = Cache::lock(
            "illuminate:cache:flexible:lock:{$this->cacheKey()}",
            300
        );
        $this->assertTrue($refreshLock->get());

        // The seven-day stale window bridges a weekend, so Monday pre-open
        // still serves the last completed payload instead of cold rebuilding.
        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 200);

        $refreshLock->release();
    }

    public function test_eod_only_response_is_not_cached_and_new_live_rows_are_visible_next_poll(): void
    {
        DB::table('option_live_counters')
            ->where('symbol', 'SPY')
            ->delete();

        $first = $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('asof', null)
            ->json();

        $this->assertNotEmpty($first['items']);
        $this->assertFalse(Cache::has($this->cacheKey()));
        $this->assertFalse(Cache::has(
            IntradayCompositeCache::createdKey($this->cacheKey())
        ));

        DB::table('option_live_counters')->insert([
            'symbol' => 'SPY',
            'trade_date' => MarketDataScenario::DATE,
            'exp_date' => MarketDataScenario::expirationDates()[0],
            'strike' => 100,
            'option_type' => 'call',
            'volume' => 77,
            'premium_usd' => 1234.0,
            'asof' => '2026-03-18 21:00:00',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $this->getJson('/api/intraday/strikes?symbol=SPY')
            ->assertOk()
            ->assertJsonPath('totals.call_vol', 77)
            ->assertJsonPath('asof', '2026-03-18 21:00:00');

        $this->assertTrue(Cache::has($this->cacheKey()));
    }

    public function test_successful_publication_marks_a_complete_payload_stale_without_deleting_it(): void
    {
        $cacheKey = $this->cacheKey();
        $payload = ['asof' => '2026-03-18 20:55:00', 'items' => [['strike' => 100]]];
        Cache::put($cacheKey, $payload, 3600);
        Cache::put(IntradayCompositeCache::createdKey($cacheKey), now()->timestamp, 3600);
        Cache::put(
            'intraday:resolvedTradeDate:SPY:'.MarketDataScenario::DATE,
            MarketDataScenario::DATE,
            3600
        );
        Cache::put(
            'intraday:repricedGex:SPY:'.MarketDataScenario::DATE,
            ['items' => [['strike' => 100]]],
            3600
        );

        IntradayCompositeCache::markPublished('SPY', MarketDataScenario::DATE);

        $this->assertSame($payload, Cache::get($cacheKey));
        $this->assertSame(0, Cache::get(IntradayCompositeCache::createdKey($cacheKey)));
        $this->assertFalse(Cache::has(
            'intraday:resolvedTradeDate:SPY:'.MarketDataScenario::DATE
        ));
        $this->assertFalse(Cache::has(
            'intraday:repricedGex:SPY:'.MarketDataScenario::DATE
        ));
    }

    private function cacheKey(): string
    {
        return IntradayCompositeCache::key('SPY', MarketDataScenario::DATE);
    }

    private function setSpyCallVolumePerStrike(int $volume): void
    {
        DB::table('option_live_counters')
            ->where('symbol', 'SPY')
            ->where('trade_date', MarketDataScenario::DATE)
            ->whereNotNull('strike')
            ->where('option_type', 'call')
            ->update([
                'volume' => $volume,
                'updated_at' => now('UTC'),
            ]);
    }
}
