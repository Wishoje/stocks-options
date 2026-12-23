<?php

use App\Http\Controllers\IntradayVolatilityController;
use App\Support\IntradayVolumeStore;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== ':memory:' || config('database.connections.sqlite.url')
    || config('database.connections.intraday_worker.host', '127.0.0.1') !== '127.0.0.1') {
    throw new RuntimeException('Probe requires isolated fixtures.');
}

$before = ini_get('mysqlnd.net_read_timeout');
$health = $kernel->handle(Request::create('/up'));
$started = hrtime(true);
$response = app(IntradayVolatilityController::class)->show(Request::create('/api/intraday/volatility', 'GET', ['symbol' => 'SPY']));
$elapsed = (hrtime(true) - $started) / 1e9;
echo json_encode([
    'cached' => $app->configurationIsCached(),
    'health' => $health->getStatusCode(),
    'registered' => config('database.connections.'.IntradayVolumeStore::WORKER) !== null,
    'read_timeout' => config('database.connections.intraday_worker.read_timeout'),
    'status' => $response->getStatusCode(),
    'result' => $response->getData(true)['status'],
    'restored' => ini_get('mysqlnd.net_read_timeout') === $before,
    'main' => DB::connection()->scalar('SELECT 1'),
    'seconds' => $elapsed,
], JSON_THROW_ON_ERROR);
