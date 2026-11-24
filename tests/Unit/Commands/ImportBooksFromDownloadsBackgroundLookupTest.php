<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use App\Console\Commands\ImportBooksFromDownloads;
use App\Services\BookImportService;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ImportBooksFromDownloadsBackgroundLookupTest extends TestCase
{
    public function testHandleCopyStartTriggersBackgroundLookupForNextBook(): void
    {
        $command = new class () extends ImportBooksFromDownloads {
            public bool $backgroundProcessStarted = false;
            public ?array $audiobookStarted = null;

            public function testSetAudiobooks(array $audiobooks, int $index): void
            {
                $this->currentAudiobooks = $audiobooks;
                $this->currentIndex = $index;
            }

            public function startNextBookLookupInBackground(?array $nextAudiobook): void
            {
                if ($nextAudiobook !== null) {
                    $this->backgroundProcessStarted = true;
                    $this->audiobookStarted = $nextAudiobook;
                }
            }

            public function triggerCopyStartForTest(): void
            {
                $this->handleCopyStart();
            }
        };

        $book1 = [
            'name' => 'Book 1',
            'path' => '/media/downloads/Book 1',
            'files' => ['/media/downloads/Book 1/1.mp3'],
            'total_size' => 1000,
        ];
        $book2 = [
            'name' => 'Book 2',
            'path' => '/media/downloads/Book 2',
            'files' => ['/media/downloads/Book 2/2.mp3'],
            'total_size' => 2000,
        ];

        $command->testSetAudiobooks([$book1, $book2], 0);
        $command->triggerCopyStartForTest();

        $this->assertTrue($command->backgroundProcessStarted);
        $this->assertSame($book2, $command->audiobookStarted);
    }

    public function testResolveNextBookLookupUsesPreloadedDataWhenAvailable(): void
    {
        $command = new class () extends ImportBooksFromDownloads {
            public ?Process $testProcess = null;

            public function setTestProcess(?Process $process, string $path): void
            {
                $this->pendingNextBookLookupProcess = $process;
                $this->pendingNextBookLookupPath = $path;
            }

            public function callResolveNextBookLookup(array $audiobook): ?array
            {
                return $this->resolveNextBookLookup($audiobook);
            }
        };

        $book2 = [
            'name' => 'Book 2',
            'path' => '/media/downloads/Book 2',
            'files' => ['/media/downloads/Book 2/2.mp3'],
            'total_size' => 2000,
        ];

        $mockProcess = $this->createMock(Process::class);
        $mockProcess->method('isRunning')->willReturn(false);
        $mockProcess->method('isSuccessful')->willReturn(true);
        $mockProcess->method('getOutput')->willReturn(json_encode([
            'stage' => BookImportService::LOOKUP_STAGE_FINALIZING,
            'percent' => 100,
            'result' => [
                'title' => 'Book 2 Title',
                'author' => ['Author 2'],
                'confidence' => 90,
            ],
        ]));

        $command->setTestProcess($mockProcess, $book2['path']);
        $result = $command->callResolveNextBookLookup($book2);

        $this->assertNotNull($result);
        $this->assertSame('Book 2 Title', $result['title']);
        $this->assertSame(100, $result['percent']);
    }

    public function testResolveNextBookLookupExtractsPartialProgressWhenProcessStillRunning(): void
    {
        $command = new class () extends ImportBooksFromDownloads {
            public function setTestProcess(?Process $process, string $path): void
            {
                $this->pendingNextBookLookupProcess = $process;
                $this->pendingNextBookLookupPath = $path;
            }

            public function callResolveNextBookLookup(array $audiobook, bool $waitIfRunning = false): ?array
            {
                return $this->resolveNextBookLookup($audiobook, $waitIfRunning);
            }
        };

        $book2 = [
            'name' => 'Book 2',
            'path' => '/media/downloads/Book 2',
            'files' => ['/media/downloads/Book 2/2.mp3'],
            'total_size' => 2000,
        ];

        $output = json_encode(['stage' => BookImportService::LOOKUP_STAGE_TAGS, 'percent' => 10, 'message' => 'Tags read']) . "\n" .
                  json_encode(['stage' => BookImportService::LOOKUP_STAGE_AI, 'percent' => 55, 'message' => 'AI analyzed', 'ai_metadata' => ['title' => 'AI Title']]) . "\n";

        $mockProcess = $this->createMock(Process::class);
        $mockProcess->method('isRunning')->willReturn(true);
        $mockProcess->method('getOutput')->willReturn($output);

        $command->setTestProcess($mockProcess, $book2['path']);
        $result = $command->callResolveNextBookLookup($book2, false);

        $this->assertNotNull($result);
        $this->assertSame(55, $result['percent']);
        $this->assertSame(BookImportService::LOOKUP_STAGE_AI, $result['stage']);
    }

    public function testResolveNextBookLookupStreamsProgressWhileRunningUntilFinished(): void
    {
        $command = new class () extends ImportBooksFromDownloads {
            public function setTestProcess(?Process $process, string $path): void
            {
                $this->pendingNextBookLookupProcess = $process;
                $this->pendingNextBookLookupPath = $path;
            }

            public function callResolveNextBookLookup(array $audiobook, bool $waitIfRunning = true): ?array
            {
                return $this->resolveNextBookLookup($audiobook, $waitIfRunning);
            }
        };

        $book2 = [
            'name' => 'Book 2',
            'path' => '/media/downloads/Book 2',
            'files' => ['/media/downloads/Book 2/2.mp3'],
            'total_size' => 2000,
        ];

        $mockProcess = $this->createMock(Process::class);
        // First call true, then false to simulate finishing after 1 iteration
        $mockProcess->method('isRunning')->willReturnOnConsecutiveCalls(true, false, false);
        $mockProcess->method('isSuccessful')->willReturn(true);
        $mockProcess->method('getIncrementalOutput')->willReturn(
            json_encode(['stage' => BookImportService::LOOKUP_STAGE_AI, 'percent' => 55, 'message' => 'AI analyzing...']) . "\n"
        );
        $mockProcess->method('getOutput')->willReturn(
            json_encode([
                'stage' => BookImportService::LOOKUP_STAGE_FINALIZING,
                'percent' => 100,
                'result' => ['title' => 'Resolved Title'],
            ])
        );

        $command->setTestProcess($mockProcess, $book2['path']);
        $result = $command->callResolveNextBookLookup($book2, true);

        $this->assertNotNull($result);
        $this->assertSame(100, $result['percent']);
        $this->assertSame('Resolved Title', $result['title']);
    }
}
