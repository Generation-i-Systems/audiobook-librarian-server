<?php

declare(strict_types=1);

namespace App\Models\Imports;

use Illuminate\Database\Eloquent\Model;

/**
 * Temporary, pre-computed import lookup result for one source path (file or directory).
 *
 * @property int $id
 * @property string $path_hash
 * @property string $path
 * @property string $fingerprint
 * @property string $variant
 * @property string $status pending|running|foreground|complete
 * @property int $percent
 * @property string|null $stage
 * @property string|null $message
 * @property int|null $owner_pid
 * @property string|null $context JSON of the file tags read during lookup (same encoding as result)
 * @property string|null $result JSON, binary values base64-wrapped (see BookImportService::encodeLookupResultForTransport)
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class ImportLookupCacheEntry extends Model
{
    protected $table = 'import_lookup_cache';

    protected $fillable = [
        'path_hash',
        'path',
        'fingerprint',
        'variant',
        'status',
        'percent',
        'stage',
        'message',
        'owner_pid',
        'result',
        'context',
    ];
}
