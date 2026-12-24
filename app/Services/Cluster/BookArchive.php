<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\Book;
use App\Services\BookPathService;
use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class BookArchive
{
    public const PARTIAL_SUFFIX = '.part';

    public function __construct(private readonly BookPathService $paths)
    {
    }

    /**
     * Absolute directory of the book's files, or null when the book has no usable directory path.
     */
    public function directoryOf(Book $book): ?string
    {
        $relative = trim((string) $book->directory_path, '/');
        if ($relative === '' || ! self::isSafeRelativePath($relative)) {
            return null;
        }

        return $this->paths->getBookRoot() . '/' . $relative;
    }

    public function hasLocalFiles(Book $book): bool
    {
        $directory = $this->directoryOf($book);
        if ($directory === null || ! is_dir($directory)) {
            return false;
        }
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $item) {
            if ($item->isFile() && ! str_ends_with($item->getFilename(), self::PARTIAL_SUFFIX)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every file under the book's directory with its size and SHA-256 (cached by path, size and mtime), or null
     * when the book has no files here.
     *
     * @return array{uuid: string, directory_path: string, files: array<int, array{path: string, size: int, sha256: string}>}|null
     */
    public function manifest(Book $book): ?array
    {
        $directory = $this->directoryOf($book);
        if ($directory === null || ! $this->hasLocalFiles($book)) {
            return null;
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            $name = $item->getFilename();
            if (! $item->isFile() || $item->isLink() || str_starts_with($name, '.') || str_ends_with($name, self::PARTIAL_SUFFIX)) {
                continue;
            }
            $path = substr($item->getPathname(), strlen($directory) + 1);
            $files[] = ['path' => $path, 'size' => (int) $item->getSize(), 'sha256' => $this->checksum($item->getPathname(), (int) $item->getSize(), (int) $item->getMTime())];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return ['uuid' => (string) $book->getAttribute('sync_uuid'), 'directory_path' => trim((string) $book->directory_path, '/'), 'files' => $files];
    }

    /**
     * The absolute path of a file inside the book's directory, or null when it is not a regular file there.
     */
    public function resolveFile(Book $book, string $relativePath): ?string
    {
        $directory = $this->directoryOf($book);
        if ($directory === null || ! self::isSafeRelativePath($relativePath)) {
            return null;
        }
        $full = $directory . '/' . $relativePath;

        return is_file($full) && ! is_link($full) ? $full : null;
    }

    public static function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '\\')) {
            return false;
        }

        return ! in_array('..', explode('/', $path), true);
    }

    private function checksum(string $fullPath, int $size, int $mtime): string
    {
        return Cache::remember('cluster:sha256:' . sha1($fullPath . '|' . $size . '|' . $mtime), now()->addDays(30), static fn (): string => (string) hash_file('sha256', $fullPath));
    }
}
