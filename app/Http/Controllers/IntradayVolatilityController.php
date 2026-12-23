<?php

namespace App\Http\Controllers;

use App\Services\IntradayVolatilityService;
use App\Support\IntradayVolumeStore;
use App\Support\Symbols;
use Illuminate\Http\Request;

class IntradayVolatilityController extends Controller
{
    public function show(Request $request)
    {
        $validated = $request->validate([
            'symbol' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9.^-]+$/'],
            'session' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expiry' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $symbol = Symbols::canon($validated['symbol']);
        $session = $validated['session'] ?? null;
        $expiry = $validated['expiry'] ?? null;
        $key = IntradayVolumeStore::cacheKey('intraday-volatility:v1:'.hash('sha256', json_encode([$symbol, $session, $expiry])));
        $service = app(IntradayVolatilityService::class);
        $payload = IntradayVolumeStore::rememberRead($key, 120, fn () => $service->build($symbol, $session, $expiry));
        if ($payload === null) {
            return response()->json($service->emptyResult($symbol, $session, $expiry, 'unavailable'), 503, [
                'Retry-After' => (string) IntradayVolumeStore::RETRY_SECONDS,
                'Cache-Control' => 'no-store',
            ]);
        }

        return response()->json($payload);
    }
}
