<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Cluster\PendingChanges;
use Illuminate\Console\Command;

class ClusterPending extends Command
{
    protected $signature = 'cluster:pending
        {--retry : Try the held packets again now}
        {--prune= : Delete held packets older than this many days (their records never arrived)}
        {--dry-run : With --prune, count what would be deleted without deleting}';

    protected $description = 'Show, retry or prune change packets held until the records they need arrive';

    public function handle(PendingChanges $pending): int
    {
        if ($this->option('prune') !== null) {
            $days = (int) $this->option('prune');
            if ($days < 1) {
                $this->error('--prune must be at least 1 day');

                return self::FAILURE;
            }
            $count = $this->option('dry-run') ? $pending->countOlderThanDays($days) : $pending->pruneOlderThanDays($days);
            $this->line(($this->option('dry-run') ? 'Would delete ' : 'Deleted ') . "{$count} held packets older than {$days} days");

            return self::SUCCESS;
        }
        if ($this->option('retry')) {
            $this->line("Applied {$pending->retry()} held packets");
        }
        $this->line("{$pending->count()} packets are waiting for records that have not arrived");

        return self::SUCCESS;
    }
}
