<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $change_uuid
 * @property string $entity
 * @property string $record_uuid
 * @property string $op
 * @property string $hlc
 * @property string $origin
 * @property array<string, mixed> $payload
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class SyncChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['change_uuid', 'entity', 'record_uuid', 'op', 'hlc', 'origin', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    /**
     * @return array{id: string, entity: string, uuid: string, op: string, hlc: string, origin: string, keys: array<string, mixed>, fields: array<string, mixed>, relations: array<string, mixed>}
     */
    public function toPacket(): array
    {
        return [
            'id' => $this->change_uuid,
            'entity' => $this->entity,
            'uuid' => $this->record_uuid,
            'op' => $this->op,
            'hlc' => $this->hlc,
            'origin' => $this->origin,
            'keys' => $this->payload['keys'] ?? [],
            'fields' => $this->payload['fields'] ?? [],
            'relations' => $this->payload['relations'] ?? [],
        ];
    }
}
