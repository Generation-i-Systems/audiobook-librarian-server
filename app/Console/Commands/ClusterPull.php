<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ClusterPeer;
use App\Services\Cluster\PeerPuller;
use Illuminate\Console\Command;

class ClusterPull extends Command
{
    protected $signature = 'cluster:pull
        {peer? : Peer name (default: every enabled peer)}
        {--limit=500 : Packets per request}
        {--dry-run : Fetch one page and report how many packets it holds, without applying}';

    protected $description = 'Pull and apply change packets from cluster peers';

    public function handle(PeerPuller $puller): int
    {
        $limit = (int) $this->option('limit');
        if ($limit < 1) {
            $this->error('--limit must be at least 1');

            return self::FAILURE;
        }

        $name = $this->argument('peer');
        $peers = ClusterPeer::query()->where('enabled', true)
            ->when($name !== null, fn ($query) => $query->where('name', (string) $name))->get();
        if ($peers->isEmpty()) {
            $this->error($name === null ? 'No enabled peers. Add one with cluster:peer:add.' : "No enabled peer named '{$name}'.");

            return self::FAILURE;
        }

        $failed = false;
        foreach ($peers as $peer) {
            try {
                $count = $puller->pull($peer, $limit, (bool) $this->option('dry-run'));
                $this->line(($this->option('dry-run') ? 'Would apply ' : 'Applied ') . "{$count} changes from {$peer->name}");
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("Pull from {$peer->name} failed: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
