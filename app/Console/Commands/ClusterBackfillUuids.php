<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Cluster\SyncedTables;
use App\Services\Cluster\SyncUuidBackfill;
use Illuminate\Console\Command;

class ClusterBackfillUuids extends Command
{
    protected $signature = 'cluster:backfill-uuids
        {--table= : Only this table (default: every synced table)}
        {--chunk=500 : Rows per chunk}
        {--dry-run : Only report how many rows would get a sync UUID}';

    protected $description = 'Assign a sync_uuid to existing rows that do not have one yet (safe to re-run)';

    public function handle(SyncUuidBackfill $backfill): int
    {
        $only = $this->option('table');
        $tables = $only === null ? SyncedTables::names() : [(string) $only];
        $chunk = (int) $this->option('chunk');
        $dryRun = (bool) $this->option('dry-run');

        if ($chunk < 1) {
            $this->error('--chunk must be at least 1');

            return self::FAILURE;
        }
        foreach ($tables as $table) {
            if (! in_array($table, SyncedTables::names(), true)) {
                $this->error("Unknown synced table '{$table}'. Known: " . implode(', ', SyncedTables::names()));

                return self::FAILURE;
            }
        }

        foreach ($tables as $table) {
            $count = $backfill->backfill($table, $chunk, $dryRun);
            $this->line(($dryRun ? 'Would assign ' : 'Assigned ') . "{$count} sync UUIDs in {$table}");
        }

        return self::SUCCESS;
    }
}
