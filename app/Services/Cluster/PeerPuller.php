<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\ClusterPeer;
use Illuminate\Support\Facades\DB;

class PeerPuller
{
    public function __construct(
        private readonly PeerClient $client,
        private readonly ChangeApplier $applier,
        private readonly PendingChanges $pending
    ) {
    }

    /**
     * Pull and apply every change the peer has after our cursor. The cursor only moves after a page applied in full,
     * so a failure leaves it where it was and the next pull retries the same page. Returns the packets applied.
     */
    public function pull(ClusterPeer $peer, int $pageSize = 500, bool $dryRun = false): int
    {
        $total = 0;
        $cursor = $peer->pull_cursor;

        try {
            do {
                $page = $this->client->get($peer, '/api/v1/cluster/changes', ['cursor' => $cursor, 'limit' => $pageSize])->json();
                if ($dryRun) {
                    return count($page['changes']);
                }

                DB::transaction(function () use ($page): void {
                    foreach ($page['changes'] as $packet) {
                        $this->applier->apply($packet);
                    }
                    $this->pending->retry();
                });
                $cursor = (int) $page['next_cursor'];
                $total += count($page['changes']);
                $peer->forceFill(['pull_cursor' => $cursor, 'last_pulled_at' => now(), 'last_error' => null])->save();
            } while ($page['has_more']);
        } catch (\Throwable $e) {
            $peer->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();

            throw $e;
        }

        return $total;
    }
}
