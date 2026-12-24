<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ClusterPeer;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ClusterPeerCommand extends Command
{
    protected $signature = 'cluster:peer
        {action : add, list, enable, disable or remove}
        {name? : Peer name}
        {url? : Peer base URL (add only), e.g. https://books.example.com}
        {--secret= : Shared secret (add only; generated and printed once when omitted)}
        {--mode=metadata : metadata or archives (add only)}
        {--dry-run : Show what would change without writing}';

    protected $description = 'Manage cluster peers (the same secret must be registered on both servers)';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'list' => $this->list(),
            'add' => $this->add(),
            'enable', 'disable', 'remove' => $this->change((string) $this->argument('action')),
            default => $this->refuse('Unknown action. Use add, list, enable, disable or remove.'),
        };
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    private function list(): int
    {
        $this->table(
            ['Name', 'URL', 'Mode', 'Enabled', 'Pull cursor', 'Last pulled', 'Pull error', 'Push cursor', 'Last pushed', 'Push error'],
            ClusterPeer::query()->orderBy('name')->get()->map(fn (ClusterPeer $peer): array => [
                $peer->name,
                $peer->url,
                $peer->mode,
                $peer->enabled ? 'yes' : 'no',
                $peer->pull_cursor,
                $peer->last_pulled_at?->toDateTimeString() ?? '-',
                $peer->last_error ?? '-',
                $peer->push_cursor,
                $peer->last_pushed_at?->toDateTimeString() ?? '-',
                $peer->last_push_error ?? '-',
            ])->all()
        );

        return self::SUCCESS;
    }

    private function add(): int
    {
        $name = (string) $this->argument('name');
        $url = (string) $this->argument('url');
        $mode = (string) $this->option('mode');
        if ($name === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return $this->refuse('Usage: cluster:peer add <name> <url> [--secret=] [--mode=metadata|archives]');
        }
        if (! in_array($mode, [ClusterPeer::MODE_METADATA, ClusterPeer::MODE_ARCHIVES], true)) {
            return $this->refuse('--mode must be metadata or archives');
        }
        if (ClusterPeer::query()->where('name', $name)->exists()) {
            return $this->refuse("A peer named '{$name}' already exists.");
        }

        $secret = (string) ($this->option('secret') ?: Str::random(48));
        if ($this->option('dry-run')) {
            $this->line("Would add peer {$name} ({$url}, {$mode})");

            return self::SUCCESS;
        }

        ClusterPeer::query()->create(['name' => $name, 'url' => rtrim($url, '/'), 'secret' => $secret, 'mode' => $mode]);
        $this->info("Added peer {$name}.");
        if (! $this->option('secret')) {
            $this->line("Shared secret (register this same value on the other server, shown once): {$secret}");
        }

        return self::SUCCESS;
    }

    private function change(string $action): int
    {
        $peer = ClusterPeer::query()->where('name', (string) $this->argument('name'))->first();
        if ($peer === null) {
            return $this->refuse('No such peer.');
        }
        if ($this->option('dry-run')) {
            $this->line("Would {$action} peer {$peer->name}");

            return self::SUCCESS;
        }

        if ($action === 'remove') {
            $peer->delete();
        } else {
            $peer->forceFill(['enabled' => $action === 'enable'])->save();
        }
        $this->info(ucfirst($action) . "d peer {$peer->name}.");

        return self::SUCCESS;
    }
}
