<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Merges packets for entities without a sync_uuid (positions, progress, statuses, bookmarks, events...). Rows are
 * written with the query builder so model events and side effects never run for remote data.
 */
class KeyedRecordMerger
{
    public function __construct(private readonly RecordIdentity $identity)
    {
    }

    /**
     * @param array<string, mixed> $keys
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $relations
     * @return array<int, string>
     */
    public function merge(string $entity, string $uuid, array $keys, array $fields, array $relations): array
    {
        $where = $this->identity->resolveKeys($entity, $keys);
        if ($where === null) {
            Log::warning('Cluster: skipped a change whose keys reference unknown records', ['entity' => $entity]);

            return [];
        }

        $stored = ClockMerge::stored($entity, $uuid);
        $won = ClockMerge::winners($fields, $stored);
        $wonRelations = ClockMerge::winners($relations, $stored, '@');
        $row = DB::table($entity)->where($where)->first();

        $clocks = array_merge($stored, array_map(fn (array $pair): string => $pair[1], $won));
        foreach ($wonRelations as $name => [, $hlc]) {
            $clocks['@' . $name] = $hlc;
        }
        $changed = array_merge(array_keys($won), array_keys($wonRelations));

        if ($this->isDeleted($clocks)) {
            if ($row !== null) {
                DB::table($entity)->where($where)->delete();
            }
        } elseif ($won !== [] || $wonRelations !== []) {
            $values = $this->values($entity, $won, $wonRelations);
            if ($row === null && array_diff(SyncSchema::fields($entity), array_keys($fields)) !== []) {
                Log::warning('Cluster: skipped a partial change for a row this server does not have', ['entity' => $entity]);

                return [];
            }
            $this->write($entity, $where, $row !== null, $values);
        }

        foreach ($won as $field => [, $hlc]) {
            ClockMerge::put($entity, $uuid, $field, $hlc);
        }
        foreach ($wonRelations as $name => [, $hlc]) {
            ClockMerge::put($entity, $uuid, '@' . $name, $hlc, $this->relationHash($wonRelations[$name][0]));
        }

        return $changed;
    }

    /**
     * A row is deleted when the latest delete is newer than every other clock of the record.
     *
     * @param array<string, string> $clocks
     */
    private function isDeleted(array $clocks): bool
    {
        $deleted = $clocks[ChangeRecorder::DELETED] ?? null;
        if ($deleted === null) {
            return false;
        }
        unset($clocks[ChangeRecorder::DELETED]);

        return $clocks === [] || HybridLogicalClock::compare($deleted, max($clocks)) > 0;
    }

    /**
     * Run the values through a scratch model so casts (json, booleans, dates) store what the app would store.
     *
     * @param array<string, array{0: mixed, 1: string}> $won
     * @param array<string, array{0: mixed, 1: string}> $wonRelations
     * @return array<string, mixed>
     */
    private function values(string $entity, array $won, array $wonRelations): array
    {
        $scratch = new (SyncSchema::model($entity))();
        foreach ($won as $field => [$value]) {
            if ($field !== ChangeRecorder::DELETED) {
                $scratch->setAttribute($field, $value);
            }
        }
        foreach ($wonRelations as $name => [$value]) {
            $definition = SyncSchema::relations($entity)[$name];
            $scratch->setAttribute($definition['column'], $value === null ? null : $this->identity->idOf($definition['entity'], (string) $value));
        }

        return $scratch->getAttributes();
    }

    /**
     * @param array<string, string|int> $where
     * @param array<string, mixed> $values
     */
    private function write(string $entity, array $where, bool $exists, array $values): void
    {
        $model = new (SyncSchema::model($entity))();
        $now = $model->freshTimestamp();
        if ($exists) {
            if ($model->usesTimestamps() && $model->getUpdatedAtColumn() !== null) {
                $values[$model->getUpdatedAtColumn()] = $now;
            }
            DB::table($entity)->where($where)->update($values);

            return;
        }
        if ($model->usesTimestamps()) {
            $values[$model->getCreatedAtColumn()] ??= $now;
            $values[$model->getUpdatedAtColumn()] ??= $now;
        }
        DB::table($entity)->insert($where + $values);
    }

    private function relationHash(mixed $value): string
    {
        return sha1((string) json_encode($value));
    }
}
