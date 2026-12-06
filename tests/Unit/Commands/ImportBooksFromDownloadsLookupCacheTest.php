<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use App\Console\Commands\ImportBooksFromDownloads;
use App\Models\Imports\ImportLookupCacheEntry;
use App\Services\BookImportService;
use App\Services\Imports\ImportLookupCacheService;
use App\Services\Imports\ImportLookupRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class ImportBooksFromDownloadsLookupCacheTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/import_cache_cmd_' . uniqid();
        File::makeDirectory($this->root . '/Book One', 0775, true);
        File::makeDirectory($this->root . '/Book Two', 0775, true);
        file_put_contents($this->root . '/Book One/a.mp3', 'aaaa');
        file_put_contents($this->root . '/Book Two/b.mp3', 'bbbb');
    }

    /** @var array<int, object> */
    private array $commands = [];

    protected function tearDown(): void
    {
        // The command's destructor must not run its exit-time cache pass after the app is gone.
        foreach ($this->commands as $command) {
            $command->markFinishedForTest();
        }
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function variant(): string
    {
        return app(ImportLookupCacheService::class)->variant('gemini-2.5-flash-lite', false);
    }

    private function seedEntry(string $name, array $result): void
    {
        app(ImportLookupCacheService::class)->put($this->root . '/' . $name, $this->variant(), $result);
    }

    public function testPrefetchShowListsCachedEntries(): void
    {
        $this->seedEntry('Book One', ['title' => 'Cached Title', 'authors' => ['Ann Author'], 'confidence' => 88]);

        $this->artisan('book:import', ['path' => [$this->root . '/Book One'], '--prefetch-show' => true])
            ->expectsOutputToContain('Cached Title')
            ->assertExitCode(0);
    }

    public function testPrefetchStatusListsTheQueueInOrderWithOneLinePerBookAndASummary(): void
    {
        File::makeDirectory($this->root . '/Book Three');
        file_put_contents($this->root . '/Book Three/c.mp3', 'c');
        $cache = app(ImportLookupCacheService::class);
        $paths = [$this->root . '/Book Two', $this->root . '/Book One', $this->root . '/Book Three'];
        $cache->prepareBatch($paths, $this->variant(), getmypid());
        $cache->put($paths[0], $this->variant(), ['title' => 'Done Title', 'authors' => ['Ann Author'], 'confidence' => 91]);
        $cache->claimForWorker($paths[1], $this->variant(), getmypid());
        $cache->reportProgress($paths[1], 55, 'ai', 'Analyzing metadata with AI...');

        \Illuminate\Support\Facades\Artisan::call('book:import', ['--prefetch-status' => true]);

        $this->assertSame(
            [
                '1. valid          Done Title - Ann Author (conf 91)  [Book Two]',
                '2. running 55%    Analyzing metadata with AI...  [Book One]',
                '3. pending 0%       [Book Three]',
                '3 book(s): 1 valid, 1 running, 1 pending',
            ],
            array_map('trim', array_values(array_filter(explode("\n", \Illuminate\Support\Facades\Artisan::output()))))
        );
    }

    public function testPrefetchStatusAndShowHandleAuthorGivenAsAnArray(): void
    {
        $this->seedEntry('Book One', ['title' => 'Array Author Book', 'author' => ['Ann Author', 'Bob Writer'], 'confidence' => 85]);

        \Illuminate\Support\Facades\Artisan::call('book:import', ['--prefetch-status' => true]);
        $this->assertStringContainsString('Array Author Book - Ann Author, Bob Writer (conf 85)', \Illuminate\Support\Facades\Artisan::output());

        \Illuminate\Support\Facades\Artisan::call('book:import', ['path' => [$this->root . '/Book One'], '--prefetch-show' => true]);
        $this->assertStringContainsString('Ann Author, Bob Writer', \Illuminate\Support\Facades\Artisan::output());
    }

    public function testPrefetchStatusSaysSoWhenTheQueueIsEmpty(): void
    {
        $this->artisan('book:import', ['--prefetch-status' => true])
            ->expectsOutputToContain('queue is empty')
            ->assertExitCode(0);
    }

    public function testCacheModesExplainAMissingTableInsteadOfCrashing(): void
    {
        \Illuminate\Support\Facades\Schema::drop('import_lookup_cache');

        $this->artisan('book:import', ['--prefetch-status' => true])
            ->expectsOutputToContain('php artisan migrate')
            ->assertExitCode(1);
    }

    public function testPrefetchShowWithoutEntriesSaysSo(): void
    {
        $this->artisan('book:import', ['--prefetch-show' => true])
            ->expectsOutputToContain('no matching entries')
            ->assertExitCode(0);
    }

    public function testPrefetchClearRemovesOnlyThePathGiven(): void
    {
        $this->seedEntry('Book One', ['title' => 'one']);
        $this->seedEntry('Book Two', ['title' => 'two']);

        $this->artisan('book:import', ['path' => [$this->root . '/Book One'], '--prefetch-clear' => true])
            ->assertExitCode(0);

        $this->assertSame(
            [realpath($this->root . '/Book Two')],
            ImportLookupCacheEntry::pluck('path')->all()
        );
    }

    public function testPrefetchClearWithoutPathClearsEverythingWhenForced(): void
    {
        $this->seedEntry('Book One', ['title' => 'one']);
        $this->seedEntry('Book Two', ['title' => 'two']);

        $this->artisan('book:import', ['--prefetch-clear' => true, '--force' => true])->assertExitCode(0);

        $this->assertSame(0, ImportLookupCacheEntry::count());
    }

    public function testPrefetchClearDoesNotRemoveEntriesOutsideTheGivenFolder(): void
    {
        $this->seedEntry('Book One', ['title' => 'one']);
        File::makeDirectory($this->root . '/Book One Extra');
        $this->seedEntry('Book One Extra', ['title' => 'extra']);

        $this->artisan('book:import', ['path' => [$this->root . '/Book One'], '--prefetch-clear' => true])
            ->assertExitCode(0);

        $this->assertSame(
            [realpath($this->root . '/Book One Extra')],
            ImportLookupCacheEntry::pluck('path')->all()
        );
    }

    public function testPrefetchGenerateStoresLookupResultForEachBook(): void
    {
        $this->mock(ImportLookupRunner::class, function ($mock): void {
            $mock->shouldReceive('runWithContext')->once()->andReturn(['result' => ['title' => 'Generated', 'confidence' => 90], 'context' => ['tags' => ['title' => 'tag']]]);
        });
        $this->partialMock(BookImportService::class, function ($mock): void {
            $mock->shouldReceive('processSpecificPaths')->andReturnUsing(
                fn (array $paths): array => array_map(
                    static fn (string $path): array => ['name' => basename($path), 'path' => $path, 'files' => [], 'total_size' => 0],
                    $paths
                )
            );
        });

        $this->artisan('book:import', ['path' => [$this->root . '/Book One'], '--prefetch-generate' => true])
            ->assertExitCode(0);

        $this->assertSame(
            ['title' => 'Generated', 'confidence' => 90],
            app(ImportLookupCacheService::class)->get($this->root . '/Book One', $this->variant())
        );
    }

    public function testPrefetchGenerateRequiresAPath(): void
    {
        $this->artisan('book:import', ['--prefetch-generate' => true])->assertExitCode(1);
    }

    public function testApplyCachedLookupPreloadsTheImporterOnHit(): void
    {
        $this->seedEntry('Book One', ['title' => 'Cached', 'confidence' => 70]);
        $command = $this->boundCommand([]);

        $hit = $command->applyCachedLookupForTest(['path' => $this->root . '/Book One']);

        $this->assertTrue($hit);
        $this->assertSame(
            ['percent' => 100, 'stage' => BookImportService::LOOKUP_STAGE_FINALIZING, 'result' => ['title' => 'Cached', 'confidence' => 70]],
            $command->preloadedFor($this->root . '/Book One')
        );
    }

    public function testApplyCachedLookupPrimesTagMetadataSoTheFilesAreNotReadAgain(): void
    {
        app(ImportLookupCacheService::class)->put(
            $this->root . '/Book One',
            $this->variant(),
            ['title' => 'Cached'],
            ['tags' => ['title' => 'From tags', 'author' => 'Ann']]
        );
        $command = $this->boundCommand([]);
        $audiobook = ['path' => $this->root . '/Book One', 'files' => [$this->root . '/Book One/a.mp3']];

        $command->applyCachedLookupForTest($audiobook);

        $this->assertSame(['title' => 'From tags', 'author' => 'Ann'], $command->tagsFor($audiobook));
    }

    public function testApplyCachedLookupMissesWhenNoPrefetchGiven(): void
    {
        $this->seedEntry('Book One', ['title' => 'Cached']);
        $command = $this->boundCommand(['--no-prefetch' => true]);

        $this->assertFalse($command->applyCachedLookupForTest(['path' => $this->root . '/Book One']));
        $this->assertNull($command->preloadedFor($this->root . '/Book One'));
    }

    public function testFinishLookupPrefetchStopsWorkerRemovesPathsFileAndPurgesMissingEntries(): void
    {
        File::makeDirectory($this->root . '/Gone');
        $this->seedEntry('Book One', ['title' => 'keep']);
        $this->seedEntry('Gone', ['title' => 'drop']);
        File::deleteDirectory($this->root . '/Gone');
        $command = $this->boundCommand([]);
        $pathsFile = $this->root . '/paths.json';
        file_put_contents($pathsFile, '[]');
        $command->setPathsFile($pathsFile);

        $command->finishLookupPrefetchForTest();

        $this->assertFileDoesNotExist($pathsFile);
        $this->assertSame(
            [realpath($this->root . '/Book One')],
            ImportLookupCacheEntry::pluck('path')->all()
        );
    }

    public function testFinishLookupPrefetchKeepsCacheUntouchedWithNoPrefetch(): void
    {
        File::makeDirectory($this->root . '/Gone');
        $this->seedEntry('Gone', ['title' => 'drop']);
        File::deleteDirectory($this->root . '/Gone');
        $command = $this->boundCommand(['--no-prefetch' => true]);

        $command->finishLookupPrefetchForTest();

        $this->assertSame(1, ImportLookupCacheEntry::count());
    }

    public function testStartLookupPrefetchQueuesEveryBookAndStartsTheWorker(): void
    {
        $command = $this->boundCommand([]);
        $books = [
            ['path' => $this->root . '/Book One'],
            ['path' => $this->root . '/Book Two'],
        ];

        $command->startLookupPrefetchForTest($books);

        $pathsFile = $command->getPathsFile();
        $this->assertNotNull($pathsFile);
        $this->assertSame(array_column($books, 'path'), json_decode((string) file_get_contents($pathsFile), true));
        $this->assertSame(1, $command->prefetchStarts);
        $this->assertSame(
            [
                [realpath($this->root . '/Book One'), 'pending', getmypid()],
                [realpath($this->root . '/Book Two'), 'pending', getmypid()],
            ],
            ImportLookupCacheEntry::orderBy('path')->get()->map(fn ($e): array => [$e->path, $e->status, $e->owner_pid])->all()
        );
        @unlink($pathsFile);
    }

    public function testStartLookupPrefetchDoesNothingForDryRunNoPrefetchOrSingleBook(): void
    {
        $books = [['path' => $this->root . '/Book One'], ['path' => $this->root . '/Book Two']];

        foreach ([['--dry-run' => true], ['--no-prefetch' => true]] as $options) {
            $command = $this->boundCommand($options);
            $command->startLookupPrefetchForTest($books);
            $this->assertSame(0, $command->prefetchStarts);
        }

        $command = $this->boundCommand([]);
        $command->startLookupPrefetchForTest([$books[0]]);
        $this->assertSame(0, $command->prefetchStarts);
    }

    public function testApplyCachedLookupClaimsAPendingBookForTheForegroundSoTheWorkerSkipsIt(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $cache->prepareBatch([$this->root . '/Book One'], $this->variant(), 999999);
        $command = $this->boundCommand([]);

        $hit = $command->applyCachedLookupForTest(['path' => $this->root . '/Book One']);

        $this->assertFalse($hit);
        $this->assertSame('foreground', $cache->entry($this->root . '/Book One')->status);
        $this->assertFalse($cache->claimForWorker($this->root . '/Book One', $this->variant(), 4242));
    }

    public function testApplyCachedLookupWaitsForARunningPrefetchInsteadOfLookingUpTwice(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $path = $this->root . '/Book One';
        $cache->prepareBatch([$path], $this->variant(), getmypid());
        $this->assertTrue($cache->claimForWorker($path, $this->variant(), getmypid()));
        $command = $this->boundCommand([]);
        $command->onWait = fn () => $cache->put($path, $this->variant(), ['title' => 'From worker']);

        $hit = $command->applyCachedLookupForTest(['path' => $path]);

        $this->assertSame(1, $command->waits);
        $this->assertTrue($hit);
        $this->assertSame('From worker', $command->preloadedFor($path)['result']['title']);
    }

    public function testApplyCachedLookupFallsBackToInlineWhenTheWorkerDroppedTheBook(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $path = $this->root . '/Book One';
        $cache->prepareBatch([$path], $this->variant(), getmypid());
        $cache->claimForWorker($path, $this->variant(), getmypid());
        $command = $this->boundCommand([]);
        $command->onWait = fn () => $cache->forget($path); // worker failed

        $this->assertFalse($command->applyCachedLookupForTest(['path' => $path]));
        $this->assertNull($command->preloadedFor($path));
    }

    public function testApplyCachedLookupTakesOverABookWhoseWorkerDied(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $path = $this->root . '/Book One';
        $cache->prepareBatch([$path], $this->variant(), getmypid());
        $cache->claimForWorker($path, $this->variant(), 999999); // no such process
        $command = $this->boundCommand([]);

        $this->assertFalse($command->applyCachedLookupForTest(['path' => $path]));
        $this->assertSame(0, $command->waits);
        $this->assertSame('foreground', $cache->entry($path)->status);
    }

    public function testWaitForPrefetchedLookupRendersTheWorkersStoredProgress(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $path = $this->root . '/Book One';
        $cache->prepareBatch([$path], $this->variant(), getmypid());
        $cache->claimForWorker($path, $this->variant(), getmypid());
        $cache->reportProgress($path, 55, 'ai', 'Analyzing metadata with AI...');
        $command = $this->boundCommand([]);

        $line = $command->progressLineFor($cache->entry($path));

        $this->assertStringContainsString('55%', $line);
        $this->assertStringContainsString('Analyzing metadata with AI...', $line);
    }

    public function testFinishLookupPrefetchDropsRowsThisRunQueuedButNeverFinished(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $cache->prepareBatch([$this->root . '/Book One', $this->root . '/Book Two'], $this->variant(), getmypid());
        $cache->put($this->root . '/Book Two', $this->variant(), ['title' => 'done']);
        $command = $this->boundCommand([]);

        $command->finishLookupPrefetchForTest();

        $this->assertSame(
            [realpath($this->root . '/Book Two')],
            ImportLookupCacheEntry::pluck('path')->all()
        );
    }

    public function testNextBookPipelineIsSkippedWhileThePrefetchWorkerHasIt(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $path = $this->root . '/Book One';
        $cache->prepareBatch([$path], $this->variant(), getmypid());
        $cache->claimForWorker($path, $this->variant(), getmypid());
        $command = $this->boundCommand([]);

        $this->assertFalse($command->foregroundMayLookUpForTest($path));
    }

    public function testThePrefetchWorkerRunsWithOutputDisabledSoAnUnreadPipeCannotBlockIt(): void
    {
        $command = new class () extends ImportBooksFromDownloads {
            public function realProcess(string $pathsFile): \Symfony\Component\Process\Process
            {
                $this->input = new ArrayInput([], $this->getDefinition());

                return $this->createPrefetchProcess($pathsFile);
            }
        };

        $process = $command->realProcess('/tmp/paths.json');

        $this->assertTrue($process->isOutputDisabled());
        $this->assertNull($process->getTimeout());
    }

    public function testCommandsWithoutPrefetchOptionsStillWork(): void
    {
        $command = new class () extends ImportBooksFromDownloads {
            protected $signature = 'test:no-prefetch-options';

            public function active(): bool
            {
                $this->input = new ArrayInput([], $this->getDefinition());

                return $this->lookupCacheActive();
            }
        };

        $this->assertTrue($command->active());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function boundCommand(array $options): object
    {
        $command = new class () extends ImportBooksFromDownloads {
            public int $prefetchStarts = 0;

            public int $waits = 0;

            /** @var (callable(): mixed)|null */
            public $onWait = null;

            protected function waitForPrefetchedLookup(string $path): void
            {
                $this->waits++;
                if ($this->onWait !== null) {
                    ($this->onWait)();
                }
            }

            public function progressLineFor(\App\Models\Imports\ImportLookupCacheEntry $entry): string
            {
                return $this->gatheringProgressLine((int) $entry->percent, (string) $entry->message, 3, 0);
            }

            public function foregroundMayLookUpForTest(string $path): bool
            {
                return $this->foregroundMayLookUp($path);
            }

            public function markFinishedForTest(bool $finished = true): void
            {
                $this->prefetchFinished = $finished;
                $this->prefetchArmed = true;
            }

            public function tagsFor(array $audiobook): ?array
            {
                return $this->getImportService()->tagMetadataFor($audiobook);
            }

            public function preloadedFor(string $path): ?array
            {
                return $this->getImportService()->getPreloadedLookup($path);
            }

            public function setPathsFile(?string $file): void
            {
                $this->prefetchPathsFile = $file;
            }

            public function getPathsFile(): ?string
            {
                return $this->prefetchPathsFile;
            }

            public function applyCachedLookupForTest(array $audiobook): bool
            {
                return $this->applyCachedLookup($audiobook);
            }

            public function finishLookupPrefetchForTest(): void
            {
                $this->finishLookupPrefetch();
            }

            public function startLookupPrefetchForTest(array $books): void
            {
                $this->startLookupPrefetch($books);
            }

            protected function createPrefetchProcess(string $pathsFile): \Symfony\Component\Process\Process
            {
                $this->prefetchStarts++;

                return new \Symfony\Component\Process\Process([PHP_BINARY, '-r', 'exit(0);']);
            }
        };
        $command->setLaravel($this->app);
        $command->run(new ArrayInput(array_merge(['--prefetch-show' => true], $options), $command->getDefinition()), new BufferedOutput());

        // run() above executed handle() in show mode only to bind input; reset the one-shot state.
        $command->setPathsFile(null);
        $command->markFinishedForTest(false);
        $this->commands[] = $command;

        return $command;
    }
}
