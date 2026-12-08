<?php

declare(strict_types=1);

namespace Tests\Cli\Feature\Commands;

use App\Models\Book;
use App\Services\AIBookProcessor;
use App\Services\AudioFileAnalyzer;
use App\Services\BookAudioDurationRefresh;
use App\Services\ChapterDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RescanBookFilesExtrasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('books');
        Storage::fake('local');
        $this->mock(BookAudioDurationRefresh::class, fn ($m) => $m->shouldReceive('refresh')->andReturn('unchanged')->byDefault());
        $this->mock(ChapterDetectionService::class, fn ($m) => $m->shouldReceive('detectForDirectory')->andReturn([])->byDefault());
        $this->mock(AIBookProcessor::class, fn ($m) => $m->shouldReceive('extractFileTags')->andReturn([])->byDefault());
    }

    public function testZeroFilledFileFlagsTheBookAndSkipsEveryChange(): void
    {
        $book = $this->book('A/Bad', ['part.mp3' => random_bytes(300_000) . str_repeat("\0", 1_200_000)]);
        $book->chapters()->create(['chapter_number' => 1, 'file_name' => 'part.mp3', 'source' => 'embedded']);
        $this->mock(BookAudioDurationRefresh::class, fn ($m) => $m->shouldNotReceive('refresh'));
        $this->mock(ChapterDetectionService::class, fn ($m) => $m->shouldNotReceive('detectForDirectory'));

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('incomplete', Artisan::output());
        $this->assertSame(1, $book->chapters()->count());
    }

    public function testSkipVerifyLetsAFlaggedBookThrough(): void
    {
        $book = $this->book('A/Bad', ['part.mp3' => random_bytes(300_000) . str_repeat("\0", 1_200_000)]);
        $this->mock(BookAudioDurationRefresh::class, fn ($m) => $m->shouldReceive('refresh')->once()->andReturn('unchanged'));

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id], '--skip-verify' => true]);

        $this->assertSame(0, $exit);
    }

    public function testDirectoryStatusIsRecordedForExistingAndMissingFolders(): void
    {
        $present = $this->book('A/Here', ['a.mp3' => 'audio']);
        $present->forceFill(['directory_exists' => false])->save();
        $gone = Book::factory()->create(['directory_path' => 'A/Gone', 'source' => 'test']);
        $gone->forceFill(['directory_exists' => true])->save();

        Artisan::call('books:rescan-files', ['books' => [$present->id, $gone->id]]);

        $this->assertTrue($present->refresh()->directory_exists);
        $this->assertNotNull($present->directory_last_checked);
        $this->assertFalse($gone->refresh()->directory_exists);
    }

    public function testDirectoryStatusIsNotChangedByDryRunOrSkipFlag(): void
    {
        $book = $this->book('A/Here', ['a.mp3' => 'audio']);
        $book->forceFill(['directory_exists' => false])->save();

        Artisan::call('books:rescan-files', ['books' => [$book->id], '--dry-run' => true]);
        $this->assertFalse($book->refresh()->directory_exists);

        Artisan::call('books:rescan-files', ['books' => [$book->id], '--skip-directory-status' => true]);
        $this->assertFalse($book->refresh()->directory_exists);
    }

    public function testFolderWithoutAudioIsWarnedAboutAndNothingElseRuns(): void
    {
        $book = $this->book('A/Empty', ['cover.jpg' => 'img']);
        $this->mock(BookAudioDurationRefresh::class, fn ($m) => $m->shouldNotReceive('refresh'));
        $this->mock(ChapterDetectionService::class, fn ($m) => $m->shouldNotReceive('detectForDirectory'));

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no audio files', Artisan::output());
    }

    public function testPlainMp3SetsGetOneChapterPerFile(): void
    {
        $book = $this->book('A/Parts', ['p2.mp3' => 'b', 'p10.mp3' => 'c', 'p1.mp3' => 'a']);
        $this->mock(AudioFileAnalyzer::class, fn ($m) => $m->shouldReceive('getAudioDuration')->andReturn(60.0));

        Artisan::call('books:rescan-files', ['books' => [$book->id], '--skip-verify' => true]);

        $rows = $book->chapters()->orderBy('chapter_number')->get();
        $this->assertSame(['p1.mp3', 'p2.mp3', 'p10.mp3'], $rows->pluck('file_name')->all());
        $this->assertSame([0.0, 60.0, 120.0], $rows->pluck('start_seconds')->map(fn ($v) => (float) $v)->all());
        $this->assertSame(['files'], $rows->pluck('source')->unique()->values()->all());
    }

    public function testImportedChaptersSurviveWhenTheirFilesStillExist(): void
    {
        $book = $this->book('A/Parts', ['p1.mp3' => 'a', 'p2.mp3' => 'b']);
        $book->chapters()->create(['chapter_number' => 1, 'title' => 'Hand made', 'file_name' => 'p1.mp3', 'source' => 'librarian_json']);

        Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(['Hand made'], $book->chapters()->pluck('title')->all());
    }

    public function testFileTagsAreRefreshedWithoutTheEmbeddedPicture(): void
    {
        $book = $this->book('A/Tags', ['a.mp3' => 'audio']);
        $this->mock(AIBookProcessor::class, fn ($m) => $m->shouldReceive('extractFileTags')->andReturn([
            'title' => 'Real Title',
            'artist' => 'Someone',
            'picture' => ['data' => 'BINARY', 'mime' => 'image/png'],
        ]));

        Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(['title' => 'Real Title', 'artist' => 'Someone'], $book->refresh()->file_tags);
    }

    public function testSkipTagsLeavesFileTagsAlone(): void
    {
        $book = $this->book('A/Tags', ['a.mp3' => 'audio']);
        $book->update(['file_tags' => ['title' => 'Old']]);
        $this->mock(AIBookProcessor::class, fn ($m) => $m->shouldNotReceive('extractFileTags'));

        Artisan::call('books:rescan-files', ['books' => [$book->id], '--skip-tags' => true, '--skip-covers' => true]);

        $this->assertSame(['title' => 'Old'], $book->refresh()->file_tags);
    }

    public function testMissingCoverIsFilledFromTheEmbeddedPicture(): void
    {
        $book = $this->book('A/Cover', ['a.mp3' => 'audio']);
        $this->mock(AIBookProcessor::class, fn ($m) => $m->shouldReceive('extractFileTags')->andReturn([
            'picture' => ['data' => 'PNG-ONE', 'mime' => 'image/png'],
        ]));

        Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame('cover.png', $book->refresh()->cover_image);
    }

    public function testDifferentEmbeddedCoverIsStagedNotApplied(): void
    {
        $book = $this->book('A/Cover', ['a.mp3' => 'audio', 'cover.jpg' => 'OLD']);
        $book->update(['cover_image' => 'cover.jpg']);
        $this->mock(AIBookProcessor::class, fn ($m) => $m->shouldReceive('extractFileTags')->andReturn([
            'picture' => ['data' => 'NEW', 'mime' => 'image/jpeg'],
        ]));

        $exit = Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertSame(0, $exit);
        $this->assertSame('cover.jpg', $book->refresh()->cover_image);
        $this->assertSame('OLD', Storage::disk('books')->get('A/Cover/cover.jpg'));
        $this->assertStringContainsString('--review-covers', Artisan::output());
    }

    public function testSkipCoversNeverTouchesCovers(): void
    {
        $book = $this->book('A/Cover', ['a.mp3' => 'audio']);
        $this->mock(AIBookProcessor::class, fn ($m) => $m->shouldReceive('extractFileTags')->andReturn([
            'picture' => ['data' => 'PNG-ONE', 'mime' => 'image/png'],
        ]));

        Artisan::call('books:rescan-files', ['books' => [$book->id], '--skip-covers' => true]);

        $this->assertNull($book->refresh()->cover_image);
    }

    public function testLargeDurationChangeIsWarnedAbout(): void
    {
        $book = $this->book('A/Long', ['a.mp3' => 'audio']);
        $book->update(['duration' => 1000, 'audio_file_count' => 1]);
        $this->mock(BookAudioDurationRefresh::class, fn ($m) => $m->shouldReceive('refresh')->andReturnUsing(function () use ($book): string {
            Book::query()->whereKey($book->id)->update(['duration' => 2000]);

            return 'updated';
        }));

        Artisan::call('books:rescan-files', ['books' => [$book->id]]);

        $this->assertStringContainsString('differs', Artisan::output());
    }

    public function testListCoversShowsPendingConflictsWithoutPrompting(): void
    {
        $book = $this->stagedConflict();

        $this->artisan('books:rescan-files', ['--list-covers' => true])
            ->expectsOutputToContain((string) $book->id)
            ->assertExitCode(0);
    }

    public function testReviewCoversKeepDismissesTheCandidate(): void
    {
        $book = $this->stagedConflict();

        $this->artisan('books:rescan-files', ['--review-covers' => true])
            ->expectsChoice('Which cover should book ' . $book->id . ' use?', 'keep', ['keep', 'use_new', 'later'])
            ->assertExitCode(0);

        $this->assertSame('cover.jpg', $book->refresh()->cover_image);
        $this->assertSame([], app(\App\Services\BookFileRescan\BookCoverReview::class)->pending());
    }

    public function testReviewCoversUseNewSwitchesTheCoverAndKeepsTheOldFile(): void
    {
        $book = $this->stagedConflict();

        $this->artisan('books:rescan-files', ['--review-covers' => true])
            ->expectsChoice('Which cover should book ' . $book->id . ' use?', 'use_new', ['keep', 'use_new', 'later'])
            ->assertExitCode(0);

        $book->refresh();
        $this->assertNotSame('cover.jpg', $book->cover_image);
        $this->assertSame('NEW', Storage::disk('books')->get('A/Cover/' . $book->cover_image));
        $this->assertSame('OLD', Storage::disk('books')->get('A/Cover/cover.jpg'));
    }

    public function testReviewCoversLaterLeavesItPending(): void
    {
        $book = $this->stagedConflict();

        $this->artisan('books:rescan-files', ['--review-covers' => true])
            ->expectsChoice('Which cover should book ' . $book->id . ' use?', 'later', ['keep', 'use_new', 'later'])
            ->assertExitCode(0);

        $this->assertCount(1, app(\App\Services\BookFileRescan\BookCoverReview::class)->pending());
    }

    private function stagedConflict(): Book
    {
        $book = $this->book('A/Cover', ['a.mp3' => 'audio', 'cover.jpg' => 'OLD']);
        $book->update(['cover_image' => 'cover.jpg']);
        app(\App\Services\BookFileRescan\BookCoverReview::class)->evaluate($book, ['data' => 'NEW', 'mime' => 'image/jpeg'], false);

        return $book;
    }

    /**
     * @param array<string, string> $files
     */
    private function book(string $directory, array $files): Book
    {
        $book = Book::factory()->create(['directory_path' => $directory, 'source' => 'test', 'cover_image' => null]);
        foreach ($files as $name => $bytes) {
            Storage::disk('books')->put($directory . '/' . $name, $bytes);
        }

        return $book;
    }
}
