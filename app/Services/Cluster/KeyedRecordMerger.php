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
    public function __construct(private readonly RecordIdentity $identity, private readonly ConflictLog $conflicts)
    {
    }

    /**
     * @param array<string, mixed> $keys
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $relations
     * @return array<int, string>|null null when the change has to wait for records that have not arrived
     */
    public function merge(string $entity, string $uuid, array $keys, array $fields, array $relations): ?array
    {
        $where = $this->identity->resolveKeys($entity, $keys);
        if ($where === null) {
            Log::info('Cluster: holding a change until the records its keys point to arrive', ['entity' => $entity]);

            return null;
        }

        $stored = ClockMerge::stored($entity, $uuid);
        $won = ClockMerge::winners($fields, $stored);
        $wonRelations = ClockMerge::winners($relations, $stored, '@');
        $row = DB::table($entity)->where($where)->first();
        $this->conflicts->record($entity, $uuid, $fields, $stored, $won, $row === null ? null : $this->scratch($entity, $row));

        $clocks = array_merge($stored, array_map(fn (array $pair): string => $pair[1], $won));
        foreach ($wonRelations as $name => [, $hlc]) {
            $clocks['@' . $name] = $hlc;
        }
        $changed = array_merge(array_keys($won), array_keys($wonRelations));

        if (ClockMerge::isDeleted($clocks)) {
            if ($row !== null) {
                DB::table($entity)->where($where)->delete();
            }
        } elseif ($won !== [] || $wonRelations !== []) {
            $values = $this->values($entity, $won, $wonRelations);
            if ($row === null && array_diff(SyncSchema::fields($entity), array_keys($fields)) !== []) {
                Log::info('Cluster: holding a partial change until its row arrives', ['entity' => $entity]);

                return null;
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

    private function scratch(string $entity, object $row): \Illuminate\Database\Eloquent\Model
    {
        return (new (SyncSchema::model($entity))())->newFromBuilder((array) $row);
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
