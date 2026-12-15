<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\SyncChange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChangeRecorder
{
    public function __construct(private readonly ClusterClock $clock, private readonly SyncContext $context)
    {
    }

    public function enabled(): bool
    {
        return (bool) config('cluster.enabled') && ! $this->context->isApplying();
    }

    /**
     * Record the given fields (null = every synced field, read back from the database so column defaults are
     * included) plus any related set that differs from what was last
     * recorded. Returns the change row, or null when there is nothing new.
     *
     * @param array<int, string>|null $fields
     */
    public function record(Model $model, ?array $fields = null): ?SyncChange
    {
        $entity = $model->getTable();
        $uuid = (string) $model->getAttribute('sync_uuid');
        if (! $this->enabled() || $uuid === '' || ! in_array($entity, SyncSchema::names(), true)) {
            return null;
        }

        $fullRecord = $fields === null;
        $fields = array_values(array_intersect($fields ?? SyncSchema::fields($entity), SyncSchema::fields($entity)));
        $relations = $this->changedRelations($model, $entity, $uuid);
        $source = $fullRecord ? ($model->newQueryWithoutScopes()->find($model->getKey()) ?? $model) : $model;
        $values = $this->fieldValues($source, $fields);
        if ($values === [] && $relations === []) {
            return null;
        }

        return DB::transaction(function () use ($entity, $uuid, $values, $relations): SyncChange {
            $stamp = $this->clock->nextStamp();
            $payload = ['fields' => [], 'relations' => []];
            foreach ($values as $field => $value) {
                $payload['fields'][$field] = [$value, $stamp];
                $this->storeClock($entity, $uuid, $field, $stamp, null);
            }
            foreach ($relations as $name => $relation) {
                $payload['relations'][$name] = [$relation['value'], $stamp];
                $this->storeClock($entity, $uuid, '@' . $name, $stamp, $relation['hash']);
            }

            return SyncChange::query()->create([
                'change_uuid' => (string) Str::uuid(),
                'entity' => $entity,
                'record_uuid' => $uuid,
                'op' => 'upsert',
                'hlc' => $stamp,
                'origin' => $this->clock->serverId(),
                'payload' => $payload,
            ]);
        });
    }

    public function hasBeenRecorded(string $entity, string $uuid): bool
    {
        return DB::table('sync_field_clocks')->where('entity', $entity)->where('record_uuid', $uuid)->exists();
    }

    /**
     * @param array<int, string> $fields
     * @return array<string, mixed>
     */
    private function fieldValues(Model $model, array $fields): array
    {
        $snapshot = (clone $model)->setHidden([])->setAppends([])->attributesToArray();
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = $snapshot[$field] ?? null;
        }

        return $values;
    }

    /**
     * @return array<string, array{value: mixed, hash: string}>
     */
    private function changedRelations(Model $model, string $entity, string $uuid): array
    {
        $changed = [];
        foreach (SyncSchema::relations($entity) as $name => $definition) {
            ['value' => $value, 'hash' => $hash] = $this->relationSnapshot($model, $name);
            $stored = DB::table('sync_field_clocks')
                ->where(['entity' => $entity, 'record_uuid' => $uuid, 'field' => '@' . $name])
                ->value('value_hash');
            if ($stored === $hash || ($stored === null && $this->isEmptyRelation($value))) {
                continue;
            }
            $this->ensureRelatedRecorded($model, $name, $definition);
            $changed[$name] = ['value' => $value, 'hash' => $hash];
        }

        return $changed;
    }

    /**
     * @return array{value: mixed, hash: string}
     */
    public function relationSnapshot(Model $model, string $name): array
    {
        $value = $this->relationValue($model, $name, SyncSchema::relations($model->getTable())[$name]);

        return ['value' => $value, 'hash' => sha1((string) json_encode($value))];
    }

    /**
     * @param array{type: string, entity: string, column?: string} $definition
     */
    private function relationValue(Model $model, string $name, array $definition): mixed
    {
        $related = $model->{$name}()->get();
        $uuid = static fn (Model $item): string => (string) $item->getAttribute('sync_uuid');

        return match ($definition['type']) {
            SyncSchema::RELATION_ONE => $related->first() === null ? null : $uuid($related->first()),
            SyncSchema::RELATION_NUMBERED => $related->map(fn (Model $item): array => [
                'uuid' => $uuid($item),
                'number' => $item->getRelation('pivot')->series_number ?? null,
            ])->sortBy('uuid')->values()->all(),
            default => $related->map($uuid)->sort()->values()->all(),
        };
    }

    private function isEmptyRelation(mixed $value): bool
    {
        return $value === null || $value === [];
    }

    /**
     * Related records are recorded first so a peer applying changes in cursor order always knows them.
     *
     * @param array{type: string, entity: string, column?: string} $definition
     */
    private function ensureRelatedRecorded(Model $model, string $name, array $definition): void
    {
        foreach ($model->{$name}()->get() as $related) {
            $relatedUuid = (string) $related->getAttribute('sync_uuid');
            if ($relatedUuid !== '' && ! $this->hasBeenRecorded($definition['entity'], $relatedUuid)) {
                $this->record($related);
            }
        }
    }

    private function storeClock(string $entity, string $uuid, string $field, string $stamp, ?string $hash): void
    {
        DB::table('sync_field_clocks')->updateOrInsert(
            ['entity' => $entity, 'record_uuid' => $uuid, 'field' => $field],
            ['hlc' => $stamp, 'value_hash' => $hash]
        );
    }
}
