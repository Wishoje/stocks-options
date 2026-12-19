<?php

namespace Tests\Feature;

use App\Exceptions\ProviderDeferred;
use App\Models\WallObservation;
use App\Services\WallInteractionService;
use App\Services\WallWatchlistService;
use App\Support\PolygonClient;
use App\Support\ProviderConcurrencyLimiter;
use App\Support\WallIntelligence\IntradayWallModel;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WallInteractionCollectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'services.massive.key' => 'test-key', 'services.massive.mode' => 'header',
            'services.massive.concurrency.enabled' => false, 'provider_backpressure.enabled' => true]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_09_25_080000_create_wall_observations_table.php'))->up();
        (require database_path('migrations/2026_09_30_120000_index_intraday_wall_sessions.php'))->up();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-09-30T14:31:00Z'));
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    private function observation(
        string $timeframe = '7d',
        string $symbol = 'SPY',
        string $observedAt = '14:00:00',
        array $changes = [],
    ): array {
        $payload = ['scope' => ['symbol' => $symbol, 'session' => '2026-09-30', 'timeframe' => $timeframe],
            'observed_at' => '2026-09-30T'.$observedAt.'Z', 'scope_key' => $timeframe, 'basis_key' => 'basis',
            'provenance' => ['quote_source' => 'test'], 'walls' => ['put' => [['strike' => 100]], 'call' => [['strike' => 110]]]];
        $payload = array_replace_recursive($payload, $changes);
        $json = json_encode($payload);
        WallObservation::insert(['content_hash' => hash('sha256', $json), 'scope_key' => hash('sha256', $timeframe),
            'symbol' => $symbol, 'dataset' => 'intraday_capture', 'schema_version' => IntradayWallModel::SCHEMA,
            'model_version' => IntradayWallModel::MODEL, 'observation_kind' => 'model_observation',
            'analysis_session' => '2026-09-30', 'source_date' => '2026-09-29', 'observed_at' => '2026-09-30 '.$observedAt,
            'captured_at' => $this->now(), 'recorded_at' => $this->now(), 'quality_state' => 'modeled',
            'payload_bytes' => strlen($json), 'payload_json' => $json, 'historical_outcome_eligible' => false]);

        return $payload;
    }

    private function provider(array $replace = []): array
    {
        return array_replace(['status' => 'OK', 'ticker' => 'SPY', 'adjusted' => false, 'results' => [
            ['t' => strtotime('2026-09-30T14:00:00Z') * 1000, 'o' => 100.5, 'h' => 100.6, 'l' => 100.4, 'c' => 100.5],
            ['t' => strtotime('2026-09-30T14:05:00Z') * 1000, 'o' => 100.5, 'h' => 100.6, 'l' => 99.7, 'c' => 99.8],
            ['t' => strtotime('2026-09-30T14:10:00Z') * 1000, 'o' => 99.8, 'h' => 99.9, 'l' => 99.6, 'c' => 99.7],
            ['t' => strtotime('2026-09-30T14:15:00Z') * 1000, 'o' => 99.7, 'h' => 99.8, 'l' => 99.5, 'c' => 99.6],
        ]], $replace);
    }

    public function test_one_request_serves_the_live_scope_and_keeps_only_completed_delayed_bars(): void
    {
        $observation = $this->observation();
        $this->observation('14d');
        Http::fake(['*' => Http::response($this->provider())]);
        $service = app(WallInteractionService::class);
        $result = $service->collect('SPY', '2026-09-30', $this->now());
        $this->assertSame('recorded', $result['status']);
        $this->assertSame(3, $result['bars']); // 10:15 bar closes after the delayed cutoff.
        $this->assertSame(1, $result['scopes']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/range/5/minute/2026-09-30/2026-09-30')
            && $request['adjusted'] === 'false' && $request['limit'] === 5000);
        $this->assertSame(1, WallObservation::where('dataset', 'intraday_price_bars')->count());
        $this->assertSame(1, WallObservation::where('dataset', 'wall_interactions')->count());
        $before = WallObservation::count();
        $observation['evidence_hash'] = WallObservation::where('dataset', 'intraday_capture')->first()->content_hash;
        $read = $service->read('SPY', '2026-09-30', '7d', [$observation]);
        $this->assertSame('acceptance_below', $read['current']['put']['status']);
        $this->assertNotNull($read['price_evidence_hash']);
        $this->assertSame('wall-setups.v1', $read['setups']['schema_version']);
        $this->assertSame('conditional-walls.v1', $read['setups']['rule_version']);
        $this->assertFalse($read['setups']['actionable']);
        $this->assertSame('wall-next-condition.v1', $read['setups']['current']['put']['next_condition']['version']);
        $this->assertSame('wall-setup-reviews.v1', $read['setup_reviews']['schema_version']);
        $this->assertNull($read['setup_reviews']['win_rate']);
        $stored = json_decode(WallObservation::where('dataset', 'wall_interactions')->first()->payload_json, true);
        $this->assertSame('wall-setups.v1', $stored['setups']['schema_version']);
        $this->assertIsArray($stored['setups']['review_seeds']);
        $this->assertSame('wall-interaction-checkpoint.v1', $stored['storage']['schema_version']);
        $this->assertSame([WallObservation::where('dataset', 'intraday_capture')->first()->content_hash], $stored['storage']['source_observation_hashes']);
        $this->assertArrayNotHasKey('bars', $stored);
        $this->assertArrayNotHasKey('readings', $stored);
        $this->assertArrayNotHasKey('readings', $stored['setups']);
        $this->assertCount(3, $read['bars']);
        $this->assertNotEmpty($read['readings']);
        $this->assertNotEmpty($read['setups']['readings']);
        $this->assertSame($read['current'], $stored['current']);
        $this->assertSame($read['setups']['current'], $stored['setups']['current']);
        $this->assertSame($before, WallObservation::count());
        $this->assertSame('recently_checked', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        Http::assertSentCount(1);
    }

    public function test_review_refresh_reuses_saved_evidence_without_new_provider_requests_or_raw_rewrites(): void
    {
        $this->observation();
        Http::fake(['*' => Http::response($this->provider())]);
        $service = app(WallInteractionService::class);
        $service->collect('SPY', '2026-09-30', $this->now());
        $original = WallObservation::where('dataset', 'wall_interactions')->first();
        $raw = WallObservation::whereIn('dataset', ['intraday_price_bars', 'intraday_capture'])->pluck('payload_json', 'content_hash')->all();
        $this->travel(1)->minutes();
        $this->assertSame('recorded', $service->refreshReviewsFromRecorded('SPY', '2026-09-30')['status']);
        Http::assertSentCount(1);
        $this->assertSame($raw, WallObservation::whereIn('dataset', ['intraday_price_bars', 'intraday_capture'])->pluck('payload_json', 'content_hash')->all());
        $this->assertSame($original->payload_json, $original->fresh()->payload_json);
        $latest = json_decode(WallObservation::where('dataset', 'wall_interactions')->latest('id')->first()->payload_json, true);
        $this->assertSame(\App\Support\WallIntelligence\WallSetupOutcomeEvaluator::VERSION, $latest['setup_lifecycle']['review_rule_version']);
        $this->assertArrayNotHasKey('bars', $latest);
        $this->assertSame('waiting_for_walls', $service->refreshReviewsFromRecorded('QQQ', '2026-09-30')['status']);
        $this->artisan('walls:refresh-reviews', ['--symbol' => ['SPY'], '--session' => '2026-09-30'])->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_a_late_close_reaches_the_watchlist_on_the_next_minute_check(): void
    {
        DB::statement('CREATE TABLE watchlists (user_id INTEGER, symbol TEXT)');
        DB::table('watchlists')->insert(['user_id' => 987, 'symbol' => 'SPY']);
        foreach (['13:55:00', '14:00:00', '14:05:00', '14:10:00', '14:15:00'] as $time) {
            $this->observation(observedAt: $time, changes: [
                'scope' => ['units' => 'USD_per_1pct_move', 'expiries' => ['2026-10-02']],
                'model_version' => IntradayWallModel::MODEL, 'audit' => ['oi_input_coverage_pct' => 100],
                'walls' => ['put' => [['strike' => 100, 'net_gex' => -1000]], 'call' => [['strike' => 101, 'net_gex' => 1000]]],
            ]);
        }

        $bars = [
            ['t' => strtotime('2026-09-30T13:55:00Z') * 1000, 'o' => 100.30, 'h' => 100.301, 'l' => 100.299, 'c' => 100.30],
            ['t' => strtotime('2026-09-30T14:00:00Z') * 1000, 'o' => 100.30, 'h' => 100.301, 'l' => 100.009, 'c' => 100.01],
            ['t' => strtotime('2026-09-30T14:05:00Z') * 1000, 'o' => 100.01, 'h' => 100.091, 'l' => 100.009, 'c' => 100.09],
            ['t' => strtotime('2026-09-30T14:10:00Z') * 1000, 'o' => 100.09, 'h' => 100.14, 'l' => 100.08, 'c' => 100.12],
        ];
        // The 14:15 close is eligible at 14:31 but absent from the first provider response.
        Http::fakeSequence()->push($this->provider(['results' => array_slice($bars, 0, 3)]))
            ->push($this->provider(['results' => $bars]));
        $service = app(WallInteractionService::class);
        $watchlist = app(WallWatchlistService::class);
        $this->assertSame(3, $service->collect('SPY', '2026-09-30', $this->now())['bars']);
        $before = $watchlist->read(987);
        $this->assertSame(1, $before['assessed_count']);
        $this->assertNotContains('conditions_met', array_column($before['items'], 'status'));

        $this->travel(1)->minutes();
        $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $item = collect($watchlist->read(987)['items'])->firstWhere('side', 'put');
        $this->assertNotNull($item);
        $this->assertSame('conditions_met', $item['status']);
        $this->assertSame('2026-09-30T14:15:00+00:00', $item['observed_at']);
        $this->assertNotEmpty($item['alert_keys']['setup']);
        Http::assertSentCount(2);
    }

    public function test_a_transient_provider_failure_can_recover_the_next_minute(): void
    {
        $this->observation();
        Http::fakeSequence()->push([], 503)->push($this->provider());
        $service = app(WallInteractionService::class);
        $this->assertSame('provider_unavailable', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->assertSame('recently_checked', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->travel(1)->minutes();
        $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        Http::assertSentCount(2);
    }

    public function test_revised_bars_append_evidence_without_overwriting_the_previous_assessment(): void
    {
        $this->observation();
        $revised = $this->provider();
        $revised['results'][2]['c'] = 99.85;
        Http::fakeSequence()->push($this->provider())->push($revised)->push($this->provider());
        $service = app(WallInteractionService::class);
        $service->collect('SPY', '2026-09-30', $this->now());
        $original = WallObservation::where('dataset', 'intraday_price_bars')->first();
        foreach ([99.85, 99.7] as $close) {
            $this->travel(1)->minutes();
            $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
            $latest = json_decode(WallObservation::where('dataset', 'intraday_price_bars')->latest('id')->value('payload_json'), true);
            $this->assertSame($close, $latest['bars'][2]['c']);
        }
        $this->assertSame($original->payload_json, $original->fresh()->payload_json);
        $this->assertSame(3, WallObservation::where('dataset', 'intraday_price_bars')->count());
        $this->assertSame(3, WallObservation::where('dataset', 'wall_interactions')->count());
        Http::assertSentCount(3);
    }

    public function test_scheduler_jitter_does_not_skip_the_next_clock_minute(): void
    {
        $this->observation();
        Http::fake(['*' => Http::response($this->provider())]);
        $service = app(WallInteractionService::class);
        $this->travelTo(CarbonImmutable::parse('2026-09-30T14:31:58Z'));
        $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->travel(1)->seconds();
        $this->assertSame('recently_checked', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->travel(1)->seconds();
        $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        Http::assertSentCount(2);
    }

    public function test_discovery_checks_only_the_requested_session_and_live_scope_once_per_symbol(): void
    {
        config(['wall_tracking.interactions_enabled' => true]);
        $this->observation('14d', 'SPY');
        $this->observation('7d', 'SPY');
        $this->observation('14d', 'QQQ');
        $this->observation('7d', 'NVDA');
        DB::table('wall_observations')->where('symbol', 'NVDA')->update(['analysis_session' => '2026-09-29']);
        Http::fake(['*' => Http::response($this->provider())]);
        DB::enableQueryLog();
        $this->artisan('walls:capture-interactions')->assertSuccessful();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        Http::assertSentCount(1);
        $this->assertSame(['SPY'], WallObservation::where('dataset', 'intraday_price_bars')->pluck('symbol')->all());
        $lookup = collect($queries)->first(fn ($query) => str_contains($query['query'], 'candidates'));
        $this->assertNotNull($lookup);
        $this->assertStringContainsString('select distinct "symbol" from "wall_observations"', $lookup['query']);
        $this->assertStringContainsString('"wall_observations"."symbol" = "candidates"."symbol"', $lookup['query']);
        $this->assertStringContainsString('limit 1', $lookup['query']);
    }

    public function test_minute_collection_records_each_opening_bar_on_its_first_eligible_tick(): void
    {
        config(['wall_tracking.interactions_enabled' => true]);
        $start = CarbonImmutable::parse('2026-09-30T13:50:01Z');
        $this->travelTo($start);
        $this->observation(observedAt: '13:30:00');
        $first = strtotime('2026-09-30T13:30:00Z') * 1000;
        $second = strtotime('2026-09-30T13:35:00Z') * 1000;
        Http::fake(['*' => Http::response($this->provider(['results' => [
            ['t' => $first, 'o' => 100, 'h' => 101, 'l' => 99, 'c' => 101],
            ['t' => $second, 'o' => 101, 'h' => 102, 'l' => 100, 'c' => 102],
        ]]))]);

        for ($minute = 0; $minute <= 6; $minute++) {
            $this->travelTo($start->addMinutes($minute));
            $this->artisan('walls:capture-interactions')->assertSuccessful();
        }

        $firstSeen = WallObservation::where('dataset', 'intraday_price_bars')->orderBy('id')
            ->pluck('payload_json', 'recorded_at')->map(fn ($json) => array_column(json_decode($json, true)['bars'], 't'))
            ->unique();
        $this->assertSame([
            '2026-09-30 13:51:01' => [$first],
            '2026-09-30 13:56:01' => [$first, $second],
        ], $firstSeen->all());
        Http::assertSentCount(7); // The 13:50:01 request preceded the first eligible close.
    }

    public function test_a_missed_minute_keeps_price_evidence_current_until_the_next_run(): void
    {
        config(['wall_tracking.interactions_enabled' => true]);
        $start = CarbonImmutable::parse('2026-09-30T14:25:01Z');
        $this->travelTo($start);
        $observation = $this->observation();
        Http::fake(['*' => Http::response($this->provider())]);
        for ($minute = 0; $minute < 5; $minute++) {
            $this->travelTo($start->addMinutes($minute));
            $this->artisan('walls:capture-interactions')->assertSuccessful();
        }

        // Miss 14:30. The 14:10 close should still be fresh when the 14:15 close becomes eligible.
        $this->travelTo(CarbonImmutable::parse('2026-09-30T14:30:31Z'));
        $service = app(WallInteractionService::class);
        $read = $service->read('SPY', '2026-09-30', '7d', [$observation]);
        $this->assertSame('ready', $read['state']);
        $this->assertSame('2026-09-30T14:10:00+00:00', $read['as_of']);

        $this->travelTo(CarbonImmutable::parse('2026-09-30T14:31:01Z'));
        $this->artisan('walls:capture-interactions')->assertSuccessful();
        $this->assertSame('2026-09-30T14:15:00+00:00', $service->read('SPY', '2026-09-30', '7d', [$observation])['as_of']);
        Http::assertSentCount(6);
    }

    public function test_redis_string_markers_suppress_only_repeat_checks_in_the_same_minute(): void
    {
        config(['wall_tracking.interactions_enabled' => true]);
        $memory = new ArrayStore;
        $connection = \Mockery::mock();
        $connection->shouldReceive('setex')->andReturnUsing(fn ($key, $ttl, $value) => $memory->put($key, (string) $value, $ttl));
        $connection->shouldReceive('get')->andReturnUsing($memory->get(...));
        $connection->shouldReceive('del')->andReturnUsing($memory->forget(...));
        $connection->shouldReceive('set', 'eval')->andReturn(true); // Uncontested lock and release.
        $redis = \Mockery::mock(RedisFactory::class);
        $redis->shouldReceive('connection')->andReturn($connection);
        Cache::swap(Cache::repository(new RedisStore($redis)));

        $symbols = ['NVDA', 'QQQ', 'SPY'];
        $responses = [];
        foreach ($symbols as $symbol) {
            $this->observation('7d', $symbol);
            $responses["*/ticker/{$symbol}/*"] = Http::response($this->provider(['ticker' => $symbol]));
        }
        Http::fake($responses);

        $start = $this->now();
        for ($minute = 0; $minute < 24; $minute++) {
            $this->travelTo($start->addMinutes($minute));
            $this->artisan('walls:capture-interactions')->assertSuccessful();
            Http::assertSentCount(($minute + 1) * count($symbols));
        }

        foreach ($symbols as $symbol) {
            $this->assertCount(24, Http::recorded(fn ($request) => str_contains($request->url(), "/ticker/{$symbol}/")));
        }
        $this->assertIsString(Cache::get('walls:bars:checked:SPY:2026-09-30'));
        $service = app(WallInteractionService::class);
        $this->assertSame('recently_checked', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->assertSame('waiting_for_walls', $service->collect('SPY', '2026-09-29', $this->now())['status']);
        Http::assertSentCount(72);
    }

    public function test_invalid_or_stale_minute_markers_do_not_suppress_collection(): void
    {
        $this->observation();
        Http::fake(['*' => Http::response($this->provider())]);
        $service = app(WallInteractionService::class);
        $key = 'walls:bars:checked:SPY:2026-09-30';
        $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $minute = Cache::get($key);
        $misses = [null, true, [], '', (float) $minute, $minute - 1, (string) ($minute + 1),
            $minute.'.0', $minute.'invalid', '0'.$minute, '+'.$minute, ' '.$minute, $minute.'e0'];
        foreach ($misses as $invalid) {
            Cache::put($key, $invalid, 600);
            $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        }
        Http::assertSentCount(1 + count($misses));
    }

    public function test_rate_limit_and_permission_failures_stop_following_provider_requests(): void
    {
        $this->observation();
        Http::fake(['*' => Http::response([], 429)]);
        $service = app(WallInteractionService::class);
        $this->assertSame('rate_limited', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->assertSame('provider_backoff', $service->collect('QQQ', '2026-09-30', $this->now())['status']);
        Http::assertSentCount(1);
        $this->assertSame(0, WallObservation::where('dataset', 'intraday_price_bars')->count());
    }

    public function test_price_client_preserves_safe_provider_retry_metadata(): void
    {
        $deadline = $this->now()->addSeconds(20);
        $limiter = \Mockery::mock(ProviderConcurrencyLimiter::class);
        $limiter->shouldReceive('massive')->once()->andThrow(new ProviderDeferred(ProviderDeferred::TIMEOUT, $deadline));
        $this->app->instance(ProviderConcurrencyLimiter::class, $limiter);
        $result = app(PolygonClient::class)->wallPriceBars('SPY', '2026-09-30');
        $this->assertSame('provider_deferred', $result['status']);
        $this->assertSame(ProviderDeferred::TIMEOUT, $result['reason']);
        $this->assertSame($deadline->toIso8601String(), $result['retry_not_before']);
        $this->assertTrue($result['request_attempted']);
        $this->assertStringNotContainsString('test-key', json_encode($result));
        Http::assertNothingSent();
    }

    public function test_a_deferred_request_can_resume_after_its_deadline_inside_the_same_minute(): void
    {
        $this->observation();
        $client = \Mockery::mock(PolygonClient::class);
        $client->shouldReceive('wallPriceBars')->twice()->with('SPY', '2026-09-30')->andReturn(
            ['status' => 'provider_deferred', 'bars' => [], 'reason' => ProviderDeferred::CAPACITY,
                'retry_not_before' => $this->now()->addSeconds(20)->toIso8601String(), 'request_attempted' => false, 'http_status' => null],
            ['status' => 'ready', 'bars' => $this->provider()['results']]
        );
        $this->app->instance(PolygonClient::class, $client);
        $service = app(WallInteractionService::class);
        $this->assertSame('provider_deferred', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->assertSame(0, WallObservation::where('dataset', 'intraday_price_bars')->count());
        $this->travel(21)->seconds();
        $this->assertSame('recorded', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $this->assertSame(1, WallObservation::where('dataset', 'intraday_price_bars')->count());
    }

    public function test_a_repeated_timeout_cannot_starve_later_symbols_in_the_scheduled_batch(): void
    {
        $this->assertBatchResumesAfterDeferral(true);
    }

    public function test_admission_deferral_resumes_the_unrequested_symbol_before_advancing(): void
    {
        $this->assertBatchResumesAfterDeferral(false);
    }

    private function assertBatchResumesAfterDeferral(bool $attempted): void
    {
        config(['wall_tracking.interactions_enabled' => true]);
        foreach (['AAPL', 'CRWV', 'SPY'] as $symbol) {
            $this->observation('7d', $symbol);
        }
        $deadline = $this->now()->addSeconds(20);
        $deferred = ['status' => 'provider_deferred', 'bars' => [],
            'reason' => $attempted ? ProviderDeferred::TIMEOUT : ProviderDeferred::CAPACITY,
            'retry_not_before' => $deadline->toIso8601String(), 'request_attempted' => $attempted, 'http_status' => null];
        $ready = ['status' => 'ready', 'bars' => $this->provider()['results']];
        $order = [];
        $client = \Mockery::mock(PolygonClient::class);
        $client->shouldReceive('wallPriceBars')->with('AAPL', '2026-09-30')->once()->andReturnUsing(function () use (&$order, $ready) {
            $order[] = 'AAPL';

            return $ready;
        });
        $client->shouldReceive('wallPriceBars')->with('SPY', '2026-09-30')->once()->andReturnUsing(function () use (&$order, $ready) {
            $order[] = 'SPY';

            return $ready;
        });
        $client->shouldReceive('wallPriceBars')->with('CRWV', '2026-09-30')->twice()->andReturnUsing(function () use (&$order, $deferred, $ready, $attempted) {
            $order[] = 'CRWV';

            return $attempted || count(array_filter($order, fn ($s) => $s === 'CRWV')) === 1 ? $deferred : $ready;
        });
        $this->app->instance(PolygonClient::class, $client);
        $this->artisan('walls:capture-interactions')->assertSuccessful();
        $this->assertSame(['AAPL', 'CRWV'], $order);
        $this->assertSame($attempted ? 'CRWV' : 'AAPL', Cache::get('walls:interaction-cursor'));
        $this->artisan('walls:capture-interactions')
            ->expectsOutput('Wall price collection is waiting for the provider retry time.')->assertSuccessful();
        $this->assertSame(['AAPL', 'CRWV'], $order);
        $this->travelTo($deadline->addSecond());
        $this->artisan('walls:capture-interactions')->assertSuccessful();
        $this->assertSame($attempted ? ['AAPL', 'CRWV', 'SPY', 'CRWV'] : ['AAPL', 'CRWV', 'CRWV', 'SPY'], $order);
        $this->assertSame(1, WallObservation::where('symbol', 'SPY')->where('dataset', 'intraday_price_bars')->count());
        $this->assertSame($attempted ? 'CRWV' : null, Cache::get('walls:interaction-cursor'));
        Http::assertNothingSent();
    }

    public function test_wrong_symbol_split_adjusted_or_paginated_responses_are_rejected(): void
    {
        foreach ([['ticker' => 'QQQ'], ['adjusted' => true], ['next_url' => 'https://api.massive.com/next']] as $change) {
            Http::fake(['*' => Http::response($this->provider($change))]);
            $this->assertSame('unexpected_response', app(PolygonClient::class)->wallPriceBars('SPY', '2026-09-30')['status']);
        }
    }

    public function test_symbol_and_session_isolation_and_no_fetch_without_walls(): void
    {
        $service = app(WallInteractionService::class);
        $this->assertSame('waiting_for_walls', $service->collect('SPY', '2026-09-30', $this->now())['status']);
        $result = $service->read('QQQ', '2026-09-29', '7d', []);
        $this->assertSame('waiting_for_bars', $result['state']);
        $this->assertEmpty($result['events']);
        Http::assertNothingSent();
    }

    public function test_disabled_or_out_of_session_schedule_does_not_fetch_and_historical_review_is_local_only(): void
    {
        config(['wall_tracking.interactions_enabled' => false]);
        $this->artisan('walls:capture-interactions')->expectsOutput('Wall interaction collection is disabled.')->assertSuccessful();
        $this->artisan('walls:capture-interactions --local-review')->assertFailed();
        config(['wall_tracking.interactions_enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-10-03T15:00:00Z'));
        $this->artisan('walls:capture-interactions')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_the_eod_review_clock_does_not_hide_newer_recorded_intraday_bars(): void
    {
        $this->app->instance('env', 'local');
        config(['ui_review.now' => '2026-09-14T12:00:00Z']);
        $middleware = new \App\Http\Middleware\UseLocalReviewClock;
        $middleware->handle(\Illuminate\Http\Request::create('/api/intraday/walls'), function () {
            $this->assertSame('2026-09-30', now()->toDateString());

            return response('ok');
        });
        $middleware->handle(\Illuminate\Http\Request::create('/api/gex-levels'), function () {
            $this->assertSame('2026-09-14', now()->toDateString());

            return response('ok');
        });
    }

    public function test_previous_session_recovery_previews_then_records_real_bars_once_across_scopes(): void
    {
        config(['wall_tracking.interactions_enabled' => true]);
        $this->observation();
        $this->observation('14d');
        $this->travelTo(CarbonImmutable::parse('2026-10-01T06:00:00Z'));
        Http::fake(['*' => Http::response($this->provider())]);
        $wallRows = WallObservation::where('dataset', 'intraday_capture')->pluck('payload_json', 'id')->all();
        $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY --dry-run')
            ->expectsOutput('SPY: {"session":"2026-09-30","wall_readings":2,"status":"would_collect"}')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(2, WallObservation::count());
        $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY --session=2026-09-30')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame(1, WallObservation::where('dataset', 'intraday_price_bars')->count());
        $this->assertSame(2, WallObservation::where('dataset', 'wall_interactions')->count());
        $assessment = json_decode(WallObservation::where('dataset', 'wall_interactions')->first()->payload_json, true);
        $this->assertNotEmpty($assessment['events']);
        $this->assertFalse($assessment['historical_outcome_eligible']);
        $this->assertSame($wallRows, WallObservation::where('dataset', 'intraday_capture')->pluck('payload_json', 'id')->all());
        $this->travel(6)->minutes(); // Skip already stored evidence even after the request cache expires.
        $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY')
            ->expectsOutput('SPY: {"session":"2026-09-30","wall_readings":2,"status":"already_recorded"}')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame(5, WallObservation::count());
    }

    public function test_recovery_requires_enabled_collection_and_a_small_explicit_symbol_list(): void
    {
        $this->observation();
        $this->travelTo(CarbonImmutable::parse('2026-10-01T06:00:00Z'));
        config(['wall_tracking.interactions_enabled' => false]);
        $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY')
            ->expectsOutput('Wall interaction collection is disabled.')->assertSuccessful();
        config(['wall_tracking.interactions_enabled' => true]);
        $this->artisan('walls:capture-interactions --recover-previous')->assertFailed();
        $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY --symbol=QQQ --symbol=TSLA --symbol=AAPL --symbol=IWM --symbol=NVDA')->assertFailed();
        $this->artisan('walls:capture-interactions --recover-previous --symbol=bad/symbol')->assertFailed();
        $this->artisan('walls:capture-interactions --recover-previous --local-review --symbol=SPY')->assertFailed();
        $this->artisan('walls:capture-interactions --dry-run')->assertFailed();
        $this->artisan('walls:capture-interactions --recover-previous --symbol=QQQ')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(1, WallObservation::count());
    }

    public function test_recovery_rejects_other_dates_and_live_hours_and_respects_early_closes(): void
    {
        config(['wall_tracking.interactions_enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-10-01T06:00:00Z'));
        foreach (['2026-10-01', '2026-09-29', '2026-02-30'] as $date) {
            $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY --session='.$date)->assertFailed();
        }
        $this->travelTo(CarbonImmutable::parse('2026-10-01T15:00:00Z'));
        $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY')->assertFailed();
        foreach (['2026-11-27T18:30:00Z', '2026-11-28T12:00:00Z'] as $at) {
            $this->travelTo(CarbonImmutable::parse($at));
            $this->artisan('walls:capture-interactions --recover-previous --symbol=SPY --dry-run')
                ->expectsOutput('SPY: {"session":"2026-11-27","wall_readings":0,"status":"waiting_for_walls"}')->assertSuccessful();
        }
        Http::assertNothingSent();
        $this->assertSame(0, WallObservation::count());
    }
}
