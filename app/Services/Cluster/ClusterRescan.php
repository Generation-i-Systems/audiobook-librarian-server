<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class ClusterRescan
{
    public function __construct(private readonly ChangeRecorder $recorder)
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

        $query->whereNotNull('sync_uuid')->chunkById($chunkSize, function ($models) use ($entity, $dryRun, &$count): void {
            /** @var Model $model */
            foreach ($models as $model) {
                $isNew = ! $this->recorder->hasBeenRecorded($entity, (string) $model->getAttribute('sync_uuid'));
                if ($dryRun) {
                    $count += $isNew ? 1 : 0;

                    continue;
                }
                $count += $this->recorder->record($model, $isNew ? null : []) === null ? 0 : 1;
            }
        });

        return $count;
    }
}
