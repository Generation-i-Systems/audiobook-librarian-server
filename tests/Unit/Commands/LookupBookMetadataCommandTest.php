<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use App\Services\BookImportService;
use Tests\TestCase;

class LookupBookMetadataCommandTest extends TestCase
{
    public function testLookupBookMetadataCommandOutputsJsonStages(): void
    {
        $tempDir = sys_get_temp_dir() . '/lookup_test_' . uniqid();
        mkdir($tempDir, 0777, true);
        touch($tempDir . '/track1.mp3');

        try {
            $exitCode = $this->artisan('book:lookup', [
                'path' => $tempDir,
                '--skip-enrichment' => true,
                '--no-ai' => true,
            ])->run();

            $this->assertSame(0, $exitCode);
        } finally {
            @unlink($tempDir . '/track1.mp3');
            @rmdir($tempDir);
        }
    }

    public function testSingleFilePathIsLookedUpWithThatFileInItsFileList(): void
    {
        $file = sys_get_temp_dir() . '/lookup_single_' . uniqid() . '.m4b';
        touch($file);
        $captured = null;

        $this->partialMock(BookImportService::class, function ($mock) use (&$captured): void {
            $mock->shouldReceive('lookupBookMetadata')->once()->andReturnUsing(
                function (array $audiobook) use (&$captured): array {
                    $captured = $audiobook;

                    return ['title' => 'x'];
                }
            );
        });

        try {
            $exitCode = $this->artisan('book:lookup', ['path' => $file, '--skip-enrichment' => true, '--no-ai' => true])->run();

            $this->assertSame(0, $exitCode);
            $this->assertSame([$file], $captured['files']);
            $this->assertSame($file, $captured['path']);
        } finally {
            @unlink($file);
        }
    }
}
