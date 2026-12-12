<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SyncUuidBackfill
{
    /**
     * Assigns a sync_uuid to every row of the table that has none, in id order and in chunks. Timestamps are left
     * alone and model events are skipped, so nothing is audited or re-synced as a change.
     *
     * @return int rows that were (or, in a dry run, would be) assigned
     */
    public function backfill(string $table, int $chunkSize, bool $dryRun): int
    {
        $modelClass = SyncedTables::models()[$table] ?? throw new \InvalidArgumentException("Unknown synced table {$table}");

        /** @var Model $model */
        $model = new $modelClass();
        $query = $model->newQueryWithoutScopes()->whereNull('sync_uuid');

        if ($dryRun) {
            return $query->count();
        }

        $assigned = 0;
        $query->chunkById($chunkSize, function ($rows) use (&$assigned): void {
            foreach ($rows as $row) {
                $row->timestamps = false;
                $row->setAttribute('sync_uuid', (string) Str::uuid());
                $row->saveQuietly(['touch' => false]);
                $assigned++;
            }
        }, $model->getKeyName());

        return $assigned;
    }
}
