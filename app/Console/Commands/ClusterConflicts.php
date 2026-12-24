<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SyncConflict;
use Illuminate\Console\Command;

class ClusterConflicts extends Command
{
    protected $signature = 'cluster:conflicts
        {--entity= : Only conflicts of this entity (books, users, ...)}
        {--limit=50 : Most recent conflicts to show}
        {--prune= : Delete conflicts older than this many days instead of listing}
        {--dry-run : With --prune, count what would be deleted without deleting}';

    protected $description = 'List (or prune) fields that two servers changed independently; the older write is kept here';

    public function handle(): int
    {
        if ($this->option('prune') !== null) {
            return $this->prune((int) $this->option('prune'));
        }

        $conflicts = SyncConflict::query()
            ->when($this->option('entity') !== null, fn ($query) => $query->where('entity', (string) $this->option('entity')))
            ->orderByDesc('id')->limit(max(1, (int) $this->option('limit')))->get();
        $this->table(
            ['When', 'Entity', 'Record', 'Field', 'Kept', 'Lost (older write)'],
            $conflicts->map(fn (SyncConflict $conflict): array => [
                $conflict->created_at?->toDateTimeString() ?? '-',
                $conflict->entity,
                $conflict->record_uuid,
                $conflict->field,
                mb_strimwidth((string) json_encode($conflict->kept_value), 0, 40, '...'),
                mb_strimwidth((string) json_encode($conflict->lost_value), 0, 40, '...'),
            ])->all()
        );

        return self::SUCCESS;
    }

    private function prune(int $days): int
    {
        if ($days < 1) {
            $this->error('--prune must be at least 1 day');

            return self::FAILURE;
        }
        $query = SyncConflict::query()->where('created_at', '<', now()->subDays($days));
        $count = $this->option('dry-run') ? $query->count() : $query->delete();
        $this->line(($this->option('dry-run') ? 'Would delete ' : 'Deleted ') . "{$count} conflicts older than {$days} days");

        return self::SUCCESS;
    }
}
