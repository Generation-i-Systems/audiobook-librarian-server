<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\AIBookProcessor;
use App\Services\BookImportService;
use Mockery;
use Tests\TestCase;

class BookImportServiceTagMemoTest extends TestCase
{
    private function audiobook(string $name = 'a'): array
    {
        return ['name' => $name, 'path' => '/x/' . $name, 'files' => ['/x/' . $name . '/1.m4b']];
    }

    public function testRepeatedExtractionForTheSameFilesReadsThemOnce(): void
    {
        $ai = Mockery::mock(AIBookProcessor::class);
        $ai->shouldReceive('extractFileTags')->once()->andReturn(['title' => 'T', 'artist' => 'Ann']);
        $service = app(BookImportService::class);

        $first = $service->extractTagMetadataFromAudiobook($this->audiobook(), $ai);
        $second = $service->extractTagMetadataFromAudiobook($this->audiobook(), $ai);

        $this->assertSame($first, $second);
        $this->assertNotEmpty($first);
    }

    public function testDifferentFilesAreExtractedSeparately(): void
    {
        $ai = Mockery::mock(AIBookProcessor::class);
        $ai->shouldReceive('extractFileTags')->twice()->andReturn(['title' => 'T']);
        $service = app(BookImportService::class);

        $service->extractTagMetadataFromAudiobook($this->audiobook('a'), $ai);
        $service->extractTagMetadataFromAudiobook($this->audiobook('b'), $ai);
    }

    public function testPrimedTagMetadataIsUsedWithoutReadingTheFiles(): void
    {
        $ai = Mockery::mock(AIBookProcessor::class);
        $ai->shouldNotReceive('extractFileTags');
        $service = app(BookImportService::class);
        $tags = ['title' => 'Primed', 'author' => 'Ann'];

        $service->primeTagMetadata($this->audiobook(), $tags);

        $this->assertSame($tags, $service->extractTagMetadataFromAudiobook($this->audiobook(), $ai));
        $this->assertSame($tags, $service->tagMetadataFor($this->audiobook()));
    }

    public function testTagMetadataForIsNullUntilExtracted(): void
    {
        $this->assertNull(app(BookImportService::class)->tagMetadataFor($this->audiobook('never')));
    }
}
