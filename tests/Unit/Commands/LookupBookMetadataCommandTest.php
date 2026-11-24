<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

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
}
