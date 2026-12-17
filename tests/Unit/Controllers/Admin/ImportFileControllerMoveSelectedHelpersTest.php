<?php

namespace Tests\Unit\Controllers\Admin;

use App\Contracts\DocumentStoreServiceInterface;
use App\Http\Controllers\Admin\ImportFileController;
use App\Services\BookImportService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ImportFileControllerMoveSelectedHelpersTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function normalizeSourcePathForMoveSelectedUnwrapsSingleRootDirectory(): void
    {
        $controller = new ImportFileControllerMoveSelectedHelpersTestDouble(
            $this->createStub(DocumentStoreServiceInterface::class),
            $this->createStub(BookImportService::class)
        );

        File::shouldReceive('isDirectory')->with('/src')->andReturn(true);
        File::shouldReceive('files')->with('/src')->andReturn([]);
        File::shouldReceive('directories')->with('/src')->andReturn(['/src/01 Title']);

        File::shouldReceive('isDirectory')->with('/src/01 Title')->andReturn(true);
        File::shouldReceive('files')->with('/src/01 Title')->andReturn(['/src/01 Title/book.m4b']);
        File::shouldReceive('directories')->with('/src/01 Title')->andReturn([]);

        $result = $controller->exposeNormalizeSourcePathForMoveSelected('/src');
        $this->assertSame('/src/01 Title', $result);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function moveDirectoryContentsToTargetMovesFilesIntoDestWithoutNesting(): void
    {
        $root = sys_get_temp_dir() . '/import_file_move_' . uniqid();
        File::makeDirectory($root . '/src/a', 0775, true);
        File::makeDirectory($root . '/dest', 0775, true);
        file_put_contents($root . '/src/a/book.m4b', 'audio');
        file_put_contents($root . '/src/cover.jpg', 'cover');

        $controller = new ImportFileControllerMoveSelectedHelpersTestDouble(
            $this->createStub(DocumentStoreServiceInterface::class),
            $this->createStub(BookImportService::class)
        );

        $controller->exposeMoveDirectoryContentsToTarget($root . '/src', $root . '/dest');

        $moved = [
            'a/book.m4b' => file_get_contents($root . '/dest/a/book.m4b'),
            'cover.jpg' => file_get_contents($root . '/dest/cover.jpg'),
            'sourceRemoved' => !is_dir($root . '/src'),
        ];
        File::deleteDirectory($root);

        $this->assertSame(['a/book.m4b' => 'audio', 'cover.jpg' => 'cover', 'sourceRemoved' => true], $moved);
    }
}

class ImportFileControllerMoveSelectedHelpersTestDouble extends ImportFileController
{
    public function exposeNormalizeSourcePathForMoveSelected(string $sourcePath): string
    {
        return $this->normalizeSourcePathForMoveSelected($sourcePath);
    }

    public function exposeMoveDirectoryContentsToTarget(string $sourceDir, string $destDir): void
    {
        $this->moveDirectoryContentsToTarget($sourceDir, $destDir);
    }
}
