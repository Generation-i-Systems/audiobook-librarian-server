<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\SyncChange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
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
        } else {
            $query->whereNotNull('sync_uuid')->chunkById($chunkSize, function ($models) use ($visit): void {
                foreach ($models as $model) {
                    $visit($model);
                }
            });
        }

        return $count + $this->recordMissingDeletions($entity, $dryRun);
    }

    /**
     * Rows removed without a model event (query-builder deletes, database cascades) leave clocks behind but no row:
     * record those as deletions so peers remove them too. Only entities that sync hard deletes are checked.
     */
    private function recordMissingDeletions(string $entity, bool $dryRun): int
    {
        if (! SyncSchema::syncsHardDeletes($entity)) {
            return 0;
        }

        $clocks = [];
        foreach (DB::table('sync_field_clocks')->where('entity', $entity)->get(['record_uuid', 'field', 'hlc']) as $row) {
            $clocks[$row->record_uuid][$row->field] = $row->hlc;
        }
        $present = [];
        $model = new (SyncSchema::model($entity))();
        foreach ($model->newQuery()->cursor() as $existing) {
            $identity = $this->identity->forModel($existing);
            if ($identity !== null) {
                $present[$identity['uuid']] = true;
            }
        }

        $count = 0;
        foreach ($clocks as $uuid => $fields) {
            if (isset($present[$uuid]) || ClockMerge::isDeleted($fields)) {
                continue;
            }
            $count++;
            if (! $dryRun) {
                $latest = SyncChange::query()->where(['entity' => $entity, 'record_uuid' => $uuid])->orderByDesc('id')->first();
                $this->recorder->recordDeletionOf($entity, (string) $uuid, (array) ($latest?->payload['keys'] ?? []));
            }
        }

        return $count;
    }
}
