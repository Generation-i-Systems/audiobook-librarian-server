<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\SyncChange;

class ChangeFeed
{
    public const MAX_LIMIT = 1000;

    /**
     * @return array{changes: array<int, array<string, mixed>>, next_cursor: int, has_more: bool}
     */
    public function since(int $cursor, int $limit): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $rows = SyncChange::query()->where('id', '>', $cursor)->orderBy('id')->limit($limit + 1)->get();
        $page = $rows->take($limit);
        $last = $page->last();

        return [
            'changes' => $page->map(fn (SyncChange $change): array => ['cursor' => $change->id] + $change->toPacket())->all(),
            'next_cursor' => $last === null ? $cursor : (int) $last->id,
            'has_more' => $rows->count() > $limit,
        ];
    }
}
