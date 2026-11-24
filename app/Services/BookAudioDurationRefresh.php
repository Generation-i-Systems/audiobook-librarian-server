<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\DocumentStoreServiceInterface;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class BookAudioDurationRefresh
{
    private const EXTENSIONS = ['mp3', 'm4a', 'm4b', 'm4p', 'mp4', 'aac', 'ogg', 'oga', 'wav', 'flac', 'wma'];

    public function __construct(private AudioFileAnalyzer $analyzer, private DocumentStoreServiceInterface $store)
    {
    }

    public function refresh(string $bookId, string $directoryPath, int $duration, int $fileCount, bool $dryRun = false): string
    {
        $root = realpath((string) config('app.book_root', storage_path('app/books')));
        $directory = $root ? realpath($root . '/' . ltrim($directoryPath, '/')) : false;
        if (!$root || !$directory || !is_dir($directory) || ($directory !== $root && !str_starts_with($directory, $root . '/'))) {
            return 'unavailable';
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                $files[substr($file->getPathname(), strlen($directory) + 1)] = [$file->getSize(), $file->getMTime()];
            }
        }
        if (!$files) {
            return 'unavailable';
        }
        ksort($files);
        $fingerprint = hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
        $key = 'book-audio-duration:' . hash('sha256', $root . "\0" . $bookId . "\0" . $directory);
        if ($duration > 0 && $fileCount === count($files) && Cache::get($key) === [$fingerprint, $duration, $fileCount]) {
            return 'unchanged';
        }
        $seconds = 0.0;
        foreach ($files as $name => $_info) {
            $value = $this->analyzer->getAudioDuration($directory . '/' . $name);
            if ($value === null || $value <= 0) {
                throw new RuntimeException('Could not read duration for audio file: ' . $name);
            }
            $seconds += $value;
        }
        $newDuration = (int) $seconds;
        if (!$dryRun) {
            $this->store->updateBook($bookId, ['duration' => $newDuration, 'audio_file_count' => count($files)]);
            Cache::forever($key, [$fingerprint, $newDuration, count($files)]);
        }
        return 'updated';
    }
}
