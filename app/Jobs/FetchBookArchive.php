<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Book;
use App\Models\ClusterPeer;
use App\Services\Cluster\ArchiveFetcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FetchBookArchive implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 7200;

    public function __construct(public readonly int $peerId, public readonly int $bookId)
    {
    }

    public function handle(ArchiveFetcher $fetcher): void
    {
        $peer = ClusterPeer::query()->whereKey($this->peerId)->where('enabled', true)->first();
        $book = Book::query()->find($this->bookId);
        if ($peer !== null && $book !== null && $peer->acceptsArchives()) {
            $fetcher->fetch($peer, $book);
        }
    }
}
