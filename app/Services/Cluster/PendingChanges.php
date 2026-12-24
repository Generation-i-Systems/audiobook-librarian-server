<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Support\Facades\DB;

/**
 * Packets that cannot be applied yet because the record they update, or a record they point to, has not arrived
 * from another server. They are kept and retried after later changes, so the result never depends on the order in
 * which servers deliver packets.
 */
class PendingChanges
{
    /**
     * @param array<string, mixed> $packet
     */
    public function stash(array $packet): void
    {
        $id = (string) ($packet['id'] ?? sha1((string) json_encode($packet)));
        DB::table('sync_pending_changes')->updateOrInsert(
            ['change_uuid' => $id],
            ['entity' => (string) $packet['entity'], 'record_uuid' => (string) $packet['uuid'], 'packet' => (string) json_encode($packet)]
        );
    }

    /**
     * Try the oldest pending packets again, repeating while a pass unblocks more of them. Returns how many were applied.
     */
    public function retry(int $limit = 500): int
    {
        $total = 0;
        do {
            $applied = $this->retryOnce($limit);
            $total += $applied;
        } while ($applied > 0 && $this->count() > 0);

        return $total;
    }

    private function retryOnce(int $limit): int
    {
        $applier = app(ChangeApplier::class);
        $applied = 0;
        foreach (DB::table('sync_pending_changes')->orderBy('id')->limit($limit)->get() as $row) {
            DB::table('sync_pending_changes')->where('id', $row->id)->delete();
            $applier->apply((array) json_decode((string) $row->packet, true));
            if (! DB::table('sync_pending_changes')->where('change_uuid', $row->change_uuid)->exists()) {
                $applied++;
            }
        }

        return $applied;
    }

    public function count(): int
    {
        return DB::table('sync_pending_changes')->count();
    }

    public function countOlderThanDays(int $days): int
    {
        return DB::table('sync_pending_changes')->where('created_at', '<', now()->subDays($days))->count();
    }

    public function pruneOlderThanDays(int $days): int
    {
        return DB::table('sync_pending_changes')->where('created_at', '<', now()->subDays($days))->delete();
    }
}
