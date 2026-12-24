<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;

class RecordLinker
{
    /**
     * Make local records adopt the peer's sync UUID when they are the same real-world record (same name, or for
     * books the same directory path, ignoring case). Keys that appear more than once on either side are skipped,
     * since guessing would merge different records. Only safe before anything was captured: the outbox refers to
     * records by UUID.
     *
     * @param array<int, array{uuid: string, key: string}> $remote
     * @return array{linked: int, already: int, unmatched: int, ambiguous: int}
     */
    public function link(string $entity, array $remote, bool $dryRun): array
    {
        $column = SyncSchema::linkColumn($entity) ?? throw new \InvalidArgumentException("{$entity} cannot be linked by key");
        $result = ['linked' => 0, 'already' => 0, 'unmatched' => 0, 'ambiguous' => 0];

        $locals = [];
        $usedUuids = [];
        $query = (new (SyncSchema::model($entity))())->newQuery()->withoutGlobalScope(SoftDeletingScope::class);
        foreach ($query->get(['id', 'sync_uuid', $column]) as $row) {
            $locals[self::normalise((string) $row->getAttribute($column))][] = $row;
            $usedUuids[(string) $row->getAttribute('sync_uuid')] = true;
        }
        $remoteCounts = array_count_values(array_map(static fn (array $record): string => self::normalise($record['key']), $remote));

        foreach ($remote as $record) {
            $key = self::normalise($record['key']);
            $matches = $locals[$key] ?? [];
            if ($matches === []) {
                $result['unmatched']++;
            } elseif (count($matches) > 1 || $remoteCounts[$key] > 1) {
                $result['ambiguous']++;
            } elseif ((string) $matches[0]->getAttribute('sync_uuid') === $record['uuid']) {
                $result['already']++;
            } elseif (isset($usedUuids[$record['uuid']])) {
                $result['ambiguous']++;
            } else {
                $result['linked']++;
                if (! $dryRun) {
                    $this->adopt($entity, (string) $matches[0]->getAttribute('sync_uuid'), $record['uuid'], (int) $matches[0]->getKey());
                }
            }
        }

        return $result;
    }

    private static function normalise(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private function adopt(string $entity, string $oldUuid, string $newUuid, int $id): void
    {
        DB::transaction(function () use ($entity, $oldUuid, $newUuid, $id): void {
            DB::table($entity)->where('id', $id)->update(['sync_uuid' => $newUuid]);
            DB::table('sync_field_clocks')->where(['entity' => $entity, 'record_uuid' => $oldUuid])->update(['record_uuid' => $newUuid]);
            DB::table('sync_changes')->where(['entity' => $entity, 'record_uuid' => $oldUuid])->update(['record_uuid' => $newUuid]);
        });
    }
}
