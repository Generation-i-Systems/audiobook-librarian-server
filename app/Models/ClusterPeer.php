<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string|null $uuid
 * @property string $name
 * @property string $url
 * @property string $secret
 * @property string $mode
 * @property int $pull_cursor
 * @property bool $enabled
 * @property \Illuminate\Support\Carbon|null $last_pulled_at
 * @property \Illuminate\Support\Carbon|null $last_pushed_at
 * @property string|null $last_error
 */
class ClusterPeer extends Model
{
    public const MODE_METADATA = 'metadata';

    public const MODE_ARCHIVES = 'archives';

    protected $fillable = ['uuid', 'name', 'url', 'secret', 'mode', 'pull_cursor', 'enabled', 'last_error'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'pull_cursor' => 'integer',
            'enabled' => 'boolean',
            'last_pulled_at' => 'datetime',
            'last_pushed_at' => 'datetime',
        ];
    }

    public function acceptsArchives(): bool
    {
        return $this->mode === self::MODE_ARCHIVES;
    }
}
