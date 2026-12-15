<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class ClusterRescan
{
    public function __construct(private readonly ChangeRecorder $recorder, private readonly RecordIdentity $identity)
    {
    }

    /**
     * Record every record that was never recorded, plus relation sets that changed without a model event
     * (pivot attach/detach). Returns the number of changes recorded, or in a dry run the number of
     * never-recorded records.
     */
    public function rescan(string $entity, int $chunkSize, bool $dryRun): int
    {
        $modelClass = SyncSchema::model($entity);
        $query = (new $modelClass())->newQuery();
        if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }
        $count = 0;
        $visit = function (Model $model) use ($entity, $dryRun, &$count): void {
            $identity = $this->identity->forModel($model);
            if ($identity === null) {
                return;
            }
            $isNew = ! $this->recorder->hasBeenRecorded($entity, $identity['uuid']);
            if ($dryRun) {
                $count += $isNew ? 1 : 0;

                return;
            }
            $count += $this->recorder->record($model, $isNew ? null : []) === null ? 0 : 1;
        };

        if (SyncSchema::isKeyed($entity)) {
            foreach ($query->cursor() as $model) {
                $visit($model);
            }

            return $count;
        }

        $query->whereNotNull('sync_uuid')->chunkById($chunkSize, function ($models) use ($visit): void {
            foreach ($models as $model) {
                $visit($model);
            }
        });

        return $count;
    }
}
