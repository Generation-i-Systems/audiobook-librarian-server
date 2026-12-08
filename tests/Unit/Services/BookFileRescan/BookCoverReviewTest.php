<?php

declare(strict_types=1);

namespace Tests\Unit\Services\BookFileRescan;

use App\Models\Book;
use App\Services\BookFileRescan\BookCoverReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BookCoverReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('books');
        Storage::fake('local');
    }

    public function testBookWithoutCoverGetsTheEmbeddedPictureWritten(): void
    {
        $book = $this->book(null);

        $result = (new BookCoverReview())->evaluate($book, ['data' => 'PNG-ONE', 'mime' => 'image/png'], false);

        $this->assertSame('filled', $result);
        $this->assertSame('cover.png', $book->refresh()->cover_image);
        $this->assertSame('PNG-ONE', Storage::disk('books')->get('A/B/cover.png'));
    }

    public function testBookWithoutCoverUsesAnImageAlreadyInTheFolder(): void
    {
        Storage::disk('books')->put('A/B/front.jpg', 'JPG');
        $book = $this->book(null);

        $result = (new BookCoverReview())->evaluate($book, null, false);

        $this->assertSame('filled', $result);
        $this->assertSame('front.jpg', $book->refresh()->cover_image);
    }

    public function testMissingCoverFileCountsAsNoCover(): void
    {
        $book = $this->book('gone.jpg');

        $result = (new BookCoverReview())->evaluate($book, ['data' => 'PNG-ONE', 'mime' => 'image/png'], false);

        $this->assertSame('filled', $result);
        $this->assertSame('cover.png', $book->refresh()->cover_image);
    }

    public function testIdenticalEmbeddedPictureChangesNothing(): void
    {
        Storage::disk('books')->put('A/B/cover.jpg', 'SAME');
        $book = $this->book('cover.jpg');

        $result = (new BookCoverReview())->evaluate($book, ['data' => 'SAME', 'mime' => 'image/jpeg'], false);

        $this->assertSame('ok', $result);
        $this->assertSame([], (new BookCoverReview())->pending());
    }

    public function testDifferentEmbeddedPictureIsStagedAndTheExistingCoverIsUntouched(): void
    {
        Storage::disk('books')->put('A/B/cover.jpg', 'OLD');
        $book = $this->book('cover.jpg');
        $review = new BookCoverReview();

        $result = $review->evaluate($book, ['data' => 'NEW', 'mime' => 'image/jpeg'], false);

        $this->assertSame('conflict', $result);
        $this->assertSame('cover.jpg', $book->refresh()->cover_image);
        $this->assertSame('OLD', Storage::disk('books')->get('A/B/cover.jpg'));
        $pending = $review->pending();
        $this->assertCount(1, $pending);
        $this->assertSame($book->id, $pending[0]['book_id']);
        $this->assertSame('NEW', Storage::disk('local')->get($pending[0]['candidate_file']));
    }

    public function testDryRunWritesNothing(): void
    {
        Storage::disk('books')->put('A/B/cover.jpg', 'OLD');
        $conflictBook = $this->book('cover.jpg');
        $emptyBook = Book::factory()->create(['directory_path' => 'C/D', 'cover_image' => null, 'source' => 'test']);
        $review = new BookCoverReview();

        $this->assertSame('conflict', $review->evaluate($conflictBook, ['data' => 'NEW', 'mime' => 'image/jpeg'], true));
        $this->assertSame('filled', $review->evaluate($emptyBook, ['data' => 'NEW', 'mime' => 'image/jpeg'], true));

        $this->assertSame([], $review->pending());
        $this->assertNull($emptyBook->refresh()->cover_image);
        Storage::disk('books')->assertMissing('C/D/cover.jpg');
    }

    public function testUseNewKeepsTheOldFileAndSwitchesTheCover(): void
    {
        Storage::disk('books')->put('A/B/cover.jpg', 'OLD');
        $book = $this->book('cover.jpg');
        $review = new BookCoverReview();
        $review->evaluate($book, ['data' => 'NEW', 'mime' => 'image/jpeg'], false);

        $review->resolve($book->id, 'use_new');

        $book->refresh();
        $this->assertNotSame('cover.jpg', $book->cover_image);
        $this->assertSame('NEW', Storage::disk('books')->get('A/B/' . $book->cover_image));
        $this->assertSame('OLD', Storage::disk('books')->get('A/B/cover.jpg'));
        $this->assertSame([], $review->pending());
    }

    public function testKeepCurrentDismissesTheSameCandidateForever(): void
    {
        Storage::disk('books')->put('A/B/cover.jpg', 'OLD');
        $book = $this->book('cover.jpg');
        $review = new BookCoverReview();
        $review->evaluate($book, ['data' => 'NEW', 'mime' => 'image/jpeg'], false);

        $review->resolve($book->id, 'keep');
        $again = $review->evaluate($book->refresh(), ['data' => 'NEW', 'mime' => 'image/jpeg'], false);

        $this->assertSame('ok', $again);
        $this->assertSame([], $review->pending());
        $this->assertSame('cover.jpg', $book->refresh()->cover_image);
    }

    public function testSecondDifferentCandidateReplacesThePendingOne(): void
    {
        Storage::disk('books')->put('A/B/cover.jpg', 'OLD');
        $book = $this->book('cover.jpg');
        $review = new BookCoverReview();
        $review->evaluate($book, ['data' => 'NEW1', 'mime' => 'image/jpeg'], false);
        $review->evaluate($book, ['data' => 'NEW2', 'mime' => 'image/jpeg'], false);

        $pending = $review->pending();

        $this->assertCount(1, $pending);
        $this->assertSame('NEW2', Storage::disk('local')->get($pending[0]['candidate_file']));
    }

    private function book(?string $cover): Book
    {
        return Book::factory()->create(['directory_path' => 'A/B', 'cover_image' => $cover, 'source' => 'test']);
    }
}
