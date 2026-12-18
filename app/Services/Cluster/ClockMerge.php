<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Support\Facades\DB;

class ClockMerge
{
    /**
     * Of the incoming `name => [value, hlc]` pairs, those whose clock beats the stored one (or that have none).
     *
     * @param array<string, mixed> $incoming
     * @param array<string, string> $stored
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function winners(array $incoming, array $stored, string $prefix = ''): array
    {
        $won = [];
        foreach ($incoming as $name => $pair) {
            [$value, $hlc] = $pair;
            $current = $stored[$prefix . $name] ?? null;
            if ($current === null || HybridLogicalClock::compare((string) $hlc, $current) > 0) {
                $won[$name] = [$value, (string) $hlc];
            }
        }

        return $won;
    }

    /**
     * A record is deleted when its latest delete clock is newer than every other clock of the record.
     *
     * @param array<string, string> $clocks
     */
    public static function isDeleted(array $clocks): bool
    {
        $deleted = $clocks[ChangeRecorder::DELETED] ?? null;
        if ($deleted === null) {
            return false;
        }
        unset($clocks[ChangeRecorder::DELETED]);

        return $clocks === [] || HybridLogicalClock::compare($deleted, max($clocks)) > 0;
    }

    /**
     * @return array<string, string>
     */
    public static function stored(string $entity, string $uuid): array
    {
        return DB::table('sync_field_clocks')->where(['entity' => $entity, 'record_uuid' => $uuid])
            ->pluck('hlc', 'field')->all();
    }

    public static function put(string $entity, string $uuid, string $field, string $hlc, ?string $hash = null): void
    {
        DB::table('sync_field_clocks')->updateOrInsert(
            ['entity' => $entity, 'record_uuid' => $uuid, 'field' => $field],
            ['hlc' => $hlc, 'value_hash' => $hash]
        );
    }
}
