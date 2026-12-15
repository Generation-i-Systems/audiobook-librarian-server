<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\ClusterPeer;
use App\Models\SyncChange;
use App\Services\Cluster\ClusterClock;
use App\Services\Cluster\PeerSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClusterEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-long-shared-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true]);
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => self::SECRET]);
    }

    /**
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function signedGet(string $path, string $secret = self::SECRET, ?int $at = null)
    {
        $headers = (new PeerSignature())->headers($secret, 'peer-server', 'GET', $path, '', $at);

        return $this->withHeaders($headers + ['Accept' => 'application/json'])->get($path);
    }

    public function testIdentityReturnsThisServersId(): void
    {
        $response = $this->signedGet('/api/v1/cluster/identity');

        $response->assertOk()->assertExactJson(['server_id' => (new ClusterClock())->serverId()]);
    }

    public function testRequestsWithoutAValidSignatureAreRejected(): void
    {
        $paths = ['/api/v1/cluster/identity', '/api/v1/cluster/changes'];
        $statuses = [];
        foreach ($paths as $path) {
            $statuses[] = $this->get($path, ['Accept' => 'application/json'])->status();
            $statuses[] = $this->signedGet($path, 'wrong-secret')->status();
            $statuses[] = $this->signedGet($path, self::SECRET, time() - 3600)->status();
        }

        $this->assertSame([401, 401, 401, 401, 401, 401], $statuses);
    }

    public function testDisabledPeersCannotAuthenticate(): void
    {
        ClusterPeer::query()->update(['enabled' => false]);

        $this->signedGet('/api/v1/cluster/identity')->assertUnauthorized();
    }

    public function testEndpointsAreHiddenWhileClusteringIsDisabled(): void
    {
        config(['cluster.enabled' => false]);

        $this->signedGet('/api/v1/cluster/identity')->assertNotFound();
    }

    public function testInsecureRequestsAreRefusedOutsideLocalUnlessAllowed(): void
    {
        $this->app['env'] = 'production';
        $refused = $this->signedGet('/api/v1/cluster/identity')->status();
        config(['cluster.allow_insecure' => true]);
        $allowed = $this->signedGet('/api/v1/cluster/identity')->status();

        $this->assertSame([426, 200], [$refused, $allowed]);
    }

    public function testChangesPageThroughTheOutboxInCursorOrder(): void
    {
        Author::factory()->count(3)->create();
        $ids = SyncChange::query()->orderBy('id')->pluck('id')->all();

        $first = $this->signedGet('/api/v1/cluster/changes?cursor=0&limit=2')->assertOk()->json();
        $second = $this->signedGet('/api/v1/cluster/changes?cursor=' . $first['next_cursor'] . '&limit=2')->json();

        $this->assertSame(
            [
                [$ids[0], $ids[1]], true, $ids[1],
                [$ids[2]], false, $ids[2],
            ],
            [
                array_column($first['changes'], 'cursor'), $first['has_more'], $first['next_cursor'],
                array_column($second['changes'], 'cursor'), $second['has_more'], $second['next_cursor'],
            ]
        );
    }

    public function testChangePacketsCarryEverythingAnApplierNeeds(): void
    {
        $author = Author::factory()->create(['name' => 'Packet Author']);
        $change = SyncChange::query()->firstOrFail();

        $packet = $this->signedGet('/api/v1/cluster/changes')->json('changes.0');

        $this->assertSame(
            ['cursor' => $change->id] + $change->toPacket(),
            $packet
        );
        $this->assertSame($author->sync_uuid, $packet['uuid']);
    }

    public function testAnEmptyOutboxKeepsTheCallersCursor(): void
    {
        $this->signedGet('/api/v1/cluster/changes?cursor=42')->assertExactJson([
            'changes' => [],
            'next_cursor' => 42,
            'has_more' => false,
        ]);
    }
}
