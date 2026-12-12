<?php

declare(strict_types=1);

namespace App\Services\Cluster;

class HybridLogicalClock
{
    private const PATTERN = '/^(\d{13})-(\d{5})-(.+)$/';

    public function __construct(private readonly string $serverId)
    {
    }

    public function next(?string $last, int $nowMs): string
    {
        [$lastMs, $lastCounter] = $this->parts($last);
        if ($nowMs > $lastMs) {
            return $this->format($nowMs, 0);
        }

        return $this->format($lastMs, $lastCounter + 1);
    }

    public function observe(?string $last, string $remote, int $nowMs): string
    {
        [$lastMs, $lastCounter] = $this->parts($last);
        [$remoteMs, $remoteCounter] = $this->parts($remote);
        $ms = max($nowMs, $lastMs, $remoteMs);

        $counter = match (true) {
            $ms === $lastMs && $ms === $remoteMs => max($lastCounter, $remoteCounter) + 1,
            $ms === $lastMs => $lastCounter + 1,
            $ms === $remoteMs => $remoteCounter + 1,
            default => 0,
        };

        return $this->format($ms, $counter);
    }

    public static function compare(string $a, string $b): int
    {
        return $a <=> $b;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parts(?string $stamp): array
    {
        if ($stamp === null) {
            return [0, 0];
        }
        if (preg_match(self::PATTERN, $stamp, $matches) !== 1) {
            throw new \InvalidArgumentException("Malformed clock stamp: {$stamp}");
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    private function format(int $ms, int $counter): string
    {
        return sprintf('%013d-%05d-%s', $ms, $counter, $this->serverId);
    }
}
