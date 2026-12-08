<?php

declare(strict_types=1);

namespace Tests\Unit\Services\BookFileRescan;

use App\Services\BookFileRescan\ZeroRunScanner;
use PHPUnit\Framework\TestCase;

class ZeroRunScannerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/zero-run-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testCleanFileHasNoProblem(): void
    {
        file_put_contents($this->dir . '/a.mp3', random_bytes(1_500_000));

        $this->assertNull((new ZeroRunScanner())->inspect($this->dir . '/a.mp3'));
    }

    public function testLongZeroRunInTheMiddleIsFlagged(): void
    {
        file_put_contents($this->dir . '/b.mp3', random_bytes(300_000) . str_repeat("\0", 1_200_000) . random_bytes(300_000));

        $reason = (new ZeroRunScanner())->inspect($this->dir . '/b.mp3');

        $this->assertNotNull($reason);
        $this->assertStringContainsString('zero', $reason);
    }

    public function testTrailingZeroRunIsFlagged(): void
    {
        file_put_contents($this->dir . '/c.m4b', random_bytes(500_000) . str_repeat("\0", 1_000_000));

        $this->assertNotNull((new ZeroRunScanner())->inspect($this->dir . '/c.m4b'));
    }

    public function testShortZeroPaddingIsAllowed(): void
    {
        file_put_contents($this->dir . '/d.mp3', random_bytes(500_000) . str_repeat("\0", 100_000) . random_bytes(500_000));

        $this->assertNull((new ZeroRunScanner())->inspect($this->dir . '/d.mp3'));
    }

    public function testEmptyFileIsFlagged(): void
    {
        file_put_contents($this->dir . '/e.mp3', '');

        $this->assertSame('empty file', (new ZeroRunScanner())->inspect($this->dir . '/e.mp3'));
    }

    public function testUnreadableFileIsFlagged(): void
    {
        $this->assertSame('unreadable file', (new ZeroRunScanner())->inspect($this->dir . '/missing.mp3'));
    }
}
