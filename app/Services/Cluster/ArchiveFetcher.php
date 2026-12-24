<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\Book;
use App\Models\ClusterPeer;
use App\Services\BookPathService;
use Illuminate\Http\Client\RequestException;
use RuntimeException;

class ArchiveFetcher
{
    public function __construct(
        private readonly PeerClient $client,
        private readonly BookArchive $archive,
        private readonly BookPathService $paths
    ) {
    }

    /**
     * Download the book's files from the peer into the book's own directory. Files already here with the same size
     * are kept; every file is checked against the peer's SHA-256 before it replaces anything. Returns the files and
     * bytes fetched, or null when the peer has no files for the book.
     *
     * @return array{files: int, bytes: int}|null
     */
    public function fetch(ClusterPeer $peer, Book $book, bool $dryRun = false): ?array
    {
        $directory = $this->archive->directoryOf($book)
            ?? throw new RuntimeException("Book {$book->id} has no usable directory path");
        $manifest = $this->manifest($peer, $book);
        if ($manifest === null) {
            return null;
        }

        $needed = array_values(array_filter($manifest['files'], fn (array $file): bool => $this->needsDownload($directory, $file)));
        $bytes = array_sum(array_column($needed, 'size'));
        if ($dryRun) {
            return ['files' => count($needed), 'bytes' => $bytes];
        }
        $this->assertRoomFor($bytes);

        foreach ($needed as $file) {
            $this->download($peer, $book, $directory, $file);
        }

        return ['files' => count($needed), 'bytes' => $bytes];
    }

    /**
     * @return array{files: array<int, array{path: string, size: int, sha256: string}>}|null
     */
    private function manifest(ClusterPeer $peer, Book $book): ?array
    {
        try {
            $manifest = $this->client->get($peer, $this->basePath($book) . '/manifest')->json();
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                return null;
            }

            throw $e;
        }
        foreach ($manifest['files'] as $file) {
            if (! BookArchive::isSafeRelativePath((string) $file['path'])) {
                throw new RuntimeException('Peer sent an unsafe file path: ' . $file['path']);
            }
        }

        return $manifest;
    }

    /**
     * @param array{path: string, size: int, sha256: string} $file
     */
    private function needsDownload(string $directory, array $file): bool
    {
        $local = $directory . '/' . $file['path'];

        return ! is_file($local) || filesize($local) !== (int) $file['size'];
    }

    private function assertRoomFor(int $bytes): void
    {
        $reserve = (int) (max(0.0, (float) config('cluster.archive_min_free_gb')) * 1024 ** 3);
        $free = (int) @disk_free_space($this->paths->getBookRoot());
        if ($bytes + $reserve > $free) {
            throw new RuntimeException("Not enough free disk space: need {$bytes} bytes plus a {$reserve} byte reserve, have {$free}");
        }
    }

    /**
     * @param array{path: string, size: int, sha256: string} $file
     */
    private function download(ClusterPeer $peer, Book $book, string $directory, array $file): void
    {
        $target = $directory . '/' . $file['path'];
        $partial = $target . BookArchive::PARTIAL_SUFFIX;
        if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0775, true) && ! is_dir(dirname($target))) {
            throw new RuntimeException('Unable to create directory ' . dirname($target));
        }

        $offset = is_file($partial) ? (int) filesize($partial) : 0;
        if ($offset > (int) $file['size']) {
            $offset = 0;
        }
        $handle = fopen($partial, $offset > 0 ? 'ab' : 'wb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open {$partial} for writing");
        }
        try {
            $response = $this->client->download($peer, $this->basePath($book) . '/file', ['path' => $file['path']], $handle, $offset);
            if ($offset > 0 && $response->status() !== 206) {
                ftruncate($handle, 0);
                rewind($handle);
                $this->client->download($peer, $this->basePath($book) . '/file', ['path' => $file['path']], $handle);
            }
        } finally {
            fclose($handle);
        }

        clearstatcache(true, $partial);
        if (filesize($partial) !== (int) $file['size'] || hash_file('sha256', $partial) !== $file['sha256']) {
            @unlink($partial);

            throw new RuntimeException("Downloaded file failed verification: {$file['path']}");
        }
        if (! @rename($partial, $target)) {
            throw new RuntimeException("Unable to move {$partial} into place");
        }
    }

    private function basePath(Book $book): string
    {
        return '/api/v1/cluster/books/' . $book->getAttribute('sync_uuid');
    }
}
