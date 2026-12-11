<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Author;
use App\Models\Book;
use App\Models\Genre;
use App\Models\ListeningEvent;
use Carbon\Carbon;
use Illuminate\Support\Str;

class StatisticsYearInReviewTest extends ApiTestCase
{
    private const DEVICE = 'year-device';

    private function addSession(Book $book, string $dateTime, int $seconds): void
    {
        $timestampMs = Carbon::parse($dateTime, 'UTC')->getTimestampMs();

        ListeningEvent::create([
            'id'           => (string) Str::uuid(),
            'user_id'      => $this->user->id,
            'book_id'      => $book->id,
            'event_type'   => 'SESSION_END',
            'timestamp_ms' => $timestampMs,
            'position_ms'  => 0,
            'metadata'     => ['sessionDurationMs' => $seconds * 1000, 'adjustedDurationMs' => $seconds * 1000, 'playbackSpeed' => 1.0],
            'device_id'    => self::DEVICE,
            'timezone'     => 'UTC',
            'sync_status'  => 'SYNCED',
            'created_at'   => $timestampMs,
            'synced_at'    => $timestampMs,
        ]);
    }

    private function bookWith(string $title, string $author, array $genres): Book
    {
        $book = Book::factory()->create(['title' => $title]);
        $book->authors()->attach(Author::firstOrCreate(['name' => $author])->id);
        foreach ($genres as $genre) {
            $book->genres()->attach(Genre::firstOrCreate(['name' => $genre])->id);
        }

        return $book;
    }

    public function test_year_in_review_summarises_the_requested_year_only(): void
    {
        $alpha = $this->bookWith('Alpha', 'Xena', ['Fantasy', 'Adventure']);
        $beta = $this->bookWith('Beta', 'Xena', ['Fantasy']);

        $this->addSession($alpha, '2025-12-31 23:00:00', 7200);
        $this->addSession($alpha, '2026-01-10 09:00:00', 7200);
        $this->addSession($beta, '2026-01-11 09:00:00', 3600);
        $this->addSession($alpha, '2026-03-05 21:00:00', 10800);

        $response = $this->withHeader('X-Device-ID', self::DEVICE)->getJson('/api/v1/statistics/year-in-review?year=2026');

        $response->assertOk();
        $this->assertSame(2026, $response->json('year'));
        $this->assertSame(6 * 3600, $response->json('total_seconds'));
        $this->assertSame(3, $response->json('active_days'));
        $this->assertSame(2, $response->json('longest_streak_days'));
        $this->assertSame(2, $response->json('books_listened'));
        $this->assertSame([['name' => 'Alpha', 'seconds' => 5 * 3600], ['name' => 'Beta', 'seconds' => 3600]], $response->json('top_books'));
        $this->assertSame([['name' => 'Xena', 'seconds' => 6 * 3600]], $response->json('top_authors'));
        $this->assertSame(
            [['name' => 'Fantasy', 'seconds' => 6 * 3600], ['name' => 'Adventure', 'seconds' => 5 * 3600]],
            $response->json('top_genres')
        );
        $this->assertSame(['key' => '2026-01', 'value' => 3 * 3600], $response->json('busiest_month_by_time'));
        $this->assertSame(['key' => '2026-01', 'value' => 2], $response->json('busiest_month_by_books'));
        $this->assertSame(['key' => '2026-03-05', 'value' => 3 * 3600], $response->json('busiest_day'));
        $this->assertSame(9, $response->json('peak_hour'));
    }

    public function test_year_in_review_is_empty_for_a_year_without_listening(): void
    {
        $response = $this->withHeader('X-Device-ID', self::DEVICE)->getJson('/api/v1/statistics/year-in-review?year=2024');

        $response->assertOk();
        $this->assertSame(0, $response->json('total_seconds'));
        $this->assertSame([], $response->json('top_books'));
        $this->assertNull($response->json('busiest_day'));
        $this->assertNull($response->json('peak_hour'));
    }

    public function test_year_in_review_rejects_an_invalid_year(): void
    {
        $this->withHeader('X-Device-ID', self::DEVICE)->getJson('/api/v1/statistics/year-in-review?year=abc')->assertStatus(422);
    }
}
