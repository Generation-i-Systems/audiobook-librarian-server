<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\ClusterPeer;
use App\Models\SyncChange;

class PeerPusher
{
    public const MAX_BACKOFF_SECONDS = 3600;

    public function __construct(private readonly PeerClient $client)
    {
    }

    /**
     * Send every local change after the peer's push cursor, page by page. The cursor only moves after the peer
     * accepted a page, so a failure resends that page later; applying a packet twice is harmless. A failing peer is
     * left alone until its backoff has passed. Returns the packets sent (in a dry run, the packets that would be).
     */
    public function push(ClusterPeer $peer, int $pageSize = 500, bool $dryRun = false, bool $force = false): int
    {
        if ($dryRun) {
            return SyncChange::query()->where('id', '>', $peer->push_cursor)->count();
        }
        if (! $force && $peer->next_push_at !== null && $peer->next_push_at->isFuture()) {
            return 0;
        }

        $total = 0;
        try {
            while (($page = $this->nextPage($peer, $pageSize))->isNotEmpty()) {
                $this->client->post($peer, '/api/v1/cluster/apply', [
                    'changes' => $page->map(fn (SyncChange $change): array => ['cursor' => $change->id] + $change->toPacket())->all(),
                ]);
                $peer->forceFill([
                    'push_cursor' => (int) $page->last()->id,
                    'last_pushed_at' => now(),
                    'push_failures' => 0,
                    'next_push_at' => null,
                    'last_push_error' => null,
                ])->save();
                $total += $page->count();
            }
        } catch (\Throwable $e) {
            $failures = $peer->push_failures + 1;
            $peer->forceFill([
                'push_failures' => $failures,
                'next_push_at' => now()->addSeconds(self::backoffSeconds($failures)),
                'last_push_error' => mb_substr($e->getMessage(), 0, 1000),
            ])->save();

            throw $e;
        }

        return $total;
    }

    public static function backoffSeconds(int $failures): int
    {
        return min(30 * 2 ** max(0, $failures - 1), self::MAX_BACKOFF_SECONDS);
    }

    /**
     * @return \Illuminate\Support\Collection<int, SyncChange>
     */
    private function nextPage(ClusterPeer $peer, int $pageSize): \Illuminate\Support\Collection
    {
        return SyncChange::query()->where('id', '>', $peer->push_cursor)->orderBy('id')->limit($pageSize)->get();
    }
}
