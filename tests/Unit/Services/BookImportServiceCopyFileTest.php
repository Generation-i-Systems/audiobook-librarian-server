<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\BookImportService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BookImportServiceCopyFileTest extends TestCase
{
    private BookImportService $service;
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(BookImportService::class);
        $this->tempDir = sys_get_temp_dir() . '/copy_file_test_' . uniqid('', true);
        File::makeDirectory($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function testCopyFileCopiesFileContentsAccurately(): void
    {
        $source = $this->tempDir . '/source.bin';
        $target = $this->tempDir . '/target.bin';
        $content = str_repeat('ABCDEF1234567890', 10000); // 160KB
        file_put_contents($source, $content);

        $result = $this->service->copyFile($source, $target);

        $this->assertTrue($result);
        $this->assertFileExists($target);
        $this->assertSame(filesize($source), filesize($target));
        $this->assertSame(hash_file('sha256', $source), hash_file('sha256', $target));
    }

    public function testCopyFileCreatesTargetDirectoryIfMissing(): void
    {
        $source = $this->tempDir . '/source.txt';
        $target = $this->tempDir . '/nested/dir/structure/target.txt';
        file_put_contents($source, 'test payload');

        $result = $this->service->copyFile($source, $target);

        $this->assertTrue($result);
        $this->assertFileExists($target);
        $this->assertSame('test payload', file_get_contents($target));
    }

    public function testCopyFileCallsProgressCallback(): void
    {
        $source = $this->tempDir . '/large_source.bin';
        $target = $this->tempDir . '/large_target.bin';
        // 5MB content
        $chunk = str_repeat('X', 1024 * 1024);
        $fp = fopen($source, 'wb');
        for ($i = 0; $i < 5; $i++) {
            fwrite($fp, $chunk);
        }
        fclose($fp);

        $progressCalls = [];
        $result = $this->service->copyFile($source, $target, function (int $copied, int $total) use (&$progressCalls) {
            $progressCalls[] = [$copied, $total];
        });

        $this->assertTrue($result);
        $this->assertNotEmpty($progressCalls);
        $lastCall = end($progressCalls);
        $this->assertSame(filesize($source), $lastCall[0]);
        $this->assertSame(filesize($source), $lastCall[1]);
    }

    public function testCopyFileThrowsOnMissingSource(): void
    {
        $source = $this->tempDir . '/nonexistent.txt';
        $target = $this->tempDir . '/target.txt';

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Source file does not exist');

        $this->service->copyFile($source, $target);
    }

    public function testAreOnSameFileSystemHandlesNonExistentTargetDirectory(): void
    {
        $source = $this->tempDir . '/source.txt';
        file_put_contents($source, 'hello');
        $targetDir = $this->tempDir . '/does/not/exist/yet/subfolder';

        $this->assertTrue($this->service->areOnSameFileSystem($source, $targetDir));
    }

    public function testCreateCopyProgressCallbackGeneratesProgressBar(): void
    {
        $reflection = new \ReflectionClass(BookImportService::class);
        $method = $reflection->getMethod('createCopyProgressCallback');
        $method->setAccessible(true);

        $messages = [];
        // The importer colours these lines with ANSI codes; the wording is what is under test.
        $callback = $method->invoke($this->service, 'Death Masks.m4b', function (string $msg) use (&$messages) {
            $messages[] = (string) preg_replace('/\e\[[0-9;]*m/', '', $msg);
        });

        $this->assertIsCallable($callback);

        // 50% through 100MB
        $callback(50 * 1024 * 1024, 100 * 1024 * 1024);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('📋 Copying Death Masks.m4b:', $messages[0]);
        $this->assertStringContainsString('50%', $messages[0]);
        $this->assertMatchesRegularExpression('/\[[█░]+\]/', $messages[0]);
        $this->assertStringContainsString('50 MB / 100 MB', $messages[0]);

        // 100% completion
        $callback(100 * 1024 * 1024, 100 * 1024 * 1024);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('✓ Copied Death Masks.m4b:', $messages[1]);
        $this->assertStringContainsString('100%', $messages[1]);
        $this->assertStringContainsString('████████████████████', $messages[1]);
    }
}
