<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\ImportUIService;
use Tests\TestCase;

class ImportUIServiceFileProgressTest extends TestCase
{
    private ImportUIService $ui;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ui = new ImportUIService();
    }

    private function getLogs(): array
    {
        $reflection = new \ReflectionClass(ImportUIService::class);
        $property = $reflection->getProperty('logs');
        $property->setAccessible(true);
        return $property->getValue($this->ui);
    }

    public function testLogMessageReplacesActiveCopyProgressLineInsteadOfFlooding(): void
    {
        $this->ui->initialize(120, 40);

        $this->ui->logMessage('Processing: Death Masks');
        $this->ui->logMessage('📋 Copying Death Masks.m4b: [████░░░░░░░░░░░░░░░░] 20% (123.0 MB / 618.1 MB)');
        $this->ui->logMessage('📋 Copying Death Masks.m4b: [████████░░░░░░░░░░░░] 40% (247.0 MB / 618.1 MB)');
        $this->ui->logMessage('📋 Copying Death Masks.m4b: [████████████░░░░░░░░] 60% (370.0 MB / 618.1 MB)');

        $logs = $this->getLogs();
        $this->assertCount(2, $logs, 'Multiple progress updates for the same file should replace the active log line rather than flooding the log buffer.');
        $this->assertSame('Processing: Death Masks', $logs[0]);
        $this->assertStringContainsString('60%', $logs[1]);

        // When copy finishes
        $this->ui->logMessage('✓ Copied Death Masks.m4b: [████████████████████] 100% (618.1 MB / 618.1 MB)');
        $logs = $this->getLogs();
        $this->assertCount(2, $logs);
        $this->assertStringContainsString('✓ Copied Death Masks.m4b:', $logs[1]);
    }

    public function testActiveFileProgressTracksCopyStateAndResetsOnCompletion(): void
    {
        $this->ui->initialize(120, 40);
        $this->assertNull($this->ui->getActiveFileProgress());

        // In progress
        $this->ui->logMessage('📋 Copying Death Masks.m4b: [██████████░░░░░░░░░░] 50% (309.0 MB / 618.1 MB)');
        $active = $this->ui->getActiveFileProgress();
        $this->assertNotNull($active);
        $this->assertSame('Death Masks.m4b', $active['filename']);
        $this->assertSame(50, $active['percent']);
        $this->assertSame('309.0 MB', $active['copied']);
        $this->assertSame('618.1 MB', $active['total']);

        // When finished
        $this->ui->logMessage('✓ Copied Death Masks.m4b: [████████████████████] 100% (618.1 MB / 618.1 MB)');
        $this->assertNull($this->ui->getActiveFileProgress());
    }

    public function testPlainModeOutputsCarriageReturnForCopyProgress(): void
    {
        $this->ui->setPlainMode(true);

        ob_start();
        $this->ui->logMessage('📋 Copying Death Masks.m4b: [██████████░░░░░░░░░░] 50% (309.0 MB / 618.1 MB)');
        $this->ui->logMessage('✓ Copied Death Masks.m4b: [████████████████████] 100% (618.1 MB / 618.1 MB)');
        $output = ob_get_clean();

        $this->assertStringStartsWith("\r📋 Copying Death Masks.m4b:", $output);
        $this->assertStringContainsString("\r✓ Copied Death Masks.m4b:", $output);
        $this->assertStringEndsWith(PHP_EOL, $output);
    }
}
