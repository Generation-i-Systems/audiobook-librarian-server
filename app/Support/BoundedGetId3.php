<?php

declare(strict_types=1);

namespace App\Support;

/**
 * getID3 with a bounded read buffer.
 *
 * getID3's QuickTime module sizes its per-atom read buffer at 25% of PHP's memory_limit. With a
 * large limit (e.g. 4G) it reads an entire `mdat` atom - the whole audio of an .m4b, 1 GB or more -
 * into a string just to look for chapter text, so reading tags from a network mount takes a minute
 * and holds the file in memory. Tags, chapters and the cover live in `moov`, which is small, so a
 * 64 MB limit (16 MB buffer) loses nothing the importer uses.
 */
final class BoundedGetId3
{
    public const MEMORY_LIMIT_BYTES = 64 * 1024 * 1024;

    public static function make(): \getID3
    {
        $getId3 = new \getID3();
        $getId3->memory_limit = self::MEMORY_LIMIT_BYTES;

        return $getId3;
    }
}
