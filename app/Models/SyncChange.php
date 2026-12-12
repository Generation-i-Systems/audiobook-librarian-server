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
}
