<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\ClusterPeer;
use App\Models\SyncChange;
use App\Services\Cluster\PeerPuller;
use App\Services\Cluster\PeerSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClusterPullTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'pull-test-secret';

    private ClusterPeer $peer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true]);
        $this->peer = ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example/', 'secret' => self::SECRET]);
    }

    /**
     * Build the packets a peer would serve by recording authors here, then forgetting them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function peerPackets(int $count): array
    {
        $uuids = [];
        foreach (Author::factory()->count($count)->create() as $author) {
            $uuids[] = $author->sync_uuid;
        }
        $packets = SyncChange::query()->orderBy('id')->get()->map(fn (SyncChange $change): array => ['cursor' => $change->id] + $change->toPacket())->all();
        Author::withTrashed()->forceDelete();
        SyncChange::query()->delete();
        app('db')->table('sync_field_clocks')->delete();

        return $packets;
    }

    /**
     * @param array<int, array<string, mixed>> $packets
     * @return array<string, mixed>
     */
    private function page(array $packets, bool $more): array
    {
        return [
            'changes' => $packets,
            'next_cursor' => $packets === [] ? 0 : end($packets)['cursor'],
            'has_more' => $more,
        ];
    }

    public function testPullAppliesEveryPageAndAdvancesTheCursorToTheLastPacket(): void
    {
        $packets = $this->peerPackets(3);
        Http::fake(['lyra.example/*' => Http::sequence()
            ->push($this->page(array_slice($packets, 0, 2), true))
            ->push($this->page(array_slice($packets, 2), false))]);

        $applied = app(PeerPuller::class)->pull($this->peer, 2);

        $this->peer->refresh();
        $this->assertSame(
            [3, 3, $packets[2]['cursor'], null, 0],
            [$applied, Author::query()->count(), $this->peer->pull_cursor, $this->peer->last_error, SyncChange::query()->count()]
        );
        $this->assertNotNull($this->peer->last_pulled_at);
    }

    public function testRequestsAreSignedWithThePeerSecretAndAskForTheStoredCursor(): void
    {
        $this->peer->forceFill(['pull_cursor' => 7])->save();
        Http::fake(['lyra.example/*' => Http::response($this->page([], false))]);

        app(PeerPuller::class)->pull($this->peer, 50);

        Http::assertSent(function (Request $request): bool {
            $path = parse_url($request->url(), PHP_URL_PATH) . '?' . parse_url($request->url(), PHP_URL_QUERY);

            return $path === '/api/v1/cluster/changes?cursor=7&limit=50'
                && (new PeerSignature())->verify(
                    self::SECRET,
                    'GET',
                    $path,
                    (int) $request->header('X-Cluster-Timestamp')[0],
                    '',
                    $request->header('X-Cluster-Signature')[0]
                );
        });
    }

    public function testAFailingPageLeavesTheCursorAndRecordsTheError(): void
    {
        $packets = $this->peerPackets(2);
        $packets[1]['entity'] = 'passwords';
        Http::fake(['lyra.example/*' => Http::response($this->page($packets, false))]);

        try {
            app(PeerPuller::class)->pull($this->peer);
            $this->fail('Expected the bad packet to fail the pull');
        } catch (\InvalidArgumentException) {
        }

        $this->peer->refresh();
        $this->assertSame([0, 0, true], [$this->peer->pull_cursor, Author::query()->count(), str_contains((string) $this->peer->last_error, 'passwords')]);
    }

    public function testAnUnreachablePeerRecordsTheErrorAndKeepsTheCursor(): void
    {
        $this->peer->forceFill(['pull_cursor' => 4])->save();
        Http::fake(['lyra.example/*' => Http::response(['error' => 'Invalid cluster signature'], 401)]);

        try {
            app(PeerPuller::class)->pull($this->peer);
            $this->fail('Expected the 401 to fail the pull');
        } catch (\Throwable) {
        }

        $this->peer->refresh();
        $this->assertSame([4, true], [$this->peer->pull_cursor, $this->peer->last_error !== null]);
    }

    public function testDryRunCountsThePageWithoutApplyingOrMovingTheCursor(): void
    {
        $packets = $this->peerPackets(2);
        Http::fake(['lyra.example/*' => Http::response($this->page($packets, false))]);

        $count = app(PeerPuller::class)->pull($this->peer, 500, true);

        $this->assertSame([2, 0, 0], [$count, Author::query()->count(), $this->peer->fresh()->pull_cursor]);
    }

    public function testPullCommandReportsAppliedChangesPerPeer(): void
    {
        $packets = $this->peerPackets(2);
        Http::fake(['lyra.example/*' => Http::response($this->page($packets, false))]);

        $this->artisan('cluster:pull')->expectsOutput('Applied 2 changes from lyra')->assertSuccessful();
    }

    public function testPullCommandFailsWithoutEnabledPeersOrWhenAPeerFails(): void
    {
        Http::fake(['lyra.example/*' => Http::response('boom', 500)]);

        $this->artisan('cluster:pull', ['peer' => 'nobody'])->assertFailed();
        $this->artisan('cluster:pull', ['peer' => 'lyra'])->assertFailed();
    }
}
