<?php

declare(strict_types=1);

namespace Tests\Cli\Feature\Commands;

use App\Models\Book;
use App\Services\BookAudioDurationRefresh;
use App\Services\ChapterDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RescanBookFilesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('books');
    }

    public function testRescanForcesDurationFileCountAndChapterRefresh(): void
    {
        $book = $this->bookWithFile('Rescanned', 'Author/Rescanned/new.m4b');
        $book->update(['duration' => 100, 'audio_file_count' => 5]);
        $book->chapters()->create(['chapter_number' => 1, 'file_name' => 'old-01.mp3', 'source' => 'embedded']);

        $this->mock(BookAudioDurationRefresh::class, function ($mock) use ($book): void {
            // Forced: current duration is passed as 0 so the fingerprint cache cannot short-circuit.
            $mock->shouldReceive('refresh')
                ->once()
                ->with((string) $book->id, 'Author/Rescanned', 0, 0, false)
                ->andReturn('updated');
        });
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldReceive('detectForDirectory')->once()->with('Author/Rescanned')->andReturn([
                ['title' => 'Opening', 'start' => 0.0, 'duration' => 60.0, 'file' => 'new.m4b'],
            ]);
        });

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(0, $exit);
        $this->assertSame(['new.m4b'], $book->chapters()->pluck('file_name')->all());
        $this->assertFileExistsOnBooksDisk('Author/Rescanned/librarian.json');
    }

    public function testDryRunChangesNothing(): void
    {
        $book = $this->bookWithFile('Dry', 'Author/Dry/new.m4b');
        $book->chapters()->create(['chapter_number' => 1, 'file_name' => 'old.mp3', 'source' => 'embedded']);

        $this->mock(BookAudioDurationRefresh::class, function ($mock) use ($book): void {
            $mock->shouldReceive('refresh')
                ->once()
                ->with((string) $book->id, 'Author/Dry', 0, 0, true)
                ->andReturn('updated');
        });
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldReceive('detectForDirectory')->once()->andReturn([
                ['title' => 'Opening', 'start' => 0.0, 'duration' => 60.0, 'file' => 'new.m4b'],
            ]);
        });

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id], '--dry-run' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(['old.mp3'], $book->chapters()->pluck('file_name')->all());
        Storage::disk('books')->assertMissing('Author/Dry/librarian.json');
    }

    public function testStaleChaptersAreRemovedWhenNothingIsDetectedAndFileIsGone(): void
    {
        $book = $this->bookWithFile('Stale', 'Author/Stale/new.mp3');
        $book->chapters()->create(['chapter_number' => 1, 'file_name' => 'gone.mp3', 'source' => 'embedded']);

        $this->mockDuration('updated');
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldReceive('detectForDirectory')->once()->andReturn([]);
        });

        Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(0, $book->chapters()->count());
    }

    public function testExistingChaptersSurviveWhenNothingDetectedButFilesStillExist(): void
    {
        $book = $this->bookWithFile('Keeps', 'Author/Keeps/part1.mp3');
        $book->chapters()->create(['chapter_number' => 1, 'title' => 'Manual', 'file_name' => 'part1.mp3', 'source' => 'librarian_json']);

        $this->mockDuration('unchanged');
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldReceive('detectForDirectory')->once()->andReturn([]);
        });

        Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(['Manual'], $book->chapters()->pluck('title')->all());
    }

    public function testSkipChaptersDoesNotDetect(): void
    {
        $book = $this->bookWithFile('Skip', 'Author/Skip/a.mp3');

        $this->mockDuration('updated');
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldNotReceive('detectForDirectory');
        });

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id], '--skip-chapters' => true]);

        $this->assertSame(0, $exit);
    }

    public function testSkipDurationDoesNotRefreshDuration(): void
    {
        $book = $this->bookWithFile('SkipDur', 'Author/SkipDur/a.mp3');

        $this->mock(BookAudioDurationRefresh::class, function ($mock): void {
            $mock->shouldNotReceive('refresh');
        });
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldReceive('detectForDirectory')->once()->andReturn([]);
        });

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id], '--skip-duration' => true]);

        $this->assertSame(0, $exit);
    }

    public function testRequiresASelection(): void
    {
        $exit = Artisan::call('books:rescan-files');

        $this->assertSame(2, $exit);
    }

    public function testMissingDirectoryIsReportedAndNothingChanges(): void
    {
        $book = Book::factory()->create(['title' => 'Gone', 'source' => 'test', 'directory_path' => 'Author/Gone']);
        $book->chapters()->create(['chapter_number' => 1, 'file_name' => 'x.mp3', 'source' => 'embedded']);

        $this->mock(BookAudioDurationRefresh::class, function ($mock): void {
            $mock->shouldNotReceive('refresh');
        });
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldNotReceive('detectForDirectory');
        });

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(0, $exit);
        $this->assertSame(1, $book->chapters()->count());
    }

    public function testDurationFailureIsCountedAsAnErrorButChaptersStillRun(): void
    {
        $book = $this->bookWithFile('Broken', 'Author/Broken/a.mp3');

        $this->mock(BookAudioDurationRefresh::class, function ($mock): void {
            $mock->shouldReceive('refresh')->once()->andThrow(new \RuntimeException('Could not read duration'));
        });
        $this->mock(ChapterDetectionService::class, function ($mock): void {
            $mock->shouldReceive('detectForDirectory')->once()->andReturn([]);
        });

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(1, $exit);
    }

    private function mockDuration(string $result): void
    {
        $this->mock(BookAudioDurationRefresh::class, function ($mock) use ($result): void {
            $mock->shouldReceive('refresh')->once()->andReturn($result);
        });
    }

    private function bookWithFile(string $title, string $filePath): Book
    {
        $book = Book::factory()->create([
            'title' => $title,
            'source' => 'test',
            'directory_path' => dirname($filePath),
        ]);

        Storage::disk('books')->put($filePath, 'audio bytes');

        return $book;
    }

    private function assertFileExistsOnBooksDisk(string $path): void
    {
        Storage::disk('books')->assertExists($path);
    }
}
