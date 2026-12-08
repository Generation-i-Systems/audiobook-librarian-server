<?php

declare(strict_types=1);

namespace App\Services\BookFileRescan;

/**
 * Detects audio files that look like incomplete downloads: empty files, or files containing a long
 * run of zero bytes (preallocated space a torrent client never filled). Compressed audio does not
 * contain runs of zeros this long, so a hit means the file is truncated or damaged.
 */
class ZeroRunScanner
{
    private const BLOCK = 262144;

    /** Consecutive all-zero blocks (3 x 256 KiB = at least 768 KiB aligned, ~1 MiB of zeros) that mark a file as bad. */
    private const THRESHOLD = 3;

    /**
     * @return string|null why the file is suspect, or null when it looks complete
     */
    public function inspect(string $path): ?string
    {
        $handle = is_file($path) && is_readable($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            return 'unreadable file';
        }

        try {
            $run = 0;
            $offset = 0;
            $total = 0;
            while (! feof($handle)) {
                $chunk = fread($handle, self::BLOCK);
                if ($chunk === false) {
                    return 'unreadable file';
                }
                if ($chunk === '') {
                    break;
                }
                $total += strlen($chunk);
                if (trim($chunk, "\0") === '') {
                    $run++;
                    if ($run >= self::THRESHOLD) {
                        return sprintf('zero-filled run of at least %d KiB ending near byte %d', $run * self::BLOCK / 1024, $offset + strlen($chunk));
                    }
                } else {
                    $run = 0;
                }
                $offset += strlen($chunk);
            }

            return $total === 0 ? 'empty file' : null;
        } finally {
            fclose($handle);
        }
    }
}
