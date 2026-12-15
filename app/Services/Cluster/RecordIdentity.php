<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Ramsey\Uuid\Uuid;

class RecordIdentity
{
    /** @var array<string, string|null> */
    private array $uuids = [];

    /**
     * The record's cross-server identity: its sync_uuid, or for keyed entities a UUID derived from the key values
     * (related records contribute their sync_uuid, so local ids never leak). Null when the identity is incomplete.
     *
     * @return array{uuid: string, keys: array<string, string|int>}|null
     */
    public function forModel(Model $model): ?array
    {
        $entity = $model->getTable();
        if (! SyncSchema::isKeyed($entity)) {
            $uuid = (string) $model->getAttribute('sync_uuid');

            return $uuid === '' ? null : ['uuid' => $uuid, 'keys' => []];
        }

        $keys = [];
        foreach (SyncSchema::keys($entity) as $key) {
            $value = $model->getAttribute($key['column']);
            if ($value === null || $value === '') {
                return null;
            }
            if (isset($key['entity'])) {
                $value = $this->uuidOf($key['entity'], (int) $value);
                if ($value === null) {
                    return null;
                }
            }
            $keys[$key['name']] = $value;
        }

        return ['uuid' => self::derive($entity, $keys), 'keys' => $keys];
    }

    /**
     * Turn a packet's key values back into local column values; null when a referenced record is unknown here.
     *
     * @param array<string, mixed> $keys
     * @return array<string, string|int>|null
     */
    public function resolveKeys(string $entity, array $keys): ?array
    {
        $where = [];
        foreach (SyncSchema::keys($entity) as $key) {
            $value = $keys[$key['name']] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            if (isset($key['entity'])) {
                $value = $this->idOf($key['entity'], (string) $value);
                if ($value === null) {
                    return null;
                }
            }
            $where[$key['column']] = $value;
        }

        return $where;
    }

    /**
     * @param array<string, string|int> $keys
     */
    public static function derive(string $entity, array $keys): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'librarian-cluster:' . $entity . '|' . implode('|', $keys))->toString();
    }

    public function uuidOf(string $entity, int $id): ?string
    {
        $cacheKey = $entity . ':' . $id;
        if (! array_key_exists($cacheKey, $this->uuids)) {
            $value = $this->query($entity)->where('id', $id)->value('sync_uuid');
            $this->uuids[$cacheKey] = $value === null ? null : (string) $value;
        }

        return $this->uuids[$cacheKey];
    }

    public function idOf(string $entity, string $uuid): ?int
    {
        $id = $this->query($entity)->where('sync_uuid', $uuid)->value('id');

        return $id === null ? null : (int) $id;
    }

    private function query(string $entity): \Illuminate\Database\Eloquent\Builder
    {
        return (new (SyncSchema::model($entity))())->newQuery()->withoutGlobalScope(SoftDeletingScope::class);
    }
}
