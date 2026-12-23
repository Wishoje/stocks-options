<?php

namespace App\Http\Controllers;

use App\Exceptions\WorkRunRateLimited;
use App\Support\IntradayCompositeCache;
use App\Support\IntradayFreshness;
use App\Support\IntradayVolumeStore;
use App\Support\Market;
use App\Support\MarketSession;
use App\Support\OptionLiveTotalsRepository;
use App\Support\QueueLanes;
use App\Support\Symbols;
use App\Support\WorkRunCoordinator;
use App\Support\WorkRunDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class IntradayController extends Controller
{
    private const STRIKES_CACHE_SECONDS = 90;

    private const STRIKES_CLOSED_CACHE_SECONDS = 900;

    private const STRIKES_REFRESH_LOCK_SECONDS = 180;

    private const REPRICED_CACHE_SECONDS = 90;

    private const EOD_OI_CACHE_SECONDS = 300;

    private const IV_CACHE_SECONDS = 45;

    private const IV_LOOKBACK_MINUTES = 12;

    private const PERF_SLOW_MS = 800;

    private const PERF_SAMPLE_PERCENT = 5;

    // POST /api/intraday/pull { symbols: ["SPY","QQQ"] }
    private function k2($v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    public function pull(
        Request $request,
        WorkRunCoordinator $runs,
        WorkRunDispatcher $dispatcher
    ) {
        $validated = $request->validate([
            'symbols' => ['required', 'array', 'min:1'],
            'symbols.*' => ['required', 'string', 'max:10'],
            'force' => ['sometimes', 'boolean'],
            'sync' => ['sometimes', 'boolean'],
        ]);
        $symbolsInput = $validated['symbols'];
        $canonical = collect($symbolsInput)
            ->map(fn ($s) => Symbols::canon((string) $s))
            ->values();

        if ($canonical->contains(fn (string $symbol): bool => ! Symbols::isValid($symbol))) {
            return response()->json([
                'message' => 'Every symbol must use a supported ticker format.',
                'code' => 'invalid_symbol',
            ], 422);
        }

        $symbols = $canonical
            ->unique()
            ->values()
            ->all();

        if (empty($symbols)) {
            return response()->json(['error' => 'symbols[] required'], 422);
        }

        $maxSymbols = max(1, (int) config('work_runs.max_symbols_per_request', 250));
        if (count($symbols) > $maxSymbols) {
            return response()->json([
                'message' => "No more than {$maxSymbols} symbols may be refreshed at once.",
                'code' => 'too_many_symbols',
                'max_symbols' => $maxSymbols,
            ], 422);
        }

        $force = (bool) $request->boolean('force', false);
        $marketOpen = Market::isRthOpen(now('America/New_York'));
        $skipped = [];

        // After close / pre-open: do not repull symbols that already have any intraday data.
        // Allow new symbols (or stale-session symbols) to bootstrap.
        if (! IntradayFreshness::enabled() && ! $force && ! $marketOpen) {
            $targetTradeDate = $this->tradingDate(now());
            $freshCutoffUtc = \Carbon\Carbon::parse($targetTradeDate, 'America/New_York')
                ->setTime(15, 30, 0)
                ->setTimezone('UTC');

            $latestAsofBySymbol = DB::table('option_live_counters')
                ->whereIn('symbol', $symbols)
                ->where('trade_date', $targetTradeDate)
                ->select('symbol')
                ->selectRaw('MAX(asof) as last_asof')
                ->groupBy('symbol')
                ->pluck('last_asof', 'symbol')
                ->all();

            $hasAnyBySymbol = DB::table('option_live_counters')
                ->whereIn('symbol', $symbols)
                ->distinct()
                ->pluck('symbol')
                ->all();

            $hasAnySet = array_fill_keys($hasAnyBySymbol, true);
            $filtered = [];
            foreach ($symbols as $sym) {
                $hasAny = isset($hasAnySet[$sym]);
                $lastAsof = $latestAsofBySymbol[$sym] ?? null;
                $sessionFresh = false;

                if ($lastAsof) {
                    try {
                        $sessionFresh = \Carbon\Carbon::parse($lastAsof)->greaterThanOrEqualTo($freshCutoffUtc);
                    } catch (\Throwable) {
                        $sessionFresh = false;
                    }
                }

                // Skip only if symbol has data and that data is fresh for the latest closed session.
                if ($hasAny && $sessionFresh) {
                    $skipped[] = $sym;

                    continue;
                }
                $filtered[] = $sym;
            }
            $symbols = $filtered;

            if (empty($symbols)) {
                return response()->json([
                    'ok' => true,
                    'skipped' => 'market_closed_fresh_session_available',
                    'target_trade_date' => $targetTradeDate,
                    'skipped_symbols' => $skipped,
                ], 200);
            }
        }

        $tradeDate = $this->tradingDate(now());
        $runPayloads = [];
        $newlyQueued = [];
        $coalesced = [];
        $rateLimited = [];
        $dispatchErrors = [];

        foreach ($symbols as $symbol) {
            try {
                if (IntradayFreshness::enabled()) {
                    $decision = app(IntradayFreshness::class)->decision($symbol, $tradeDate, $force);
                    // Let the coordinator return the existing pending/failed run and its backoff.
                    if (in_array($decision['reason'], ['market_closed', 'recently_completed'], true)) {
                        $skipped[] = $symbol;

                        continue;
                    }
                }
                $claim = $runs->claim(
                    'intraday_refresh',
                    $symbol,
                    ['trade_date' => $tradeDate],
                    QueueLanes::intraday($symbol, interactive: true),
                    $request->user(),
                    reuseCompleted: ! $force
                );
            } catch (WorkRunRateLimited $exception) {
                $rateLimited[$symbol] = $exception->retryAfterSeconds;

                continue;
            }

            $run = $claim['run'];
            $queued = false;
            if ($claim['created']) {
                try {
                    $queued = $dispatcher->dispatch($run);
                } catch (Throwable $exception) {
                    $dispatchErrors[$symbol] = $exception::class;
                }
            }

            if ($claim['created'] && $queued) {
                $newlyQueued[] = $symbol;
            } elseif (! $claim['created']) {
                $coalesced[] = $symbol;
            }

            $runPayloads[] = array_merge($runs->payload($run->fresh()), [
                'queued' => $queued,
                'coalesced' => ! $claim['created'],
            ]);
        }

        $retryAfter = $rateLimited === [] ? null : max($rateLimited);
        $statusCode = match (true) {
            $dispatchErrors !== [] => 503,
            $runPayloads === [] && $rateLimited !== [] => 429,
            $newlyQueued !== [] => 202,
            default => 200,
        };
        $headers = $retryAfter ? ['Retry-After' => (string) $retryAfter] : [];

        return response()->json([
            'ok' => $dispatchErrors === [] && $rateLimited === [],
            'dispatch' => 'async',
            'queued_symbols' => array_values(array_unique(array_merge($newlyQueued, $coalesced))),
            'newly_queued_symbols' => $newlyQueued,
            'coalesced_symbols' => $coalesced,
            'skipped_symbols' => $skipped,
            'rate_limited_symbols' => array_keys($rateLimited),
            'dispatch_error_symbols' => array_keys($dispatchErrors),
            'retry_after_seconds' => $retryAfter,
            'runs' => $runPayloads,
        ], $statusCode, $headers);
    }

    // GET /api/intraday/summary?symbol=SPY
    public function summary(Request $request, OptionLiveTotalsRepository $totals)
    {
        $startedAt = microtime(true);
        $symbol = strtoupper($request->query('symbol', 'SPY'));
        $preferredTradeDate = $this->tradingDate(now());
        $tradeDate = $this->resolveTradeDate($symbol, $preferredTradeDate);

        $row = $totals->read($symbol, $tradeDate);

        $open = $this->isMarketOpen();
        if (! $row) {
            $payload = [
                'open' => $open,
                'trade_date' => $tradeDate,
                'asof' => null,
                'stale_seconds' => null,
                'totals' => [
                    'call_vol' => 0,
                    'put_vol' => 0,
                    'total' => 0,
                    'pcr_vol' => null,
                    'premium' => 0,
                ],
            ];

            $this->logPerf('summary', $symbol, $startedAt, [
                'trade_date' => $tradeDate,
                'cache_hit' => false,
                'has_row' => false,
                'market_open' => $open,
            ]);

            if (IntradayFreshness::enabled()) {
                $payload = array_replace($payload, app(IntradayFreshness::class)->metadata($symbol, $tradeDate, false));
            }

            return response()->json($payload);
        }

        $callVol = (int) $row['call_volume'];
        $putVol = (int) $row['put_volume'];

        $pcr = $callVol > 0 ? round($putVol / $callVol, 3) : null;

        $asof = $row['asof'] ? \Carbon\Carbon::parse($row['asof']) : null;
        $staleSeconds = $asof ? now('America/New_York')->diffInSeconds($asof) : null;

        $payload = [
            'open' => $open,
            'trade_date' => $tradeDate,
            'asof' => $asof,
            'stale_seconds' => $staleSeconds,
            'totals' => [
                'call_vol' => $callVol,
                'put_vol' => $putVol,
                'total' => (int) $row['volume'],
                'pcr_vol' => $pcr,
                'premium' => (float) $row['premium_usd'],
            ],
        ];

        $this->logPerf('summary', $symbol, $startedAt, [
            'trade_date' => $tradeDate,
            'cache_hit' => false,
            'has_row' => true,
            'stale_seconds' => $staleSeconds,
            'market_open' => $open,
        ]);

        if (IntradayFreshness::enabled()) {
            $payload = array_replace($payload, app(IntradayFreshness::class)->metadata($symbol, $tradeDate, true));
        }

        return response()->json($payload);
    }

    // GET /api/intraday/volume-by-strike?symbol=SPY
    public function volumeByStrike(Request $request)
    {
        $symbol = strtoupper($request->query('symbol', 'SPY'));
        $preferredTradeDate = $this->tradingDate(now());
        $tradeDate = $this->resolveTradeDate($symbol, $preferredTradeDate);

        // Pull latest rows for this symbol+day WHERE strike is not null (so skip the totals row)
        // We'll aggregate per strike across expirations.
        $rows = \App\Models\OptionLiveCounter::query()
            ->where('symbol', $symbol)
            ->where('trade_date', $tradeDate)
            ->whereNotNull('strike')
            ->orderBy('strike')
            ->get([
                'strike',
                'option_type',
                'volume',
            ]);

        // Roll up: strike -> { call_vol, put_vol }
        $byStrike = [];
        foreach ($rows as $r) {
            $K = (string) $r->strike;
            if (! isset($byStrike[$K])) {
                $byStrike[$K] = [
                    'strike' => (float) $r->strike,
                    'call_vol' => 0,
                    'put_vol' => 0,
                ];
            }
            if ($r->option_type === 'call') {
                $byStrike[$K]['call_vol'] += (int) $r->volume;
            } elseif ($r->option_type === 'put') {
                $byStrike[$K]['put_vol'] += (int) $r->volume;
            }
        }

        // turn dict -> array sorted by strike asc
        $items = array_values($byStrike);
        usort($items, fn ($a, $b) => $a['strike'] <=> $b['strike']);

        return response()->json([
            'items' => $items,
        ]);
    }

    private function tradingDate(\Carbon\Carbon $now): string
    {
        if (IntradayFreshness::enabled()) {
            return MarketSession::describe($now)['trade_date'];
        }
        $ny = $now->copy()->setTimezone('America/New_York');
        $t = (int) $ny->format('Hi');
        if ($ny->isWeekend() || $t < 930) {
            $ny->previousWeekday();
        }

        return $ny->toDateString();
    }

    /**
     * Prefer the expected session date, but if no intraday rows exist for that symbol/day,
     * fall back to the latest available trade_date so pre-open users still see last session.
     */
    private function resolveTradeDate(string $symbol, string $preferredTradeDate): string
    {
        $cacheKey = "intraday:resolvedTradeDate:{$symbol}:{$preferredTradeDate}";

        return Cache::remember($cacheKey, now()->addSeconds(60), function () use ($symbol, $preferredTradeDate) {
            $hasPreferred = DB::table('option_live_counters')
                ->where('symbol', $symbol)
                ->where('trade_date', $preferredTradeDate)
                ->exists();

            if ($hasPreferred) {
                return $preferredTradeDate;
            }

            $latest = DB::table('option_live_counters')
                ->where('symbol', $symbol)
                ->max('trade_date');

            return $latest ?: $preferredTradeDate;
        });
    }

    /**
     * helper for summary(): sum today's call/put vol across all buckets
     */
    private function sumTypeVolumes(string $symbol, string $tradeDate): array
    {
        $rows = \App\Models\OptionLiveCounter::query()
            ->where('symbol', $symbol)
            ->where('trade_date', $tradeDate)
            ->whereIn('option_type', ['call', 'put'])
            ->select('option_type', DB::raw('SUM(volume) as vol'))
            ->groupBy('option_type')
            ->pluck('vol', 'option_type');

        return [(int) ($rows['call'] ?? 0), (int) ($rows['put'] ?? 0)];
    }

    public function ua(Request $request)
    {
        // TODO: replace with true intraday UA logic.
        // For now just call the same service you use for /api/ua so the UI has data.
        return app(\App\Http\Controllers\ActivityController::class)->index($request);
    }

    /**
     * GET /api/intraday/strikes?symbol=SPY
     * Returns a single payload with:
     *  - call/put volume by strike (today)
     *  - call/put premium by strike (today)
     *  - EOD OI by strike (call/put)
     *  - Vol/OI, PCR by strike
     *  - Repriced Net GEX by strike (uses live S, IV-by-strike if available, fallback IV)
     */
    public function strikesComposite(Request $request)
    {
        $startedAt = microtime(true);
        $symbol = strtoupper($request->query('symbol', 'SPY'));
        $preferredTradeDate = $this->tradingDate(now());
        $tradeDate = $this->resolveTradeDate($symbol, $preferredTradeDate);

        $cacheKey = IntradayCompositeCache::key($symbol, $tradeDate);
        $cacheHit = Cache::has($cacheKey);

        $marketOpen = $this->isMarketOpen();
        $freshSeconds = $marketOpen
            ? self::STRIKES_CACHE_SECONDS
            : self::STRIKES_CLOSED_CACHE_SECONDS;
        $staleSeconds = IntradayCompositeCache::STALE_SECONDS;

        // Cache::remember values from releases before stale-while-revalidate do not
        // have Laravel's creation marker. Preserve that warm payload on deploy so
        // the first request does not synchronously rebuild a heavy symbol.
        IntradayCompositeCache::promoteLegacy($cacheKey, $staleSeconds);

        $data = IntradayCompositeCache::remember($cacheKey, [$freshSeconds, $staleSeconds], function () use ($symbol, $tradeDate) {
            // 1) Intraday volume & premium by strike (today)
            $rows = DB::table('option_live_counters')
                ->where('symbol', $symbol)
                ->where('trade_date', $tradeDate)
                ->whereNotNull('strike')
                ->select(
                    'strike',
                    'option_type',
                    DB::raw('SUM(volume) as vol'),
                    DB::raw('SUM(COALESCE(premium_usd,0)) as prem')
                )
                ->groupBy('strike', 'option_type')
                ->get();

            $byK = [];
            foreach ($rows as $r) {
                $k = $this->k2($r->strike);
                if (! isset($byK[$k])) {
                    $byK[$k] = [
                        'strike' => (float) $r->strike,
                        'call_vol' => 0, 'put_vol' => 0,
                        'call_prem' => 0.0, 'put_prem' => 0.0,
                        'oi_call_eod' => 0, 'oi_put_eod' => 0,
                        'vol_oi' => null, 'pcr' => null,
                        'net_gex_live' => null, 'net_gex_delta' => null,
                    ];
                }
                if ($r->option_type === 'call') {
                    $byK[$k]['call_vol'] += (int) $r->vol;
                    $byK[$k]['call_prem'] += (float) $r->prem;
                } elseif ($r->option_type === 'put') {
                    $byK[$k]['put_vol'] += (int) $r->vol;
                    $byK[$k]['put_prem'] += (float) $r->prem;
                }
            }

            // 2) EOD OI join
            $eodOi = $this->eodOiByStrike($symbol);
            foreach ($eodOi as $kRaw => $oi) {
                $k = $this->k2($kRaw);
                if (! isset($byK[$k])) {
                    $byK[$k] = [
                        'strike' => (float) $k,
                        'call_vol' => 0,
                        'put_vol' => 0,
                        'call_prem' => 0.0,
                        'put_prem' => 0.0,
                        'oi_call_eod' => 0,
                        'oi_put_eod' => 0,
                        'vol_oi' => null,
                        'pcr' => null,
                        'net_gex_live' => null,
                        'net_gex_delta' => null,
                    ];
                }
                $byK[$k]['oi_call_eod'] = (int) ($oi['call'] ?? 0);
                $byK[$k]['oi_put_eod'] = (int) ($oi['put'] ?? 0);
            }

            // 3) ratios
            foreach ($byK as &$row) {
                $totVol = $row['call_vol'] + $row['put_vol'];
                $totOi = $row['oi_call_eod'] + $row['oi_put_eod'];
                $row['pcr'] = $row['call_vol'] > 0 ? round($row['put_vol'] / max(1, $row['call_vol']), 4) : null;
                $row['vol_oi'] = $totOi > 0 ? round($totVol / $totOi, 4) : null;
            }
            unset($row);

            // 4) repriced GEX
            $iv = $this->latestIvByStrike($symbol);
            $repriced = $this->repricedGexCompute($symbol, array_values($byK), $iv ?? []);
            foreach ($repriced as $k => $vals) {
                if (isset($byK[$k])) {
                    $byK[$k]['net_gex_live'] = $vals['net_gex_live'];
                    $byK[$k]['net_gex_delta'] = $vals['net_gex_delta'];
                }
            }

            $items = array_values($byK);
            usort($items, fn ($a, $b) => $a['strike'] <=> $b['strike']);

            $totCall = array_sum(array_column($items, 'call_vol'));
            $totPut = array_sum(array_column($items, 'put_vol'));
            $pcr = $totCall > 0 ? round($totPut / $totCall, 3) : null;
            $asof = DB::table('option_live_counters')
                ->where('symbol', $symbol)
                ->where('trade_date', $tradeDate)
                ->max('asof');

            $asofCarbon = $asof ? \Carbon\Carbon::parse($asof) : null;

            return [
                ...($iv === null ? ['iv_status' => 'unavailable'] : []),
                'open' => $this->isMarketOpen(),
                'asof' => $asof,
                'stale_seconds' => $asofCarbon
                    ? now('America/New_York')->diffInSeconds($asofCarbon)
                    : null,
                'totals' => [
                    'call_vol' => $totCall,
                    'put_vol' => $totPut,
                    'pcr_vol' => $pcr,
                    'premium' => array_sum(array_map(
                        fn ($r) => $r['call_prem'] + $r['put_prem'],
                        $items
                    )),
                ],
                'items' => $items,
            ];
        }, ['seconds' => self::STRIKES_REFRESH_LOCK_SECONDS]);

        // EOD OI can produce strikes before a cold symbol has any live rows.
        // Do not let an unready response mask the queued intraday publication.
        if (($data['asof'] ?? null) === null && ! isset($data['iv_status'])) {
            IntradayCompositeCache::forgetUnready($cacheKey);
        }

        // Freshness metadata belongs to this response, not to the moment the
        // cached strike payload was built. A prior-session stale response must
        // not tell the browser that the market is still closed.
        $data['open'] = $marketOpen;
        $data['stale_seconds'] = isset($data['asof'])
            ? abs((int) now('America/New_York')->diffInSeconds(\Carbon\Carbon::parse($data['asof'])))
            : null;

        $this->logPerf('strikesComposite', $symbol, $startedAt, [
            'trade_date' => $tradeDate,
            'cache_hit' => $cacheHit,
            'items' => count($data['items'] ?? []),
            'asof' => $data['asof'] ?? null,
            'market_open' => (bool) ($data['open'] ?? false),
            'stale_seconds' => $data['stale_seconds'] ?? null,
        ]);

        if (IntradayFreshness::enabled()) {
            $data = array_replace($data, app(IntradayFreshness::class)->metadata($symbol, $tradeDate, ($data['asof'] ?? null) !== null));
        }

        return response()->json($data, 200, isset($data['iv_status']) ? ['Cache-Control' => 'no-store'] : []);
    }

    /**
     * Optional separate endpoint if you want to fetch just the GEX series.
     * GET /api/intraday/repriced-gex-by-strike?symbol=SPY
     */
    public function repricedGexByStrike(Request $request)
    {
        $symbol = strtoupper($request->query('symbol', 'SPY'));
        $preferredTradeDate = $this->tradingDate(now());
        $tradeDate = $this->resolveTradeDate($symbol, $preferredTradeDate);

        $cacheKey = IntradayCompositeCache::repricedKey($symbol, $tradeDate);
        $data = IntradayCompositeCache::remember($cacheKey, self::REPRICED_CACHE_SECONDS, function () use ($symbol) {
            // build 'byK' minimal with OI
            $eodOi = $this->eodOiByStrike($symbol);
            $byK = [];
            foreach ($eodOi as $k => $oi) {
                $byK[] = [
                    'strike' => (float) $k,
                    'oi_call_eod' => (int) ($oi['call'] ?? 0),
                    'oi_put_eod' => (int) ($oi['put'] ?? 0),
                ];
            }
            $iv = $this->latestIvByStrike($symbol);
            $repr = $this->repricedGexCompute($symbol, $byK, $iv ?? []);
            $items = [];
            foreach ($repr as $k => $vals) {
                $items[] = [
                    'strike' => (float) $k,
                    'net_gex_live' => $vals['net_gex_live'],
                    'net_gex_delta' => $vals['net_gex_delta'],
                ];
            }
            usort($items, fn ($a, $b) => $a['strike'] <=> $b['strike']);

            return ['items' => $items, ...($iv === null ? ['iv_status' => 'unavailable'] : [])];
        });

        return response()->json($data, 200, isset($data['iv_status']) ? ['Cache-Control' => 'no-store'] : []);
    }

    /** ---------- helpers ---------- */

    /**
     * Return EOD OI by strike (sum across expiries), split by call/put.
     * Array keyed by strike string: ['123.0' => ['call'=>..., 'put'=>...], ...]
     */
    private function eodOiByStrike(string $symbol): array
    {
        $latestKey = "intraday:eodOiLatest:{$symbol}";
        $latest = Cache::remember($latestKey, now()->addSeconds(60), function () use ($symbol) {
            return DB::table('option_chain_data as o')
                ->join('option_expirations as e', 'e.id', '=', 'o.expiration_id')
                ->where('e.symbol', $symbol)
                ->max('o.data_date');
        });

        if (! $latest) {
            return [];
        }

        $cacheKey = "intraday:eodOiByStrike:{$symbol}:{$latest}";

        return Cache::remember($cacheKey, now()->addSeconds(self::EOD_OI_CACHE_SECONDS), function () use ($symbol, $latest) {
            $rows = DB::table('option_chain_data as o')
                ->join('option_expirations as e', 'e.id', '=', 'o.expiration_id')
                ->where('e.symbol', $symbol)
                // data_date is already a DATE column. Comparing it directly
                // keeps the (expiration_id, data_date) index usable; wrapping
                // it in DATE() made cold heavy-symbol reads scan far more rows.
                ->where('o.data_date', $latest)
                ->select('o.strike', 'o.option_type', DB::raw('SUM(COALESCE(o.open_interest,0)) as oi'))
                ->groupBy('o.strike', 'o.option_type')
                ->get();

            $out = [];
            foreach ($rows as $r) {
                $k = $this->k2($r->strike);
                if (! isset($out[$k])) {
                    $out[$k] = ['call' => 0, 'put' => 0];
                }
                if ($r->option_type === 'call') {
                    $out[$k]['call'] += (int) $r->oi;
                } elseif ($r->option_type === 'put') {
                    $out[$k]['put'] += (int) $r->oi;
                }
            }

            return $out;
        });
    }

    /**
     * Compute repriced net GEX by strike using live S and per-strike IV if available.
     * Returns array keyed by strike string.
     *
     * net_gex = (call_oi - put_oi) * contract_mult * S^2 * gamma(S,K,σ,τ)
     */
    private function repricedGexCompute(string $symbol, array $byK, array $ivMap): array
    {
        // live underlying spot (fallback to last cached)
        $S = $this->currentSpot($symbol) ?? 100.0;

        // time to expiry: use next weekly as an anchor (in years)
        $tau = $this->approxTimeToNearestExpiryYears($symbol) ?? (1.0 / 365.0); // fallback ~1 day

        $r = 0.00; // risk-free (ignore intraday)
        $q = 0.00; // dividend yield (ignore intraday)
        $mult = 100.0;

        // EOD net gex at open repriced baseline (optional): use same sigma for delta calc
        // We can cache baseline as 0 for brevity; or compute once from your EOD gex if available.
        $baseline = 0.0;

        $out = [];
        foreach ($byK as $row) {
            $K = (float) $row['strike'];
            $kS = $this->k2($K);

            $oiCall = (int) ($row['oi_call_eod'] ?? 0);
            $oiPut = (int) ($row['oi_put_eod'] ?? 0);
            if (($oiCall + $oiPut) === 0) {
                $out[$kS] = ['net_gex_live' => 0.0, 'net_gex_delta' => 0.0];

                continue;
            }

            $sigma = (float) ($ivMap[$kS] ?? 0.20); // 20% fallback
            $gamma = $this->bsGamma($S, $K, $r, $q, max(0.0001, $sigma), max(1e-6, $tau));
            $net = ($oiCall - $oiPut) * $mult * $S * $S * $gamma;

            $out[$kS] = ['net_gex_live' => round($net, 3), 'net_gex_delta' => round($net - $baseline, 3)];
        }

        return $out;
    }

    private function bsGamma(float $S, float $K, float $r, float $q, float $sigma, float $tau): float
    {
        // d1 = [ln(S/K) + (r - q + 0.5 σ^2) τ] / (σ √τ)
        $sqrtTau = sqrt($tau);
        $d1 = (log(max(1e-12, $S / $K)) + ($r - $q + 0.5 * $sigma * $sigma) * $tau) / ($sigma * $sqrtTau);
        // φ(d1) / (S σ √τ) * e^{-q τ}
        $phi = exp(-0.5 * $d1 * $d1) / sqrt(2 * M_PI);

        return $phi * exp(-$q * $tau) / (max(1e-12, $S) * $sigma * $sqrtTau);
    }

    private function latestIvByStrike(string $symbol): ?array
    {
        if (! $this->isMarketOpen()) {
            return [];
        }

        if (config('database.intraday_volume_connection') === 'default' && ! IntradayVolumeStore::hasTable()) {
            return [];
        }

        $bucket = now('UTC')->format('YmdHi');
        $cacheKey = IntradayVolumeStore::cacheKey("intraday:ivByStrike:{$symbol}:{$bucket}");

        return IntradayVolumeStore::rememberRead($cacheKey, self::IV_CACHE_SECONDS, function () use ($symbol) {
            // Use a tighter lookback so SPY/QQQ scans don't overwhelm DB under load.
            $since = now()->subMinutes(self::IV_LOOKBACK_MINUTES);

            $rows = IntradayVolumeStore::connection()->table(IntradayVolumeStore::TABLE)
                ->where('symbol', $symbol)
                ->where('captured_at', '>=', $since)
                ->whereNotNull('implied_volatility')
                ->selectRaw('strike_price as strike, AVG(implied_volatility) as iv')
                ->groupBy('strike_price')
                ->get();

            $out = [];
            foreach ($rows as $r) {
                $out[(string) $r->strike] = max(0.01, (float) $r->iv);
            }

            return $out;
        });
    }

    private function approxTimeToNearestExpiryYears(string $symbol): ?float
    {
        $nowNy = now('America/New_York');
        // The expiration catalog is the source of truth and has a
        // (symbol, expiration_date) index. Looking up MAX(fetched_at) in the
        // snapshots table took 5-6 seconds for MU/SPY before a second query
        // could select the same nearest expiration.
        $exp = DB::table('option_expirations')
            ->where('symbol', $symbol)
            ->where('expiration_date', '>=', $nowNy->toDateString())
            ->orderBy('expiration_date')
            ->value('expiration_date');

        if (! $exp) {
            return null;
        }
        $days = max(0.25, \Carbon\Carbon::parse($exp, 'America/New_York')->endOfDay()->diffInHours($nowNy) / 24.0);

        return $days / 365.0;
    }

    private function currentSpot(string $symbol): ?float
    {
        // underlying_quotes has one indexed current row per symbol. The legacy
        // option_snapshots fallback scans a large table when the market is
        // closed (6.8s for SPY in production) and still returns no recent row.
        $spot = DB::table('underlying_quotes')
            ->where('symbol', $symbol)
            ->value('last_price');

        return $spot !== null && (float) $spot > 0
            ? (float) $spot
            : null;
    }

    private function isMarketOpen(): bool
    {
        return \App\Support\Market::isRthOpen(now('America/New_York'));
    }

    private function logPerf(string $endpoint, string $symbol, float $startedAt, array $context = []): void
    {
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $payload = array_merge([
            'endpoint' => $endpoint,
            'symbol' => $symbol,
            'duration_ms' => $durationMs,
        ], $context);

        if ($durationMs >= self::PERF_SLOW_MS) {
            Log::warning('intraday.perf.slow', $payload);

            return;
        }

        if (mt_rand(1, 100) <= self::PERF_SAMPLE_PERCENT) {
            Log::info('intraday.perf', $payload);
        }
    }
}
