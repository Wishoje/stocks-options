<?php

namespace Tests\Feature;

use App\Exceptions\ProviderDeferred;
use App\Jobs\FetchCalculatorChainJob;
use App\Jobs\FetchPolygonIntradayOptionsJob;
use App\Jobs\Middleware\DeferProviderWork;
use App\Models\WorkRun;
use App\Support\CalculatorExecutionFreshness;
use App\Support\CalculatorPrimeScheduler;
use App\Support\CalculatorPublicationRepository;
use App\Support\ProviderRequestReplay;
use App\Support\ScheduledFillBackpressure;
use App\Support\WorkRunCoordinator;
use App\Support\WorkRunDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MySqlTestCase;

class ProviderQueueIntegrationTest extends MySqlTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-08 16:00:00', 'UTC'));
        config()->set('provider_backpressure.enabled', true);
        config()->set('provider_backpressure.replay.enabled', false);
        config()->set('cache.default', 'array');
        config()->set('queue_lanes.isolated', false);
        config()->set('services.massive.concurrency.enabled', false);
        config()->set('calculator.scheduler.fallback_symbols', ['SPY', 'QQQ']);
        config()->set('work_runs.rate_limits.accepted_provider_per_minute', 1000);
        config()->set('work_runs.rate_limits.accepted_symbol_per_minute', 1000);
        Cache::flush();
        Bus::fake();
        Http::preventStrayRequests();
        $this->pressure(false);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_repeated_scheduler_buckets_share_durable_symbol_intent(): void
    {
        $scheduler = app(CalculatorPrimeScheduler::class);
        $first = $scheduler->dispatchDue();
        $this->assertCount(2, $first['dispatched']);
        $this->travel(5)->minutes();
        $second = $scheduler->dispatchDue();
        $this->assertCount(2, $second['coalesced']);
        $this->assertSame([], $second['dispatched']);
        $this->assertDatabaseCount('work_runs', 2);
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 2);
        Bus::assertDispatched(FetchCalculatorChainJob::class, fn ($job): bool => $job->workRunId !== null && $job->schedulerGeneration === null);
    }

    public function test_product_universe_replaces_fallback_and_coalesces_pending_calculator_runs_without_watchlists(): void
    {
        config(['product_universe.enabled' => true, 'product_universe.symbols' => ['AVGO', ' avgo ', 'NFLX', 'SPY']]);
        $this->publishCatalog('SPY', now('UTC')->toImmutable()->subMinute());
        $scheduler = app(CalculatorPrimeScheduler::class);
        $first = $scheduler->dispatchDue();
        $this->assertSame(3, $first['configured_count']);
        $this->assertSame(['AVGO', 'NFLX'], $first['dispatched']);

        $this->travel(5)->minutes();
        $next = $scheduler->dispatchDue();
        $this->assertSame(['AVGO', 'NFLX'], $next['coalesced']);
        $this->assertSame([], $next['dispatched']);
        $this->assertSame(['AVGO', 'NFLX'], WorkRun::orderBy('symbol')->pluck('symbol')->all());
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 2);
        Http::assertNothingSent();
    }

    public function test_pressure_preserves_undispatched_intent_then_recovers_when_clear(): void
    {
        $this->pressure(true);
        $result = app(CalculatorPrimeScheduler::class)->dispatchDue();
        $this->assertCount(2, $result['deferred']);
        Bus::assertNothingDispatched();
        $this->assertSame(0, (int) DB::table('work_runs')->sum('dispatch_attempts'));
        Cache::flush();
        $this->pressure(false);
        $this->travel(21)->seconds();
        foreach (WorkRun::all() as $run) {
            $this->assertTrue(app(WorkRunDispatcher::class)->dispatch($run));
        }
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 2);
        $this->assertDatabaseCount('work_runs', 2);
    }

    public static function calculatorClocks(): array
    {
        return [
            'winter' => ['2026-12-23', 10],
            'summer, configured window' => ['2026-07-15', 7],
        ];
    }

    #[DataProvider('calculatorClocks')]
    public function test_durable_scheduler_compares_utc_heads_at_the_exact_cutoff(string $day, int $minutes): void
    {
        $at = CarbonImmutable::parse("$day 16:45:00", 'UTC');
        $this->travelTo($at);
        config([
            'calculator.scheduler.fresh_minutes' => $minutes,
            'product_universe.enabled' => true,
            'product_universe.symbols' => ['ADBE', 'EDGE', 'FRESH'],
        ]);
        $cutoff = $at->subMinutes($minutes);
        $this->publishCatalog('ADBE', $at->setTime(14, 39, 40), '2027-01-22');
        $this->publishCatalog('EDGE', $cutoff, '2027-01-22');
        $this->publishCatalog('FRESH', $cutoff->addSecond(), '2027-01-22');

        $scheduler = app(CalculatorPrimeScheduler::class);
        $this->assertSame('market_closed', $scheduler->dispatchDue($at->setTime(13, 25))['status']);
        DB::enableQueryLog();
        $this->assertSame(['ADBE', 'EDGE'], $scheduler->dispatchDue()['dispatched']);
        $this->assertSame(['ADBE', 'EDGE'], $scheduler->dispatchDue($at->setTimezone('America/Chicago'))['coalesced']);
        $this->assertStringNotContainsString('calculator_expiry_publication_rows', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 2);
        Http::assertNothingSent();
    }

    #[DataProvider('calculatorClocks')]
    public function test_execution_compares_both_utc_heads_with_injected_market_time(string $day, int $minutes): void
    {
        $at = CarbonImmutable::parse("$day 16:45:00", 'UTC')->setTimezone('America/New_York');
        config(['calculator.scheduler.fresh_minutes' => $minutes]);
        $this->publishCatalog('ADBE', $at->subMinutes($minutes), '2027-01-22');
        $freshness = app(CalculatorExecutionFreshness::class);
        foreach ([null, '2027-01-22'] as $expiry) {
            $this->assertTrue($freshness->isFresh('ADBE', $expiry, $at->subSecond()));
            $this->assertFalse($freshness->isFresh('ADBE', $expiry, $at));
            $this->assertFalse($freshness->isFresh('ADBE', $expiry, $at->addSecond()));
        }
    }

    public function test_durable_mixed_catalog_completes_and_is_not_eligible_again_on_the_next_tick(): void
    {
        $now = CarbonImmutable::parse('2026-12-23 16:45:00', 'UTC');
        $this->travelTo($now);
        config([
            'product_universe.enabled' => true, 'product_universe.symbols' => ['ADBE'],
            'services.massive.key' => 'fake', 'services.massive.base' => 'https://massive.test',
        ]);
        $this->publishCatalog('ADBE', $now->subHour(), '2027-01-22');
        $repository = app(CalculatorPublicationRepository::class);
        $head = $repository->expiryHead('ADBE', '2027-01-22');
        Http::fake([
            '*/v3/snapshot?*' => Http::response(['results' => []]),
            '*/v3/snapshot/options/ADBE*' => Http::response(['results' => [
                ['details' => ['expiration_date' => '2027-01-22', 'contract_type' => 'call', 'strike_price' => 205]],
                ['details' => ['expiration_date' => '2027-01-29', 'contract_type' => 'call', 'strike_price' => 205],
                    'day' => ['close' => 1.5], 'updated' => '2026-12-23T16:30:00Z'],
            ]]),
        ]);
        $scheduler = app(CalculatorPrimeScheduler::class);
        $this->assertSame(['ADBE'], $scheduler->dispatchDue()['dispatched']);
        $job = Bus::dispatched(FetchCalculatorChainJob::class)->sole();
        $job->handle();
        $this->assertSame('completed', WorkRun::findOrFail($job->workRunId)->status);
        $this->assertSame($head, $repository->expiryHead('ADBE', '2027-01-22'));
        $this->assertSame(2, $repository->authoritativeCatalog('ADBE')['completed_count']);
        $this->travel(5)->minutes();
        $this->assertSame(0, $scheduler->dispatchDue()['eligible_count']);
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 1);
        Http::assertSentCount(2);
    }

    public function test_scheduled_recovery_from_a_zero_head_respects_cooldown_and_delayed_source_order(): void
    {
        $this->withoutMiddleware();
        $now = CarbonImmutable::parse('2026-12-23 16:45:00', 'UTC');
        $this->travelTo($now);
        config([
            'product_universe.enabled' => true, 'product_universe.symbols' => ['ADBE'],
            'services.massive.key' => 'fake', 'services.massive.base' => 'https://massive.test',
        ]);
        $expiry = '2027-01-22';
        $this->publishCatalog('ADBE', $now->setTime(14, 39, 40), $expiry);
        $repository = app(CalculatorPublicationRepository::class);
        $zeroHead = $repository->expiryHead('ADBE', $expiry);
        DB::table('calculator_expiry_publication_rows')->where('publication_id', $zeroHead['current_publication_id'])
            ->update(['mid' => 0, 'bid' => 0, 'ask' => 0]);
        $contract = [
            'details' => ['expiration_date' => $expiry, 'contract_type' => 'call', 'strike_price' => 205],
            'implied_volatility' => 0.28,
        ];
        $priced = fn (string $source, float $mid) => $contract + ['updated' => $source, 'last_quote' => ['midpoint' => $mid]];
        Http::fake([
            '*/v3/snapshot?*' => Http::response(['results' => []]),
            '*/v3/snapshot/options/ADBE*' => Http::sequence()
                ->push(['results' => [$contract]])
                ->push(['results' => [$priced('2026-12-23T14:37:00Z', 2.25)]])
                ->push(['results' => [$contract]])
                ->push(['results' => [$priced('2026-12-23T16:50:00Z', 3.25)]])
                ->push(['results' => [$priced('2026-12-23T16:49:59Z', 9.99)]]),
        ]);
        $scheduler = app(CalculatorPrimeScheduler::class);
        $tick = function () use ($scheduler): WorkRun {
            $this->assertSame(['ADBE'], $scheduler->dispatchDue()['dispatched']);
            $job = Bus::dispatched(FetchCalculatorChainJob::class)->last();
            $job->handle();

            return WorkRun::findOrFail($job->workRunId);
        };
        // An old non-null source time on a zero observation is not a price.
        $this->assertSame('completed', $tick()->status);
        $this->assertNotSame($zeroHead, $repository->expiryHead('ADBE', $expiry));
        $this->travel(5)->minutes();
        $this->assertSame(0, $scheduler->dispatchDue()['eligible_count']);
        $this->getJson('/api/option-chain?symbol=ADBE&expiry='.$expiry)->assertOk()
            ->assertJsonPath('health.option_price_status', 'unavailable')->assertJsonPath('source_asof', null)
            ->assertJsonPath('health.price_refresh_due', false);
        $this->postJson('/api/prime-calculator', ['symbol' => 'ADBE'])->assertOk()->assertJsonPath('coalesced', true);
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 1);
        $this->travel(5)->minutes();
        $this->assertSame('completed', $tick()->status);
        $first = $repository->expiryHead('ADBE', $expiry);
        $this->assertSame(2.25, (float) $repository->publishedExpiry('ADBE', $expiry)['rows'][0]['mid']);
        foreach ([$first, $repository->catalogHead('ADBE')] as $head) {
            $this->assertSame('2026-12-23 14:37:00', substr($head['max_source_asof'], 0, 19));
        }
        $this->travel(10)->minutes();
        $this->assertSame('failed', $tick()->status);
        $this->assertSame($first, $repository->expiryHead('ADBE', $expiry));
        $this->assertSame(['ADBE'], $scheduler->dispatchDue()['coalesced']);
        $this->travel(5)->minutes();
        $this->assertSame('completed', $tick()->status);
        $this->assertSame(3.25, (float) $repository->publishedExpiry('ADBE', $expiry)['rows'][0]['mid']);
        $head = $repository->expiryHead('ADBE', $expiry);
        $catalog = $repository->catalogHead('ADBE');
        $this->travel(10)->minutes();
        $tick();
        $this->assertSame('superseded', $repository->latestRunForSymbol('ADBE')['run']['status']);
        $this->assertSame($head, $repository->expiryHead('ADBE', $expiry));
        $this->assertSame($catalog, $repository->catalogHead('ADBE'));
        $this->assertDatabaseCount('option_snapshots', 2);
        Http::assertSentCount(10);
    }

    public function test_selected_expiry_recovers_by_ordinary_post_and_keeps_its_prices_through_a_failed_retry(): void
    {
        $this->withoutMiddleware();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 16:45:00', 'UTC'));
        config(['services.massive.key' => 'fake', 'services.massive.base' => 'https://massive.test']);
        $params = ['symbol' => 'ADBE', 'expiry' => '2027-01-22'];
        $url = '/api/option-chain?'.http_build_query($params);
        $empty = [
            'details' => ['expiration_date' => $params['expiry'], 'contract_type' => 'call', 'strike_price' => 205],
            'implied_volatility' => 0.28,
        ];
        Http::fake([
            '*/v3/snapshot?*' => Http::response(['results' => []]),
            '*/v3/snapshot/options/ADBE*' => Http::sequence()
                ->push(['results' => [$empty]])
                ->push(['results' => [$empty]])
                ->push(['results' => [$empty + ['updated' => '2026-12-23T16:43:00Z', 'day' => ['close' => 2.25]]]])
                ->push(['results' => [$empty]]),
        ]);
        $refresh = function () use ($params): void {
            $this->postJson('/api/prime-calculator', $params)->assertAccepted();
            Bus::dispatched(FetchCalculatorChainJob::class)->last()->handle();
        };
        foreach ([1, 2] as $attempt) {
            $refresh();
            $this->getJson($url)->assertOk()->assertJsonPath('health.option_price_status', 'unavailable')
                ->assertJsonPath('run_state', 'complete')->assertJsonPath('failure_reason', null)
                ->assertJsonPath('publication.retained', false)
                ->assertJsonPath('health.price_refresh_due', false)->assertJsonPath('chain.0.mid', null);
            $this->travel(9)->minutes();
            $this->getJson($url)->assertJsonPath('health.price_refresh_due', false);
            $this->postJson('/api/prime-calculator', $params)->assertOk()->assertJsonPath('coalesced', true);
            Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, $attempt);
            $this->travel(1)->minute();
            $this->getJson($url)->assertJsonPath('health.price_refresh_due', true);
        }
        $refresh();
        $this->getJson($url)->assertOk()->assertJsonPath('health.option_price_status', 'available')
            ->assertJsonPath('source_asof', '2026-12-23T16:43:00+00:00')
            ->assertJsonPath('health.price_refresh_due', false)->assertJsonPath('chain.0.mid', 2.25);
        $this->travel(10)->minutes();
        $refresh();
        $this->getJson($url)->assertOk()->assertJsonPath('health.option_price_status', 'stale')
            ->assertJsonPath('run.failure_code', 'option_prices_unavailable')->assertJsonPath('chain.0.mid', 2.25);
        $this->postJson('/api/prime-calculator', $params)->assertOk()->assertJsonPath('coalesced', true);
        $this->assertDatabaseCount('calculator_catalog_heads', 0);
        $this->assertDatabaseCount('option_snapshots', 0);
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 4);
        Http::assertSentCount(8);
    }

    public function test_execution_reuses_fresh_complete_catalog_without_provider_or_new_publication(): void
    {
        $this->publishCatalog('SPY', now('UTC')->toImmutable()->subMinute());
        $this->assertTrue(app(CalculatorExecutionFreshness::class)->isFresh('SPY'));
        $this->assertTrue(app(CalculatorExecutionFreshness::class)->isFresh('SPY', '2026-09-18'));
        $before = DB::table('calculator_publication_runs')->count();
        (new FetchCalculatorChainJob('SPY'))->handle();
        $this->assertSame($before, DB::table('calculator_publication_runs')->count());
        $result = app(CalculatorPrimeScheduler::class)->dispatchDue();
        $this->assertSame(['QQQ'], $result['dispatched']);
        $this->travel(9)->minutes();
        $this->assertFalse(app(CalculatorExecutionFreshness::class)->isFresh('SPY'));
    }

    public function test_an_old_pending_calculator_refresh_dispatches_once_when_transport_is_empty(): void
    {
        $run = app(WorkRunCoordinator::class)->claim('calculator_refresh', 'SPY', ['expiry' => null],
            'calculator-fill-heavy', at: now('UTC')->toImmutable()->subHour())['run'];
        // Production telemetry: an old durable intent, but no queued deliveries.
        Cache::put('provider-backpressure:queue-sample:v2', [[
            'queue' => $run->queue, 'interactive' => false, 'ready' => 0,
            'ready_head_age_seconds' => null, 'oldest_due_intent_age_seconds' => 3600,
        ]], 2);
        $this->app->instance(ScheduledFillBackpressure::class, new ScheduledFillBackpressure);
        $dispatcher = app(WorkRunDispatcher::class);
        $this->assertTrue($dispatcher->dispatch($run));
        $this->assertFalse($dispatcher->dispatch($run->fresh()));
        $this->assertSame(1, $run->fresh()->dispatch_attempts);
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 1);
        Bus::assertDispatched(FetchCalculatorChainJob::class, fn ($job): bool => $job->workRunId === $run->id && $job->expiry === null);
        Http::assertNothingSent();
    }

    public function test_pending_live_quotes_defer_calculator_admission_without_delaying_the_quote(): void
    {
        $runs = app(WorkRunCoordinator::class);
        $calculator = $runs->claim('calculator_refresh', 'SPY', ['expiry' => null], 'calculator-fill-heavy')['run'];
        $quote = $runs->claim('quote_refresh', 'SPY', ['session_date' => '2026-09-08', 'phase' => 'regular'], 'quotes')['run'];
        Cache::put('provider-backpressure:queue-sample:v2', [[
            'queue' => 'quotes', 'interactive' => false, 'market_data' => true, 'ready' => 0,
            'reserved' => 0, 'oldest_due_intent_age_seconds' => 0,
        ]], 2);
        $this->app->instance(ScheduledFillBackpressure::class, new ScheduledFillBackpressure);
        $dispatcher = app(WorkRunDispatcher::class);
        $this->assertFalse($dispatcher->dispatch($calculator));
        $this->assertTrue($dispatcher->dispatch($quote));
        $this->assertSame(0, $calculator->fresh()->dispatch_attempts);
        Bus::assertNotDispatched(FetchCalculatorChainJob::class);
        $this->travel(21)->seconds();
        Cache::put('provider-backpressure:queue-sample:v2', [], 2);
        $this->assertTrue($dispatcher->dispatch($calculator->fresh()));
        Bus::assertDispatchedTimes(FetchCalculatorChainJob::class, 1);
        Http::assertNothingSent();
    }

    public function test_an_already_queued_background_calculator_yields_before_http_when_intraday_work_is_busy(): void
    {
        Cache::put('provider-backpressure:queue-sample:v2', [[
            'queue' => 'intraday-heavy', 'interactive' => false, 'market_data' => true, 'ready' => 0,
            'reserved' => 1, 'oldest_due_intent_age_seconds' => null,
        ]], 2);
        $this->app->instance(ScheduledFillBackpressure::class, new ScheduledFillBackpressure);
        try {
            (new FetchCalculatorChainJob('SPY'))->onQueue('calculator-fill-heavy')->handle();
            $this->fail('Background calculator work must yield before fetching a catalog.');
        } catch (ProviderDeferred $exception) {
            $this->assertSame(ProviderDeferred::BACKPRESSURE, $exception->reason);
        }
        Http::assertNothingSent();
    }

    public function test_middleware_persists_durable_wait_without_releasing_old_token_payload(): void
    {
        $runs = app(WorkRunCoordinator::class);
        $run = $runs->claim('intraday_refresh', 'SPY', ['trade_date' => '2026-09-08'], 'intraday')['run'];
        $reservation = $runs->reserveDispatch($run->id);
        $token = $reservation['delivery_token'];
        $runs->markDispatched($run->id, $token);
        $job = new FetchPolygonIntradayOptionsJob(['SPY'], tradeDate: '2026-09-08', workRunId: $run->id, workRunDeliveryToken: $token);
        $transport = Mockery::mock(Job::class);
        $transport->shouldReceive('attempts')->andReturn(1);
        $transport->shouldNotReceive('release');
        $job->setJob($transport);
        $deadline = now('UTC')->toImmutable()->addMinutes(2);
        (new DeferProviderWork)->handle($job, function () use ($runs, $run, $token, $deadline): void {
            $this->assertTrue($runs->markStarted($run->id, $token, 1));
            throw new ProviderDeferred(ProviderDeferred::CAPACITY, $deadline);
        });
        $run->refresh();
        $this->assertSame('pending', $run->status);
        $this->assertNull($run->delivery_token);
        $this->assertSame(1, $run->provider_admission_deferrals);
        $this->assertTrue($run->next_dispatch_at->equalTo($deadline));
        $this->assertFalse($runs->markCompleted($run->id, $token, 1));
    }

    public function test_bounded_scan_prioritizes_live_and_interactive_work_before_older_background_calculators(): void
    {
        $runs = app(WorkRunCoordinator::class);
        $at = now('UTC')->toImmutable();
        $fill = $runs->claim('calculator_refresh', 'SPY', [], 'calculator-fill', at: $at->subHour(), applyAdmissionLimits: false)['run'];
        $quote = $runs->claim('quote_refresh', 'SPY', [], 'quotes', at: $at->subMinutes(3), applyAdmissionLimits: false)['run'];
        $interactive = $runs->claim('calculator_refresh', 'QQQ', [], 'calculator-interactive', at: $at->subMinutes(2), applyAdmissionLimits: false)['run'];
        $intraday = $runs->claim('intraday_refresh', 'SPY', [], 'intraday-heavy', at: $at->subMinute(), applyAdmissionLimits: false)['run'];

        $this->assertSame([$quote->id, $interactive->id, $intraday->id], $runs->dispatchable(3, $at)->modelKeys());
        $this->assertSame([$quote->id, $interactive->id, $intraday->id, $fill->id], $runs->dispatchable(4, $at)->modelKeys());
    }

    public function test_legacy_capacity_waits_do_not_consume_provider_failure_budget(): void
    {
        $job = new FetchCalculatorChainJob('SPY');
        $transport = Mockery::mock(Job::class);
        $transport->shouldReceive('uuid')->andReturn('fixture-legacy');
        $transport->shouldReceive('attempts')->andReturn(1);
        $transport->shouldReceive('release')->times(5)->with(60);
        $transport->shouldNotReceive('fail');
        $job->setJob($transport);
        $this->assertNotNull($job->retryUntil());
        for ($i = 0; $i < 5; $i++) {
            (new DeferProviderWork)->handle($job, function (): void {
                app(ProviderRequestReplay::class)->recordPhysicalRequest();
                throw new ProviderDeferred(ProviderDeferred::COOLDOWN, now('UTC')->toImmutable()->addMinute());
            });
        }
        $this->assertSame(3, $job->maxExceptions);
        Bus::assertNothingDispatched();
    }

    public function test_three_real_provider_failures_terminalize_legacy_work(): void
    {
        $job = new FetchCalculatorChainJob('SPY');
        $transport = Mockery::mock(Job::class);
        $transport->shouldReceive('uuid')->andReturn('fixture-failures');
        $transport->shouldReceive('attempts')->andReturn(1);
        $transport->shouldReceive('release')->twice()->with(60);
        $transport->shouldReceive('fail')->once()->with(Mockery::type(ProviderDeferred::class));
        $job->setJob($transport);
        for ($i = 0; $i < 3; $i++) {
            (new DeferProviderWork)->handle($job, function (): void {
                app(ProviderRequestReplay::class)->recordPhysicalRequest();
                throw new ProviderDeferred(ProviderDeferred::RATE_LIMITED, now('UTC')->toImmutable()->addMinute(), 429);
            });
        }
        Bus::assertNothingDispatched();
    }

    private function pressure(bool $blocked): void
    {
        $mock = Mockery::mock(ScheduledFillBackpressure::class);
        $mock->shouldReceive('deferral')->andReturnUsing(fn (): ?ProviderDeferred => $blocked
            ? new ProviderDeferred(ProviderDeferred::BACKPRESSURE, now('UTC')->toImmutable()->addSeconds(20)) : null);
        $this->app->instance(ScheduledFillBackpressure::class, $mock);
    }

    private function publishCatalog(string $symbol, CarbonImmutable $at, string $expiry = '2026-09-18'): void
    {
        $repository = app(CalculatorPublicationRepository::class);
        $run = $repository->startCatalogRun($symbol, ownerKey: 'fixture:'.$symbol, at: $at);
        $repository->freezeCatalog($run['id'], [$expiry], 'massive-contracts', $at, true, $expiry, at: $at);
        $repository->stageAndPublishExpiry($run['id'], $expiry, 'massive-snapshot', $at, $at, [[
            'type' => 'call', 'strike' => 600,
            'bid' => 1.0, 'ask' => 1.2, 'mid' => 1.1, 'implied_volatility' => 0.2,
        ]], $at);
        $this->assertTrue($repository->completeCatalog($run['id'], $at)['advanced']);
    }
}
