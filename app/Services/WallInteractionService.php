<?php

namespace App\Services;

use App\Models\WallObservation;
use App\Support\PolygonClient;
use App\Support\WallIntelligence\IntradayWallModel;
use App\Support\WallIntelligence\WallInteractionCheckpoint;
use App\Support\WallIntelligence\WallInteractionDetector;
use App\Support\WallIntelligence\WallInteractionRules;
use App\Support\WallIntelligence\WallSetupEvaluator;
use App\Support\WallIntelligence\WallSetupOutcomeEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class WallInteractionService
{
    private const PRICE_SCHEMA = 'wall-price-bars.v1';

    public function cutoff(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now('UTC'))->subSeconds(
            max(900, (int) config('wall_tracking.quote_delay_seconds', 0)) + 30
        );
    }

    /** No HTTP, writes or queue fanout on a user request. */
    public function read(string $symbol, ?string $session, string $timeframe, array $observations): array
    {
        $bundle = $session ? $this->latestPriceBundle($symbol, $session) : null;
        $payload = $bundle ? json_decode($bundle->payload_json, true, 512, JSON_THROW_ON_ERROR) : [];
        $result = (new WallInteractionDetector)->analyze($symbol, $session, $timeframe, $observations, $payload['bars'] ?? [], $this->cutoff());
        $result['price_evidence_hash'] = $bundle?->content_hash;
        $result['price_recorded_at'] = $bundle?->recorded_at;
        $result['price_delay_seconds'] = 900;
        $result['setups'] = (new WallSetupEvaluator)->analyze($result, $observations);
        $result['setup_reviews'] = app(WallSetupHistoryService::class)->read($result);

        return $result;
    }

    public function collect(string $symbol, string $session, CarbonImmutable $now): array
    {
        $result = $this->collectCurrent($symbol, $session, $now);
        if (! in_array($result['status'], ['recently_checked', 'busy'], true)) {
            Cache::put('walls:bars:status:'.$symbol.':'.$session, [
                ...$result, 'checked_at' => $now->toIso8601String(),
            ], $now->addDay());
        }

        return $result;
    }

    private function collectCurrent(string $symbol, string $session, CarbonImmutable $now): array
    {
        if (Cache::has('walls:bars:provider-backoff')) {
            return ['status' => 'provider_backoff'];
        }
        $lock = Cache::lock('walls:bars:lock:'.$symbol, 120);
        if (! $lock->get()) {
            return ['status' => 'busy'];
        }
        try {
            $checkedKey = 'walls:bars:checked:'.$symbol.':'.$session;
            // A late or corrected five-minute close can arrive on any minute tick.
            $minute = intdiv($now->getTimestamp(), 60);
            $checkedMinute = Cache::get($checkedKey);
            // Redis can return the saved minute as decimal text.
            if ($checkedMinute === $minute || $checkedMinute === (string) $minute) {
                return ['status' => 'recently_checked'];
            }
            $base = WallObservation::where('symbol', $symbol)->where('dataset', 'intraday_capture')
                ->where('analysis_session', $session)->where('schema_version', IntradayWallModel::SCHEMA)
                ->where('observation_kind', 'model_observation');
            if ($session === $now->setTimezone('America/New_York')->toDateString()) {
                $base->where('payload_json->scope->timeframe', IntradayWallTracker::LIVE_TIMEFRAME);
            }
            $scopes = (clone $base)->select('payload_json->scope->timeframe as timeframe')->distinct()->pluck('timeframe')->all();
            if (! $scopes) {
                return ['status' => 'waiting_for_walls'];
            }
            $response = app(PolygonClient::class)->wallPriceBars($symbol, $session);
            if ($response['status'] === 'provider_deferred') {
                // The provider deadline controls when a deferred request can resume.
                return array_intersect_key($response, array_flip(['status', 'reason', 'retry_not_before',
                    'request_attempted', 'http_status']));
            }
            Cache::put($checkedKey, $minute, $now->addMinute());
            if ($response['status'] !== 'ready') {
                if (in_array($response['status'], ['access_not_available', 'rate_limited'], true)) {
                    Cache::put('walls:bars:provider-backoff', true, $now->addMinutes(15));
                }

                return ['status' => $response['status']];
            }
            $cutoff = $this->cutoff($now);
            // The detector also validates OHLC, session hours and interval completion.
            $bars = (new WallInteractionDetector)->analyze($symbol, $session, '14d', [], $response['bars'], $cutoff)['bars'];
            $bars = array_map(function ($bar) {
                unset($bar['id']);

                return $bar;
            }, $bars);
            if (! $bars) {
                return ['status' => 'waiting_for_completed_bars'];
            }
            $bundle = ['schema_version' => self::PRICE_SCHEMA, 'symbol' => $symbol, 'session' => $session,
                'source' => 'massive_5m_unadjusted', 'collected_at' => $now->toIso8601String(),
                'provider_request_id' => $response['request_id'] ?? null, 'bars' => $bars];
            [$hash, $bars] = $this->priceEvidence($bundle, $now);
            $events = 0;
            foreach ($scopes as $scope) {
                if (! in_array($scope, IntradayWallTracker::TIMEFRAMES, true)) {
                    continue;
                }
                $rows = (clone $base)->where('payload_json->scope->timeframe', $scope)
                    ->orderByDesc('observed_at')->orderByDesc('id')->limit(500)->get(['content_hash', 'payload_json']);
                $observations = $rows->reverse()->map(function ($row) {
                    $payload = json_decode($row->payload_json, true, 512, JSON_THROW_ON_ERROR);
                    unset($payload['strike_data']);
                    $payload['evidence_hash'] = $row->content_hash;

                    return $payload;
                })->values()->all();
                $analysis = (new WallInteractionDetector)->analyze($symbol, $session, $scope, $observations, $bars, $cutoff);
                $analysis['price_evidence_hash'] = $hash;
                $analysis['setups'] = (new WallSetupEvaluator)->analyze($analysis, $observations);
                $analysis['setups']['review_seeds'] = (new WallSetupOutcomeEvaluator)->seeds($analysis['setups']);
                $reviews = app(WallSetupHistoryService::class)->read($analysis);
                $analysis['setup_lifecycle'] = (new \App\Support\WallIntelligence\WallSetupLifecycle)->build($analysis, $reviews);
                $checkpoint = (new WallInteractionCheckpoint)->build($analysis, $observations);
                $this->record($symbol, $session, 'wall_interactions', $checkpoint, $now);
                $events += count($analysis['events']);
            }

            return ['status' => 'recorded', 'bars' => count($bars), 'scopes' => count($scopes), 'events' => $events];
        } finally {
            $lock->release();
        }
    }

    private function latestPriceBundle(string $symbol, string $session): ?WallObservation
    {
        return WallObservation::where('symbol', $symbol)->where('dataset', 'intraday_price_bars')
            ->where('analysis_session', $session)->where('schema_version', self::PRICE_SCHEMA)
            ->orderByDesc('id')->first(['content_hash', 'payload_json', 'recorded_at', 'observation_kind']);
    }

    /** @return array{string, array} Evidence hash and the exact bars used to compute bar IDs. */
    private function priceEvidence(array $bundle, CarbonImmutable $now): array
    {
        // An older match may predate a correction. Only the latest bundle is eligible for reuse.
        $latest = $this->latestPriceBundle($bundle['symbol'], $bundle['session']);
        if ($latest && $latest->observation_kind === 'completed_price_bars'
            && hash('sha256', $latest->payload_json) === $latest->content_hash) {
            $saved = json_decode($latest->payload_json, true);
            if (is_array($saved) && $this->samePriceEvidence($saved, $bundle)) {
                // Preserve the original field order because the detector hashes each serialized bar.
                return [$latest->content_hash, $saved['bars']];
            }
        }

        $hash = $this->record($bundle['symbol'], $bundle['session'], 'intraday_price_bars', $bundle, $now);

        return [$hash, $bundle['bars']];
    }

    private function samePriceEvidence(array $saved, array $bundle): bool
    {
        if (! isset($saved['collected_at']) || ! is_array($saved['bars'] ?? null)
            || count($saved['bars']) !== count($bundle['bars'])) {
            return false;
        }
        unset($saved['collected_at'], $saved['provider_request_id'], $bundle['collected_at'], $bundle['provider_request_id']);
        if ($saved === $bundle) {
            return true;
        }
        // Compare all fields strictly, ignoring only JSON object key order.
        ksort($saved);
        ksort($bundle);
        foreach (array_keys($bundle['bars']) as $index) {
            if (! is_array($saved['bars'][$index] ?? null)) {
                return false;
            }
            ksort($saved['bars'][$index]);
            ksort($bundle['bars'][$index]);
        }

        return $saved === $bundle;
    }

    /** Append a current lifecycle from retained evidence; no provider call or raw-data rewrite. */
    public function refreshReviewsFromRecorded(string $symbol, string $session): array
    {
        $lock = Cache::lock('walls:bars:lock:'.$symbol, 120);
        if (! $lock->get()) {
            return ['status' => 'busy'];
        }
        try {
            $rows = WallObservation::where('symbol', $symbol)->where('dataset', 'intraday_capture')
                ->where('analysis_session', $session)->where('schema_version', IntradayWallModel::SCHEMA)
                ->where('observation_kind', 'model_observation')
                ->where('payload_json->scope->timeframe', IntradayWallTracker::LIVE_TIMEFRAME)
                ->orderByDesc('observed_at')->orderByDesc('id')->limit(501)->get(['content_hash', 'payload_json']);
            if ($rows->count() > 500) {
                return ['status' => 'observation_limit'];
            }
            $observations = $rows->reverse()->map(function ($row) {
                $payload = json_decode($row->payload_json, true, flags: JSON_THROW_ON_ERROR);
                unset($payload['strike_data']);
                $payload['evidence_hash'] = $row->content_hash;

                return $payload;
            })->values()->all();
            if (! $observations) {
                return ['status' => 'waiting_for_walls'];
            }
            $analysis = $this->read($symbol, $session, IntradayWallTracker::LIVE_TIMEFRAME, $observations);
            if (empty($analysis['as_of']) || empty($analysis['price_evidence_hash'])) {
                return ['status' => 'waiting_for_completed_bars'];
            }
            $reviews = $analysis['setup_reviews'];
            unset($analysis['setup_reviews']);
            $analysis['setups']['review_seeds'] = (new WallSetupOutcomeEvaluator)->seeds($analysis['setups']);
            $analysis['setup_lifecycle'] = (new \App\Support\WallIntelligence\WallSetupLifecycle)->build($analysis, $reviews);
            $checkpoint = (new WallInteractionCheckpoint)->build($analysis, $observations);
            $this->record($symbol, $session, 'wall_interactions', $checkpoint, CarbonImmutable::now('UTC'));

            return ['status' => 'recorded', 'qualified' => $reviews['summary']['qualified'],
                'qualified_outcomes' => $reviews['summary']['qualified_outcomes']];
        } finally {
            $lock->release();
        }
    }

    private function record(string $symbol, string $session, string $dataset, array $payload, CarbonImmutable $now): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $hash = hash('sha256', $json);
        $scope = hash('sha256', json_encode([$symbol, $session, $dataset, $payload['timeframe'] ?? null, WallInteractionRules::VERSION]));
        WallObservation::query()->insertOrIgnore([
            'content_hash' => $hash, 'scope_key' => $scope, 'symbol' => $symbol, 'dataset' => $dataset,
            'schema_version' => $payload['schema_version'], 'model_version' => WallInteractionRules::VERSION,
            'observation_kind' => $dataset === 'intraday_price_bars' ? 'completed_price_bars' : 'interaction_assessment',
            'analysis_session' => $session, 'source_date' => $session,
            'observed_at' => isset($payload['as_of']) ? CarbonImmutable::parse($payload['as_of'])->utc()->toDateTimeString() : null,
            'captured_at' => $now->toDateTimeString(), 'recorded_at' => $now->toDateTimeString(),
            'quality_state' => 'descriptive', 'historical_outcome_eligible' => false,
            'payload_bytes' => strlen($json), 'payload_json' => $json,
        ]);

        return $hash;
    }
}
