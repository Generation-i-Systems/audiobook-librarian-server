<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Support\Str;

trait HasSyncUuid
{
    public static function bootHasSyncUuid(): void
    {
        static::creating(static function ($model): void {
            if (empty($model->sync_uuid)) {
                $model->sync_uuid = (string) Str::uuid();
            }
        });
    }
}
