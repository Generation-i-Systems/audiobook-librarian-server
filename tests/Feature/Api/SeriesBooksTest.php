<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Book;
use App\Models\Genre;
use App\Models\Series;

class SeriesBooksTest extends ApiTestCase
{
    public function testBooksBySeriesReturns404ForUnknownSeries(): void
    {
        $response = $this->getJson('/api/v1/series/999999/books');

        $response->assertStatus(404);
    }

    public function testBooksBySeriesIncludesNeedsReviewBooks(): void
    {
        $series = Series::factory()->create();

        $reviewed = Book::factory()->create(['needs_review' => false]);
        $series->books()->attach($reviewed->id, ['series_number' => '1']);

        $pendingReview = Book::factory()->create(['needs_review' => true]);
        $series->books()->attach($pendingReview->id, ['series_number' => '2']);

        $response = $this->getJson("/api/v1/series/{$series->id}/books");

        $response->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($reviewed->id, $ids);
        $this->assertContains($pendingReview->id, $ids);
    }

    public function testBooksBySeriesReturnsDistinctGenresAcrossItsBooks(): void
    {
        $series = Series::factory()->create();
        $fantasy = Genre::factory()->create(['name' => 'Fantasy']);
        $action = Genre::factory()->create(['name' => 'Action']);

        $bookA = Book::factory()->create(['needs_review' => false]);
        $bookA->genres()->attach([$fantasy->id, $action->id]);
        $series->books()->attach($bookA->id, ['series_number' => '1']);

        $bookB = Book::factory()->create(['needs_review' => false]);
        $bookB->genres()->attach($fantasy->id);
        $series->books()->attach($bookB->id, ['series_number' => '2']);

        // Needs Review books remain available in API listings, including their genres.
        $onlyOnPendingBook = Genre::factory()->create(['name' => 'Horror']);
        $pendingReview = Book::factory()->create(['needs_review' => true]);
        $pendingReview->genres()->attach($onlyOnPendingBook->id);
        $series->books()->attach($pendingReview->id, ['series_number' => '3']);

        $response = $this->getJson("/api/v1/series/{$series->id}/books");

        $response->assertOk();
        $genreNames = array_column($response->json('genres'), 'name');
        $this->assertSame(['Action', 'Fantasy', 'Horror'], $genreNames);
    }

    public function testBooksBySeriesFiltersByGenreIdsWithOrSemantics(): void
    {
        $series = Series::factory()->create();
        $fantasy = Genre::factory()->create(['name' => 'Fantasy']);
        $action = Genre::factory()->create(['name' => 'Action']);
        $horror = Genre::factory()->create(['name' => 'Horror']);

        $fantasyBook = Book::factory()->create(['needs_review' => false]);
        $fantasyBook->genres()->attach($fantasy->id);
        $series->books()->attach($fantasyBook->id, ['series_number' => '1']);

        $actionBook = Book::factory()->create(['needs_review' => false]);
        $actionBook->genres()->attach($action->id);
        $series->books()->attach($actionBook->id, ['series_number' => '2']);

        $horrorBook = Book::factory()->create(['needs_review' => false]);
        $horrorBook->genres()->attach($horror->id);
        $series->books()->attach($horrorBook->id, ['series_number' => '3']);

        $response = $this->getJson("/api/v1/series/{$series->id}/books?" . http_build_query([
            'genre_ids' => [$fantasy->id, $action->id],
        ]));

        $response->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($fantasyBook->id, $ids);
        $this->assertContains($actionBook->id, $ids);
        $this->assertNotContains($horrorBook->id, $ids);
    }

    public function testBooksBySeriesAcceptsPerPageAsQueryStringString(): void
    {
        $series = Series::factory()->create();
        $book = Book::factory()->create(['needs_review' => false]);
        $series->books()->attach($book->id, ['series_number' => '1']);

        // The client sends ?page=1&per_page=100, so per_page arrives as a string.
        $response = $this->getJson("/api/v1/series/{$series->id}/books?page=1&per_page=100");

        $response->assertOk();
        $this->assertSame(100, $response->json('meta.per_page'));
        $this->assertSame($book->id, $response->json('data.0.id'));
    }

    public function testBooksBySeriesReturnsTheRequestedPage(): void
    {
        $series = Series::factory()->create();
        $numbers = ['1', '2', '3', '4', '5'];
        $bookIds = [];
        foreach ($numbers as $number) {
            $book = Book::factory()->create(['needs_review' => false]);
            $series->books()->attach($book->id, ['series_number' => $number]);
            $bookIds[] = $book->id;
        }
        $perPage = 2;

        $response = $this->getJson("/api/v1/series/{$series->id}/books?page=2&per_page={$perPage}");

        $response->assertOk();
        $this->assertSame(
            [
                'ids' => [$bookIds[2], $bookIds[3]],
                'meta' => [
                    'current_page' => 2,
                    'from' => 3,
                    'last_page' => 3,
                    'per_page' => $perPage,
                    'to' => 4,
                    'total' => count($numbers),
                ],
            ],
            [
                'ids' => array_column($response->json('data'), 'id'),
                'meta' => $response->json('meta'),
            ]
        );
    }

    public function testBooksBySeriesOrdersByNumberInRequestedSeriesThenTitleWithUnnumberedLast(): void
    {
        $series = Series::factory()->create();
        $otherSeries = Series::factory()->create();
        $attach = function (string $title, ?string $number, ?string $otherNumber) use ($series, $otherSeries): int {
            $book = Book::factory()->create(['title' => $title, 'needs_review' => false]);
            $series->books()->attach($book->id, ['series_number' => $number]);
            if ($otherNumber !== null) {
                $otherSeries->books()->attach($book->id, ['series_number' => $otherNumber]);
            }

            return $book->id;
        };

        $unnumbered = $attach('Aardvark', null, '1');
        $ten = $attach('Bravo', '10', null);
        $twoB = $attach('Delta', '2', '99');
        $twoA = $attach('Charlie', '2', null);
        $oneAndHalf = $attach('Echo', '1.5', '3');

        $response = $this->getJson("/api/v1/series/{$series->id}/books");

        $response->assertOk();
        $this->assertSame(
            [
                ['id' => $oneAndHalf, 'series_number' => '1.5'],
                ['id' => $twoA, 'series_number' => '2'],
                ['id' => $twoB, 'series_number' => '2'],
                ['id' => $ten, 'series_number' => '10'],
                ['id' => $unnumbered, 'series_number' => null],
            ],
            array_map(
                fn (array $book): array => ['id' => $book['id'], 'series_number' => $book['series_number']],
                $response->json('data')
            )
        );
    }

    public function testBooksBySeriesKeepsEveryOtherSeriesOfAMultiSeriesBook(): void
    {
        $series = Series::factory()->create(['name' => 'Main Saga']);
        $otherSeries = Series::factory()->create(['name' => 'Omnibus']);
        $book = Book::factory()->create(['needs_review' => false]);
        $series->books()->attach($book->id, ['series_number' => '3']);
        $otherSeries->books()->attach($book->id, ['series_number' => '1']);

        $response = $this->getJson("/api/v1/series/{$series->id}/books");

        $response->assertOk();
        $seriesByName = array_column($response->json('data.0.series'), 'series_number', 'name');
        ksort($seriesByName);
        $this->assertSame(
            ['series_number' => '3', 'series' => ['Main Saga' => '3', 'Omnibus' => '1']],
            ['series_number' => $response->json('data.0.series_number'), 'series' => $seriesByName]
        );
    }
}
