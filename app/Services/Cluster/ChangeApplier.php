<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ChangeApplier
{
    public function __construct(
        private readonly ClusterClock $clock,
        private readonly SyncContext $context,
        private readonly ChangeRecorder $recorder,
        private readonly KeyedRecordMerger $keyed,
        private readonly ConflictLog $conflicts,
        private readonly PendingChanges $pending
    ) {
    }

    /**
     * Merge one packet into the local database, field by field: a field only changes when the packet's clock is
     * greater than the clock stored for it. Applying a packet twice is a no-op. Returns the names of the fields and
     * relations that changed here.
     *
     * @param array<string, mixed> $packet
     * @return array<int, string>
     */
    public function apply(array $packet): array
    {
        $entity = (string) ($packet['entity'] ?? '');
        $uuid = (string) ($packet['uuid'] ?? '');
        $modelClass = SyncSchema::model($entity);
        $knownFields = SyncSchema::fields($entity);
        $knownRelations = SyncSchema::relations($entity);
        $fields = array_intersect_key((array) ($packet['fields'] ?? []), array_flip(array_merge($knownFields, [ChangeRecorder::DELETED])));
        $relations = array_intersect_key((array) ($packet['relations'] ?? []), $knownRelations);
        if ($uuid === '') {
            throw new \InvalidArgumentException('Packet has no record uuid');
        }

        $this->clock->observe((string) ($packet['hlc'] ?? $this->newestClock($fields, $relations)));

        $changed = DB::transaction(fn (): ?array => $this->context->applying(
            fn (): ?array => SyncSchema::isKeyed($entity)
                ? $this->keyed->merge($entity, $uuid, (array) ($packet['keys'] ?? []), $fields, $relations)
                : $this->merge($modelClass, $entity, $uuid, $fields, $relations)
        ));
        if ($changed === null) {
            $this->pending->stash($packet);

            return [];
        }

        return $changed;
    }

    /**
     * @param class-string<Model> $modelClass
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $relations
     * @return array<int, string>|null null when the packet has to wait for records that have not arrived
     */
    private function merge(string $modelClass, string $entity, string $uuid, array $fields, array $relations): ?array
    {
        $model = (new $modelClass())->newQuery()->withoutGlobalScope(SoftDeletingScope::class)
            ->where('sync_uuid', $uuid)->first();
        if ($model === null && ! isset($fields[ChangeRecorder::DELETED])
            && array_diff(SyncSchema::fields($entity), array_keys($fields)) !== []) {
            Log::info('Cluster: holding a partial change until its record arrives', ['entity' => $entity, 'uuid' => $uuid]);

            return null;
        }

        $stored = ClockMerge::stored($entity, $uuid);
        $won = ClockMerge::winners($fields, $stored);
        $wonRelations = ClockMerge::winners($relations, $stored, '@');
        $this->conflicts->record($entity, $uuid, $fields, $stored, $won, $model);
        $clocks = array_merge(
            $stored,
            array_map(static fn (array $pair): string => $pair[1], $won),
            array_combine(
                array_map(static fn (string $name): string => '@' . $name, array_keys($wonRelations)),
                array_map(static fn (array $pair): string => $pair[1], $wonRelations)
            )
        );
        if (ClockMerge::isDeleted($clocks)) {
            return $this->applyDeletion($model, $entity, $uuid, $won, $wonRelations);
        }
        if ($this->referencesUnknownRecord($entity, $wonRelations)) {
            Log::info('Cluster: holding a change until the records it points to arrive', ['entity' => $entity, 'uuid' => $uuid]);

            return null;
        }
        $model ??= (new $modelClass())->forceFill(['sync_uuid' => $uuid]);

        foreach ($won as $field => [$value]) {
            $model->setAttribute($field, $value);
        }
        foreach ($wonRelations as $name => [$value]) {
            $definition = SyncSchema::relations($entity)[$name];
            if ($definition['type'] === SyncSchema::RELATION_ONE) {
                $model->setAttribute($definition['column'], $this->resolveOne($definition['entity'], $value));
            }
        }
        if ($won !== [] || $wonRelations !== [] || ! $model->exists) {
            $model->save();
        }

        if (isset($won['password'])) {
            DB::table($entity)->where('id', $model->getKey())->update(['password' => $won['password'][0]]);
        }
        foreach ($wonRelations as $name => [$value]) {
            $this->syncRelation($model, $name, $value);
        }
        $this->storeClocks($entity, $uuid, $model, $won, $wonRelations);

        return array_merge(array_keys($won), array_keys($wonRelations));
    }

    /**
     * @param array<string, array{0: mixed, 1: string}> $won
     * @param array<string, array{0: mixed, 1: string}> $wonRelations
     * @return array<int, string>
     */
    private function applyDeletion(?Model $model, string $entity, string $uuid, array $won, array $wonRelations): array
    {
        $model?->delete();
        foreach ($won as $field => [, $hlc]) {
            ClockMerge::put($entity, $uuid, $field, $hlc, null);
        }
        foreach ($wonRelations as $name => [, $hlc]) {
            ClockMerge::put($entity, $uuid, '@' . $name, $hlc, null);
        }

        return array_merge(array_keys($won), array_keys($wonRelations));
    }

    /**
     * @param array<string, array{0: mixed, 1: string}> $wonRelations
     */
    private function referencesUnknownRecord(string $entity, array $wonRelations): bool
    {
        foreach ($wonRelations as $name => [$value]) {
            $definition = SyncSchema::relations($entity)[$name];
            $targets = $definition['type'] === SyncSchema::RELATION_ONE ? [$value] : (array) $value;
            foreach ($targets as $target) {
                $uuid = is_array($target) ? ($target['uuid'] ?? null) : $target;
                if ($uuid !== null && $this->resolveOne($definition['entity'], $uuid) === null) {
                    return true;
                }
            }
        }

        return false;
    }

    private function syncRelation(Model $model, string $name, mixed $value): void
    {
        $definition = SyncSchema::relations($model->getTable())[$name];
        if ($definition['type'] === SyncSchema::RELATION_ONE) {
            return;
        }

        $ids = [];
        foreach ((array) $value as $item) {
            $uuid = is_array($item) ? (string) $item['uuid'] : (string) $item;
            $id = $this->resolveOne($definition['entity'], $uuid);
            if ($id === null) {
                Log::warning('Cluster: relation target not found locally', ['relation' => $name, 'uuid' => $uuid]);

                continue;
            }
            $ids[$id] = is_array($item) ? ['series_number' => $item['number'] ?? null] : [];
        }
        $model->{$name}()->sync($ids);
    }

    private function resolveOne(string $entity, mixed $uuid): ?int
    {
        if ($uuid === null) {
            return null;
        }
        $id = (new (SyncSchema::model($entity))())->newQuery()->withoutGlobalScope(SoftDeletingScope::class)
            ->where('sync_uuid', (string) $uuid)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param array<string, array{0: mixed, 1: string}> $won
     * @param array<string, array{0: mixed, 1: string}> $wonRelations
     */
    private function storeClocks(string $entity, string $uuid, Model $model, array $won, array $wonRelations): void
    {
        foreach ($won as $field => [, $hlc]) {
            ClockMerge::put($entity, $uuid, $field, $hlc, null);
        }
        foreach ($wonRelations as $name => [, $hlc]) {
            ClockMerge::put($entity, $uuid, '@' . $name, $hlc, $this->recorder->relationSnapshot($model, $name)['hash']);
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $relations
     */
    private function newestClock(array $fields, array $relations): string
    {
        $stamps = array_map(static fn (array $pair): string => (string) $pair[1], array_merge($fields, $relations));
        rsort($stamps, SORT_STRING);

        return $stamps[0] ?? throw new \InvalidArgumentException('Packet has no fields and no clock');
    }
}
