<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Jobs\PushClusterChanges;
use App\Models\Author;
use App\Models\ClusterPeer;
use App\Models\SyncChange;
use App\Services\Cluster\PeerPusher;
use App\Services\Cluster\PeerSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ClusterPushTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'push-test-secret';

    private ClusterPeer $peer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true]);
        $this->peer = ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example/', 'secret' => self::SECRET])->refresh();
    }

    public function testPushSendsEverythingAfterTheCursorInSignedPagesAndAdvancesIt(): void
    {
        Author::factory()->count(5)->create();
        $ids = SyncChange::query()->orderBy('id')->pluck('id')->all();
        Http::fake(['lyra.example/*' => Http::response(['applied' => 2])]);

        $sent = app(PeerPusher::class)->push($this->peer, 2);

        $pages = Http::recorded()->map(fn (array $pair): array => array_column($pair[0]->data()['changes'], 'cursor'));
        $this->assertSame(
            [[array_slice($ids, 0, 2), array_slice($ids, 2, 2), array_slice($ids, 4)], 5, end($ids)],
            [$pages->all(), $sent, $this->peer->fresh()->push_cursor]
        );
    }

    public function testPushRequestsCarryAValidSignatureOverTheBody(): void
    {
        Author::factory()->create();
        Http::fake(['lyra.example/*' => Http::response(['applied' => 1])]);

        app(PeerPusher::class)->push($this->peer);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://lyra.example/api/v1/cluster/apply'
            && (new PeerSignature())->verify(
                self::SECRET,
                'POST',
                '/api/v1/cluster/apply',
                (int) $request->header('X-Cluster-Timestamp')[0],
                $request->body(),
                $request->header('X-Cluster-Signature')[0]
            ));
    }

    public function testAFailedPushKeepsTheCursorRecordsTheErrorAndBacksOff(): void
    {
        Author::factory()->create();
        Http::fake(['lyra.example/*' => Http::response('boom', 500)]);
        $pusher = app(PeerPusher::class);

        try {
            $pusher->push($this->peer);
            $this->fail('Expected the push to fail');
        } catch (\Throwable) {
        }
        $afterFailure = $this->peer->fresh();
        $skipped = $pusher->push($afterFailure);

        $this->assertSame(
            [0, 1, true, 0, 1],
            [
                $afterFailure->push_cursor,
                $afterFailure->push_failures,
                $afterFailure->last_push_error !== null && $afterFailure->next_push_at?->isFuture(),
                $skipped,
                Http::recorded()->count(),
            ]
        );
    }

    public function testASuccessfulPushClearsTheBackoff(): void
    {
        Author::factory()->create();
        $this->peer->forceFill(['push_failures' => 3, 'next_push_at' => now()->subMinute(), 'last_push_error' => 'old'])->save();
        Http::fake(['lyra.example/*' => Http::response(['applied' => 1])]);

        app(PeerPusher::class)->push($this->peer);

        $peer = $this->peer->fresh();
        $this->assertSame([0, null, null], [$peer->push_failures, $peer->next_push_at, $peer->last_push_error]);
    }

    public function testBackoffDoublesFromThirtySecondsUpToAnHour(): void
    {
        $this->assertSame(
            [30, 60, 120, 3600, 3600],
            array_map(PeerPusher::backoffSeconds(...), [1, 2, 3, 8, 50])
        );
    }

    public function testDryRunCountsPendingPacketsWithoutSending(): void
    {
        Author::factory()->count(3)->create();
        Http::fake();

        $count = app(PeerPusher::class)->push($this->peer, 500, true);

        Http::assertNothingSent();
        $this->assertSame([3, 0], [$count, $this->peer->fresh()->push_cursor]);
    }

    public function testPushCommandReportsAndFailsWhenAPeerIsUnreachable(): void
    {
        Author::factory()->create();
        Http::fake(['lyra.example/*' => Http::response('boom', 500)]);

        $this->artisan('cluster:push')->assertExitCode(1);
        $this->artisan('cluster:push', ['--force' => true, '--dry-run' => true])->expectsOutput('Would send 1 changes to lyra')->assertExitCode(0);
    }

    public function testCapturedChangesQueueOneDelayedPushPerBurst(): void
    {
        config(['cluster.push_on_change' => true, 'cluster.push_delay_seconds' => 5]);
        Cache::flush();
        Queue::fake();

        Author::factory()->count(3)->create();

        Queue::assertPushed(PushClusterChanges::class, 1);
    }

    public function testNothingIsQueuedWhenPushOnChangeIsOff(): void
    {
        config(['cluster.push_on_change' => false]);
        Queue::fake();

        Author::factory()->create();

        Queue::assertNothingPushed();
    }

    public function testTheApplyEndpointMergesPushedPacketsAndRejectsUnknownEntities(): void
    {
        Author::factory()->create(['name' => 'Pushed Author']);
        $packets = SyncChange::query()->get()->map(fn (SyncChange $change): array => $change->toPacket())->all();
        Author::withTrashed()->forceDelete();
        SyncChange::query()->delete();
        DB::table('sync_field_clocks')->delete();

        $good = $this->signedPost(['changes' => $packets]);
        $bad = $this->signedPost(['changes' => [['entity' => 'passwords', 'uuid' => 'x']]]);

        $good->assertOk()->assertExactJson(['applied' => count($packets)]);
        $this->assertSame([422, 1], [$bad->status(), Author::query()->where('name', 'Pushed Author')->count()]);
    }

    public function testTheApplyEndpointRejectsAnUnsignedBody(): void
    {
        $this->postJson('/api/v1/cluster/apply', ['changes' => []])->assertStatus(401);
    }

    /**
     * @param array<string, mixed> $payload
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function signedPost(array $payload)
    {
        $body = (string) json_encode($payload);
        $headers = (new PeerSignature())->headers(self::SECRET, 'peer-server', 'POST', '/api/v1/cluster/apply', $body);

        return $this->call('POST', '/api/v1/cluster/apply', [], [], [], $this->transformHeadersToServerVars($headers + [
            'Accept' => 'application/json', 'Content-Type' => 'application/json',
        ]), $body);
    }
}
