<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\SourceTrashService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SourceTrashServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/trash_svc_' . uniqid();
        File::makeDirectory($this->root . '/src/sub', 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function service(): object
    {
        return new class () extends SourceTrashService {
            public function move(string $s, string $d): bool
            {
                return $this->moveDirectory($s, $d);
            }

            public function moveF(string $s, string $d): bool
            {
                return $this->moveFile($s, $d);
            }

            protected function renamePath(string $source, string $destination): bool
            {
                return false; // simulate cross-filesystem rename failure
            }
        };
    }

    public function testMoveDirectoryFallsBackToStreamCopyAndRemovesSource(): void
    {
        $content = random_bytes(5000);
        file_put_contents($this->root . '/src/a.m4b', $content);
        file_put_contents($this->root . '/src/sub/b.jpg', 'cover');

        $this->assertTrue($this->service()->move($this->root . '/src', $this->root . '/dest/payload'));

        $this->assertSame($content, file_get_contents($this->root . '/dest/payload/a.m4b'));
        $this->assertSame('cover', file_get_contents($this->root . '/dest/payload/sub/b.jpg'));
        $this->assertDirectoryDoesNotExist($this->root . '/src');
    }

    public function testMoveFileFallsBackToStreamCopyAndRemovesSource(): void
    {
        $content = random_bytes(3000);
        file_put_contents($this->root . '/one.m4b', $content);

        $this->assertTrue($this->service()->moveF($this->root . '/one.m4b', $this->root . '/out/payload'));

        $this->assertSame($content, file_get_contents($this->root . '/out/payload'));
        $this->assertFileDoesNotExist($this->root . '/one.m4b');
    }

    private function realRenameService(bool $sameDevice): object
    {
        return new class ($sameDevice) extends SourceTrashService {
            public function __construct(private bool $sameDevice)
            {
            }

            public function moveF(string $s, string $d): bool
            {
                return $this->moveFile($s, $d);
            }

            protected function isSameDevice(string $source, string $destination): bool
            {
                return $this->sameDevice;
            }
        };
    }

    public function testMoveFileRenamesWhenSourceAndDestinationShareADevice(): void
    {
        file_put_contents($this->root . '/one.m4b', 'audio');
        $inode = fileinode($this->root . '/one.m4b');

        $this->assertTrue($this->realRenameService(true)->moveF($this->root . '/one.m4b', $this->root . '/out/payload'));

        $this->assertSame($inode, fileinode($this->root . '/out/payload'));
    }

    public function testMoveFileNeverCallsRenameAcrossDevices(): void
    {
        file_put_contents($this->root . '/one.m4b', 'audio');
        $inode = fileinode($this->root . '/one.m4b');

        $this->assertTrue($this->realRenameService(false)->moveF($this->root . '/one.m4b', $this->root . '/out/payload'));

        $this->assertNotSame($inode, fileinode($this->root . '/out/payload'));
        $this->assertSame('audio', file_get_contents($this->root . '/out/payload'));
        $this->assertFileDoesNotExist($this->root . '/one.m4b');
    }
}
