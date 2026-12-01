<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\BoundedGetId3;
use Tests\TestCase;

class BoundedGetId3Test extends TestCase
{
    public function testMakeCapsTheMemoryLimitSoQuicktimeAtomReadsStayBounded(): void
    {
        $getId3 = BoundedGetId3::make();

        $this->assertInstanceOf(\getID3::class, $getId3);
        $this->assertSame(BoundedGetId3::MEMORY_LIMIT_BYTES, $getId3->memory_limit);
    }

    public function testTheQuicktimeBufferIsAQuarterOfTheCappedLimitAndFarBelowABigAudioAtom(): void
    {
        $buffer = BoundedGetId3::MEMORY_LIMIT_BYTES / 4;
        $oneGigabyteAudiobook = 1024 * 1024 * 1024;

        $this->assertLessThanOrEqual(32 * 1024 * 1024, $buffer);
        $this->assertLessThan($oneGigabyteAudiobook / 20, $buffer);
    }

    public function testAnalyzeStillReadsTagsFromARealFile(): void
    {
        $file = sys_get_temp_dir() . '/bounded_' . uniqid() . '.mp3';
        // Minimal ID3v2.3 tag with a TIT2 frame followed by a few bytes of audio-ish data.
        $frame = "TIT2\x00\x00\x00\x05\x00\x00\x00Dune";
        $size = strlen($frame);
        $syncsafe = chr(($size >> 21) & 0x7F) . chr(($size >> 14) & 0x7F) . chr(($size >> 7) & 0x7F) . chr($size & 0x7F);
        file_put_contents($file, "ID3\x03\x00\x00" . $syncsafe . $frame . str_repeat("\xFF\xFB\x90\x00", 64));

        try {
            $info = BoundedGetId3::make()->analyze($file);
            $this->assertSame(['Dune'], $info['tags']['id3v2']['title'] ?? null);
        } finally {
            @unlink($file);
        }
    }
}
