<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ClusterPeer;
use App\Models\SyncChange;
use App\Services\Cluster\PeerClient;
use App\Services\Cluster\RecordLinker;
use App\Services\Cluster\SyncSchema;
use Illuminate\Console\Command;

class ClusterLinkRecords extends Command
{
    protected $signature = 'cluster:link-records
        {peer : Peer name}
        {--entity=* : Entities to link (default: books, authors, narrators, series, genres, publishers)}
        {--force : Link even though changes were already captured (their references keep the old UUIDs)}
        {--dry-run : Report what would be linked without changing anything}';

    protected $description = 'Pair records imported independently on two servers (same name or book directory) so they share one sync UUID';

    public function handle(PeerClient $client, RecordLinker $linker): int
    {
        $peer = ClusterPeer::query()->where('name', (string) $this->argument('peer'))->first();
        if ($peer === null) {
            $this->error('No such peer.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->option('dry-run') && SyncChange::query()->exists()) {
            $this->error('Changes were already captured here, and they refer to records by UUID. Run this before the first rescan, or pass --force.');

            return self::FAILURE;
        }

        $entities = $this->option('entity') === [] ? SyncSchema::linkableEntities() : (array) $this->option('entity');
        $unknown = array_diff($entities, SyncSchema::linkableEntities());
        if ($unknown !== []) {
            $this->error('Cannot link: ' . implode(', ', $unknown) . '. Known: ' . implode(', ', SyncSchema::linkableEntities()));

            return self::FAILURE;
        }

        $verb = $this->option('dry-run') ? 'Would link' : 'Linked';
        foreach ($entities as $entity) {
            $result = $linker->link($entity, $this->fetchRemote($client, $peer, $entity), (bool) $this->option('dry-run'));
            $this->line("{$entity}: {$verb} {$result['linked']}; {$result['already']} already linked; {$result['ambiguous']} skipped as ambiguous; {$result['unmatched']} only on {$peer->name}");
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, array{uuid: string, key: string}>
     */
    private function fetchRemote(PeerClient $client, ClusterPeer $peer, string $entity): array
    {
        $records = [];
        $cursor = 0;
        do {
            $page = $client->get($peer, '/api/v1/cluster/identities', ['entity' => $entity, 'cursor' => $cursor, 'limit' => 1000])->json();
            $records = array_merge($records, $page['records']);
            $cursor = (int) $page['next_cursor'];
        } while ($page['has_more']);

        return $records;
    }
}
