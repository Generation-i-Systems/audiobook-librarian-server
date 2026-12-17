<?php

declare(strict_types=1);

namespace App\Support;

use FilesystemIterator;
use RuntimeException;

/**
 * PHP's rename() falls back to its own copy() on EXDEV, and copy() uses copy_file_range(2), which hangs
 * on NFSv4.2 server-side copies of large files. These helpers rename only within one device and
 * otherwise copy with user-space chunked streams.
 */
final class CrossDeviceFile
{
    private const CHUNK_SIZE = 2 * 1024 * 1024;

    public static function isSameDevice(string $source, string $destination): bool
    {
        $sourceStat = @stat($source);
        $destinationStat = @stat(self::nearestExistingPath($destination));

        if ($sourceStat === false || $destinationStat === false) {
            return false;
        }

        return $sourceStat['dev'] === $destinationStat['dev'];
    }

    public static function move(string $source, string $destination): bool
    {
        if (self::isSameDevice($source, $destination)) {
            return @rename($source, $destination);
        }

        try {
            if (is_dir($source) && !is_link($source)) {
                self::copyDirectory($source, $destination);
                self::deleteDirectory($source);
            } else {
                self::copyFile($source, $destination);
                if (!@unlink($source)) {
                    throw new RuntimeException("Unable to remove source after copy: {$source}");
                }
            }
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    public static function copyFile(string $source, string $destination): void
    {
        $directory = dirname($destination);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create directory: {$directory}");
        }

        $in = @fopen($source, 'rb');
        if ($in === false) {
            throw new RuntimeException("Unable to open source for reading: {$source}");
        }

        $out = @fopen($destination, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException("Unable to open destination for writing: {$destination}");
        }

        try {
            while (!feof($in)) {
                $buffer = fread($in, self::CHUNK_SIZE);
                if ($buffer === false) {
                    throw new RuntimeException("Failed reading: {$source}");
                }
                if ($buffer !== '' && fwrite($out, $buffer) !== strlen($buffer)) {
                    throw new RuntimeException("Failed writing: {$destination}");
                }
            }
        } catch (RuntimeException $e) {
            fclose($in);
            fclose($out);
            @unlink($destination);
            throw $e;
        }

        fclose($in);
        fclose($out);
    }

    public static function copyDirectory(string $source, string $destination): void
    {
        if (!is_dir($destination) && !@mkdir($destination, 0775, true) && !is_dir($destination)) {
            throw new RuntimeException("Unable to create directory: {$destination}");
        }

        foreach (new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS) as $item) {
            $target = $destination . '/' . $item->getFilename();
            if ($item->isDir() && !$item->isLink()) {
                self::copyDirectory($item->getPathname(), $target);
            } else {
                self::copyFile($item->getPathname(), $target);
            }
        }
    }

    private static function deleteDirectory(string $directory): void
    {
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $item) {
            if ($item->isDir() && !$item->isLink()) {
                self::deleteDirectory($item->getPathname());
            } elseif (!@unlink($item->getPathname())) {
                throw new RuntimeException("Unable to remove source after copy: {$item->getPathname()}");
            }
        }

        if (!@rmdir($directory)) {
            throw new RuntimeException("Unable to remove source directory after copy: {$directory}");
        }
    }

    private static function nearestExistingPath(string $path): string
    {
        $path = rtrim($path, '/');

        while ($path !== '' && !file_exists($path)) {
            $path = dirname($path);
        }

        return $path === '' ? '/' : $path;
    }
}
