<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\CrossDeviceFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CrossDeviceFileTest extends TestCase
{
    private string $root;

    private string $otherDeviceRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cross_device_' . uniqid();
        mkdir($this->root, 0775, true);

        if (is_dir('/dev/shm') && stat('/dev/shm')['dev'] !== stat($this->root)['dev']) {
            $this->otherDeviceRoot = '/dev/shm/cross_device_' . uniqid();
            mkdir($this->otherDeviceRoot, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        if ($this->otherDeviceRoot !== '') {
            File::deleteDirectory($this->otherDeviceRoot);
        }
        parent::tearDown();
    }

    public function testIsSameDeviceUsesNearestExistingAncestorOfMissingDestination(): void
    {
        file_put_contents($this->root . '/a.m4b', 'x');

        $this->assertTrue(CrossDeviceFile::isSameDevice($this->root . '/a.m4b', $this->root . '/missing/deeper/b.m4b'));
    }

    public function testIsSameDeviceIsFalseWhenSourceIsMissing(): void
    {
        $this->assertFalse(CrossDeviceFile::isSameDevice($this->root . '/nope', $this->root . '/b'));
    }

    public function testMoveRenamesWithinOneDevice(): void
    {
        file_put_contents($this->root . '/a.m4b', 'audio');
        $inode = fileinode($this->root . '/a.m4b');

        $this->assertTrue(CrossDeviceFile::move($this->root . '/a.m4b', $this->root . '/b.m4b'));

        $this->assertSame($inode, fileinode($this->root . '/b.m4b'));
        $this->assertFileDoesNotExist($this->root . '/a.m4b');
    }

    public function testMoveCopiesFileAcrossDevicesAndRemovesSource(): void
    {
        if ($this->otherDeviceRoot === '') {
            $this->markTestSkipped('No second device available for the cross-device check.');
        }
        $content = random_bytes(5000);
        file_put_contents($this->otherDeviceRoot . '/a.m4b', $content);

        $this->assertTrue(CrossDeviceFile::move($this->otherDeviceRoot . '/a.m4b', $this->root . '/out/b.m4b'));

        $this->assertSame($content, file_get_contents($this->root . '/out/b.m4b'));
        $this->assertFileDoesNotExist($this->otherDeviceRoot . '/a.m4b');
    }

    public function testMoveCopiesDirectoryTreeAcrossDevicesAndRemovesSource(): void
    {
        if ($this->otherDeviceRoot === '') {
            $this->markTestSkipped('No second device available for the cross-device check.');
        }
        mkdir($this->otherDeviceRoot . '/book/sub', 0775, true);
        file_put_contents($this->otherDeviceRoot . '/book/a.m4b', 'audio');
        file_put_contents($this->otherDeviceRoot . '/book/sub/cover.jpg', 'cover');

        $this->assertTrue(CrossDeviceFile::move($this->otherDeviceRoot . '/book', $this->root . '/moved'));

        $this->assertSame(
            ['a.m4b' => 'audio', 'sub/cover.jpg' => 'cover'],
            [
                'a.m4b' => file_get_contents($this->root . '/moved/a.m4b'),
                'sub/cover.jpg' => file_get_contents($this->root . '/moved/sub/cover.jpg'),
            ]
        );
        $this->assertDirectoryDoesNotExist($this->otherDeviceRoot . '/book');
    }

    public function testMoveReturnsFalseAndKeepsSourceWhenSourceIsMissing(): void
    {
        $this->assertFalse(CrossDeviceFile::move($this->root . '/missing.m4b', $this->root . '/b.m4b'));
    }

    public function testCopyFileLeavesSourceAndWritesIdenticalBytes(): void
    {
        $content = random_bytes(3 * 1024 * 1024 + 7);
        file_put_contents($this->root . '/a.bin', $content);

        CrossDeviceFile::copyFile($this->root . '/a.bin', $this->root . '/deep/b.bin');

        $this->assertSame($content, file_get_contents($this->root . '/deep/b.bin'));
        $this->assertSame($content, file_get_contents($this->root . '/a.bin'));
    }
}
