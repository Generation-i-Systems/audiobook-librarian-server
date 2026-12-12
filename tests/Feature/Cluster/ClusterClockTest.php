<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\ClusterPeer;
use App\Models\ClusterState;
use App\Models\SyncChange;
use App\Services\Cluster\ClusterClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusterClockTest extends TestCase
{
    use RefreshDatabase;

    public function testClusterTablesExistWithTheirKeyColumns(): void
    {
        $expected = [
            'cluster_state' => ['server_id', 'last_hlc'],
            'cluster_peers' => ['uuid', 'name', 'url', 'secret', 'mode', 'pull_cursor', 'enabled', 'last_error'],
            'sync_changes' => ['change_uuid', 'entity', 'record_uuid', 'op', 'hlc', 'origin', 'payload'],
        ];

        $actual = [];
        foreach ($expected as $table => $columns) {
            $actual[$table] = Schema::hasTable($table) ? array_values(array_filter(
                $columns,
                fn (string $column): bool => Schema::hasColumn($table, $column)
            )) : [];
        }

        $this->assertSame($expected, $actual);
    }

    public function testServerIdIsAStableUuidStoredOnce(): void
    {
        $clock = new ClusterClock();

        $first = $clock->serverId();

        $this->assertTrue(Str::isUuid($first));
        $this->assertSame($first, (new ClusterClock())->serverId());
        $this->assertSame(1, ClusterState::query()->count());
    }

    public function testNextStampIsStrictlyIncreasingAndCarriesTheServerId(): void
    {
        $clock = new ClusterClock();
        $stamps = [];
        for ($i = 0; $i < 25; $i++) {
            $stamps[] = $clock->nextStamp();
        }

        $sorted = $stamps;
        sort($sorted, SORT_STRING);

        $this->assertSame($sorted, $stamps);
        $this->assertCount(25, array_unique($stamps));
        $this->assertStringEndsWith('-' . $clock->serverId(), $stamps[0]);
    }

    public function testNextStampIsPersistedAsTheLastClock(): void
    {
        $clock = new ClusterClock();

        $stamp = $clock->nextStamp();

        $this->assertSame($stamp, ClusterState::query()->firstOrFail()->last_hlc);
    }

    public function testObserveMovesTheClockPastAFutureRemoteStamp(): void
    {
        $clock = new ClusterClock();
        $remote = sprintf('%013d-%05d-%s', (int) (microtime(true) * 1000) + 3_600_000, 7, 'remote-server');

        $observed = $clock->observe($remote);
        $next = $clock->nextStamp();

        $this->assertGreaterThan($remote, $observed);
        $this->assertGreaterThan($observed, $next);
    }

    public function testPeerSecretIsEncryptedAtRestAndHiddenFromSerialization(): void
    {
        $secret = Str::random(40);
        $peer = ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://peer.example', 'secret' => $secret]);

        $stored = DB::table('cluster_peers')->where('id', $peer->id)->value('secret');

        $this->assertSame(
            ['plain' => $secret, 'storedAsPlain' => false, 'serialized' => false, 'mode' => 'metadata', 'cursor' => 0],
            [
                'plain' => $peer->fresh()->secret,
                'storedAsPlain' => $stored === $secret,
                'serialized' => array_key_exists('secret', $peer->toArray()),
                'mode' => $peer->fresh()->mode,
                'cursor' => $peer->fresh()->pull_cursor,
            ]
        );
    }

    public function testSyncChangePayloadRoundTripsAsAnArray(): void
    {
        $payload = ['fields' => ['title' => ['New', '0000000000001-00000-a']], 'relations' => ['authors' => ['u1']]];
        $change = SyncChange::query()->create([
            'change_uuid' => (string) Str::uuid(),
            'entity' => 'books',
            'record_uuid' => (string) Str::uuid(),
            'op' => 'upsert',
            'hlc' => '0000000000001-00000-a',
            'origin' => (string) Str::uuid(),
            'payload' => $payload,
        ]);

        $this->assertSame($payload, $change->fresh()->payload);
    }
}
