<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\Book;
use App\Models\BookPosition;
use App\Models\User;
use Database\Factories\ListeningEventFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackfillFurthestPositionsTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = 'device-1';

    private const COMMAND = 'stats:backfill-furthest-positions';

    public function testBackfillSetsTheFurthestEventPositionAndItsTime(): void
    {
        $furthestMs = 3_500_000;
        $reachedAtMs = 1_790_000_000_000;
        [$user, $book] = $this->createRewoundPosition();
        $this->createEvent($user->id, $book->id, 'PLAY_PAUSE', $reachedAtMs - 5000, 1_000_000);
        $this->createEvent($user->id, $book->id, 'SESSION_END', $reachedAtMs, $furthestMs);
        $this->createEvent($user->id, $book->id, 'DOWNLOAD_COMPLETE', $reachedAtMs + 500, $furthestMs + 1);

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame(
            ['furthest_position_ms' => $furthestMs, 'furthest_position_at_ms' => $reachedAtMs],
            $this->furthestColumns($user->id, $book->id),
        );
    }

    public function testBackfillUsesTheCurrentPositionWhenNoEventWentFurther(): void
    {
        $currentMs = 2_000_000;
        $currentAtMs = 1_790_000_000_000;
        [$user, $book] = $this->createRewoundPosition($currentMs, $currentAtMs);

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame(
            ['furthest_position_ms' => $currentMs, 'furthest_position_at_ms' => $currentAtMs],
            $this->furthestColumns($user->id, $book->id),
        );
    }

    public function testBackfillDryRunChangesNothing(): void
    {
        [$user, $book] = $this->createRewoundPosition();
        $this->createEvent($user->id, $book->id, 'SESSION_END', 1_790_000_000_000, 3_500_000);

        $this->artisan(self::COMMAND, ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(
            ['furthest_position_ms' => null, 'furthest_position_at_ms' => null],
            $this->furthestColumns($user->id, $book->id),
        );
    }

    public function testBackfillNeverLowersAStoredFurthestPosition(): void
    {
        $storedMs = 3_000_000;
        $storedAtMs = 1_790_000_500_000;
        [$user, $book] = $this->createRewoundPosition();
        BookPosition::query()->where('user_id', $user->id)
            ->update(['furthest_position_ms' => $storedMs, 'furthest_position_at_ms' => $storedAtMs]);
        $this->createEvent($user->id, $book->id, 'SESSION_END', 1_790_000_000_000, $storedMs - 1);

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame(
            ['furthest_position_ms' => $storedMs, 'furthest_position_at_ms' => $storedAtMs],
            $this->furthestColumns($user->id, $book->id),
        );
    }

    public function testBackfillRaisesAStoredFurthestPositionFromAnEarlierFurtherEvent(): void
    {
        $eventMs = 3_500_000;
        $eventAtMs = 1_790_000_000_000;
        [$user, $book] = $this->createRewoundPosition();
        BookPosition::query()->where('user_id', $user->id)
            ->update(['furthest_position_ms' => 100_000, 'furthest_position_at_ms' => $eventAtMs + 900_000]);
        $this->createEvent($user->id, $book->id, 'SESSION_END', $eventAtMs, $eventMs);

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame(
            ['furthest_position_ms' => $eventMs, 'furthest_position_at_ms' => $eventAtMs],
            $this->furthestColumns($user->id, $book->id),
        );
    }

    /** @return array{User, Book} */
    private function createRewoundPosition(int $positionMs = 0, int $atMs = 1_790_000_900_000): array
    {
        $user = User::factory()->create();
        $book = Book::factory()->create(['duration' => 3600]);
        BookPosition::query()->insert([
            'user_id' => $user->id,
            'book_id' => $book->id,
            'device_id' => self::DEVICE_ID,
            'position_ms' => $positionMs,
            'progress_percentage' => 0,
            'completed' => false,
            'last_event_timestamp_ms' => $atMs,
            'last_event_id' => 'latest',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$user, $book];
    }

    private function createEvent(int $userId, int $bookId, string $type, int $timestampMs, int $positionMs): void
    {
        ListeningEventFactory::new()->create([
            'user_id' => $userId,
            'book_id' => $bookId,
            'device_id' => self::DEVICE_ID,
            'event_type' => $type,
            'timestamp_ms' => $timestampMs,
            'position_ms' => $positionMs,
        ]);
    }

    /** @return array<string, int|null> */
    private function furthestColumns(int $userId, int $bookId): array
    {
        $position = BookPosition::query()->where('user_id', $userId)->where('book_id', $bookId)->firstOrFail();

        return [
            'furthest_position_ms' => $position->furthest_position_ms,
            'furthest_position_at_ms' => $position->furthest_position_at_ms,
        ];
    }
}
