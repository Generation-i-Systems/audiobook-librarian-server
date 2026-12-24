<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Support\Facades\DB;

class PacketBatchApplier
{
    public function __construct(private readonly ChangeApplier $applier, private readonly PendingChanges $pending)
    {
    }

    /**
     * Apply a pushed batch in one transaction, then retry packets that were waiting for records this batch may have
     * brought. Returns the number of packets in the batch.
     *
     * @param array<int, mixed> $packets
     */
    public function apply(array $packets): int
    {
        return DB::transaction(function () use ($packets): int {
            foreach ($packets as $packet) {
                $this->applier->apply((array) $packet);
            }
            $this->pending->retry();

            return count($packets);
        });
    }
}
