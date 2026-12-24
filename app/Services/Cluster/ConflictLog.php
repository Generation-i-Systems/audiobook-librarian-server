<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\SyncConflict;
use Illuminate\Database\Eloquent\Model;

class ConflictLog
{
    /**
     * Log incoming field values that lose to a stored clock written by a different server and that differ from what
     * is kept: those are concurrent edits, where last-writer-wins silently drops one side. An older write from the
     * same server is just a stale replay and is not a conflict.
     *
     * @param array<string, mixed> $incoming field => [value, hlc]
     * @param array<string, string> $stored field => hlc
     * @param array<string, array{0: mixed, 1: string}> $won
     * @return int conflicts logged
     */
    public function record(string $entity, string $uuid, array $incoming, array $stored, array $won, ?Model $current): int
    {
        if ($current === null) {
            return 0;
        }
        $snapshot = (clone $current)->setHidden([])->setAppends([])->attributesToArray();
        $logged = 0;
        foreach ($incoming as $field => $pair) {
            [$value, $hlc] = $pair;
            $keptHlc = $stored[$field] ?? null;
            if (isset($won[$field]) || $field === ChangeRecorder::DELETED || $keptHlc === null || $keptHlc === (string) $hlc) {
                continue;
            }
            if (self::originOf((string) $hlc) === self::originOf($keptHlc) || ! array_key_exists($field, $snapshot)) {
                continue;
            }
            if (json_encode($snapshot[$field]) === json_encode($value)) {
                continue;
            }
            SyncConflict::query()->create([
                'entity' => $entity,
                'record_uuid' => $uuid,
                'field' => $field,
                'kept_value' => $snapshot[$field],
                'lost_value' => $value,
                'kept_hlc' => $keptHlc,
                'lost_hlc' => (string) $hlc,
            ]);
            $logged++;
        }

        return $logged;
    }

    public static function originOf(string $hlc): string
    {
        return explode('-', $hlc, 3)[2] ?? '';
    }
}
