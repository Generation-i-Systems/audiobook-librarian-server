<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Cluster\ChangeRecorder;
use App\Services\Cluster\ClusterRescan as ClusterRescanService;
use App\Services\Cluster\SyncSchema;
use Illuminate\Console\Command;

class ClusterRescan extends Command
{
    protected $signature = 'cluster:rescan
        {--table= : Only this synced table (default: all)}
        {--chunk=500 : Rows per chunk}
        {--dry-run : Only report how many records were never recorded}';

    protected $description = 'Record records and relation changes that the sync outbox has not seen (safe to re-run)';

    public function handle(ClusterRescanService $rescan, ChangeRecorder $recorder): int
    {
        $only = $this->option('table');
        $entities = $only === null ? SyncSchema::names() : [(string) $only];
        $chunk = (int) $this->option('chunk');
        $dryRun = (bool) $this->option('dry-run');

        if ($chunk < 1) {
            $this->error('--chunk must be at least 1');

            return self::FAILURE;
        }
        foreach ($entities as $entity) {
            if (! in_array($entity, SyncSchema::names(), true)) {
                $this->error("Unknown synced table '{$entity}'. Known: " . implode(', ', SyncSchema::names()));

                return self::FAILURE;
            }
        }
        if (! $dryRun && ! $recorder->enabled()) {
            $this->error('Cluster capture is off. Set CLUSTER_ENABLED=true first (or use --dry-run).');

            return self::FAILURE;
        }

        foreach ($entities as $entity) {
            $count = $rescan->rescan($entity, $chunk, $dryRun);
            $this->line(($dryRun ? 'Would record ' : 'Recorded ') . "{$count} changes for {$entity}");
        }

        return self::SUCCESS;
    }
}
