<?php

namespace Tests\Web\Unit\Controllers;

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
        $controller = new ImportFileControllerMoveSelectedHelpersTestDouble(
            $this->createStub(DocumentStoreServiceInterface::class),
            $this->createStub(BookImportService::class)
        );
        $sandbox = sys_get_temp_dir() . '/move-contents-' . uniqid();
        $files = ['a/book.m4b' => 'audio bytes', 'cover.jpg' => 'cover bytes'];
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname($sandbox . '/src/' . $path));
            file_put_contents($sandbox . '/src/' . $path, $content);
        }
        File::ensureDirectoryExists($sandbox . '/dest');

        try {
            $controller->exposeMoveDirectoryContentsToTarget($sandbox . '/src', $sandbox . '/dest');

            $moved = [];
            foreach (array_keys($files) as $path) {
                $moved[$path] = (string) file_get_contents($sandbox . '/dest/' . $path);
            }
            $this->assertSame([$files, false], [$moved, is_dir($sandbox . '/src')]);
        } finally {
            File::deleteDirectory($sandbox);
        }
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
