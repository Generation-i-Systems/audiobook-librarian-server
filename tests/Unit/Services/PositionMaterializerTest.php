<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Book;
use App\Models\BookPosition;
use App\Models\User;
use App\Services\PositionMaterializer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PositionMaterializerTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = 'device-1';

    public function testMaterializeKeepsTheFurthestPositionAfterARewindToTheStart(): void
    {
        $furthestMs = 3_500_000;
        $reachedAtMs = 1_790_000_000_000;
        [$userId, $bookId] = $this->createUserAndBook();
        $materializer = new PositionMaterializer();

        $materializer->materialize($this->event($userId, $bookId, 'PLAY_PAUSE', $reachedAtMs, $furthestMs));
        $materializer->materialize($this->event($userId, $bookId, 'SEEK', $reachedAtMs + 1000, 0));

        $this->assertSame(
            ['position_ms' => 0, 'furthest_position_ms' => $furthestMs, 'furthest_position_at_ms' => $reachedAtMs],
            $this->positionColumns($userId, $bookId),
        );
    }

    public function testMaterializeRaisesTheFurthestPositionFromAnOlderEventArrivingLate(): void
    {
        $laterPositionMs = 1_000_000;
        $olderFurtherPositionMs = 2_000_000;
        $laterAtMs = 1_790_000_100_000;
        $olderAtMs = 1_790_000_000_000;
        [$userId, $bookId] = $this->createUserAndBook();
        $materializer = new PositionMaterializer();

        $materializer->materialize($this->event($userId, $bookId, 'PLAY_PAUSE', $laterAtMs, $laterPositionMs));
        $materializer->materialize($this->event($userId, $bookId, 'PLAY_PAUSE', $olderAtMs, $olderFurtherPositionMs));

        $this->assertSame(
            [
                'position_ms' => $laterPositionMs,
                'furthest_position_ms' => $olderFurtherPositionMs,
                'furthest_position_at_ms' => $olderAtMs,
            ],
            $this->positionColumns($userId, $bookId),
        );
    }

    /** @return array{int, int} */
    private function createUserAndBook(): array
    {
        return [(int) User::factory()->create()->id, (int) Book::factory()->create(['duration' => 3600])->id];
    }

    /** @return array<string, mixed> */
    private function event(int $userId, int $bookId, string $type, int $timestampMs, int $positionMs): array
    {
        return [
            'id' => "{$type}-{$timestampMs}",
            'user_id' => $userId,
            'book_id' => $bookId,
            'device_id' => self::DEVICE_ID,
            'event_type' => $type,
            'timestamp_ms' => $timestampMs,
            'position_ms' => $positionMs,
            'metadata' => [],
        ];
    }

    /** @return array<string, int|null> */
    private function positionColumns(int $userId, int $bookId): array
    {
        $position = BookPosition::query()
            ->where('user_id', $userId)
            ->where('book_id', $bookId)
            ->where('device_id', self::DEVICE_ID)
            ->firstOrFail();

        return [
            'position_ms' => $position->position_ms,
            'furthest_position_ms' => $position->furthest_position_ms,
            'furthest_position_at_ms' => $position->furthest_position_at_ms,
        ];
    }
}
