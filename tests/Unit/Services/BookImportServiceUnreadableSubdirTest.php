<?php

namespace Tests\Unit\Services;

use App\Services\BookImportService;
use App\Services\GenreMappingService;
use App\Services\SourceTrashService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookImportServiceUnreadableSubdirTest extends TestCase
{
    use RefreshDatabase;

    #[\PHPUnit\Framework\Attributes\Test]
    public function unreadableSubdirectoryIsSkippedInsteadOfAbortingTheScan(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read any directory');
        }

        $root = sys_get_temp_dir() . '/unreadable_sub_' . uniqid();
        $locked = $root . '/locked';
        mkdir($locked, 0777, true);
        $book = $root . '/book.m4b';
        file_put_contents($book, str_repeat('a', 11 * 1024 * 1024));
        file_put_contents($locked . '/x.m4b', 'x');
        chmod($locked, 0000);

        try {
            $service = new BookImportService(
                $this->app->make(GenreMappingService::class),
                $this->app->make(SourceTrashService::class)
            );
            $result = $service->processAudiobookDirectory($root);

            $this->assertNotNull($result);
            $this->assertSame([$book], $result['files']);
        } finally {
            chmod($locked, 0755);
            @unlink($locked . '/x.m4b');
            @rmdir($locked);
            @unlink($book);
            @rmdir($root);
        }
    }
}
