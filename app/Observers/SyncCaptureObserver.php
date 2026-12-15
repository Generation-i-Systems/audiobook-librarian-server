<?php

declare(strict_types=1);

namespace App\Observers;

use App\Services\Cluster\ChangeRecorder;
use App\Services\Cluster\SyncSchema;
use Illuminate\Database\Eloquent\Model;

class SyncCaptureObserver
{
    public function __construct(private readonly ChangeRecorder $recorder)
    {
    }

    public function created(Model $model): void
    {
        $this->recorder->record($model);
    }

    public function updated(Model $model): void
    {
        $this->recorder->record($model, array_keys($model->getChanges()));
    }

    public function deleted(Model $model): void
    {
        if (! method_exists($model, 'isForceDeleting')) {
            $this->recorder->recordDeletion($model);

            return;
        }
        if ($model->isForceDeleting()) {
            return;
        }

        $this->recorder->record($model, ['deleted_at']);
    }

    public static function register(): void
    {
        foreach (SyncSchema::entities() as $definition) {
            $definition['model']::observe(self::class);
        }
    }
}
