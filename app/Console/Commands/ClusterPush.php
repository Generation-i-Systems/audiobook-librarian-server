<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ClusterPeer;
use App\Services\Cluster\PeerPusher;
use Illuminate\Console\Command;

class ClusterPush extends Command
{
    protected $signature = 'cluster:push
        {peer? : Peer name (default: every enabled peer)}
        {--limit=500 : Packets per request}
        {--force : Ignore a peer\'s retry backoff}
        {--dry-run : Report how many packets would be sent, without sending}';

    protected $description = 'Push local change packets to cluster peers';

    public function handle(PeerPusher $pusher): int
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
            $this->error($name === null ? 'No enabled peers. Add one with cluster:peer add.' : "No enabled peer named '{$name}'.");

            return self::FAILURE;
        }

        $failed = false;
        foreach ($peers as $peer) {
            try {
                $count = $pusher->push($peer, $limit, (bool) $this->option('dry-run'), (bool) $this->option('force'));
                $this->line(($this->option('dry-run') ? 'Would send ' : 'Sent ') . "{$count} changes to {$peer->name}");
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("Push to {$peer->name} failed: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
