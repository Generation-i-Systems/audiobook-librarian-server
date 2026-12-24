<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\ClusterPeer;
use App\Services\Cluster\ArchiveFetcher;
use App\Services\Cluster\BookArchive;
use App\Services\Cluster\PeerClient;
use Illuminate\Console\Command;

class ClusterArchive extends Command
{
    protected $signature = 'cluster:archive
        {action : missing (list books without files here), fetch (download from peers) or send (ask a peer to download from us)}
        {peer? : Peer name (fetch: default every archives-mode peer; send: required)}
        {--book= : Sync UUID or id of one book (required for send)}
        {--max-books= : Most books to fetch in one run (fetch without --book; default CLUSTER_AUTO_FETCH_MAX_BOOKS)}
        {--dry-run : Report what would be transferred without transferring}';

    protected $description = 'Transfer book files between cluster peers (peers in archives mode)';

    public function handle(BookArchive $archive, ArchiveFetcher $fetcher, PeerClient $client): int
    {
        return match ($this->argument('action')) {
            'missing' => $this->missing($archive),
            'fetch' => $this->fetch($archive, $fetcher),
            'send' => $this->send($client),
            default => $this->refuse('Unknown action. Use missing, fetch or send.'),
        };
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    private function missing(BookArchive $archive): int
    {
        $count = 0;
        foreach ($this->missingBooks($archive, null) as $book) {
            $this->line("{$book->sync_uuid}  {$book->title}");
            $count++;
        }
        $this->info("{$count} books have no files on this server.");

        return self::SUCCESS;
    }

    private function fetch(BookArchive $archive, ArchiveFetcher $fetcher): int
    {
        $peers = $this->archivePeers();
        if ($peers->isEmpty()) {
            return $this->refuse('No enabled peer in archives mode (cluster:peer add <name> <url> --mode=archives).');
        }

        $limit = $this->option('book') === null ? (int) ($this->option('max-books') ?? config('cluster.auto_fetch_max_books')) : 1;
        $books = $this->option('book') === null ? $this->missingBooks($archive, $limit) : [$this->bookOption()];
        if ($books === [null]) {
            return $this->refuse('Unknown book.');
        }

        $failed = false;
        foreach ($books as $book) {
            $fetched = false;
            foreach ($peers as $peer) {
                try {
                    $result = $fetcher->fetch($peer, $book, (bool) $this->option('dry-run'));
                } catch (\Throwable $e) {
                    $failed = true;
                    $this->error("{$book->title}: {$peer->name} failed: {$e->getMessage()}");

                    continue;
                }
                if ($result !== null) {
                    $this->line(($this->option('dry-run') ? 'Would fetch ' : 'Fetched ') . "{$result['files']} files ({$result['bytes']} bytes) of {$book->title} from {$peer->name}");
                    $fetched = true;

                    break;
                }
            }
            if (! $fetched) {
                $this->warn("{$book->title}: no peer has its files");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function send(PeerClient $client): int
    {
        $peer = $this->archivePeers()->first();
        $book = $this->bookOption();
        if ($peer === null || $this->argument('peer') === null || $book === null) {
            return $this->refuse('Usage: cluster:archive send <archives-mode peer> --book=<uuid or id>');
        }
        if ($this->option('dry-run')) {
            $this->line("Would ask {$peer->name} to download {$book->title}");

            return self::SUCCESS;
        }

        try {
            $client->post($peer, '/api/v1/cluster/books/' . $book->getAttribute('sync_uuid') . '/fetch', []);
        } catch (\Throwable $e) {
            return $this->refuse("Request to {$peer->name} failed: {$e->getMessage()}");
        }
        $this->info("{$peer->name} was asked to download {$book->title}");

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Support\Collection<int, ClusterPeer>
     */
    private function archivePeers(): \Illuminate\Support\Collection
    {
        $name = $this->argument('peer');

        return ClusterPeer::query()->where('enabled', true)->where('mode', ClusterPeer::MODE_ARCHIVES)
            ->when($name !== null, fn ($query) => $query->where('name', (string) $name))->orderBy('name')->get();
    }

    private function bookOption(): ?Book
    {
        $value = (string) $this->option('book');

        return Book::query()->where('sync_uuid', $value)->when(ctype_digit($value), fn ($query) => $query->orWhere('id', (int) $value))->first();
    }

    /**
     * @return array<int, Book>
     */
    private function missingBooks(BookArchive $archive, ?int $limit): array
    {
        $found = [];
        foreach (Book::query()->whereNotNull('directory_path')->whereNotNull('sync_uuid')->orderBy('id')->lazyById(500) as $book) {
            if ($archive->directoryOf($book) !== null && ! $archive->hasLocalFiles($book)) {
                $found[] = $book;
                if ($limit !== null && count($found) >= $limit) {
                    break;
                }
            }
        }

        return $found;
    }
}
