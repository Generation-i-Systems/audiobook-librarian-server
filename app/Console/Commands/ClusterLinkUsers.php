<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ClusterPeer;
use App\Services\Cluster\PeerClient;
use App\Services\Cluster\UserLinker;
use Illuminate\Console\Command;

class ClusterLinkUsers extends Command
{
    protected $signature = 'cluster:link-users
        {peer : Peer name}
        {--dry-run : Report what would be linked without changing anything}';

    protected $description = 'Pair local accounts with a peer\'s accounts by email so they share one sync UUID';

    public function handle(PeerClient $client, UserLinker $linker): int
    {
        $peer = ClusterPeer::query()->where('name', (string) $this->argument('peer'))->first();
        if ($peer === null) {
            $this->error('No such peer.');

            return self::FAILURE;
        }

        $remote = $client->get($peer, '/api/v1/cluster/users')->json('users', []);
        $result = $linker->link($remote, (bool) $this->option('dry-run'));

        $verb = $this->option('dry-run') ? 'Would link' : 'Linked';
        $this->line("{$verb} {$result['linked']} accounts; {$result['already']} already linked; "
            . "{$result['unmatched']} only on {$peer->name} (they arrive with the first pull)");

        return self::SUCCESS;
    }
}
