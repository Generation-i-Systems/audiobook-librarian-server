<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\AI\AIProviderInterface;
use App\Contracts\AI\AIResponse;
use App\Models\Author;
use App\Models\Book;
use App\Models\ListeningEvent;
use App\Models\RecommendationShelf;
use App\Models\RecommendationShelfBook;
use App\Models\Series;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class StatisticsYearInReviewRecommendationsTest extends ApiTestCase
{
    private const DEVICE = 'recs-device';

    private const ENDPOINT = '/api/v1/statistics/year-in-review/recommendations?year=2026';

    private \ArrayObject $prompts;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->prompts = new \ArrayObject();
    }

    /** @param array<int, array<string, string>>|null $suggestions null makes the AI call fail */
    private function fakeAi(?array $suggestions): void
    {
        $prompts = $this->prompts;
        $this->app->bind(AIProviderInterface::class, fn () => new class ($prompts, $suggestions) implements AIProviderInterface {
            public function __construct(private \ArrayObject $prompts, private ?array $suggestions)
            {
            }

            public function complete(string $prompt, array $options = []): AIResponse
            {
                return AIResponse::failure('unused');
            }

            public function completeStructured(string $prompt, array $schema, array $options = []): AIResponse
            {
                $this->prompts->append($prompt);

                return $this->suggestions === null
                    ? AIResponse::failure('down')
                    : AIResponse::successWithData(['recommendations' => $this->suggestions]);
            }

            public function transcribe(string $audioPath): ?string
            {
                return null;
            }

            public function describeImage(string $imagePath, ?string $prompt = null): AIResponse
            {
                return AIResponse::failure('unused');
            }

            public function getName(): string
            {
                return 'fake';
            }

            public function getModel(): string
            {
                return 'fake';
            }

            public function canMakeRequest(): bool
            {
                return true;
            }

            public function getUsageStats(): array
            {
                return [];
            }
        });
    }

    private function audiobook(string $title, string $author, int $audioFiles = 1): Book
    {
        $book = Book::factory()->create(['title' => $title, 'audio_file_count' => $audioFiles]);
        $book->authors()->attach(Author::firstOrCreate(['name' => $author])->id);

        return $book;
    }

    private function listen(Book $book, string $dateTime, int $seconds): void
    {
        $timestampMs = Carbon::parse($dateTime, 'UTC')->getTimestampMs();
        ListeningEvent::create([
            'id' => (string) Str::uuid(),
            'user_id' => $this->user->id,
            'book_id' => $book->id,
            'event_type' => 'SESSION_END',
            'timestamp_ms' => $timestampMs,
            'position_ms' => 0,
            'metadata' => ['sessionDurationMs' => $seconds * 1000, 'adjustedDurationMs' => $seconds * 1000, 'playbackSpeed' => 1.0],
            'device_id' => self::DEVICE,
            'timezone' => 'UTC',
            'sync_status' => 'SYNCED',
            'created_at' => $timestampMs,
            'synced_at' => $timestampMs,
        ]);
    }

    private function prompt(): ?string
    {
        return $this->prompts[0] ?? null;
    }

    private function recommendations(): array
    {
        $response = $this->withHeader('X-Device-ID', self::DEVICE)->getJson(self::ENDPOINT);
        $response->assertOk();

        return $response->json('recommendations');
    }

    private function titles(array $recommendations): array
    {
        return array_map(fn (array $recommendation): string => $recommendation['book']['title'], $recommendations);
    }

    public function test_returns_only_the_ai_suggestions_that_exist_as_audiobooks_in_order_up_to_five(): void
    {
        $listened = $this->audiobook('Heard It', 'Xena');
        $this->listen($listened, '2026-02-01 10:00:00', 3600);
        $library = collect(['One', 'Two', 'Three', 'Four', 'Five', 'Six'])->map(fn (string $t) => $this->audiobook($t, 'Yara'));
        $this->audiobook('Print Only', 'Yara', audioFiles: 0);
        $this->fakeAi([
            ['title' => 'Missing From Library', 'author' => 'Zed', 'reason' => 'nope'],
            ['title' => 'Print Only', 'author' => 'Yara', 'reason' => 'no audio'],
            ['title' => 'Two', 'author' => 'Yara', 'reason' => 'Loved the pacing'],
            ['title' => 'One', 'author' => 'Yara', 'reason' => 'More of the same'],
            ['title' => 'Three', 'author' => 'Yara', 'reason' => 'c'],
            ['title' => 'Four', 'author' => 'Yara', 'reason' => 'd'],
            ['title' => 'Five', 'author' => 'Yara', 'reason' => 'e'],
            ['title' => 'Six', 'author' => 'Yara', 'reason' => 'f'],
        ]);

        $recommendations = $this->recommendations();

        $this->assertSame(['Two', 'One', 'Three', 'Four', 'Five'], $this->titles($recommendations));
        $this->assertSame('Loved the pacing', $recommendations[0]['reason']);
        $this->assertSame('ai', $recommendations[0]['source']);
        $this->assertCount(6, $library);
    }

    public function test_never_recommends_a_book_the_listener_already_listened_to(): void
    {
        $heard = $this->audiobook('Heard It', 'Xena');
        $this->listen($heard, '2025-06-01 10:00:00', 3600);
        $this->listen($this->audiobook('This Year', 'Xena'), '2026-02-01 10:00:00', 3600);
        $fresh = $this->audiobook('Fresh', 'Yara');
        $this->fakeAi([
            ['title' => 'Heard It', 'author' => 'Xena', 'reason' => 'a'],
            ['title' => 'This Year', 'author' => 'Xena', 'reason' => 'b'],
            ['title' => 'Fresh', 'author' => 'Yara', 'reason' => 'c'],
        ]);

        $this->assertSame([$fresh->title], $this->titles($this->recommendations()));
    }

    public function test_prompt_describes_listened_books_with_series_size_and_asks_for_twenty_audio_books(): void
    {
        $series = Series::create(['name' => 'The Long Saga']);
        $first = $this->audiobook('Saga One', 'Xena');
        foreach ([$first, $this->audiobook('Saga Two', 'Xena'), $this->audiobook('Saga Three', 'Xena')] as $index => $book) {
            $book->series()->attach($series->id, ['series_number' => $index + 1]);
        }
        $this->listen($first, '2026-02-01 10:00:00', 7200);
        $this->fakeAi([]);

        $this->recommendations();

        $this->assertStringContainsString('Saga One', $this->prompt());
        $this->assertStringContainsString('"series":"The Long Saga"', $this->prompt());
        $this->assertStringContainsString('"series_size":3', $this->prompt());
        $this->assertStringContainsString('"hours":2', $this->prompt());
        $this->assertStringContainsString('exactly 20', $this->prompt());
        $this->assertStringContainsString('AUDIO format', $this->prompt());
    }

    public function test_fills_from_the_discovery_shelves_when_the_ai_is_unavailable(): void
    {
        $this->listen($this->audiobook('This Year', 'Xena'), '2026-02-01 10:00:00', 3600);
        $shelfBook = $this->audiobook('Shelf Pick', 'Yara');
        $printOnly = $this->audiobook('Shelf Print', 'Yara', audioFiles: 0);
        $shelf = RecommendationShelf::create(['user_id' => $this->user->id, 'shelf_key' => 'genre', 'title' => 'For you', 'sort_order' => 1]);
        foreach ([$shelfBook, $printOnly] as $rank => $book) {
            RecommendationShelfBook::create(['shelf_id' => $shelf->id, 'book_id' => $book->id, 'rank' => $rank, 'score' => 1.0]);
        }
        $this->fakeAi(null);

        $recommendations = $this->recommendations();

        $this->assertSame(['Shelf Pick'], $this->titles($recommendations));
        $this->assertSame('engine', $recommendations[0]['source']);
        $this->assertNull($recommendations[0]['reason']);
    }

    public function test_tops_up_ai_matches_with_shelf_books_without_duplicates(): void
    {
        $this->listen($this->audiobook('This Year', 'Xena'), '2026-02-01 10:00:00', 3600);
        $aiPick = $this->audiobook('AI Pick', 'Yara');
        $other = $this->audiobook('Shelf Other', 'Yara');
        $shelf = RecommendationShelf::create(['user_id' => $this->user->id, 'shelf_key' => 'genre', 'title' => 'For you', 'sort_order' => 1]);
        foreach ([$aiPick, $other] as $rank => $book) {
            RecommendationShelfBook::create(['shelf_id' => $shelf->id, 'book_id' => $book->id, 'rank' => $rank, 'score' => 1.0]);
        }
        $this->fakeAi([['title' => 'AI Pick', 'author' => 'Yara', 'reason' => 'Because']]);

        $recommendations = $this->recommendations();

        $this->assertSame(['AI Pick', 'Shelf Other'], $this->titles($recommendations));
        $this->assertSame(['ai', 'engine'], array_column($recommendations, 'source'));
    }

    public function test_repeat_authors_fill_remaining_slots_when_too_few_distinct_authors(): void
    {
        $this->listen($this->audiobook('This Year', 'Xena'), '2026-02-01 10:00:00', 3600);
        $this->audiobook('Yara One', 'Yara');
        $this->audiobook('Yara Two', 'Yara');
        $this->audiobook('Zed One', 'Zed');
        $this->fakeAi([
            ['title' => 'Yara One', 'author' => 'Yara', 'reason' => 'a'],
            ['title' => 'Yara Two', 'author' => 'Yara', 'reason' => 'b'],
            ['title' => 'Zed One', 'author' => 'Zed', 'reason' => 'c'],
        ]);

        $this->assertSame(['Yara One', 'Yara Two', 'Zed One'], $this->titles($this->recommendations()));
    }

    public function test_recommends_at_most_one_book_per_series(): void
    {
        $this->listen($this->audiobook('This Year', 'Xena'), '2026-02-01 10:00:00', 3600);
        $series = Series::create(['name' => 'Same Saga']);
        $saga = [$this->audiobook('Saga A', 'Yara'), $this->audiobook('Saga B', 'Zed')];
        foreach ($saga as $index => $book) {
            $book->series()->attach($series->id, ['series_number' => $index + 1]);
        }
        $this->audiobook('Standalone', 'Wren');
        $this->fakeAi([
            ['title' => 'Saga A', 'author' => 'Yara', 'reason' => 'a'],
            ['title' => 'Saga B', 'author' => 'Zed', 'reason' => 'b'],
            ['title' => 'Standalone', 'author' => 'Wren', 'reason' => 'c'],
        ]);

        $this->assertSame(['Saga A', 'Standalone'], $this->titles($this->recommendations()));
    }

    public function test_keeps_a_repeat_author_only_to_fill_slots_after_distinct_authors(): void
    {
        $this->listen($this->audiobook('This Year', 'Xena'), '2026-02-01 10:00:00', 3600);
        $this->audiobook('Yara One', 'Yara');
        $this->audiobook('Yara Two', 'Yara');
        $this->audiobook('Zed One', 'Zed');
        $this->audiobook('Wren One', 'Wren');
        $this->audiobook('Vera One', 'Vera');
        $this->audiobook('Una One', 'Una');
        $this->fakeAi([
            ['title' => 'Yara One', 'author' => 'Yara', 'reason' => 'a'],
            ['title' => 'Yara Two', 'author' => 'Yara', 'reason' => 'b'],
            ['title' => 'Zed One', 'author' => 'Zed', 'reason' => 'c'],
            ['title' => 'Wren One', 'author' => 'Wren', 'reason' => 'd'],
            ['title' => 'Vera One', 'author' => 'Vera', 'reason' => 'e'],
            ['title' => 'Una One', 'author' => 'Una', 'reason' => 'f'],
        ]);

        $this->assertSame(['Yara One', 'Zed One', 'Wren One', 'Vera One', 'Una One'], $this->titles($this->recommendations()));
    }

    public function test_shelf_fill_also_skips_a_series_already_recommended(): void
    {
        $this->listen($this->audiobook('This Year', 'Xena'), '2026-02-01 10:00:00', 3600);
        $series = Series::create(['name' => 'Shared Saga']);
        $aiPick = $this->audiobook('AI Saga', 'Yara');
        $sameSeries = $this->audiobook('Shelf Saga', 'Zed');
        $other = $this->audiobook('Shelf Other', 'Wren');
        foreach ([$aiPick, $sameSeries] as $book) {
            $book->series()->attach($series->id, ['series_number' => 1]);
        }
        $shelf = RecommendationShelf::create(['user_id' => $this->user->id, 'shelf_key' => 'genre', 'title' => 'For you', 'sort_order' => 1]);
        foreach ([$sameSeries, $other] as $rank => $book) {
            RecommendationShelfBook::create(['shelf_id' => $shelf->id, 'book_id' => $book->id, 'rank' => $rank, 'score' => 1.0]);
        }
        $this->fakeAi([['title' => 'AI Saga', 'author' => 'Yara', 'reason' => 'a']]);

        $this->assertSame(['AI Saga', 'Shelf Other'], $this->titles($this->recommendations()));
    }

    public function test_returns_no_recommendations_without_listening_or_shelves(): void
    {
        $this->fakeAi([['title' => 'Anything', 'author' => 'Yara', 'reason' => 'x']]);
        $this->audiobook('Anything', 'Yara');

        $this->assertSame([], $this->recommendations());
        $this->assertNull($this->prompt());
    }
}
