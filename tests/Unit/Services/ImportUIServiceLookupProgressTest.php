<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\ImportUIService;
use Tests\TestCase;

class ImportUIServiceLookupProgressTest extends TestCase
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

    public function testUpdateLookupProgressSetsActiveLookupProgress(): void
    {
        $this->ui->initialize(100, 40);

        $this->assertNull($this->ui->getActiveLookupProgress());

        $this->ui->updateLookupProgress('Analyzing metadata with AI...', 55);

        $active = $this->ui->getActiveLookupProgress();
        $this->assertNotNull($active);
        $this->assertEquals('Analyzing metadata with AI...', $active['step']);
        $this->assertEquals(55, $active['percent']);
    }

    public function testClearLookupProgressResetsActiveProgress(): void
    {
        $this->ui->initialize(100, 40);

        $this->ui->updateLookupProgress('Enriching with external metadata...', 80);
        $this->assertNotNull($this->ui->getActiveLookupProgress());

        $this->ui->clearLookupProgress();
        $this->assertNull($this->ui->getActiveLookupProgress());
    }

    public function testDrawProgressRendersOverallProgressOnly(): void
    {
        $this->ui->initialize(100, 40);

        $mockScreen = $this->createMock(\SoloTerm\Screen\Screen::class);
        $writtenText = '';
        $mockScreen->method('write')->willReturnCallback(function (string $text) use (&$writtenText, $mockScreen) {
            $writtenText .= $text;
            return $mockScreen;
        });

        $reflection = new \ReflectionClass(ImportUIService::class);
        $screenProp = $reflection->getProperty('screen');
        $screenProp->setAccessible(true);
        $screenProp->setValue($this->ui, $mockScreen);

        $method = $reflection->getMethod('drawProgress');
        $method->setAccessible(true);

        $this->ui->updateProgress(1, 2);
        $this->ui->updateLookupProgress('Analyzing metadata with AI...', 55);
        $this->ui->updateFileProgress('chapter01.mp3', 500, 1000);

        $writtenText = '';
        $method->invoke($this->ui);

        // Top line must ONLY show overall progress
        $this->assertStringContainsString('Progress:', $writtenText);
        $this->assertStringContainsString('50%', $writtenText);
        $this->assertStringContainsString('(1/2)', $writtenText);
        $this->assertStringNotContainsString('Copying chapter01.mp3', $writtenText);
        $this->assertStringNotContainsString('Looking up info:', $writtenText);
    }

    public function testLogMessageWithLookupPatternUpdatesProgressAndReplacesLog(): void
    {
        $this->ui->initialize(100, 40);

        $this->ui->logMessage('🔍 Looking up metadata: [███████████░░░░░░░░] 55% Analyzing metadata with AI...');

        $active = $this->ui->getActiveLookupProgress();
        $this->assertNotNull($active);
        $this->assertEquals(55, $active['percent']);
        $this->assertStringContainsString('Analyzing metadata with AI...', $active['step']);

        // Log a subsequent update
        $this->ui->logMessage('🔍 Looking up metadata: [████████████████░░░░] 80% Enriching with external data...');

        $active = $this->ui->getActiveLookupProgress();
        $this->assertEquals(80, $active['percent']);
        $this->assertStringContainsString('Enriching with external data...', $active['step']);

        // Check that in-progress lookup log lines were replaced in place
        $logs = $this->getLogs();
        $lookupLogs = array_filter($logs, fn ($msg) => str_contains($msg, 'Looking up metadata:'));
        $this->assertCount(1, $lookupLogs);
    }

    public function testPlainModeOutputsCarriageReturnForLookupProgress(): void
    {
        $this->ui->setPlainMode(true);

        ob_start();
        $this->ui->logMessage('🔍 Looking up metadata: [███████████░░░░░░░░] 55% Analyzing metadata with AI...');
        $this->ui->logMessage('🔍 Looking up metadata: [████████████████░░░░] 80% Enriching with external data...');
        $this->ui->logMessage('✅ Metadata lookup complete: [████████████████████] 100%');
        $output = ob_get_clean();

        $this->assertStringStartsWith("\r🔍 Looking up metadata: [███████████░░░░░░░░] 55%", $output);
        $this->assertStringContainsString("\r🔍 Looking up metadata: [████████████████░░░░] 80%", $output);
        $this->assertStringEndsWith(PHP_EOL, $output);
    }

    public function testColoredGatheringProgressLineReplacesInActivityLog(): void
    {
        $this->ui->initialize(100, 40);

        $line1 = "\e[1;35m🔍 Gathering data\e[0m: [\e[1;36m███████████\e[1;35m░░░░░░░░] \e[1;33m55%\e[0m \e[1;37mAnalyzing metadata with AI...\e[0m";
        $line2 = "\e[1;35m🔍 Gathering data\e[0m: [\e[1;36m████████████████\e[1;35m░░░░] \e[1;33m80%\e[0m \e[1;37mEnriching with external metadata...\e[0m";
        $line3 = "\e[1;32m✅ Data gathering complete: [\e[32m████████████████████\e[1;32m] 100%\e[0m";

        $this->ui->logMessage($line1);
        $this->ui->logMessage($line2);
        $this->ui->logMessage($line3);

        $logs = $this->getLogs();
        $gatheringLogs = array_filter($logs, fn ($msg) => str_contains($msg, 'Gathering data') || str_contains($msg, 'Data gathering complete'));
        $this->assertCount(1, $gatheringLogs);
        $this->assertStringContainsString('Data gathering complete', end($gatheringLogs));
    }
}
