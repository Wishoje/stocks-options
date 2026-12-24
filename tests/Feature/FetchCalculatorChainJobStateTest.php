<?php

namespace Tests\Feature;

use App\Jobs\FetchCalculatorChainJob;
use App\Support\CalculatorExecutionFreshness;
use App\Support\CalculatorPublicationRepository;
use App\Support\CalculatorRefreshState;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class FetchCalculatorChainJobStateTest extends TestCase
{
    use DatabaseTransactions;

    private CarbonImmutable $now;

    private CalculatorRefreshState $states;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-08-12 10:00:00', 'America/New_York');
        Carbon::setTestNow($this->now);
        Cache::flush();

        if (DB::getDriverName() === 'sqlite' && ! Schema::hasTable('option_snapshots')) {
            Schema::create('option_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->string('symbol');
                $table->string('ticker');
                $table->string('type');
                $table->decimal('strike', 12, 2);
                $table->date('expiry');
                $table->decimal('bid', 10, 2);
                $table->decimal('ask', 10, 2);
                $table->decimal('mid', 10, 2);
                $table->decimal('implied_volatility', 10, 6)->nullable();
                $table->decimal('underlying_price', 12, 2)->nullable();
                $table->timestamp('fetched_at');
                $table->unique(
                    ['symbol', 'type', 'strike', 'expiry', 'fetched_at'],
                    'option_snapshots_contract_fetch_unique'
                );
            });
        }

        if (DB::getDriverName() === 'sqlite' && ! Schema::hasTable('underlying_quotes')) {
            Schema::create('underlying_quotes', function (Blueprint $table): void {
                $table->id();
                $table->string('symbol')->unique();
                $table->string('source')->nullable();
                $table->decimal('last_price', 14, 6);
                $table->decimal('prev_close', 14, 6)->nullable();
                $table->timestamp('asof');
                $table->timestamps();
            });
        }

        if (DB::getDriverName() === 'sqlite' && ! Schema::hasTable('option_expirations')) {
            Schema::create('option_expirations', function (Blueprint $table): void {
                $table->id();
                $table->string('symbol', 32);
                $table->date('expiration_date');
                $table->timestamps();
                $table->unique(['symbol', 'expiration_date']);
            });
        }

        if (! Schema::hasTable('calculator_publication_runs')) {
            $migration = require database_path(
                'migrations/2026_08_16_000003_create_calculator_publication_tables.php'
            );
            $migration->up();
        }

        config()->set('queue_lanes.isolated', false);
        config()->set('services.massive.concurrency.enabled', false);
        config()->set('services.massive.key', 'massive-test');
        config()->set('services.massive.base', 'https://api.massive.test');
        config()->set('services.massive.mode', 'header');

        $this->states = app(CalculatorRefreshState::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_scheduled_job_moves_from_pending_to_started_to_completed_after_rows_commit(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-success');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                $this->assertSame(
                    CalculatorRefreshState::STATUS_STARTED,
                    $this->states->get('AAPL')['status'] ?? null
                );

                return Http::response([
                    'results' => [[
                        'ticker' => 'O:AAPL260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2.0, 'ask' => 2.2],
                    ]],
                ]);
            }

            return Http::response([
                'results' => [[
                    'last_quote' => ['midpoint' => 150.0],
                ]],
            ]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $state = $this->states->get('AAPL');
        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $state['status'] ?? null);
        $this->assertSame($generation, $state['last_success_generation'] ?? null);
        $this->assertNotNull($state['completed_at'] ?? null);
        $this->assertSame(1, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
        $this->assertNull(DB::table('option_snapshots')->where('symbol', 'AAPL')->value('underlying_price'));
        $catalog = app(CalculatorPublicationRepository::class)->authoritativeCatalog('AAPL');
        $this->assertSame('complete', $catalog['state']);
        $this->assertSame(1, $catalog['expected_count']);
        $this->assertSame(1, $catalog['completed_count']);
        $this->assertSame('2026-08-21', $catalog['expirations'][0]['expiration']);
        $this->assertSame(1, $catalog['expirations'][0]['row_count']);
    }

    public function test_positive_quote_sides_precede_fallbacks_and_iv_is_never_a_price(): void
    {
        $contracts = [
            ['last_quote' => ['midpoint' => 0, 'bid' => 2, 'ask' => 2.4], 'day' => ['close' => 9]],
            ['lastQuote' => ['mid' => 0, 'bid' => 0, 'ask_price' => 1.2], 'fmv' => 9],
            ['last_quote' => ['mid' => 0, 'bid_price' => 0.004]],
            ['lastTrade' => ['price' => 0], 'fmv' => 0.65],
            ['last_trade' => ['p' => 0.45], 'day' => ['close' => 8]],
            ['day' => ['close' => 0.35]],
            ['implied_volatility' => 0.28, 'day' => ['vwap' => 1, 'previous_close' => 2]],
        ];
        foreach ($contracts as $index => &$contract) {
            $contract['details'] = ['expiration_date' => '2027-01-22', 'strike_price' => 200 + $index, 'contract_type' => 'call'];
        }
        unset($contract);
        $this->fakeOptionResponses([$contracts]);
        (new FetchCalculatorChainJob('ADBE'))->handle();

        $rows = app(CalculatorPublicationRepository::class)->publishedExpiry('ADBE', '2027-01-22')['rows'];
        $this->assertSame([2.2, 1.2, 0.004, 0.65, 0.45, 0.35, null], collect($rows)
            ->map(fn ($row) => $row['mid'] === null ? null : (float) $row['mid'])->all());
        $this->assertNull($rows[1]['bid']);
        $this->assertNull($rows[6]['ask']);
        $this->assertSame(0.28, (float) $rows[6]['implied_volatility']);
        $this->assertDatabaseCount('option_snapshots', 7);
    }

    private function enableChainReads(): void
    {
        if (! Schema::hasTable('work_run_slots')) {
            Schema::create('work_run_slots', function (Blueprint $table): void {
                $table->char('key', 64)->primary();
                $table->uuid('current_run_id')->nullable();
            });
        }
        $this->withoutMiddleware();
    }

    public function test_never_priced_full_catalog_tracks_new_dates_and_reuses_fresh_unavailable_chains(): void
    {
        $this->enableChainReads();
        $a = '2026-08-21';
        $b = '2027-01-22';
        $c = '2027-01-29';
        $contract = static fn (string $expiry): array => [
            'details' => ['expiration_date' => $expiry, 'strike_price' => 205, 'contract_type' => 'call'],
            'implied_volatility' => 0.28, 'day' => [],
        ];
        $catalogs = [[$a], [$a, $b], [$a, $b, $c], ['2027-02-19']];
        $this->fakeOptionResponses(array_map(fn ($dates) => array_map($contract, $dates), $catalogs));
        foreach ($catalogs as $index => $dates) {
            [$generation, $token] = $this->claim('ADBE', "never-priced-{$index}");
            (new FetchCalculatorChainJob('ADBE', null, $generation, $token))->handle();
            $this->assertSame('completed', $this->states->get('ADBE')['status']);
            $this->assertTrue(app(CalculatorExecutionFreshness::class)->isFresh('ADBE', null, $this->now));
            $expiry = end($dates);
            foreach ([1, 2] as $view) {
                $response = $this->getJson("/api/option-chain?symbol=ADBE&expiry={$expiry}")
                    ->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('catalog_state', 'complete')
                    ->assertJsonPath('run_state', 'complete')->assertJsonPath('resolved_expiry', $expiry)
                    ->assertJsonPath('selected_chain_state', 'ready')->assertJsonPath('chain.0.mid', null)
                    ->assertJsonPath('chain.0.iv', 0.28)->assertJsonPath('source_asof', null)
                    ->assertJsonPath('publication.retained', false)->assertJsonPath('publication.source_asof', null)
                    ->assertJsonPath('health.option_price_status', 'unavailable')->assertJsonPath('health.price_refresh_due', false);
                $this->assertSame($dates, array_column($response->json('expirations'), 'value'));
                $this->assertSame(array_fill(0, count($dates), null),
                    array_column(array_column($response->json('expirations'), 'publication'), 'source_asof'));
            }
            $this->now = $index === 1 ? $this->now->addDay() : $this->now->addMinutes(15);
            Carbon::setTestNow($this->now);
        }
        $this->assertDatabaseCount('option_snapshots', 0);
        $this->assertDatabaseCount('calculator_publication_runs', 4);
        Http::assertSentCount(8);
    }

    public function test_mixed_catalog_keeps_a_priced_expiry_without_freezing_membership_or_the_other_prices(): void
    {
        $this->enableChainReads();
        $a = '2026-08-21';
        $b = '2027-01-22';
        $c = '2026-08-28';
        $contract = static fn (string $expiry, ?float $close): array => [
            'details' => ['expiration_date' => $expiry, 'strike_price' => 205, 'contract_type' => 'call'],
            'implied_volatility' => 0.28, 'day' => $close === null ? [] : ['close' => $close],
        ];
        $this->fakeOptionResponses([
            [$contract($a, 2), $contract($b, 5)],
            [$contract($a, 2.1), $contract($b, null), $contract($c, 1)],
            [$contract($a, 2.2), $contract($b, null), $contract($c, 1.1)],
            [$contract($a, 2.3), $contract($b, 5.2), $contract($c, 1.2)],
        ]);
        $repository = app(CalculatorPublicationRepository::class);
        (new FetchCalculatorChainJob('ADBE'))->handle();
        $head = $repository->expiryHead('ADBE', $b);
        $before = $this->getJson("/api/option-chain?symbol=ADBE&expiry={$b}")->assertOk()->json();
        $catalog = $repository->catalogHead('ADBE');

        foreach ([[2.1, 1.0], [2.2, 1.1]] as $index => [$priceA, $priceC]) {
            $this->now = $index === 0 ? $this->now->addMinutes(15) : $this->now->addDay();
            Carbon::setTestNow($this->now);
            [$generation, $token] = $this->claim('ADBE', "mixed-{$index}");
            (new FetchCalculatorChainJob('ADBE', null, $generation, $token))->handle();
            $this->assertSame('completed', $this->states->get('ADBE')['status']);
            $this->assertNotSame($catalog, $repository->catalogHead('ADBE'));
            $catalog = $repository->catalogHead('ADBE');
            $this->assertTrue(app(CalculatorExecutionFreshness::class)->isFresh('ADBE', null, $this->now));
            $this->assertSame($head, $repository->expiryHead('ADBE', $b));
            $this->assertDatabaseCount('option_snapshots', 2);

            foreach ([$a => $priceA, $c => $priceC, $b => 5.0] as $expiry => $price) {
                $read = $this->getJson("/api/option-chain?symbol=ADBE&expiry={$expiry}")
                    ->assertOk()->assertJsonPath('resolved_expiry', $expiry)
                    ->assertJsonPath('status', 'ok')->assertJsonPath('catalog_state', 'complete')
                    ->assertJsonPath('run_state', 'complete')->assertJsonPath('failed_count', 0)
                    ->assertJsonPath('completed_count', 3)->assertJsonPath('health.price_refresh_due', false)
                    ->assertJsonPath('publication.retained', $expiry === $b)
                    ->assertJsonPath('health.option_price_status', $expiry === $b ? 'stale' : 'available');
                $this->assertSame([$a, $c, $b], array_column($read->json('expirations'), 'value'));
                $this->assertSame($price, (float) $read->json('chain.0.mid'));
                if ($expiry === $b) {
                    $read->assertJsonPath('snapshot_at', $before['snapshot_at'])
                        ->assertJsonPath('source_asof', $before['source_asof']);
                }
            }
        }
        $this->now = $this->now->addMinutes(15);
        Carbon::setTestNow($this->now);
        [$generation, $token] = $this->claim('ADBE', 'mixed-recovery');
        (new FetchCalculatorChainJob('ADBE', null, $generation, $token))->handle();
        $this->getJson("/api/option-chain?symbol=ADBE&expiry={$b}")->assertOk()
            ->assertJsonPath('publication.retained', false)->assertJsonPath('chain.0.mid', 5.2);
        $this->assertDatabaseCount('option_snapshots', 5);
    }

    public function test_a_delayed_price_can_lose_to_the_prior_head_without_hiding_a_new_unpriced_expiry(): void
    {
        $this->enableChainReads();
        $a = '2026-08-21';
        $b = '2026-08-28';
        $contract = static fn (string $expiry, string $time, ?float $price): array => [
            'details' => ['expiration_date' => $expiry, 'contract_type' => 'call', 'strike_price' => 205],
            'updated' => '2026-08-12T'.$time.':00Z',
            'day' => $price === null ? [] : ['close' => $price],
        ];
        $this->fakeOptionResponses([
            [$contract($a, '14:10', 2.25)],
            [$contract($a, '14:05', 9.99), $contract($b, '14:20', null)],
            [$contract($a, '14:06', 8.88), $contract($b, '14:19', null), $contract('2026-09-04', '14:18', null)],
            [$contract($a, '14:30', null), $contract($b, '14:30', null)],
        ]);
        $repository = app(CalculatorPublicationRepository::class);
        $refresh = function (int $minute): array {
            $this->now = $this->now->setTime(10, $minute);
            Carbon::setTestNow($this->now);
            [$generation, $token] = $this->claim('ADBE', 'delayed-'.$minute);
            (new FetchCalculatorChainJob('ADBE', null, $generation, $token))->handle();

            return app(CalculatorPublicationRepository::class)->latestRunForSymbol('ADBE');
        };
        $refresh(25);
        $prior = $repository->expiryHead('ADBE', $a);
        $before = $this->getJson('/api/option-chain?symbol=ADBE')->assertOk()
            ->assertJsonPath('source_asof', '2026-08-12T14:10:00+00:00')->json();

        $mixed = $refresh(35);
        $this->assertSame([null, null], array_column($mixed['expirations'], 'source_asof'));
        $this->assertSame($prior, $repository->expiryHead('ADBE', $a));
        $this->assertSame('complete', $mixed['run']['status'], $mixed['run']['failure_code'] ?? '');
        $catalog = $repository->catalogHead('ADBE');
        $this->assertSame($mixed['run']['id'], $catalog['current_run_id']);
        $this->assertSame('2026-08-12 14:20:00', substr($catalog['max_source_asof'], 0, 19));
        $this->getJson('/api/option-chain?symbol=ADBE')->assertOk()
            ->assertJsonPath('status', 'ok')->assertJsonPath('publication.id', $before['publication']['id'])
            ->assertJsonPath('source_asof', $before['source_asof'])->assertJsonPath('snapshot_at', $before['snapshot_at'])
            ->assertJsonPath('health.option_price_status', 'stale')->assertJsonPath('chain.0.mid', 2.25);
        $new = $this->getJson('/api/option-chain?symbol=ADBE&expiry='.$b)->assertOk()
            ->assertJsonPath('resolved_expiry', $b)->assertJsonPath('selected_chain_state', 'ready')
            ->assertJsonPath('health.option_price_status', 'unavailable')->assertJsonPath('chain.0.mid', null)
            ->assertJsonPath('source_asof', null)->assertJsonPath('health.price_refresh_due', false);
        $this->assertSame([$a, $b], array_column($new->json('expirations'), 'value'));

        $this->assertSame('superseded', $refresh(45)['run']['status']);
        $this->assertSame($catalog, $repository->catalogHead('ADBE'));
        $this->assertSame('failed', $refresh(55)['run']['status']);
        $this->assertSame($catalog, $repository->catalogHead('ADBE'));
        $this->assertSame($prior, $repository->expiryHead('ADBE', $a));
        $this->assertDatabaseCount('option_snapshots', 1);
    }

    public function test_unpriced_expiry_preserves_priced_heads_and_legacy_on_catalog_and_selected_refresh(): void
    {
        $empty = [
            'details' => ['expiration_date' => '2027-01-22', 'strike_price' => 205, 'contract_type' => 'call'],
            'implied_volatility' => 0.28, 'day' => [],
        ];
        $priced = $empty + ['last_quote' => ['midpoint' => 2.25]];
        $this->fakeOptionResponses([[$priced], [$empty], [$empty]]);
        $repository = app(CalculatorPublicationRepository::class);
        (new FetchCalculatorChainJob('ADBE'))->handle();
        $head = $repository->expiryHead('ADBE', '2027-01-22');
        $catalog = $repository->catalogHead('ADBE');

        [$generation, $token] = $this->claim('ADBE', 'unpriced');
        (new FetchCalculatorChainJob('ADBE', null, $generation, $token))->handle();
        $this->assertSame('failed', $this->states->get('ADBE')['status']);
        $candidate = $repository->latestRunForSymbol('ADBE');
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame(['failed'], array_column($candidate['expirations'], 'readiness'));
        $this->assertSame('option_prices_unavailable', $candidate['expirations'][0]['failure_code']);
        $this->assertSame($catalog, $repository->catalogHead('ADBE'));
        $this->assertSame($head, $repository->expiryHead('ADBE', '2027-01-22'));

        (new FetchCalculatorChainJob('ADBE', '2027-01-22'))->handle();
        $this->assertSame('failed', $repository->latestRunForSymbol('ADBE')['run']['status']);
        $this->assertSame($head, $repository->expiryHead('ADBE', '2027-01-22'));
        $this->assertDatabaseCount('option_snapshots', 1);
        $this->assertSame(2.25, (float) DB::table('option_snapshots')->value('mid'));
    }

    public function test_unpriced_candidate_cannot_hide_priced_legacy_rows_before_the_first_head(): void
    {
        DB::table('option_snapshots')->insert([
            'symbol' => 'ADBE', 'ticker' => 'LEGACY', 'strike' => 205, 'type' => 'call', 'expiry' => '2027-01-22',
            'bid' => 0, 'ask' => 1.25, 'mid' => 0, 'fetched_at' => $this->now->subHour(),
        ]);
        $this->fakeOptionResponses([[[
            'details' => ['expiration_date' => '2027-01-22', 'strike_price' => 205, 'contract_type' => 'call'],
            'last_quote' => ['bid' => -1, 'ask' => 0, 'midpoint' => 0], 'implied_volatility' => 0.28,
        ]]]);
        (new FetchCalculatorChainJob('ADBE'))->handle();
        $this->assertDatabaseCount('calculator_expiry_heads', 0);
        $this->assertDatabaseCount('calculator_catalog_heads', 0);
        $this->assertDatabaseCount('option_snapshots', 1);
    }

    public function test_never_priced_sparse_expiry_keeps_contracts_and_does_not_block_catalog_refreshes(): void
    {
        $sparse = [
            'details' => ['expiration_date' => '2027-01-22', 'strike_price' => 205, 'contract_type' => 'put'],
            'implied_volatility' => 0.28,
        ];
        $priced = [
            'details' => ['expiration_date' => '2027-01-29', 'strike_price' => 205, 'contract_type' => 'call'],
            'last_quote' => ['midpoint' => 2.25],
        ];
        $firstTrade = $sparse + ['day' => ['close' => 0.55], 'updated' => '2026-08-12T13:58:00Z'];
        $this->fakeOptionResponses([
            [$sparse, $priced + ['updated' => '2026-08-12T13:45:00Z']],
            [$sparse, $priced + ['updated' => '2026-08-12T14:00:00Z']],
            [$firstTrade, $priced + ['updated' => '2026-08-12T14:15:00Z']],
        ]);
        $repository = app(CalculatorPublicationRepository::class);
        foreach (['first', 'second'] as $generation) {
            [, $token] = $this->claim('ADBE', $generation);
            (new FetchCalculatorChainJob('ADBE', null, $generation, $token))->handle();
            $this->assertSame('completed', $this->states->get('ADBE')['status']);
            $this->assertSame(2, $repository->authoritativeCatalog('ADBE')['expected_count']);
            $this->assertNull($repository->publishedExpiry('ADBE', '2027-01-22')['rows'][0]['mid']);
            $this->now = $this->now->addMinutes(15);
            Carbon::setTestNow($this->now);
        }
        $this->assertDatabaseCount('option_snapshots', 0);
        (new FetchCalculatorChainJob('ADBE'))->handle();
        $published = $repository->publishedExpiry('ADBE', '2027-01-22');
        $this->assertSame(0.55, (float) $published['rows'][0]['mid']);
        $this->assertSame('2026-08-12 13:58:00', substr($published['source_asof'], 0, 19));
        $this->assertDatabaseCount('option_snapshots', 2);
    }

    private function fakeOptionResponses(array $batches): void
    {
        Http::preventStrayRequests();
        $options = Http::sequence();
        foreach ($batches as $rows) {
            $options->push(['results' => $rows]);
        }
        Http::fake([
            '*/v3/snapshot/options/ADBE*' => $options,
            '*/v3/snapshot?*' => Http::response(['results' => []]),
        ]);
    }

    public function test_terminal_empty_discovery_publishes_a_truthful_empty_catalog(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-empty');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => []]);
            }

            return Http::response(['results' => [['last_quote' => ['midpoint' => 150.0]]]]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $state = $this->states->get('AAPL');
        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $state['status'] ?? null);
        $this->assertNotNull($state['completed_at'] ?? null);
        $this->assertNotNull($state['last_success_at'] ?? null);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
        $run = DB::table('calculator_publication_runs')->where('symbol', 'AAPL')->first();
        $this->assertSame('complete', $run->status);
        $this->assertSame(0, (int) $run->expected_count);
        $this->assertDatabaseHas('calculator_catalog_heads', [
            'symbol' => 'AAPL',
            'current_run_id' => $run->id,
        ]);
    }

    public function test_terminal_empty_discovery_cannot_replace_a_nonempty_last_known_good_catalog(): void
    {
        $publications = app(CalculatorPublicationRepository::class);
        $baselineAt = $this->now->subMinute();
        $baseline = $publications->startCatalogRun(
            'AAPL',
            ownerKey: 'test:nonempty-baseline',
            at: $baselineAt
        );
        $publications->freezeCatalog(
            (string) $baseline['id'],
            ['2026-08-21'],
            'test',
            $baselineAt,
            terminalCursorReached: true,
            at: $baselineAt
        );
        $baselinePublication = $publications->stageAndPublishExpiry(
            (string) $baseline['id'],
            '2026-08-21',
            'test',
            $baselineAt,
            $baselineAt,
            [[
                'ticker' => 'CANONICAL-LKG',
                'type' => 'call',
                'strike' => 150,
                'bid' => 2,
                'ask' => 2.2,
                'mid' => 2.1,
                'implied_volatility' => 0.2,
            ]],
            $baselineAt
        );
        $publications->completeCatalog((string) $baseline['id'], $baselineAt);
        DB::table('option_snapshots')->insert([
            'symbol' => 'AAPL',
            'ticker' => 'LEGACY-LKG',
            'type' => 'call',
            'strike' => 150,
            'expiry' => '2026-08-21',
            'bid' => 2,
            'ask' => 2.2,
            'mid' => 2.1,
            'implied_volatility' => 0.2,
            'underlying_price' => 150,
            'fetched_at' => $baselineAt,
        ]);

        [$generation, $token] = $this->claim('AAPL', 'generation-empty-after-nonempty');
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => []]);
            }

            return Http::response(['results' => [['last_quote' => ['midpoint' => 151.0]]]]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $this->states->get('AAPL')['status']);
        $candidate = $publications->latestRunForSymbol('AAPL');
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame('provider_empty_after_nonempty', $candidate['run']['failure_code']);
        $this->assertSame($baseline['id'], $publications->catalogHead('AAPL')['current_run_id']);
        $this->assertSame(
            $baselinePublication['publication_id'],
            $publications->expiryHead('AAPL', '2026-08-21')['current_publication_id']
        );
        $this->assertSame('CANONICAL-LKG', $publications->publishedExpiry(
            'AAPL',
            '2026-08-21'
        )['rows'][0]['ticker']);
        $this->assertSame(1, DB::table('calculator_expiry_publications')->count());
        $this->assertSame(1, DB::table('calculator_expiry_publication_rows')->count());
        $this->assertSame(1, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
        $this->assertSame(
            'LEGACY-LKG',
            DB::table('option_snapshots')->where('symbol', 'AAPL')->value('ticker')
        );
    }

    public function test_first_canonical_empty_discovery_cannot_hide_legacy_last_known_good_rows(): void
    {
        $legacyAt = $this->now->subMinute();
        DB::table('option_snapshots')->insert([
            'symbol' => 'AAPL',
            'ticker' => 'LEGACY-ONLY-LKG',
            'type' => 'call',
            'strike' => 150,
            'expiry' => '2026-08-21',
            'bid' => 2,
            'ask' => 2.2,
            'mid' => 2.1,
            'implied_volatility' => 0.2,
            'underlying_price' => 150,
            'fetched_at' => $legacyAt,
        ]);
        [$generation, $token] = $this->claim('AAPL', 'generation-empty-over-legacy');
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => []]);
            }

            return Http::response(['results' => [['last_quote' => ['midpoint' => 151.0]]]]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $this->states->get('AAPL')['status']);
        $candidate = app(CalculatorPublicationRepository::class)->latestRunForSymbol('AAPL');
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame('provider_empty_after_nonempty', $candidate['run']['failure_code']);
        $this->assertNull(app(CalculatorPublicationRepository::class)->catalogHead('AAPL'));
        $this->assertSame(0, DB::table('calculator_expiry_publications')->count());
        $this->assertSame(0, DB::table('calculator_expiry_publication_rows')->count());
        $this->assertSame(1, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
        $this->assertSame(
            'LEGACY-ONLY-LKG',
            DB::table('option_snapshots')->where('symbol', 'AAPL')->value('ticker')
        );
    }

    public function test_selected_expiry_publication_does_not_create_a_partial_legacy_symbol_cohort(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => [[
                    'ticker' => 'O:AAPL260821C00150000',
                    'details' => [
                        'contract_type' => 'call',
                        'strike_price' => 150,
                        'expiration_date' => '2026-08-21',
                    ],
                    'last_quote' => ['bid' => 2, 'ask' => 2.2],
                ]]]);
            }

            return Http::response(['results' => [['last_quote' => ['midpoint' => 150.0]]]]);
        });

        (new FetchCalculatorChainJob('AAPL', '2026-08-21'))->handle();

        $publications = app(CalculatorPublicationRepository::class);
        $published = $publications->publishedExpiry('AAPL', '2026-08-21');
        $this->assertSame('O:AAPL260821C00150000', $published['rows'][0]['ticker']);
        $this->assertSame('complete', $publications->run($published['run_id'])['status']);
        $this->assertNull($publications->catalogHead('AAPL'));
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_adjusted_same_strike_contracts_publish_without_collapsing_identity(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-adjusted-contracts');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => [
                    [
                        'ticker' => 'O:AAPL260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2, 'ask' => 2.2],
                    ],
                    [
                        'ticker' => 'O:AAPL1260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 3, 'ask' => 3.2],
                    ],
                ]]);
            }

            return Http::response(['results' => [['last_quote' => ['midpoint' => 150.0]]]]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $this->states->get('AAPL')['status']);
        $published = app(CalculatorPublicationRepository::class)
            ->publishedExpiry('AAPL', '2026-08-21');
        $this->assertSame(2, $published['row_count']);
        $this->assertSame(
            ['O:AAPL1260821C00150000', 'O:AAPL260821C00150000'],
            collect($published['rows'])->pluck('ticker')->sort()->values()->all()
        );
        $this->assertCount(2, collect($published['rows'])->pluck('contract_key')->unique());
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_discovered_expiry_with_no_usable_rows_blocks_complete_catalog(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-unusable-expiry');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => [
                    [
                        'ticker' => 'O:AAPL260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2, 'ask' => 2.2],
                    ],
                    [
                        'ticker' => 'O:AAPL260828X00150000',
                        'details' => [
                            'contract_type' => 'unknown',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-28',
                        ],
                        'last_quote' => ['bid' => 1, 'ask' => 1.2],
                    ],
                ]]);
            }

            return Http::response(['results' => [['last_quote' => ['midpoint' => 150.0]]]]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $this->states->get('AAPL')['status']);
        $publications = app(CalculatorPublicationRepository::class);
        $candidate = $publications->latestRunForSymbol('AAPL');
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame(2, (int) $candidate['run']['expected_count']);
        $this->assertSame(1, (int) $candidate['run']['completed_count']);
        $this->assertSame(1, (int) $candidate['run']['failed_count']);
        $this->assertSame('expiration_failed', $candidate['run']['failure_code']);
        $this->assertNotNull($candidate['run']['completed_at']);
        $failed = collect($candidate['expirations'])->firstWhere('expiration', '2026-08-28');
        $this->assertSame('failed', $failed['readiness']);
        $this->assertSame('expected_expiry_missing', $failed['failure_code']);
        $this->assertNull($publications->catalogHead('AAPL'));
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_catalog_membership_preserves_zero_dte_and_excludes_noncanonical_or_expired_dates(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-date-membership');

        $contract = static fn (string $ticker, string $expiration, float $strike): array => [
            'ticker' => $ticker,
            'details' => [
                'contract_type' => 'call',
                'strike_price' => $strike,
                'expiration_date' => $expiration,
            ],
            'last_quote' => ['bid' => 1, 'ask' => 1.2],
        ];

        Http::fake(function (Request $request) use ($contract) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => [
                    $contract('ZERO-DTE', '2026-08-12', 150),
                    $contract('FUTURE', '2026-08-21', 151),
                    $contract('EXPIRED', '2026-08-11', 152),
                    $contract('NONCANONICAL', '2026-08-28T00:00:00Z', 153),
                    $contract('INVALID-DATE', '2026-02-30', 154),
                ]]);
            }

            return Http::response(['results' => [['last_quote' => ['midpoint' => 150.0]]]]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $this->states->get('AAPL')['status']);
        $catalog = app(CalculatorPublicationRepository::class)->authoritativeCatalog('AAPL');
        $this->assertSame('complete', $catalog['state']);
        $this->assertSame(
            ['2026-08-12', '2026-08-21'],
            collect($catalog['expirations'])->pluck('expiration')->all()
        );
        $this->assertSame(
            ['FUTURE', 'ZERO-DTE'],
            DB::table('option_snapshots')->where('symbol', 'AAPL')->orderBy('ticker')->pluck('ticker')->all()
        );
    }

    public function test_a_timestamped_real_one_hundred_dollar_quote_and_provider_iv_are_persisted(): void
    {
        [$generation, $token] = $this->claim('EXACT', 'generation-exact-price');
        $asofNanoseconds = $this->now->utc()->format('U').'000000000';

        Http::fake(function (Request $request) use ($asofNanoseconds) {
            if (str_contains($request->url(), '/v3/snapshot/options/EXACT')) {
                return Http::response([
                    'results' => [[
                        'ticker' => 'O:EXACT260821C00100000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 100,
                            'expiration_date' => '2026-08-21',
                        ],
                        'implied_volatility' => 0.25,
                        'last_quote' => ['bid' => 2.0, 'ask' => 2.2],
                    ]],
                ]);
            }

            return Http::response([
                'results' => [[
                    'updated' => $asofNanoseconds,
                    'last_quote' => ['midpoint' => 100.0],
                ]],
            ]);
        });

        (new FetchCalculatorChainJob('EXACT', null, $generation, $token))->handle();

        $quote = DB::table('underlying_quotes')->where('symbol', 'EXACT')->first();
        $snapshot = DB::table('option_snapshots')->where('symbol', 'EXACT')->first();
        $this->assertSame(100.0, (float) $quote->last_price);
        $this->assertSame('massive-v3-snapshot', $quote->source);
        $this->assertSame(100.0, (float) $snapshot->underlying_price);
        $this->assertSame(0.25, (float) $snapshot->implied_volatility);
        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $this->states->get('EXACT')['status']);
        $published = app(CalculatorPublicationRepository::class)
            ->publishedExpiry('EXACT', '2026-08-21');
        $this->assertSame(0.25, (float) $published['rows'][0]['implied_volatility']);
        $this->assertSame('O:EXACT260821C00100000', $published['rows'][0]['ticker']);
    }

    public function test_http_failure_after_a_page_cannot_replace_the_complete_catalog(): void
    {
        $publications = app(CalculatorPublicationRepository::class);
        $baselineAt = $this->now->subMinute();
        $baseline = $publications->startCatalogRun(
            'AAPL',
            ownerKey: 'test:baseline',
            at: $baselineAt
        );
        $publications->freezeCatalog(
            (string) $baseline['id'],
            ['2026-08-21'],
            'test',
            $baselineAt,
            terminalCursorReached: true,
            at: $baselineAt
        );
        $publication = $publications->stageAndPublishExpiry(
            (string) $baseline['id'],
            '2026-08-21',
            'test',
            $baselineAt,
            $baselineAt,
            [[
                'ticker' => 'BASELINE',
                'type' => 'call',
                'strike' => 150,
                'bid' => 2,
                'ask' => 2.2,
                'mid' => 2.1,
                'implied_volatility' => 0.2,
            ]],
            $baselineAt
        );
        $publications->completeCatalog((string) $baseline['id'], $baselineAt);

        [$generation, $token] = $this->claim('AAPL', 'generation-http-failure');
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                if (($query['cursor'] ?? null) === 'http-failure-page-2') {
                    return Http::response(['error' => 'provider unavailable'], 503);
                }

                return Http::response([
                    'results' => [[
                        'ticker' => 'NEW-PARTIAL',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 151,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 1.9, 'ask' => 2.1],
                    ]],
                    'next_url' => 'https://api.massive.test/v3/snapshot/options/AAPL?cursor=http-failure-page-2',
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(
            CalculatorRefreshState::STATUS_FAILED,
            $this->states->get('AAPL')['status'] ?? null
        );
        $head = $publications->catalogHead('AAPL');
        $this->assertSame($baseline['id'], $head['current_run_id']);
        $expiry = $publications->publishedExpiry('AAPL', '2026-08-21');
        $this->assertSame($publication['publication_id'], $expiry['publication_id']);
        $this->assertSame('BASELINE', $expiry['rows'][0]['ticker']);
        $candidate = $publications->latestRunForSymbol('AAPL');
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame('provider_http_error', $candidate['run']['failure_code']);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_empty_intermediate_page_follows_its_next_cursor_before_publishing(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-empty-intermediate');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                if (($query['cursor'] ?? null) === 'empty-page-2') {
                    return Http::response(['results' => [[
                        'ticker' => 'O:AAPL260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2, 'ask' => 2.2],
                    ]]]);
                }

                return Http::response([
                    'results' => [],
                    'next_url' => 'https://api.massive.test/v3/snapshot/options/AAPL?cursor=empty-page-2',
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $this->states->get('AAPL')['status']);
        $this->assertSame(1, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
        $catalog = app(CalculatorPublicationRepository::class)->authoritativeCatalog('AAPL');
        $this->assertSame('complete', $catalog['state']);
        $this->assertSame(['2026-08-21'], collect($catalog['expirations'])->pluck('expiration')->all());
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['cursor'] ?? null) === 'empty-page-2';
        });
    }

    public function test_malformed_success_payload_cannot_replace_the_last_complete_catalog(): void
    {
        $publications = app(CalculatorPublicationRepository::class);
        $baselineAt = $this->now->subMinute();
        $baseline = $publications->startCatalogRun('AAPL', ownerKey: 'test:malformed-baseline', at: $baselineAt);
        $publications->freezeCatalog(
            (string) $baseline['id'],
            ['2026-08-21'],
            'test',
            $baselineAt,
            terminalCursorReached: true,
            at: $baselineAt
        );
        $baselinePublication = $publications->stageAndPublishExpiry(
            (string) $baseline['id'],
            '2026-08-21',
            'test',
            $baselineAt,
            $baselineAt,
            [[
                'ticker' => 'BASELINE',
                'type' => 'call',
                'strike' => 150,
                'bid' => 2,
                'ask' => 2.2,
                'mid' => 2.1,
            ]],
            $baselineAt
        );
        $publications->completeCatalog((string) $baseline['id'], $baselineAt);
        [$generation, $token] = $this->claim('AAPL', 'generation-invalid-payload');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['status' => 'OK']);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $this->states->get('AAPL')['status']);
        $this->assertSame($baseline['id'], $publications->catalogHead('AAPL')['current_run_id']);
        $this->assertSame(
            $baselinePublication['publication_id'],
            $publications->expiryHead('AAPL', '2026-08-21')['current_publication_id']
        );
        $candidate = $publications->latestRunForSymbol('AAPL');
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame('provider_invalid_payload', $candidate['run']['failure_code']);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_pagination_cap_does_not_write_partial_legacy_snapshots(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-pagination-cap');
        $page = 0;

        Http::fake(function (Request $request) use (&$page) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                $page++;

                return Http::response([
                    'results' => [[
                        'ticker' => 'O:AAPL260821C'.str_pad((string) $page, 8, '0', STR_PAD_LEFT),
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 100 + $page,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 1, 'ask' => 1.2],
                    ]],
                    'next_url' => 'https://api.massive.test/v3/snapshot/options/AAPL?cursor=calculator-cap-page-'.($page + 1),
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $expectedPages = max(50, (int) env('CALC_CHAIN_MAX_PAGES', 150));
        $this->assertSame($expectedPages, $page);
        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $this->states->get('AAPL')['status']);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
        $this->assertNull(app(CalculatorPublicationRepository::class)->catalogHead('AAPL'));
        $candidate = app(CalculatorPublicationRepository::class)->latestRunForSymbol('AAPL');
        $this->assertSame('capped', $candidate['run']['status']);
        $this->assertSame('discovery_capped', $candidate['run']['failure_code']);
    }

    public function test_bearer_auth_preserves_the_provider_cursor_for_a_catalog_page(): void
    {
        config()->set('services.massive.mode', 'bearer');
        [$generation, $token] = $this->claim('AAPL', 'generation-bearer-cursor');
        $chainQueries = [];

        Http::fake(function (Request $request) use (&$chainQueries) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/v3/snapshot/options/AAPL') {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $chainQueries[] = $query;

                if (($query['cursor'] ?? null) === 'catalog-page-2') {
                    return Http::response(['results' => [[
                        'ticker' => 'O:AAPL260821P00151000',
                        'details' => [
                            'contract_type' => 'put',
                            'strike_price' => 151,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2.5, 'ask' => 2.7],
                    ]]]);
                }

                return Http::response([
                    'results' => [[
                        'ticker' => 'O:AAPL260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2, 'ask' => 2.2],
                    ]],
                    'next_url' => 'https://api.massive.test/v3/snapshot/options/AAPL?cursor=catalog-page-2',
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertCount(2, $chainQueries);
        $this->assertSame('catalog-page-2', $chainQueries[1]['cursor'] ?? null);
        $this->assertSame('250', (string) ($chainQueries[1]['limit'] ?? null));
        $this->assertSame('strike_price', $chainQueries[1]['sort'] ?? null);
        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $this->states->get('AAPL')['status']);
        $this->assertSame(2, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_bearer_auth_preserves_the_provider_cursor_for_a_selected_expiry_page(): void
    {
        config()->set('services.massive.mode', 'bearer');
        $chainQueries = [];

        Http::fake(function (Request $request) use (&$chainQueries) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/v3/snapshot/options/AAPL') {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $chainQueries[] = $query;

                if (($query['cursor'] ?? null) === 'expiry-page-2') {
                    return Http::response(['results' => [[
                        'ticker' => 'O:AAPL260821P00151000',
                        'details' => [
                            'contract_type' => 'put',
                            'strike_price' => 151,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2.5, 'ask' => 2.7],
                    ]]]);
                }

                return Http::response([
                    'results' => [[
                        'ticker' => 'O:AAPL260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2, 'ask' => 2.2],
                    ]],
                    'next_url' => 'https://api.massive.test/v3/snapshot/options/AAPL?cursor=expiry-page-2',
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', '2026-08-21'))->handle();

        $this->assertCount(2, $chainQueries);
        $this->assertSame('2026-08-21', $chainQueries[0]['expiration_date'] ?? null);
        $this->assertSame('expiry-page-2', $chainQueries[1]['cursor'] ?? null);
        $this->assertSame('2026-08-21', $chainQueries[1]['expiration_date'] ?? null);
        $published = app(CalculatorPublicationRepository::class)
            ->publishedExpiry('AAPL', '2026-08-21');
        $this->assertSame(2, $published['row_count']);
        $this->assertSame('complete', app(CalculatorPublicationRepository::class)
            ->run($published['run_id'])['status']);
    }

    public function test_query_auth_appends_the_api_key_without_replacing_the_provider_cursor(): void
    {
        config()->set('services.massive.mode', 'query');
        [$generation, $token] = $this->claim('AAPL', 'generation-query-cursor');
        $chainQueries = [];

        Http::fake(function (Request $request) use (&$chainQueries) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/v3/snapshot/options/AAPL') {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $chainQueries[] = $query;

                if (($query['cursor'] ?? null) === 'query-page-2') {
                    return Http::response(['results' => [[
                        'ticker' => 'O:AAPL260821P00151000',
                        'details' => [
                            'contract_type' => 'put',
                            'strike_price' => 151,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2.5, 'ask' => 2.7],
                    ]]]);
                }

                return Http::response([
                    'results' => [[
                        'ticker' => 'O:AAPL260821C00150000',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 2, 'ask' => 2.2],
                    ]],
                    'next_url' => 'https://api.massive.test/v3/snapshot/options/AAPL?cursor=query-page-2',
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertCount(2, $chainQueries);
        $this->assertSame('massive-test', $chainQueries[0]['apiKey'] ?? null);
        $this->assertSame('query-page-2', $chainQueries[1]['cursor'] ?? null);
        $this->assertSame('massive-test', $chainQueries[1]['apiKey'] ?? null);
        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $this->states->get('AAPL')['status']);
        $this->assertSame(2, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_untrusted_cursor_origin_is_rejected_without_forwarding_provider_credentials(): void
    {
        config()->set('services.massive.mode', 'bearer');
        [$generation, $token] = $this->claim('AAPL', 'generation-untrusted-cursor');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response([
                    'results' => [[
                        'ticker' => 'UNTRUSTED-PARTIAL',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 1, 'ask' => 1.2],
                    ]],
                    'next_url' => 'https://attacker.invalid/v3/snapshot/options/AAPL?cursor=stolen',
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        Http::assertNotSent(
            fn (Request $request): bool => parse_url($request->url(), PHP_URL_HOST) === 'attacker.invalid'
        );
        $candidate = app(CalculatorPublicationRepository::class)->latestRunForSymbol('AAPL');
        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $this->states->get('AAPL')['status']);
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame('provider_cursor_scope_violation', $candidate['run']['failure_code']);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_repeated_pagination_cursor_fails_closed_without_legacy_rows(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-pagination-cycle');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response([
                    'results' => [[
                        'ticker' => 'CYCLE-PARTIAL',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 1, 'ask' => 1.2],
                    ]],
                    'next_url' => 'https://api.massive.test/v3/snapshot/options/AAPL?cursor=cycle-page',
                ]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $this->states->get('AAPL')['status']);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
        $this->assertNull(app(CalculatorPublicationRepository::class)->catalogHead('AAPL'));
        $candidate = app(CalculatorPublicationRepository::class)->latestRunForSymbol('AAPL');
        $this->assertSame('failed', $candidate['run']['status']);
        $this->assertSame('provider_pagination_cycle', $candidate['run']['failure_code']);
    }

    public function test_older_bulk_candidate_cannot_write_legacy_rows_over_a_newer_expiry_publication(): void
    {
        $publications = app(CalculatorPublicationRepository::class);
        $generation = 'generation-older-bulk';
        $olderAt = $this->now->subMinutes(2);
        $olderRun = $publications->startCatalogRun(
            'AAPL',
            ownerKey: 'scheduler:'.$generation,
            purpose: 'scheduled_catalog',
            at: $olderAt
        );
        $newerAt = $this->now->subMinute();
        $newer = $publications->startSelectedExpiryRun(
            'AAPL',
            '2026-08-21',
            ownerKey: 'test:newer-interactive',
            at: $newerAt
        );
        $newerPublication = $publications->stageAndPublishExpiry(
            (string) $newer['id'],
            '2026-08-21',
            'test',
            $newerAt,
            $newerAt,
            [[
                'ticker' => 'NEWER-INTERACTIVE',
                'type' => 'call',
                'strike' => 150,
                'bid' => 3,
                'ask' => 3.2,
                'mid' => 3.1,
            ]],
            $newerAt
        );
        [, $token] = $this->claim('AAPL', $generation);
        $olderTimestamp = $olderAt->utc()->format('U').'000000000';

        Http::fake(function (Request $request) use ($olderTimestamp) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => [[
                    'ticker' => 'OLDER-BULK',
                    'updated' => $olderTimestamp,
                    'details' => [
                        'contract_type' => 'call',
                        'strike_price' => 150,
                        'expiration_date' => '2026-08-21',
                    ],
                    'last_quote' => ['bid' => 1, 'ask' => 1.2],
                ]]]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $this->assertSame('complete', $publications->run((string) $olderRun['id'])['status']);
        $this->assertSame(
            $newerPublication['publication_id'],
            $publications->expiryHead('AAPL', '2026-08-21')['current_publication_id']
        );
        $this->assertSame('NEWER-INTERACTIVE', $publications
            ->publishedExpiry('AAPL', '2026-08-21')['rows'][0]['ticker']);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_retry_resumes_the_frozen_run_without_replacing_an_already_ready_expiry(): void
    {
        $generation = 'generation-resume-frozen';
        $publications = app(CalculatorPublicationRepository::class);
        $baselineAt = $this->now->subMinute();
        $run = $publications->startCatalogRun(
            'AAPL',
            ownerKey: 'scheduler:'.$generation,
            purpose: 'scheduled_catalog',
            at: $baselineAt
        );
        $publications->freezeCatalog(
            (string) $run['id'],
            ['2026-08-21', '2026-08-28'],
            'massive-options-snapshot',
            $baselineAt,
            terminalCursorReached: true,
            discoveryHorizon: '2026-08-28',
            at: $baselineAt
        );
        $first = $publications->stageAndPublishExpiry(
            (string) $run['id'],
            '2026-08-21',
            'massive-options-snapshot',
            $baselineAt,
            $baselineAt,
            [[
                'ticker' => 'READY-FIRST',
                'type' => 'call',
                'strike' => 150,
                'bid' => 2,
                'ask' => 2.2,
                'mid' => 2.1,
            ]],
            $baselineAt
        );
        [, $token] = $this->claim('AAPL', $generation);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v3/snapshot/options/AAPL')) {
                return Http::response(['results' => [
                    [
                        'ticker' => 'CHANGED-FIRST',
                        'details' => [
                            'contract_type' => 'call',
                            'strike_price' => 150,
                            'expiration_date' => '2026-08-21',
                        ],
                        'last_quote' => ['bid' => 3, 'ask' => 3.2],
                    ],
                    [
                        'ticker' => 'READY-SECOND',
                        'details' => [
                            'contract_type' => 'put',
                            'strike_price' => 151,
                            'expiration_date' => '2026-08-28',
                        ],
                        'last_quote' => ['bid' => 2.5, 'ask' => 2.7],
                    ],
                ]]);
            }

            return Http::response(['results' => []]);
        });

        (new FetchCalculatorChainJob('AAPL', null, $generation, $token))->handle();

        $manifest = $publications->runManifest((string) $run['id']);
        $this->assertSame('complete', $manifest['run']['status']);
        $this->assertSame(2, (int) $manifest['run']['completed_count']);
        $this->assertSame(2, DB::table('calculator_expiry_publications')
            ->where('run_id', $run['id'])->count());
        $stillFirst = $publications->publishedExpiry('AAPL', '2026-08-21');
        $this->assertSame($first['publication_id'], $stillFirst['publication_id']);
        $this->assertSame('READY-FIRST', $stillFirst['rows'][0]['ticker']);
        $second = $publications->publishedExpiry('AAPL', '2026-08-28');
        $this->assertSame('READY-SECOND', $second['rows'][0]['ticker']);
        $this->assertSame(0, DB::table('option_snapshots')->where('symbol', 'AAPL')->count());
    }

    public function test_terminal_exception_marks_only_the_current_claim_failed(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-terminal');
        $job = new FetchCalculatorChainJob('AAPL', null, $generation, $token);

        $job->failed(new RuntimeException('provider failed'));

        $state = $this->states->get('AAPL');
        $this->assertSame(CalculatorRefreshState::STATUS_FAILED, $state['status'] ?? null);
        $this->assertSame('terminal_exception:RuntimeException', $state['failure_reason'] ?? null);
        $run = app(CalculatorPublicationRepository::class)->latestRunForSymbol('AAPL');
        $this->assertSame('failed', $run['run']['status']);
        $this->assertSame('terminal_exception', $run['run']['failure_code']);
    }

    public function test_scheduler_identity_uses_generation_but_not_random_claim_token(): void
    {
        $first = new FetchCalculatorChainJob('AAPL', null, 'generation-a', 'token-a');
        $sameGeneration = new FetchCalculatorChainJob('AAPL', null, 'generation-a', 'token-b');
        $nextGeneration = new FetchCalculatorChainJob('AAPL', null, 'generation-b', 'token-c');

        $this->assertSame($first->idempotencyKey(), $sameGeneration->idempotencyKey());
        $this->assertNotSame($first->idempotencyKey(), $nextGeneration->idempotencyKey());
    }

    public function test_completed_generation_cannot_regress_to_started_after_redelivery(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-completed');
        $this->assertTrue($this->states->markStarted('AAPL', $generation, $token, 1, $this->now));
        $this->assertTrue($this->states->markCompleted('AAPL', $generation, $token, $this->now));

        Cache::put('calculator:refresh-active:v1:catalog:AAPL', [
            'generation' => $generation,
            'claim_token' => $token,
        ], $this->now->addHour());

        $this->assertFalse($this->states->markStarted(
            'AAPL',
            $generation,
            $token,
            2,
            $this->now->addMinute()
        ));
        $this->assertSame(CalculatorRefreshState::STATUS_COMPLETED, $this->states->get('AAPL')['status']);
    }

    public function test_claim_rechecks_freshness_atomically_after_scheduler_bulk_read(): void
    {
        [$generation, $token] = $this->claim('AAPL', 'generation-race-winner');
        $this->states->markStarted('AAPL', $generation, $token, 1, $this->now);
        $this->states->markCompleted('AAPL', $generation, $token, $this->now);

        $losingClaim = $this->states->claim(
            'AAPL',
            'generation-race-loser',
            'calculator',
            $this->now,
            $this->now->subMinutes(10)
        );

        $this->assertNull($losingClaim);
        $this->assertSame('generation-race-winner', $this->states->get('AAPL')['generation']);
    }

    public function test_repeated_failures_back_off_exponentially_and_success_resets_the_count(): void
    {
        [$firstGeneration, $firstToken] = $this->claim('AAPL', 'generation-failure-one');
        $this->states->markStarted('AAPL', $firstGeneration, $firstToken, 1, $this->now);
        $this->states->markFailed('AAPL', $firstGeneration, $firstToken, 'no_contracts', $this->now);

        $secondAt = $this->now->addMinutes(5);
        $secondToken = $this->states->claim('AAPL', 'generation-failure-two', 'calculator', $secondAt);
        $this->assertNotNull($secondToken);
        $this->states->markStarted('AAPL', 'generation-failure-two', $secondToken, 1, $secondAt);
        $this->states->markFailed('AAPL', 'generation-failure-two', $secondToken, 'no_contracts', $secondAt);

        $failed = $this->states->get('AAPL');
        $this->assertSame(2, $failed['failure_count'] ?? null);
        $this->assertSame(
            $secondAt->addMinutes(10)->timestamp,
            CarbonImmutable::parse($failed['next_eligible_at'])->timestamp
        );

        $recoveryAt = $secondAt->addMinutes(10);
        $recoveryToken = $this->states->claim('AAPL', 'generation-recovered', 'calculator', $recoveryAt);
        $this->assertNotNull($recoveryToken);
        $this->states->markStarted('AAPL', 'generation-recovered', $recoveryToken, 1, $recoveryAt);
        $this->states->markCompleted('AAPL', 'generation-recovered', $recoveryToken, $recoveryAt);

        $this->assertSame(0, $this->states->get('AAPL')['failure_count'] ?? null);
    }

    /** @return array{string, string} */
    private function claim(string $symbol, string $generation): array
    {
        $token = $this->states->claim($symbol, $generation, 'calculator', $this->now);
        $this->assertNotNull($token);

        return [$generation, $token];
    }
}
