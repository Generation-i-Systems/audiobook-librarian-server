<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Cluster;

use App\Services\Cluster\HybridLogicalClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HybridLogicalClockTest extends TestCase
{
    private const SERVER = 'srv-a';

    /**
     * @return array<string, array{0: ?string, 1: int, 2: string}>
     */
    public static function nextCases(): array
    {
        return [
            'first stamp uses the wall clock with counter zero' => [
                null, 1_700_000_000_000, '1700000000000-00000-srv-a',
            ],
            'later wall clock resets the counter' => [
                '1700000000000-00007-srv-a', 1_700_000_000_500, '1700000000500-00000-srv-a',
            ],
            'same millisecond bumps the counter' => [
                '1700000000000-00007-srv-a', 1_700_000_000_000, '1700000000000-00008-srv-a',
            ],
            'wall clock behind the last stamp keeps the last millisecond' => [
                '1700000009000-00002-srv-a', 1_700_000_000_000, '1700000009000-00003-srv-a',
            ],
        ];
    }

    #[DataProvider('nextCases')]
    public function testNextStampFollowsTheLocalClockRules(?string $last, int $nowMs, string $expected): void
    {
        $clock = new HybridLogicalClock(self::SERVER);

        $this->assertSame($expected, $clock->next($last, $nowMs));
    }

    /**
     * @return array<string, array{0: ?string, 1: string, 2: int, 3: string}>
     */
    public static function observeCases(): array
    {
        return [
            'remote ahead of both advances past the remote' => [
                '1700000000000-00001-srv-a', '1700000005000-00004-srv-b', 1_700_000_001_000,
                '1700000005000-00005-srv-a',
            ],
            'local ahead of both advances past the local' => [
                '1700000008000-00009-srv-a', '1700000005000-00004-srv-b', 1_700_000_001_000,
                '1700000008000-00010-srv-a',
            ],
            'equal milliseconds advance past the larger counter' => [
                '1700000005000-00002-srv-a', '1700000005000-00006-srv-b', 1_700_000_001_000,
                '1700000005000-00007-srv-a',
            ],
            'wall clock ahead of both resets the counter' => [
                '1700000000000-00001-srv-a', '1700000001000-00004-srv-b', 1_700_000_009_000,
                '1700000009000-00000-srv-a',
            ],
            'no local history' => [
                null, '1700000005000-00004-srv-b', 1_700_000_001_000,
                '1700000005000-00005-srv-a',
            ],
        ];
    }

    #[DataProvider('observeCases')]
    public function testObserveAdvancesPastEverythingSeen(
        ?string $last,
        string $remote,
        int $nowMs,
        string $expected,
    ): void {
        $clock = new HybridLogicalClock(self::SERVER);

        $this->assertSame($expected, $clock->observe($last, $remote, $nowMs));
    }

    public function testStampsAreStrictlyIncreasingWhateverTheWallClockDoes(): void
    {
        $clock = new HybridLogicalClock(self::SERVER);
        $wallClock = [5_000, 5_000, 4_000, 9_000, 9_000, 1_000, 9_001];
        $last = null;

        foreach ($wallClock as $nowMs) {
            $stamp = $clock->next($last, $nowMs);
            if ($last !== null) {
                $this->assertGreaterThan(0, HybridLogicalClock::compare($stamp, $last));
            }
            $last = $stamp;
        }
    }

    public function testObservedStampIsGreaterThanBothInputs(): void
    {
        $clock = new HybridLogicalClock(self::SERVER);
        $local = '1700000003000-00002-srv-a';
        $remote = '1700000003000-00009-srv-b';

        $stamp = $clock->observe($local, $remote, 1_700_000_000_000);

        $this->assertGreaterThan(0, HybridLogicalClock::compare($stamp, $local));
        $this->assertGreaterThan(0, HybridLogicalClock::compare($stamp, $remote));
    }

    public function testCompareOrdersByTimeThenCounterThenServer(): void
    {
        $ordered = [
            '1700000000000-00000-srv-a',
            '1700000000000-00000-srv-b',
            '1700000000000-00001-srv-a',
            '1700000000001-00000-srv-a',
        ];
        $shuffled = [$ordered[3], $ordered[1], $ordered[0], $ordered[2]];

        usort($shuffled, HybridLogicalClock::compare(...));

        $this->assertSame($ordered, $shuffled);
    }

    public function testCompareIsAntisymmetric(): void
    {
        $a = '1700000000000-00003-srv-a';
        $b = '1700000000000-00003-srv-b';

        $this->assertSame(-HybridLogicalClock::compare($a, $b), HybridLogicalClock::compare($b, $a));
        $this->assertSame(0, HybridLogicalClock::compare($a, $a));
    }

    public function testMalformedStampIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new HybridLogicalClock(self::SERVER))->next('not-a-stamp', 1_700_000_000_000);
    }
}
