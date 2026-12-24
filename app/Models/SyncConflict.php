<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A field that two servers changed independently: the older write lost and is kept here so it can be recovered.
 *
 * @property int $id
 * @property string $entity
 * @property string $record_uuid
 * @property string $field
 * @property mixed $kept_value
 * @property mixed $lost_value
 * @property string $kept_hlc
 * @property string $lost_hlc
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class SyncConflict extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['entity', 'record_uuid', 'field', 'kept_value', 'lost_value', 'kept_hlc', 'lost_hlc'];

    protected function casts(): array
    {
        return ['kept_value' => 'array', 'lost_value' => 'array'];
    }
}
