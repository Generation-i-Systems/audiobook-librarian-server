<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Book;
use App\Models\BookPosition;
use Database\Factories\ListeningEventFactory;
use App\Models\User;
use App\Models\UserBookStatus;
use App\Services\BookCompletionService;
use App\Services\PositionMaterializer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookCompletionServiceTest extends TestCase
{
    use RefreshDatabase;

    public function testGetCompletedBookDatesForUserIgnoresBookPositionsReferencingNoRealBook(): void
    {
        // Regression test: some synced book_positions rows carry a book_id that was never
        // matched to a real server book (e.g. a client sending its own local-only id), which
        // must not be treated as a real completion — it previously poisoned "most recent
        // completions" ranking since the phantom row still had a (bogus) date.
        $user = User::factory()->create();
        $realBook = Book::factory()->create(['duration' => 3600]);

        BookPosition::query()->create([
            'user_id' => $user->id,
            'book_id' => $realBook->id,
            'device_id' => 'device-1',
            'position_ms' => 3600000,
            'progress_percentage' => 100,
            'completed' => true,
            'last_event_timestamp_ms' => now()->subDay()->valueOf(),
            'last_event_id' => 'event-1',
        ]);

        BookPosition::query()->create([
            'user_id' => $user->id,
            'book_id' => 999999999,
            'device_id' => 'device-1',
            'position_ms' => 3600000,
            'progress_percentage' => 100,
            'completed' => true,
            // Deliberately the most recent timestamp, to prove it doesn't outrank the real book.
            'last_event_timestamp_ms' => now()->valueOf(),
            'last_event_id' => 'event-2',
        ]);

        $service = new BookCompletionService();
        $dates = $service->getCompletedBookDatesForUser($user->id);

        $this->assertCount(1, $dates);
        $this->assertTrue($dates->has($realBook->id));
        $this->assertFalse($dates->has(999999999));
    }

    public function testGetCompletedBookDatesForUserIgnoresACompletedFlagFarShortOfTheBooksDuration(): void
    {
        // Regression: a real device sent a BOOK_FINISH event for a ~13-hour book after only
        // 37 seconds of playback (position_ms=37590 vs duration=46628s) — completed=true was
        // trusted at face value, so the book showed up as "just finished" in discovery shelves
        // despite the user not having listened to any meaningful portion of it.
        $user = User::factory()->create();
        $barelyStartedBook = Book::factory()->create(['duration' => 46628]);
        $genuinelyFinishedBook = Book::factory()->create(['duration' => 3600]);

        BookPosition::query()->create([
            'user_id' => $user->id,
            'book_id' => $barelyStartedBook->id,
            'device_id' => 'device-1',
            'position_ms' => 37590,
            'progress_percentage' => 100,
            'completed' => true,
            'last_event_timestamp_ms' => now()->valueOf(),
            'last_event_id' => 'event-bogus',
        ]);

        BookPosition::query()->create([
            'user_id' => $user->id,
            'book_id' => $genuinelyFinishedBook->id,
            'device_id' => 'device-1',
            'position_ms' => 3600000,
            'progress_percentage' => 100,
            'completed' => true,
            'last_event_timestamp_ms' => now()->valueOf(),
            'last_event_id' => 'event-real',
        ]);

        $service = new BookCompletionService();
        $dates = $service->getCompletedBookDatesForUser($user->id);

        $this->assertFalse($dates->has($barelyStartedBook->id));
        $this->assertTrue($dates->has($genuinelyFinishedBook->id));
    }

    public function testGetCompletedBookDatesForUserCountsAFinishedBookRewoundToTheStartAtItsFinishTime(): void
    {
        // Regression: the player rewinds a finished book to 0, so the materialized position
        // (position_ms=0, last_event_timestamp_ms=the rewind) failed the duration check and
        // Year in Review counted 19 finished books where the stats page showed 102.
        $durationSeconds = 36560;
        $finishedAtMs = Carbon::create(2026, 11, 10, 17, 48)->getTimestampMs();
        $rewoundAtMs = $finishedAtMs + 18000;
        $user = User::factory()->create();
        $book = Book::factory()->create(['duration' => $durationSeconds]);

        $this->createListeningEvent($user->id, $book->id, 'BOOK_FINISH', $finishedAtMs, $durationSeconds * 1000);
        $this->createListeningEvent($user->id, $book->id, 'SEEK', $rewoundAtMs, 0);
        $this->createCompletedPosition($user->id, $book->id, 0, $rewoundAtMs);

        $dates = (new BookCompletionService())->getCompletedBookDatesForUser($user->id);

        $this->assertSame([$book->id => $finishedAtMs], $dates->map->getTimestampMs()->all());
    }

    public function testGetCompletedBookDatesForUserIgnoresAFinishEventFarShortOfTheBooksDurationAfterARewind(): void
    {
        $durationSeconds = 46628;
        $strayFinishPositionMs = 37590;
        $user = User::factory()->create();
        $book = Book::factory()->create(['duration' => $durationSeconds]);
        $finishedAtMs = now()->subHour()->getTimestampMs();

        $this->createListeningEvent($user->id, $book->id, 'BOOK_FINISH', $finishedAtMs, $strayFinishPositionMs);
        $this->createCompletedPosition($user->id, $book->id, 0, $finishedAtMs + 1000);

        $dates = (new BookCompletionService())->getCompletedBookDatesForUser($user->id);

        $this->assertSame([], $dates->all());
    }

    public function testGetCompletedBookDatesForUserCountsABookMarkedCompleteUnlessLaterUnmarked(): void
    {
        $markedAtMs = Carbon::create(2026, 3, 4, 12)->getTimestampMs();
        $user = User::factory()->create();
        $markedBook = Book::factory()->create(['duration' => 3600]);
        $unmarkedBook = Book::factory()->create(['duration' => 3600]);

        $this->createListeningEvent($user->id, $markedBook->id, 'BOOK_MARK_COMPLETE', $markedAtMs, 0);
        $this->createListeningEvent($user->id, $unmarkedBook->id, 'BOOK_MARK_COMPLETE', $markedAtMs, 0);
        $this->createListeningEvent($user->id, $unmarkedBook->id, 'BOOK_UNMARK_COMPLETE', $markedAtMs + 1000, 0);

        $dates = (new BookCompletionService())->getCompletedBookDatesForUser($user->id);

        $this->assertSame([$markedBook->id => $markedAtMs], $dates->map->getTimestampMs()->all());
    }

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function listenedToEndProvider(): array
    {
        $tenHours = 36000;
        $oneHour = 3600;

        return [
            'past 95 percent of a long book' => [$tenHours, (int) ($tenHours * 1000 * 0.951), true],
            'exactly 95 percent' => [$tenHours, (int) ($tenHours * 1000 * 0.95), true],
            'short of 95 percent with over five minutes left' => [$tenHours, (int) ($tenHours * 1000 * 0.94), false],
            'five minutes left of a short book below 95 percent' => [$oneHour, ($oneHour - 300) * 1000, true],
            'just over five minutes left of a short book' => [$oneHour, ($oneHour - 301) * 1000, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listenedToEndProvider')]
    public function testGetCompletedBookDatesForUserCountsABookListenedPast95PercentOrWithinFiveMinutesOfTheEnd(
        int $durationSeconds,
        int $furthestPositionMs,
        bool $expectedFinished,
    ): void {
        $reachedAtMs = Carbon::create(2026, 5, 6, 7)->getTimestampMs();
        $user = User::factory()->create();
        $book = Book::factory()->create(['duration' => $durationSeconds]);

        $this->materializeEvent($user->id, $book->id, 'PLAY_PAUSE', $reachedAtMs, $furthestPositionMs);
        $this->materializeEvent($user->id, $book->id, 'SEEK', $reachedAtMs + 1000, 0);

        $dates = (new BookCompletionService())->getCompletedBookDatesForUser($user->id);

        $this->assertSame($expectedFinished ? [$book->id => $reachedAtMs] : [], $dates->map->getTimestampMs()->all());
    }

    public function testGetCompletedBookDatesForUserCountsASyncedPositionNearTheEndWithoutAnyEvent(): void
    {
        $durationSeconds = 36000;
        $syncedAtMs = Carbon::create(2026, 8, 9, 10)->getTimestampMs();
        $user = User::factory()->create();
        $book = Book::factory()->create(['duration' => $durationSeconds]);

        BookPosition::query()->create([
            'user_id' => $user->id,
            'book_id' => $book->id,
            'device_id' => 'device-1',
            'position_ms' => ($durationSeconds - 60) * 1000,
            'progress_percentage' => 99,
            'completed' => false,
            'last_event_timestamp_ms' => $syncedAtMs,
            'last_event_id' => 'position-sync',
        ]);

        $dates = (new BookCompletionService())->getCompletedBookDatesForUser($user->id);

        $this->assertSame([$book->id => $syncedAtMs], $dates->map->getTimestampMs()->all());
    }

    public function testGetCompletedBookDatesForUserDropsABookListenedToTheEndThenUnmarked(): void
    {
        $durationSeconds = 3600;
        $reachedAtMs = Carbon::create(2026, 5, 6, 7)->getTimestampMs();
        $user = User::factory()->create();
        $book = Book::factory()->create(['duration' => $durationSeconds]);

        $this->createListeningEvent($user->id, $book->id, 'BOOK_FINISH', $reachedAtMs, $durationSeconds * 1000);
        $this->createListeningEvent($user->id, $book->id, 'BOOK_UNMARK_COMPLETE', $reachedAtMs + 1000, 0);

        $dates = (new BookCompletionService())->getCompletedBookDatesForUser($user->id);

        $this->assertSame([], $dates->all());
    }

    private function createListeningEvent(int $userId, int $bookId, string $eventType, int $timestampMs, int $positionMs): void
    {
        ListeningEventFactory::new()->create([
            'user_id' => $userId,
            'book_id' => $bookId,
            'event_type' => $eventType,
            'timestamp_ms' => $timestampMs,
            'position_ms' => $positionMs,
        ]);
    }

    private function materializeEvent(int $userId, int $bookId, string $eventType, int $timestampMs, int $positionMs): void
    {
        (new PositionMaterializer())->materialize([
            'id' => "{$eventType}-{$timestampMs}",
            'user_id' => $userId,
            'book_id' => $bookId,
            'device_id' => 'device-1',
            'event_type' => $eventType,
            'timestamp_ms' => $timestampMs,
            'position_ms' => $positionMs,
            'metadata' => [],
        ]);
    }

    private function createCompletedPosition(int $userId, int $bookId, int $positionMs, int $lastEventTimestampMs): void
    {
        BookPosition::query()->create([
            'user_id' => $userId,
            'book_id' => $bookId,
            'device_id' => 'device-1',
            'position_ms' => $positionMs,
            'progress_percentage' => 0,
            'completed' => true,
            'last_event_timestamp_ms' => $lastEventTimestampMs,
            'last_event_id' => 'event-latest',
        ]);
    }

    public function testGetInProgressBookIdsForUserIgnoresPhantomBookIds(): void
    {
        $user = User::factory()->create();
        $realBook = Book::factory()->create();

        BookPosition::query()->create([
            'user_id' => $user->id,
            'book_id' => $realBook->id,
            'device_id' => 'device-1',
            'position_ms' => 1800000,
            'progress_percentage' => 50,
            'completed' => false,
            'last_event_timestamp_ms' => now()->valueOf(),
            'last_event_id' => 'event-3',
        ]);

        BookPosition::query()->create([
            'user_id' => $user->id,
            'book_id' => 888888888,
            'device_id' => 'device-1',
            'position_ms' => 1800000,
            'progress_percentage' => 50,
            'completed' => false,
            'last_event_timestamp_ms' => now()->valueOf(),
            'last_event_id' => 'event-4',
        ]);

        $service = new BookCompletionService();
        $ids = $service->getInProgressBookIdsForUser($user->id);

        $this->assertSame([$realBook->id], $ids);
    }

    public function testGetEngagedBookIdsForUserIncludesUserBookStatusRow(): void
    {
        // user_book_status.book_id has a real foreign key to books, so a phantom row can't
        // exist there — unlike book_progress/book_positions, whose sync-writable rows can.
        // This just confirms the merge still correctly surfaces a normal status row.
        $user = User::factory()->create();
        $realBook = Book::factory()->create();

        UserBookStatus::factory()->create([
            'user_id' => $user->id,
            'book_id' => $realBook->id,
            'status' => 'queue',
        ]);

        $service = new BookCompletionService();
        $ids = $service->getEngagedBookIdsForUser($user->id);

        $this->assertSame([$realBook->id], $ids);
    }
}
