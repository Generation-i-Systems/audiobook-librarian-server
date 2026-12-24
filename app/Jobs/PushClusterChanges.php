<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ClusterPeer;
use App\Services\Cluster\PeerPusher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PushClusterChanges implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Queue one push shortly after a change; changes captured in the meantime ride along with it.
     */
    public static function dispatchSoon(): void
    {
        $delay = max(0, (int) config('cluster.push_delay_seconds'));
        if (! config('cluster.push_on_change') || ! Cache::add('cluster:push-queued', true, max(1, $delay))) {
            return;
        }

        self::dispatch()->delay(now()->addSeconds($delay))->afterCommit();
    }

    public function handle(PeerPusher $pusher): void
    {
        foreach (ClusterPeer::query()->where('enabled', true)->get() as $peer) {
            try {
                $pusher->push($peer);
            } catch (\Throwable $e) {
                Log::warning('Cluster: push failed', ['peer' => $peer->name, 'error' => $e->getMessage()]);
            }
        }
    }
}
