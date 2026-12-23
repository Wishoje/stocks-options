<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LocksCommandProcess;
use App\Support\IntradayVolumeStore;
use Illuminate\Console\Command;

class PruneIntradayOptionVolumes extends Command
{
    use LocksCommandProcess;

    protected $signature = 'intraday:prune-option-volumes
        {--hours=24 : Keep this many recent hours}
        {--batch=10000 : Rows deleted per batch, capped at 10000}
        {--sleep-ms=50 : Sleep between batches in milliseconds}';

    protected $description = 'Delete old rows from intraday_option_volumes';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $batch = max(1000, min(10000, (int) $this->option('batch')));
        $sleepMs = max(0, (int) $this->option('sleep-ms'));
        $cutoff = now('UTC')->subHours($hours);

        $this->info("Pruning intraday_option_volumes before {$cutoff->toDateTimeString()} UTC (batch={$batch})...");

        $deleted = 0;
        $lastId = 0;
        $connection = IntradayVolumeStore::connection();
        $table = $connection->table(IntradayVolumeStore::TABLE);
        $highestId = (int) (clone $table)->max('id');
        if (! (clone $table)->where('captured_at', '<', $cutoff)->exists()) {
            $this->info('Deleted 0 rows total.');

            return self::SUCCESS;
        }
        if ($connection->getDriverName() === 'mysql') {
            // Read the next page in primary-key order, even if the optimizer
            // underestimates how many rows are older than the cutoff.
            $table->forceIndex('PRIMARY');
        }
        do {
            // Scan each part of the primary key once, rather than restarting
            // through deleted pages for every batch. Later inserts wait until tomorrow.
            $ids = (clone $table)
                ->where('id', '>', $lastId)->where('id', '<=', $highestId)
                ->where('captured_at', '<', $cutoff)
                ->orderBy('id')->limit($batch)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $firstId = (int) $ids[0];
            $lastId = (int) end($ids);
            // A dense page is exactly one primary-key range. With holes, use
            // short explicit lists so a refreshed or newly filled hole is safe.
            // Never pass 10,000 IN values to a single MySQL DELETE.
            $dense = $lastId - $firstId + 1 === count($ids);
            foreach ($dense ? [$ids] : array_chunk($ids, 500) as $page) {
                $delete = $connection->table(IntradayVolumeStore::TABLE);
                if ($dense) {
                    $delete->whereBetween('id', [$firstId, $lastId]);
                } else {
                    $delete->whereIntegerInRaw('id', $page);
                }
                $n = $delete->where('captured_at', '<', $cutoff)->delete();
                $deleted += $n;
                if ($n > 0 && $sleepMs > 0) {
                    usleep($sleepMs * 1000);
                }
            }
        } while (count($ids) === $batch && $lastId < $highestId);

        $this->info("Deleted {$deleted} rows total.");

        return self::SUCCESS;
    }
}
