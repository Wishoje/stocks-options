<?php

namespace Tests\Feature;

use App\Support\CalculatorPublicationRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CalculatorPublicationRepositoryTest extends TestCase
{
    private CalculatorPublicationRepository $publications;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('calculator_publication_runs')) {
            $migration = require database_path(
                'migrations/2026_08_16_000003_create_calculator_publication_tables.php'
            );
            $migration->up();
        }
        if (! Schema::hasTable('option_snapshots')) {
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
                $table->index(['symbol', 'expiry']);
            });
        }
        if (! Schema::hasTable('option_expirations')) {
            Schema::create('option_expirations', function (Blueprint $table): void {
                $table->id();
                $table->string('symbol', 32);
                $table->date('expiration_date');
                $table->timestamps();
                $table->unique(['symbol', 'expiration_date']);
            });
        }

        foreach ([
            'calculator_expiry_heads',
            'calculator_catalog_heads',
            'calculator_run_expirations',
            'calculator_expiry_publication_rows',
            'calculator_expiry_publications',
            'calculator_publication_runs',
            'calculator_symbol_generations',
        ] as $table) {
            DB::table($table)->delete();
        }
        DB::table('option_snapshots')->delete();
        DB::table('option_expirations')->delete();

        $this->publications = new CalculatorPublicationRepository;
    }

    protected function tearDown(): void
    {
        foreach ([
            'calculator_expiry_heads',
            'calculator_catalog_heads',
            'calculator_run_expirations',
            'calculator_expiry_publication_rows',
            'calculator_expiry_publications',
            'calculator_publication_runs',
            'calculator_symbol_generations',
        ] as $table) {
            DB::table($table)->delete();
        }
        DB::table('option_snapshots')->delete();
        DB::table('option_expirations')->delete();

        parent::tearDown();
    }

    public function test_generations_are_monotonic_per_symbol_and_independent_from_optional_work_runs(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $first = $this->publications->startCatalogRun(' spy ', ownerKey: 'scheduler:first', at: $at);
        $second = $this->publications->startSelectedExpiryRun(
            'SPY',
            '2026-08-21',
            workRunId: '11111111-1111-4111-8111-111111111111',
            at: $at->addSecond()
        );
        $retry = $this->publications->startSelectedExpiryRun(
            'SPY',
            '2026-08-21',
            workRunId: '11111111-1111-4111-8111-111111111111',
            at: $at->addSeconds(2)
        );
        $other = $this->publications->startCatalogRun(
            'QQQ',
            ownerKey: 'scheduler:first',
            at: $at->addSeconds(3)
        );

        $this->assertSame('SPY', $first['symbol']);
        $this->assertSame(1, (int) $first['generation']);
        $this->assertNull($first['work_run_id']);
        $this->assertSame(2, (int) $second['generation']);
        $this->assertSame($second['id'], $retry['id']);
        $this->assertSame(2, (int) $retry['generation']);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $second['work_run_id']);
        $this->assertSame(1, (int) $other['generation']);
        $this->assertSame(
            $second['id'],
            $this->publications->runForWorkRun(
                '11111111-1111-4111-8111-111111111111'
            )['run']['id']
        );
        $this->assertSame($second['id'], $this->publications->latestRunForSymbol('SPY')['run']['id']);

        try {
            $this->publications->startCatalogRun(
                'QQQ',
                workRunId: '11111111-1111-4111-8111-111111111111',
                at: $at->addSeconds(4)
            );
            $this->fail('One durable work run must not own multiple publication scopes.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('multiple calculator publication scopes', $exception->getMessage());
        }
        $this->assertSame(3, DB::table('calculator_publication_runs')->count());
    }

    public function test_catalog_membership_is_absent_until_terminal_discovery_is_frozen_and_then_immutable(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $run = $this->publications->startCatalogRun('SPY', ownerKey: 'test:freeze', at: $at);

        $this->assertSame(0, DB::table('calculator_run_expirations')->count());
        $this->expectExceptionForStageBeforeFreeze((string) $run['id'], $at);
        try {
            $this->publications->freezeCatalog(
                (string) $run['id'],
                ['2026-08-21'],
                'massive-contracts',
                $at,
                false,
                '2026-11-20',
                at: $at
            );
            $this->fail('A non-terminal discovery must not freeze expected expirations.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('terminal discovery cursor', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('calculator_run_expirations')->count());

        $frozen = $this->publications->freezeCatalog(
            (string) $run['id'],
            ['2026-09-18', '2026-08-21', '2026-08-21'],
            'massive-contracts',
            $at,
            true,
            '2026-11-20',
            at: $at
        );
        $this->assertSame(2, (int) $frozen['expected_count']);
        $this->assertSame(2, DB::table('calculator_run_expirations')->count());
        $this->assertTrue((bool) $frozen['discovery_terminal']);

        $same = $this->publications->freezeCatalog(
            (string) $run['id'],
            ['2026-08-21', '2026-09-18'],
            'massive-contracts',
            $at,
            true,
            '2026-11-20',
            at: $at->addMinute()
        );
        $this->assertSame($frozen['expected_expirations_hash'], $same['expected_expirations_hash']);

        $this->expectException(LogicException::class);
        $this->publications->freezeCatalog(
            (string) $run['id'],
            ['2026-08-21'],
            'massive-contracts',
            $at,
            true,
            '2026-11-20',
            at: $at->addMinutes(2)
        );
    }

    public function test_identical_duplicate_contracts_collapse_to_one_deterministic_row(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $run = $this->catalogRun('SPY', ['2026-08-21'], $at);
        $row = $this->row(600.0);

        $published = $this->publications->stageAndPublishExpiry(
            (string) $run['id'],
            '2026-08-21',
            'massive-snapshot',
            $at,
            $at,
            [$row, $row],
            $at
        );
        $stored = DB::table('calculator_expiry_publications')
            ->where('id', $published['publication_id'])
            ->first(['row_count', 'content_hash']);

        $this->assertSame(1, (int) $stored->row_count);
        $this->assertSame(1, DB::table('calculator_expiry_publication_rows')->count());

        $nextAt = $at->addMinute();
        $nextRun = $this->catalogRun('SPY', ['2026-08-21'], $nextAt);
        $next = $this->publications->stageAndPublishExpiry(
            (string) $nextRun['id'],
            '2026-08-21',
            'massive-snapshot',
            $nextAt,
            $nextAt,
            [$row],
            $nextAt
        );
        $nextHash = DB::table('calculator_expiry_publications')
            ->where('id', $next['publication_id'])
            ->value('content_hash');

        $this->assertSame($stored->content_hash, $nextHash);
    }

    public function test_conflicting_duplicate_contract_identity_fails_without_replacing_last_known_good(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $lastKnownGood = $this->completeOneExpiryCatalog('SPY', $at, 600.0);
        $candidateAt = $at->addMinutes(2);
        $candidate = $this->catalogRun('SPY', ['2026-08-21'], $candidateAt);
        $first = $this->row(600.0);
        $conflict = $first;
        $conflict['mid'] = 9.99;

        try {
            $this->publications->stageAndPublishExpiry(
                (string) $candidate['id'],
                '2026-08-21',
                'massive-snapshot',
                $candidateAt,
                $candidateAt,
                [$first, $conflict],
                $candidateAt
            );
            $this->fail('Conflicting quotes for one contract identity must fail closed.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Conflicting rows', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('calculator_expiry_publications')->count());
        $this->assertSame(1, DB::table('calculator_expiry_publication_rows')->count());
        $this->assertSame(
            $lastKnownGood['publication_id'],
            $this->publications->expiryHead('SPY', '2026-08-21')['current_publication_id']
        );
        $this->assertSame(
            'pending',
            DB::table('calculator_run_expirations')
                ->where('run_id', $candidate['id'])
                ->value('readiness')
        );
    }

    public function test_failure_between_row_chunks_rolls_back_rows_readiness_and_pointer(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $run = $this->catalogRun('SPY', ['2026-08-21'], $at);
        $rows = [];
        for ($strike = 1; $strike <= 101; $strike++) {
            $rows[] = $this->row((float) $strike);
        }

        $rowInsertCount = 0;
        $armed = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$rowInsertCount, &$armed): void {
            if (
                ! $armed
                || ! str_starts_with(strtolower(ltrim($query)), 'insert')
                || ! str_contains(strtolower($query), 'calculator_expiry_publication_rows')
            ) {
                return;
            }

            $rowInsertCount++;
            if ($rowInsertCount === 2) {
                $armed = false;

                throw new RuntimeException('Injected failure before the second publication row chunk.');
            }
        });

        try {
            $this->publications->stageAndPublishExpiry(
                (string) $run['id'],
                '2026-08-21',
                'massive-snapshot',
                $at,
                $at,
                $rows,
                $at
            );
            $this->fail('The injected second-chunk failure should escape the publication transaction.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('second publication row chunk', $exception->getMessage());
        }

        $this->assertSame(2, $rowInsertCount);
        $this->assertSame(0, DB::table('calculator_expiry_publications')->count());
        $this->assertSame(0, DB::table('calculator_expiry_publication_rows')->count());
        $this->assertSame(0, DB::table('calculator_expiry_heads')->count());
        $this->assertSame(
            'pending',
            DB::table('calculator_run_expirations')->where('run_id', $run['id'])->value('readiness')
        );
    }

    public function test_adjusted_contracts_with_the_same_type_and_strike_keep_distinct_identity(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $run = $this->catalogRun('AAPL', ['2026-08-21'], $at);
        $standard = $this->row(150.0);
        $standard['ticker'] = 'O:AAPL260821C00150000';
        $adjusted = $this->row(150.0);
        $adjusted['ticker'] = 'O:AAPL1260821C00150000';
        $adjusted['mid'] = 3.1;

        $published = $this->publications->stageAndPublishExpiry(
            (string) $run['id'],
            '2026-08-21',
            'massive-snapshot',
            $at,
            $at,
            [$standard, $adjusted],
            $at
        );

        $rows = collect($this->publications->publicationRows($published['publication_id']));
        $this->assertCount(2, $rows);
        $this->assertSame(
            ['O:AAPL1260821C00150000', 'O:AAPL260821C00150000'],
            $rows->pluck('ticker')->sort()->values()->all()
        );
        $this->assertCount(2, $rows->pluck('contract_key')->unique());
        $this->assertSame(2, (int) DB::table('calculator_expiry_publications')
            ->where('id', $published['publication_id'])
            ->value('row_count'));
    }

    public function test_selected_expiry_publishes_rows_and_iv_without_advancing_the_catalog(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $run = $this->publications->startSelectedExpiryRun(
            'SPY',
            '2026-08-21',
            ownerKey: 'test:selected',
            at: $at
        );
        $result = $this->publications->stageAndPublishExpiry(
            (string) $run['id'],
            '2026-08-21',
            'massive-snapshot',
            $at,
            $at,
            [$this->row(600.0, 0.245)],
            $at
        );

        $this->assertTrue($result['head_advanced']);
        $this->assertSame('complete', $result['run']['status']);
        $this->assertNull($this->publications->catalogHead('SPY'));

        $published = $this->publications->publishedExpiry('SPY', '2026-08-21');
        $this->assertNotNull($published);
        $this->assertSame($result['publication_id'], $published['publication_id']);
        $this->assertSame(1, $published['row_count']);
        $this->assertSame(0.245, (float) $published['rows'][0]['implied_volatility']);
    }

    public function test_catalog_advances_only_after_every_frozen_expiration_is_ready(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $run = $this->catalogRun('SPY', ['2026-08-21', '2026-09-18'], $at);

        $this->stage((string) $run['id'], '2026-08-21', $at, 600.0);
        $incomplete = $this->publications->completeCatalog((string) $run['id'], $at->addMinute());
        $this->assertFalse($incomplete['advanced']);
        $this->assertSame('expirations_not_ready', $incomplete['reason']);
        $this->assertNull($this->publications->catalogHead('SPY'));

        $this->stage((string) $run['id'], '2026-09-18', $at->addMinutes(2), 610.0);
        $complete = $this->publications->completeCatalog((string) $run['id'], $at->addMinutes(3));
        $this->assertTrue($complete['advanced']);
        $this->assertSame('complete', $complete['run']['status']);

        $catalog = $this->publications->authoritativeCatalog('SPY');
        $this->assertNotNull($catalog);
        $this->assertSame((string) $run['id'], $catalog['run_id']);
        $this->assertSame(2, $catalog['expected_count']);
        $this->assertCount(2, $catalog['expirations']);
        $this->assertNotNull($catalog['expirations'][0]['publication_id']);
        $this->assertNotNull($catalog['expirations'][1]['publication_id']);
    }

    public function test_terminal_empty_discovery_is_a_complete_empty_catalog_not_a_failed_fetch(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $run = $this->catalogRun('EMPTY', [], $at);

        $completion = $this->publications->completeCatalog((string) $run['id'], $at->addMinute());
        $this->assertTrue($completion['advanced']);
        $this->assertSame('complete', $completion['run']['status']);
        $this->assertSame(0, (int) $completion['run']['expected_count']);
        $this->assertSame(0, (int) $completion['run']['failed_count']);

        $catalog = $this->publications->authoritativeCatalog('EMPTY');
        $this->assertNotNull($catalog);
        $this->assertSame('complete', $catalog['state']);
        $this->assertSame([], $catalog['expirations']);
    }

    public function test_empty_candidate_cannot_replace_a_nonempty_head_that_appears_after_discovery_freezes(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $baseline = $this->publications->startCatalogRun(
            'SPY',
            ownerKey: 'test:concurrent-nonempty-baseline',
            at: $at
        );
        $emptyCandidate = $this->catalogRun('SPY', [], $at->addMinute());

        $baseline = $this->publications->freezeCatalog(
            (string) $baseline['id'],
            ['2026-08-21'],
            'massive-contracts',
            $at,
            true,
            '2026-08-21',
            at: $at->addMinutes(2)
        );
        $baselinePublication = $this->stage(
            (string) $baseline['id'],
            '2026-08-21',
            $at,
            600.0
        );
        $this->assertTrue($this->publications->completeCatalog(
            (string) $baseline['id'],
            $at->addMinutes(3)
        )['advanced']);

        $completion = $this->publications->completeCatalog(
            (string) $emptyCandidate['id'],
            $at->addMinutes(4)
        );

        $this->assertFalse($completion['advanced']);
        $this->assertSame('provider_empty_after_nonempty', $completion['reason']);
        $this->assertSame('failed', $completion['run']['status']);
        $this->assertSame('provider_empty_after_nonempty', $completion['run']['failure_code']);
        $this->assertNotNull($completion['run']['completed_at']);
        $this->assertSame(
            $baseline['id'],
            $this->publications->catalogHead('SPY')['current_run_id']
        );
        $this->assertSame(
            $baselinePublication['publication_id'],
            $this->publications->expiryHead('SPY', '2026-08-21')['current_publication_id']
        );
        $this->assertSame(1, DB::table('calculator_expiry_publications')->count());
        $this->assertSame(1, DB::table('calculator_expiry_publication_rows')->count());
    }

    public function test_empty_candidate_cannot_hide_current_rollout_evidence_without_a_catalog_head(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        DB::table('option_snapshots')->insert([
            'symbol' => 'LEGACY',
            'ticker' => 'LEGACY-ONLY',
            'type' => 'call',
            'strike' => 100,
            'expiry' => '2026-08-21',
            'bid' => 1,
            'ask' => 1.2,
            'mid' => 1.1,
            'implied_volatility' => 0.2,
            'underlying_price' => 100,
            'fetched_at' => $at,
        ]);
        DB::table('option_expirations')->insert([
            'symbol' => 'EOD',
            'expiration_date' => '2026-08-21',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        $selected = $this->publications->startSelectedExpiryRun(
            'SELECTED',
            '2026-08-21',
            ownerKey: 'test:selected-evidence',
            at: $at
        );
        $this->publications->stageAndPublishExpiry(
            (string) $selected['id'],
            '2026-08-21',
            'massive-snapshot',
            $at,
            $at,
            [$this->row(100.0)],
            $at
        );

        foreach (['LEGACY', 'EOD', 'SELECTED'] as $offset => $symbol) {
            $candidate = $this->catalogRun($symbol, [], $at->addMinutes($offset + 1));
            $completion = $this->publications->completeCatalog(
                (string) $candidate['id'],
                $at->addMinutes($offset + 5)
            );

            $this->assertFalse($completion['advanced']);
            $this->assertSame('provider_empty_after_nonempty', $completion['reason']);
            $this->assertSame('failed', $completion['run']['status']);
            $this->assertSame(
                'provider_empty_after_nonempty',
                $completion['run']['failure_code']
            );
            $this->assertNull($this->publications->catalogHead($symbol));
        }
    }

    public function test_capped_and_failed_runs_cannot_claim_complete_or_move_the_catalog(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $capped = $this->publications->startCatalogRun('SPY', ownerKey: 'test:capped', at: $at);
        $this->publications->markCapped((string) $capped['id'], at: $at->addMinute());
        $cappedCompletion = $this->publications->completeCatalog(
            (string) $capped['id'],
            $at->addMinutes(2)
        );
        $this->assertFalse($cappedCompletion['advanced']);
        $this->assertSame('capped', $cappedCompletion['reason']);

        $failed = $this->catalogRun('QQQ', ['2026-08-21'], $at);
        $this->publications->markExpiryFailed(
            (string) $failed['id'],
            '2026-08-21',
            'provider_error',
            'Provider request failed.',
            $at->addMinute()
        );
        $failedCompletion = $this->publications->completeCatalog(
            (string) $failed['id'],
            $at->addMinutes(2)
        );
        $this->assertFalse($failedCompletion['advanced']);
        $this->assertSame('expirations_not_ready', $failedCompletion['reason']);
        $this->assertSame('failed', $failedCompletion['run']['status']);
        $this->assertSame('expiration_failed', $failedCompletion['run']['failure_code']);
        $this->assertNotNull($failedCompletion['run']['completed_at']);
        $duplicateTerminal = $this->publications->markCapped(
            (string) $failed['id'],
            at: $at->addMinutes(3)
        );
        $this->assertSame('failed', $duplicateTerminal['status']);
        $this->assertSame('expiration_failed', $duplicateTerminal['failure_code']);
        $this->assertNull($this->publications->catalogHead('SPY'));
        $this->assertNull($this->publications->catalogHead('QQQ'));
    }

    public function test_first_failed_or_capped_terminal_result_wins_duplicate_delivery_races(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $failedRun = $this->publications->startCatalogRun(
            'FAIL',
            ownerKey: 'test:first-failed',
            at: $at
        );
        $failed = $this->publications->markRunFailed(
            (string) $failedRun['id'],
            'provider_http_error',
            'The first terminal result failed.',
            $at->addMinute()
        );
        $failedAfterCap = $this->publications->markCapped(
            (string) $failedRun['id'],
            'A duplicate delivery later reached its page cap.',
            $at->addMinutes(2)
        );
        $failedAgain = $this->publications->markRunFailed(
            (string) $failedRun['id'],
            'different_failure',
            'A later failure must not rewrite the first terminal result.',
            $at->addMinutes(3)
        );

        foreach ([$failed, $failedAfterCap, $failedAgain] as $result) {
            $this->assertSame('failed', $result['status']);
            $this->assertSame('provider_http_error', $result['failure_code']);
            $this->assertSame('The first terminal result failed.', $result['failure_reason']);
            $this->assertFalse((bool) $result['discovery_capped']);
            $this->assertTrue(CarbonImmutable::parse((string) $result['completed_at'])
                ->equalTo($at->addMinute()));
        }
        $this->assertSame(
            'failed',
            $this->publications->completeCatalog((string) $failedRun['id'], $at->addMinutes(4))['reason']
        );

        $cappedRun = $this->publications->startCatalogRun(
            'CAP',
            ownerKey: 'test:first-capped',
            at: $at
        );
        $capped = $this->publications->markCapped(
            (string) $cappedRun['id'],
            'The first terminal result reached its page cap.',
            $at->addMinute()
        );
        $cappedAfterFailure = $this->publications->markRunFailed(
            (string) $cappedRun['id'],
            'terminal_exception',
            'A duplicate delivery failed later.',
            $at->addMinutes(2)
        );
        $cappedAgain = $this->publications->markCapped(
            (string) $cappedRun['id'],
            'A later cap must not rewrite the first terminal result.',
            $at->addMinutes(3)
        );

        foreach ([$capped, $cappedAfterFailure, $cappedAgain] as $result) {
            $this->assertSame('capped', $result['status']);
            $this->assertSame('discovery_capped', $result['failure_code']);
            $this->assertSame(
                'The first terminal result reached its page cap.',
                $result['failure_reason']
            );
            $this->assertTrue((bool) $result['discovery_capped']);
            $this->assertTrue(CarbonImmutable::parse((string) $result['completed_at'])
                ->equalTo($at->addMinute()));
        }
    }

    public function test_older_generation_and_older_source_time_cannot_replace_a_newer_expiry_or_catalog(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $old = $this->catalogRun('SPY', ['2026-08-21'], $at, $at);
        $new = $this->catalogRun(
            'SPY',
            ['2026-08-21'],
            $at->addMinute(),
            $at->addMinutes(2)
        );

        $newPublication = $this->stage(
            (string) $new['id'],
            '2026-08-21',
            $at->addMinutes(2),
            601.0
        );
        $this->assertTrue($newPublication['head_advanced']);
        $this->assertTrue(
            $this->publications->completeCatalog((string) $new['id'], $at->addMinutes(3))['advanced']
        );

        $oldPublication = $this->stage(
            (string) $old['id'],
            '2026-08-21',
            $at->addMinutes(4),
            599.0
        );
        $this->assertFalse($oldPublication['head_advanced']);
        $oldCompletion = $this->publications->completeCatalog((string) $old['id'], $at->addMinutes(5));
        $this->assertFalse($oldCompletion['advanced']);
        $this->assertSame('older_than_catalog_head', $oldCompletion['reason']);

        $newerGenerationOlderSource = $this->publications->startSelectedExpiryRun(
            'SPY',
            '2026-08-21',
            ownerKey: 'test:older-source',
            at: $at->addMinutes(6)
        );
        $olderSourcePublication = $this->stage(
            (string) $newerGenerationOlderSource['id'],
            '2026-08-21',
            $at->subMinute(),
            602.0
        );
        $this->assertFalse($olderSourcePublication['head_advanced']);

        $head = $this->publications->expiryHead('SPY', '2026-08-21');
        $this->assertSame($newPublication['publication_id'], $head['current_publication_id']);
        $this->assertSame(3, DB::table('calculator_expiry_publications')->count());
    }

    public function test_an_entirely_unpriced_replacement_cannot_hide_the_previous_catalog_even_if_all_dates_changed(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $prior = $this->completeOneExpiryCatalog('SPY', $at, 600);
        $next = $this->catalogRun('SPY', ['2026-08-28'], $at->addMinutes(15));
        $this->publications->stageAndPublishExpiry($next['id'], '2026-08-28', 'snapshot', $at, $at,
            [['type' => 'call', 'strike' => 600, 'mid' => 0, 'implied_volatility' => 0.35]], $at);
        $this->assertFalse($this->publications->completeCatalog($next['id'], $at->addMinutes(16))['advanced']);
        $this->assertSame('failed', $this->publications->run($next['id'])['status']);
        $this->assertSame($prior['run']['id'], $this->publications->catalogHead('SPY')['current_run_id']);
    }

    public function test_a_mixed_hint_cannot_publish_an_entirely_unpriced_retry_using_only_a_carried_price(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $prior = $this->completeOneExpiryCatalog('SPY', $at, 600);
        $nextAt = $at->addMinutes(15);
        $next = $this->catalogRun('SPY', ['2026-08-21', '2026-08-28'], $nextAt);
        foreach (['2026-08-21', '2026-08-28'] as $date) {
            $this->publications->stageAndPublishExpiry($next['id'], $date, 'snapshot', $nextAt, $nextAt,
                [['type' => 'call', 'strike' => 600, 'mid' => 0]], $nextAt, catalogHasPrices: true);
        }

        $this->assertSame('option_prices_unavailable', $this->publications->completeCatalog($next['id'], $nextAt)['reason']);
        $this->assertSame($prior['run']['id'], $this->publications->catalogHead('SPY')['current_run_id']);
        $this->assertSame($prior['publication_id'], $this->publications->expiryHead('SPY', '2026-08-21')['current_publication_id']);
    }

    public static function winningExpiryPrices(): iterable
    {
        yield 'unpriced winner' => [0.0, false];
        yield 'priced winner' => [3.1, true];
    }

    #[DataProvider('winningExpiryPrices')]
    public function test_a_rejected_priced_candidate_cannot_substitute_for_the_winning_price(float $mid, bool $advances): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $prior = $this->completeOneExpiryCatalog('SPY', $at, 600);
        $a = '2026-08-28';
        $b = '2026-09-04';
        $next = $this->catalogRun('SPY', [$a, $b], $at->addMinutes(15));
        $time = $at->addMinutes(16);
        $selected = $this->publications->startSelectedExpiryRun('SPY', $a, ownerKey: 'winner', at: $time);
        $zero = [['type' => 'call', 'strike' => 600, 'mid' => 0]];
        $winner = $this->publications->stageAndPublishExpiry($selected['id'], $a, 'snapshot', $time, $time,
            [['type' => 'call', 'strike' => 600, 'mid' => $mid]], $time);
        $this->assertTrue($winner['head_advanced']);
        $this->assertFalse($this->stage($next['id'], $a, $at->addMinutes(15), 601)['head_advanced']);
        $this->publications->stageAndPublishExpiry($next['id'], $b, 'snapshot', $time, $time, $zero, $time, catalogHasPrices: true);

        $completion = $this->publications->completeCatalog($next['id'], $time);
        $this->assertSame($advances, $completion['advanced']);
        $this->assertSame($advances ? null : 'option_prices_unavailable', $completion['reason']);
        $this->assertSame($advances, $this->publications->completeCatalog($next['id'], $time->addMinute())['advanced']);
        $this->assertSame($advances ? $next['id'] : $prior['run']['id'], $this->publications->catalogHead('SPY')['current_run_id']);
        $this->assertSame($winner['publication_id'], $this->publications->expiryHead('SPY', $a)['current_publication_id']);
    }

    public static function priorMenuPrices(): iterable
    {
        foreach (['canonical', 'legacy', 'legacy without catalog'] as $source) {
            yield $source.' still selectable' => [$source, '2026-08-22 03:59:59', false];
            yield $source.' expired at completion' => [$source, '2026-08-22 04:00:00', true];
        }
    }

    #[DataProvider('priorMenuPrices')]
    public function test_only_prices_selectable_at_new_york_completion_protect_the_old_menu(
        string $source,
        string $completed,
        bool $advances
    ): void {
        $at = $this->time('2026-08-21 14:00:00');
        $expiry = '2026-08-21';
        $zero = [['type' => 'call', 'strike' => 600, 'mid' => 0]];
        if ($source === 'canonical') {
            $this->completeOneExpiryCatalog('SPY', $at, 600);
        } else {
            if ($source === 'legacy') {
                $old = $this->catalogRun('SPY', [$expiry], $at);
                $this->publications->stageAndPublishExpiry($old['id'], $expiry, 'snapshot', $at, $at, $zero, $at);
                $this->assertTrue($this->publications->completeCatalog($old['id'], $at)['advanced']);
            }
            DB::table('option_snapshots')->insert(['symbol' => 'SPY', 'expiry' => $expiry,
                'ticker' => 'legacy', 'type' => 'call', 'strike' => 600, 'bid' => 0, 'ask' => 1.25,
                'mid' => 0, 'fetched_at' => $at]);
        }
        $beforeMidnight = $this->time('2026-08-22 03:55:00');
        $next = $this->catalogRun('SPY', ['2026-08-28'], $beforeMidnight);
        $this->publications->stageAndPublishExpiry($next['id'], '2026-08-28', 'snapshot',
            $beforeMidnight, $beforeMidnight, $zero, $beforeMidnight);
        $result = $this->publications->completeCatalog($next['id'], $this->time($completed));
        $this->assertSame($advances, $result['advanced']);
        $this->assertSame($advances ? null : 'option_prices_unavailable', $result['reason']);
        if ($advances) {
            $catalog = $this->publications->authoritativeCatalog('SPY');
            $this->assertSame(['2026-08-28'], array_column($catalog['expirations'], 'expiration'));
        }
    }

    public function test_disjoint_unpriced_catalog_rechecks_selected_and_legacy_prices_before_advancing(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $expiry = '2026-08-21';
        $unpriced = [['type' => 'call', 'strike' => 600, 'mid' => 0]];
        foreach (['SELECTED', 'LEGACY', 'PRIOR', 'FIRST'] as $symbol) {
            $initial = null;
            if ($symbol !== 'FIRST') {
                $initial = $this->catalogRun($symbol, [$expiry], $at);
                $this->publications->stageAndPublishExpiry($initial['id'], $expiry, 'snapshot', $at, $at, $unpriced, $at);
                $this->assertTrue($this->publications->completeCatalog($initial['id'], $at)['advanced']);
            }
            $next = $this->catalogRun($symbol, ['2026-08-28'], $at->addMinutes(15));
            $this->publications->stageAndPublishExpiry($next['id'], '2026-08-28', 'snapshot', $at, $at, $unpriced, $at);

            if ($symbol === 'LEGACY') {
                DB::table('option_snapshots')->insert(['symbol' => $symbol, 'expiry' => $expiry,
                    'ticker' => 'legacy', 'type' => 'call', 'strike' => 600, 'bid' => 0, 'ask' => 1.25,
                    'mid' => 0, 'fetched_at' => $at]);
            } else {
                $selected = $this->publications->startSelectedExpiryRun($symbol, $expiry, ownerKey: 'concurrent');
                $this->stage($selected['id'], $expiry, $at->addMinutes(16), 600);
                if ($symbol === 'PRIOR') {
                    $zero = $this->publications->startSelectedExpiryRun($symbol, $expiry, ownerKey: 'pre-fix');
                    $observation = $this->stage($zero['id'], $expiry, $at->addMinutes(17), 600);
                    DB::table('calculator_expiry_publication_rows')->where('publication_id', $observation['publication_id'])
                        ->update(['bid' => 0, 'ask' => 0, 'mid' => 0]);
                }
            }
            $result = $this->publications->completeCatalog($next['id'], $at->addMinutes(18));
            $this->assertSame('option_prices_unavailable', $result['reason'], $symbol);
            $this->assertSame($initial['id'] ?? null, $this->publications->catalogHead($symbol)['current_run_id'] ?? null);
        }
    }

    public function test_first_delayed_price_can_replace_a_zero_observation_but_not_a_newer_generation_or_rollback(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $expiry = '2026-08-21';
        $late = $this->catalogRun('SPY', [$expiry], $at->subMinute(), $at->addHour());
        $zero = $this->catalogRun('SPY', [$expiry], $at);
        $observation = $this->publications->stageAndPublishExpiry(
            $zero['id'], $expiry, 'snapshot', $at, $at, [['type' => 'call', 'strike' => 600, 'mid' => 0]], $at
        );
        $this->assertTrue($this->publications->completeCatalog($zero['id'], $at)['advanced']);
        $this->assertFalse($this->stage($late['id'], $expiry, $at->addHour(), 599)['head_advanced']);
        $this->assertFalse($this->publications->completeCatalog($late['id'], $at)['advanced']);

        $source = $at->subMinutes(2);
        $first = $this->catalogRun('SPY', [$expiry], $at->addMinutes(15), $source);
        $price = $this->stage($first['id'], $expiry, $source, 600);
        $this->assertTrue($price['head_advanced']);
        $this->assertTrue($this->publications->completeCatalog($first['id'], $at->addMinutes(15))['advanced']);
        $this->publications->rollbackCatalog('SPY', $first['id']);
        $this->publications->rollbackExpiry('SPY', $expiry, $price['publication_id']);

        $retry = $this->catalogRun('SPY', [$expiry], $at->addMinutes(30), $source->subSecond());
        $this->assertFalse($this->stage($retry['id'], $expiry, $source->subSecond(), 599)['head_advanced']);
        $this->assertFalse($this->publications->completeCatalog($retry['id'])['advanced']);
        $this->assertSame($zero['id'], $this->publications->catalogHead('SPY')['current_run_id']);
        $published = $this->publications->publishedExpiry('SPY', $expiry, preferPriced: true);
        $this->assertSame($observation['publication_id'], $published['publication_id']);
        $this->assertFalse($published['retained']);
    }

    public function test_a_historical_zero_cannot_erase_a_real_price_fence_or_admit_an_older_retry(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $expiry = '2026-08-21';
        $prior = $this->completeOneExpiryCatalog('SPY', $at, 600);
        $zero = $this->completeOneExpiryCatalog('SPY', $at->addMinutes(15), 600);
        DB::table('calculator_expiry_publication_rows')->where('publication_id', $zero['publication_id'])
            ->update(['bid' => 0, 'ask' => 0, 'mid' => 0]);
        $retry = $this->catalogRun('SPY', [$expiry], $at->addMinutes(30), $at->subSecond());
        $this->assertFalse($this->stage($retry['id'], $expiry, $at->subSecond(), 599)['head_advanced']);
        $this->assertFalse($this->publications->completeCatalog($retry['id'])['advanced']);
        $this->assertSame($prior['publication_id'],
            $this->publications->publishedExpiry('SPY', $expiry, preferPriced: true)['publication_id']);

        // The delayed trade is newer than the actual price, even though it predates the zero.
        $delayed = $this->catalogRun('SPY', [$expiry], $at->addMinutes(35), $at->addMinute());
        $this->assertTrue($this->stage($delayed['id'], $expiry, $at->addMinute(), 601)['head_advanced']);
        $this->assertTrue($this->publications->completeCatalog($delayed['id'])['advanced']);
        $newer = $this->publications->startSelectedExpiryRun('SPY', $expiry, ownerKey: 'selected:concurrent');
        $this->assertFalse($this->stage($newer['id'], $expiry, $at, 602)['head_advanced']);
        $this->assertSame($delayed['id'], $this->publications->publishedExpiry('SPY', $expiry)['run_id']);
    }

    public function test_two_historical_zeros_cannot_hide_a_retained_price_from_either_source_fence(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $expiry = '2026-08-21';
        $this->completeOneExpiryCatalog('SPY', $at, 600);
        $first = $this->completeOneExpiryCatalog('SPY', $at->addMinutes(15), 600);
        $second = $this->completeOneExpiryCatalog('SPY', $at->addMinutes(30), 600);
        // Old writers left non-null source times in both manifests, even without prices.
        DB::table('calculator_expiry_publication_rows')
            ->whereIn('publication_id', [$first['publication_id'], $second['publication_id']])
            ->update(['bid' => 0, 'ask' => 0, 'mid' => 0]);
        $head = $this->publications->expiryHead('SPY', $expiry);
        $catalog = $this->publications->catalogHead('SPY');
        $older = $at->subMinutes(5);
        $retry = $this->catalogRun('SPY', [$expiry], $at->addMinutes(45), $older);
        $staged = $this->stage($retry['id'], $expiry, $older, 590);
        $completed = $this->publications->completeCatalog($retry['id'], $at->addMinutes(46));
        $this->assertSame([false, false], [$staged['head_advanced'], $completed['advanced']]);
        $this->assertSame($head, $this->publications->expiryHead('SPY', $expiry));
        $this->assertSame($catalog, $this->publications->catalogHead('SPY'));

        $delayed = $at->addMinutes(5);
        $next = $this->catalogRun('SPY', [$expiry], $at->addHour(), $delayed);
        $this->assertTrue($this->stage($next['id'], $expiry, $delayed, 601)['head_advanced']);
        $this->assertTrue($this->publications->completeCatalog($next['id'])['advanced']);
        foreach ([$this->publications->expiryHead('SPY', $expiry), $this->publications->catalogHead('SPY')] as $advanced) {
            $this->assertSame('2026-08-16 14:05:00', substr($advanced['max_source_asof'], 0, 19));
        }
    }

    public static function incompleteCatalogStates(): iterable
    {
        yield ['failed'];
        yield ['partial'];
    }

    #[DataProvider('incompleteCatalogStates')]
    public function test_a_price_published_by_an_incomplete_catalog_still_protects_its_expiry_after_two_zeros(string $state): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $expiry = '2026-08-28';
        $prior = $this->catalogRun('SPY', [$expiry, '2026-09-04'], $at);
        $this->assertTrue($this->stage($prior['id'], $expiry, $at, 600)['head_advanced']);
        if ($state === 'failed') {
            $this->publications->markExpiryFailed($prior['id'], '2026-09-04', 'missing', 'Missing sibling', $at);
        }
        $this->assertSame($state, $this->publications->completeCatalog($prior['id'], $at)['run']['status']);
        foreach ([15, 30] as $minutes) {
            $time = $at->addMinutes($minutes);
            $run = $this->publications->startSelectedExpiryRun('SPY', $expiry, ownerKey: 'zero-'.$minutes, at: $time);
            $zero = $this->stage($run['id'], $expiry, $time, 600);
            $this->assertTrue($zero['head_advanced']);
            // Pre-fix zero observations had non-null manifest clocks.
            DB::table('calculator_expiry_publication_rows')->where('publication_id', $zero['publication_id'])
                ->update(['bid' => 0, 'ask' => 0, 'mid' => 0]);
        }
        $head = $this->publications->expiryHead('SPY', $expiry);
        $retry = $this->publications->startSelectedExpiryRun('SPY', $expiry, ownerKey: 'retry', at: $at->addMinutes(45));
        $this->assertFalse($this->stage($retry['id'], $expiry, $at->subMinutes(5), 590)['head_advanced']);
        $this->assertSame($head, $this->publications->expiryHead('SPY', $expiry));
        $new = $this->publications->startSelectedExpiryRun('SPY', $expiry, ownerKey: 'valid', at: $at->addHour());
        $this->assertTrue($this->stage($new['id'], $expiry, $at->addMinutes(5), 601)['head_advanced']);
        $this->assertSame('2026-08-16 14:05:00', substr($this->publications->expiryHead('SPY', $expiry)['max_source_asof'], 0, 19));
    }

    public function test_an_incomplete_catalog_does_not_fence_the_catalog_clock_or_another_expiry(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $prior = $this->catalogRun('SPY', ['2026-08-28', '2026-09-04'], $at);
        $this->assertTrue($this->stage($prior['id'], '2026-08-28', $at, 600)['head_advanced']);
        foreach ([15, 30] as $minute) {
            $zero = $this->completeOneExpiryCatalog('SPY', $at->addMinutes($minute), 600);
            DB::table('calculator_expiry_publication_rows')->where('publication_id', $zero['publication_id'])
                ->update(['bid' => 0, 'ask' => 0, 'mid' => 0]);
        }
        $source = $at->subMinutes(5);
        $first = $this->catalogRun('SPY', ['2026-08-21'], $at->addMinutes(45), $source);
        $this->assertTrue($this->stage($first['id'], '2026-08-21', $source, 601)['head_advanced']);
        $this->assertTrue($this->publications->completeCatalog($first['id'], $at->addMinutes(46))['advanced']);
    }

    public function test_unrelated_prices_and_rejected_candidates_do_not_block_a_first_delayed_price(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $expiry = '2026-08-21';
        $this->completeOneExpiryCatalog('OTHER', $at, 600);
        $late = $this->catalogRun('SPY', [$expiry], $at, $at->addMinute());
        $rejected = $this->publications->startSelectedExpiryRun('SPY', $expiry, ownerKey: 'pre-fix', at: $at);
        $zero = $this->catalogRun('SPY', [$expiry], $at->addMinutes(5));
        $observe = function (array $run, CarbonImmutable $time) use ($expiry): void {
            $this->publications->stageAndPublishExpiry($run['id'], $expiry, 'snapshot', $time, $time,
                [['type' => 'call', 'strike' => 600, 'mid' => 0]], $time);
            $this->assertTrue($this->publications->completeCatalog($run['id'], $time)['advanced']);
        };
        $observe($zero, $at->addMinutes(5));
        $this->assertFalse($this->stage($rejected['id'], $expiry, $at, 601)['head_advanced']);
        $this->assertSame('superseded', $this->publications->run($rejected['id'])['status']);
        // Older manifests kept a timestamp even when the selected run lost its only race.
        DB::table('calculator_run_expirations')->where('run_id', $rejected['id'])->update(['source_asof' => $at]);
        $otherDate = $this->publications->startSelectedExpiryRun('SPY', '2026-08-28', ownerKey: 'unrelated');
        $this->stage($otherDate['id'], '2026-08-28', $at, 600);
        $this->assertFalse($this->stage($late['id'], $expiry, $at->addMinute(), 602)['head_advanced']);
        $this->assertFalse($this->publications->completeCatalog($late['id'], $at->addMinutes(6))['advanced']);

        // A full run can win the catalog race while losing this expiry to a selected update.
        $racing = $this->catalogRun('SPY', [$expiry], $at->addMinutes(7));
        $selected = $this->publications->startSelectedExpiryRun('SPY', $expiry, ownerKey: 'winner');
        $this->publications->stageAndPublishExpiry($selected['id'], $expiry, 'snapshot', $at->addMinutes(8),
            $at->addMinutes(8), [['type' => 'call', 'strike' => 600, 'mid' => 0]], $at->addMinutes(8));
        $this->assertFalse($this->stage($racing['id'], $expiry, $at->addMinutes(7), 603)['head_advanced']);
        $this->assertTrue($this->publications->completeCatalog($racing['id'], $at->addMinutes(9))['advanced']);
        foreach ([15, 30] as $minute) {
            $time = $at->addMinutes($minute);
            $observe($this->catalogRun('SPY', [$expiry], $time), $time);
        }
        $source = $at->subMinutes(5);
        $first = $this->catalogRun('SPY', [$expiry], $at->addMinutes(45), $source);
        $this->assertTrue($this->stage($first['id'], $expiry, $source, 601)['head_advanced']);
        $this->assertTrue($this->publications->completeCatalog($first['id'])['advanced']);
    }

    public function test_replaying_a_carried_observation_cannot_overwrite_a_concurrent_selected_price(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $expiry = '2026-08-21';
        $this->completeOneExpiryCatalog('SPY', $at, 600);
        $mixed = $this->catalogRun('SPY', [$expiry, '2026-08-28'], $at->addMinute());
        $this->stage($mixed['id'], '2026-08-28', $at->addMinute(), 600);
        $carry = fn (float $strike) => $this->publications->stageAndPublishExpiry(
            $mixed['id'], $expiry, 'snapshot', $at, $at, [['type' => 'call', 'strike' => $strike]], $at,
            catalogHasPrices: true
        );
        $observation = $carry(600);
        $this->assertFalse($observation['head_advanced']);
        $selected = $this->publications->startSelectedExpiryRun('SPY', $expiry, ownerKey: 'selected:concurrent');
        $price = $this->stage($selected['id'], $expiry, $at->addMinutes(2), 601);
        $this->assertTrue($price['head_advanced']);
        $this->assertTrue($this->publications->completeCatalog($mixed['id'])['advanced']);
        $replay = $carry(600);
        $this->assertTrue($replay['idempotent']);
        $this->assertFalse($replay['head_advanced']);
        $this->assertSame($observation['publication_id'], $replay['publication_id']);
        $this->assertSame($price['publication_id'], $this->publications->publishedExpiry('SPY', $expiry)['publication_id']);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('immutable expiration publication');
        $carry(602);
    }

    public function test_catalog_and_expiry_rollback_swap_only_pointers_and_preserve_high_water_marks(): void
    {
        $at = $this->time('2026-08-16 14:00:00');
        $first = $this->completeOneExpiryCatalog('SPY', $at, 600.0);
        $second = $this->completeOneExpiryCatalog('SPY', $at->addMinutes(2), 605.0);

        $catalog = $this->publications->rollbackCatalog('SPY', (string) $second['run']['id'], $at->addMinutes(4));
        $expiry = $this->publications->rollbackExpiry(
            'SPY',
            '2026-08-21',
            $second['publication_id'],
            $at->addMinutes(4)
        );

        $this->assertSame((string) $first['run']['id'], $catalog['current_run_id']);
        $this->assertSame((string) $second['run']['id'], $catalog['previous_run_id']);
        $this->assertSame(2, (int) $catalog['max_generation']);
        $this->assertSame($first['publication_id'], $expiry['current_publication_id']);
        $this->assertSame($second['publication_id'], $expiry['previous_publication_id']);
        $this->assertSame(2, (int) $expiry['max_generation']);
        $this->assertSame(2, DB::table('calculator_expiry_publications')->count());
        $this->assertSame(2, DB::table('calculator_expiry_publication_rows')->count());

        $retry = $this->publications->stageAndPublishExpiry(
            (string) $second['run']['id'],
            '2026-08-21',
            'massive-snapshot',
            $at->addMinutes(2),
            $at->addMinutes(2),
            [$this->row(605.0)],
            $at->addMinutes(5)
        );
        $this->assertTrue($retry['idempotent']);
        $this->assertFalse($retry['head_advanced']);
        $this->assertSame($first['publication_id'], $this->publications->expiryHead(
            'SPY',
            '2026-08-21'
        )['current_publication_id']);
    }

    private function expectExceptionForStageBeforeFreeze(string $runId, CarbonImmutable $at): void
    {
        try {
            $this->stage($runId, '2026-08-21', $at, 600.0);
            $this->fail('A catalog run must not stage before terminal discovery is frozen.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('freeze terminal discovery', $exception->getMessage());
        }
    }

    /** @param list<string> $expirations @return array<string,mixed> */
    private function catalogRun(
        string $symbol,
        array $expirations,
        CarbonImmutable $at,
        ?CarbonImmutable $catalogSourceAsOf = null
    ): array {
        $run = $this->publications->startCatalogRun(
            $symbol,
            ownerKey: 'test:catalog:'.$at->format('U.u'),
            at: $at
        );

        return $this->publications->freezeCatalog(
            (string) $run['id'],
            $expirations,
            'massive-contracts',
            $catalogSourceAsOf ?? $at,
            true,
            '2026-11-20',
            at: $at
        );
    }

    /** @return array<string,mixed> */
    private function stage(
        string $runId,
        string $expiration,
        CarbonImmutable $sourceAsOf,
        float $strike
    ): array {
        return $this->publications->stageAndPublishExpiry(
            $runId,
            $expiration,
            'massive-snapshot',
            $sourceAsOf,
            $sourceAsOf,
            [$this->row($strike)],
            $sourceAsOf
        );
    }

    /** @return array{run:array<string,mixed>,publication_id:string} */
    private function completeOneExpiryCatalog(
        string $symbol,
        CarbonImmutable $at,
        float $strike
    ): array {
        $run = $this->catalogRun($symbol, ['2026-08-21'], $at);
        $publication = $this->stage((string) $run['id'], '2026-08-21', $at, $strike);
        $completion = $this->publications->completeCatalog((string) $run['id'], $at->addMinute());
        $this->assertTrue($completion['advanced']);

        return ['run' => $completion['run'], 'publication_id' => $publication['publication_id']];
    }

    /** @return array<string,mixed> */
    private function row(float $strike, ?float $impliedVolatility = null): array
    {
        return [
            'ticker' => sprintf('O:TEST%08dC%08d', 20260821, (int) ($strike * 1000)),
            'type' => 'call',
            'strike' => $strike,
            'bid' => 1.0,
            'ask' => 1.2,
            'mid' => 1.1,
            'implied_volatility' => $impliedVolatility,
        ];
    }

    private function time(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }
}
