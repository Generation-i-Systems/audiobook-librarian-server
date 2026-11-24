<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\BookImportService;
use Tests\TestCase;

class BookImportServiceLookupProgressTest extends TestCase
{
    private BookImportService $importService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importService = app(BookImportService::class);
    }

    public function testLookupStagePercentagesReflectHistoricalWeights(): void
    {
        $stages = BookImportService::LOOKUP_STAGE_PERCENTAGES;

        $this->assertArrayHasKey(BookImportService::LOOKUP_STAGE_TAGS, $stages);
        $this->assertArrayHasKey(BookImportService::LOOKUP_STAGE_AI, $stages);
        $this->assertArrayHasKey(BookImportService::LOOKUP_STAGE_ENRICHMENT, $stages);
        $this->assertArrayHasKey(BookImportService::LOOKUP_STAGE_SERIES_DUPLICATES, $stages);
        $this->assertArrayHasKey(BookImportService::LOOKUP_STAGE_FINALIZING, $stages);

        $this->assertSame(10, $stages[BookImportService::LOOKUP_STAGE_TAGS]);
        $this->assertSame(55, $stages[BookImportService::LOOKUP_STAGE_AI]);
        $this->assertSame(80, $stages[BookImportService::LOOKUP_STAGE_ENRICHMENT]);
        $this->assertSame(90, $stages[BookImportService::LOOKUP_STAGE_SERIES_DUPLICATES]);
        $this->assertSame(100, $stages[BookImportService::LOOKUP_STAGE_FINALIZING]);
    }

    public function testOnCopyStartCallbackFiresWhenCopyBegins(): void
    {
        $callbackFired = false;
        $capturedBook = null;

        $this->importService->setOnCopyStartCallback(function (array $audiobook) use (&$callbackFired, &$capturedBook) {
            $callbackFired = true;
            $capturedBook = $audiobook;
        });

        $testAudiobook = [
            'name' => 'The Dresden Files 04 - Death Masks',
            'path' => '/media/downloads/Death Masks',
            'files' => ['/media/downloads/Death Masks/Death Masks.m4b'],
            'total_size' => 648000000,
        ];

        $this->importService->triggerCopyStart($testAudiobook);

        $this->assertTrue($callbackFired);
        $this->assertSame($testAudiobook, $capturedBook);
    }

    public function testPreloadedLookupCanBeStoredAndRetrieved(): void
    {
        $path = '/media/downloads/Book Two';
        $this->assertNull($this->importService->getPreloadedLookup($path));

        $preloaded = [
            'title' => 'Book Two',
            'author' => ['Jim Butcher'],
            'stage' => BookImportService::LOOKUP_STAGE_FINALIZING,
            'percent' => 100,
        ];

        $this->importService->setPreloadedLookup($path, $preloaded);
        $this->assertSame($preloaded, $this->importService->getPreloadedLookup($path));
    }

    public function testLookupBookMetadataCallsProgressCallbackWithProgressiveStages(): void
    {
        $testAudiobook = [
            'name' => 'Test Book',
            'path' => '/media/downloads/Test Book',
            'files' => [],
            'total_size' => 0,
        ];

        $stagesCalled = [];
        $percentagesCalled = [];

        $progressCallback = function (string $stage, int $percent, string $message) use (&$stagesCalled, &$percentagesCalled) {
            $stagesCalled[] = $stage;
            $percentagesCalled[] = $percent;
        };

        $result = $this->importService->lookupBookMetadata(
            $testAudiobook,
            null,
            $progressCallback,
            ['skip_enrichment' => true, 'mock_ai' => true]
        );

        $this->assertNotEmpty($stagesCalled);
        $this->assertContains(BookImportService::LOOKUP_STAGE_TAGS, $stagesCalled);
        $this->assertContains(BookImportService::LOOKUP_STAGE_AI, $stagesCalled);
        $this->assertContains(10, $percentagesCalled);
        $this->assertContains(55, $percentagesCalled);
    }

    public function testLookupBookMetadataStartsAboveZeroWhenPartiallyPreloaded(): void
    {
        $testAudiobook = [
            'name' => 'Test Book',
            'path' => '/media/downloads/Test Book',
            'files' => [],
            'total_size' => 0,
        ];

        $this->importService->setPreloadedLookup($testAudiobook['path'], [
            'stage' => BookImportService::LOOKUP_STAGE_AI,
            'percent' => 55,
            'ai_metadata' => [
                'title' => 'Preloaded Title',
                'author' => ['Preloaded Author'],
                'confidence' => 85,
            ],
        ]);

        $percentagesCalled = [];
        $progressCallback = function (string $stage, int $percent, string $message) use (&$percentagesCalled) {
            $percentagesCalled[] = $percent;
        };

        $result = $this->importService->lookupBookMetadata(
            $testAudiobook,
            null,
            $progressCallback,
            ['skip_enrichment' => true]
        );

        $this->assertNotEmpty($percentagesCalled);
        // The first reported percentage should be at or above 55% (no 0% or 10% progress bar shown)
        $this->assertGreaterThanOrEqual(55, $percentagesCalled[0]);
    }
}
