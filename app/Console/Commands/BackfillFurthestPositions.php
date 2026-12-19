<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BookPosition;
use App\Models\ListeningEvent;
use App\Services\PositionMaterializer;
use Illuminate\Console\Command;

/**
 * One-time (and safe to repeat) fill of book_positions.furthest_position_ms/_at_ms for rows written
 * before the materializer tracked them, from the user's listening events. A stored value is only
 * ever raised, never lowered. `-n` is Laravel's own --no-interaction, so the preview is `--dry-run` only.
 */
class BackfillFurthestPositions extends Command
{
    protected $signature = 'stats:backfill-furthest-positions
                            {--user= : Only this user id}
                            {--dry-run : Show what would be filled without changing anything}';

    protected $description = 'Fill the furthest listening position of each book position from its listening events.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $userOption = $this->option('user');

        $userIds = BookPosition::query()
            ->when($userOption !== null, fn ($query) => $query->where('user_id', (int) $userOption))
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id');

        $total = 0;
        foreach ($userIds as $userId) {
            $furthestByKey = $this->furthestEventPositions((int) $userId);
            $positions = BookPosition::query()->where('user_id', $userId)->get();

            foreach ($positions as $position) {
                $key = $position->book_id . '|' . $position->device_id;
                [$furthestMs, $atMs] = $furthestByKey[$key] ?? [-1, null];
                if ($furthestMs < (int) $position->position_ms || $atMs === null) {
                    [$furthestMs, $atMs] = [(int) $position->position_ms, (int) $position->last_event_timestamp_ms];
                }
                if ($position->furthest_position_ms !== null && $furthestMs <= $position->furthest_position_ms) {
                    continue;
                }

                if ($this->getOutput()->isVerbose()) {
                    $this->line(sprintf(
                        '%sUser %d book %d device %s: furthest %d ms at %d',
                        $dryRun ? '[dry run] ' : '',
                        $userId,
                        $position->book_id,
                        $position->device_id,
                        $furthestMs,
                        $atMs,
                    ));
                }

                if (! $dryRun) {
                    $position->update(['furthest_position_ms' => $furthestMs, 'furthest_position_at_ms' => $atMs]);
                }
                $total++;
            }
        }

        $this->info($dryRun ? "{$total} position(s) would be filled." : "{$total} position(s) filled.");

        return self::SUCCESS;
    }

    /** @return array<string, array{int, int}> "book_id|device_id" => [furthest position, when] */
    private function furthestEventPositions(int $userId): array
    {
        $furthest = [];
        $events = ListeningEvent::query()
            ->where('user_id', $userId)
            ->whereNotNull('book_id')
            ->whereIn('event_type', PositionMaterializer::POSITION_CARRYING_EVENTS)
            ->select(['id', 'book_id', 'device_id', 'position_ms', 'timestamp_ms'])
            ->toBase()
            ->lazyById(5000, 'id');

        foreach ($events as $event) {
            $key = $event->book_id . '|' . $event->device_id;
            if (! isset($furthest[$key]) || (int) $event->position_ms > $furthest[$key][0]) {
                $furthest[$key] = [(int) $event->position_ms, (int) $event->timestamp_ms];
            }
        }

        return $furthest;
    }
}
