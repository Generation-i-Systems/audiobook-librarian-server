<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Author;
use App\Models\Book;
use App\Models\Series;

class AuthorSeriesTest extends ApiTestCase
{
    public function testSeriesByAuthorReturns404ForUnknownAuthor(): void
    {
        $response = $this->getJson('/api/v1/authors/999999/series');

        $response->assertStatus(404);
    }

    public function testSeriesByAuthorListsEverySeriesOfTheAuthorsBooksOnceSortedByName(): void
    {
        $author = Author::factory()->create(['name' => 'Series Writer']);
        $otherAuthor = Author::factory()->create(['name' => 'Someone Else']);
        $zeta = Series::factory()->create(['name' => 'Zeta Cycle']);
        $alpha = Series::factory()->create(['name' => 'Alpha Saga']);
        $notTheirs = Series::factory()->create(['name' => 'Not Theirs']);

        $multiSeriesBook = Book::factory()->create(['needs_review' => false]);
        $multiSeriesBook->authors()->attach($author->id);
        $zeta->books()->attach($multiSeriesBook->id, ['series_number' => '1']);
        $alpha->books()->attach($multiSeriesBook->id, ['series_number' => '4']);

        $secondBook = Book::factory()->create(['needs_review' => false]);
        $secondBook->authors()->attach($author->id);
        $zeta->books()->attach($secondBook->id, ['series_number' => '2']);

        $otherBook = Book::factory()->create(['needs_review' => false]);
        $otherBook->authors()->attach($otherAuthor->id);
        $notTheirs->books()->attach($otherBook->id, ['series_number' => '1']);

        $response = $this->getJson("/api/v1/authors/{$author->id}/series");

        $response->assertOk();
        $this->assertSame(
            [
                'author' => ['id' => $author->id, 'name' => 'Series Writer'],
                'series' => [
                    ['id' => $alpha->id, 'name' => 'Alpha Saga'],
                    ['id' => $zeta->id, 'name' => 'Zeta Cycle'],
                ],
            ],
            $response->json()
        );
    }
}
