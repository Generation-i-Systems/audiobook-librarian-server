<?php

declare(strict_types=1);

namespace App\Services\Cluster;

class SyncContext
{
    private int $depth = 0;

    public function isApplying(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Run a callback whose model writes must not be captured again (changes received from a peer).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function applying(callable $callback): mixed
    {
        $this->depth++;
        try {
            return $callback();
        } finally {
            $this->depth--;
        }
    }
}
