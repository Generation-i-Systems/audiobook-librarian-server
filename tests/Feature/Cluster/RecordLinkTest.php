<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\ClusterPeer;
use App\Models\SyncChange;
use App\Services\Cluster\PeerSignature;
use App\Services\Cluster\RecordLinker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecordLinkTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'link-test-secret';

    public function testSameNamesAdoptThePeersUuidIgnoringCaseAndOthersAreCounted(): void
    {
        $same = Author::factory()->create(['name' => 'Iain M. Banks']);
        $already = Author::factory()->create(['name' => 'Ursula Le Guin']);
        Author::factory()->create(['name' => 'Local Only']);
        $remoteUuid = (string) Str::uuid();

        $result = app(RecordLinker::class)->link('authors', [
            ['uuid' => $remoteUuid, 'key' => 'iain m. banks'],
            ['uuid' => (string) $already->sync_uuid, 'key' => 'Ursula Le Guin'],
            ['uuid' => (string) Str::uuid(), 'key' => 'Remote Only'],
        ], false);

        $this->assertSame(
            [['linked' => 1, 'already' => 1, 'unmatched' => 1, 'ambiguous' => 0], $remoteUuid],
            [$result, $same->fresh()->getAttribute('sync_uuid')]
        );
    }

    public function testBooksAreMatchedByDirectoryPath(): void
    {
        $book = Book::factory()->create(['directory_path' => 'Author/Title']);
        $uuid = (string) Str::uuid();

        app(RecordLinker::class)->link('books', [['uuid' => $uuid, 'key' => 'Author/Title']], false);

        $this->assertSame($uuid, $book->fresh()->getAttribute('sync_uuid'));
    }

    public function testDuplicateKeysOnEitherSideAreSkippedInsteadOfGuessed(): void
    {
        Author::factory()->create(['name' => 'Twin']);
        Author::factory()->create(['name' => 'TWIN']);
        Author::factory()->create(['name' => 'Solo']);
        $before = Author::query()->pluck('sync_uuid')->all();

        $result = app(RecordLinker::class)->link('authors', [
            ['uuid' => (string) Str::uuid(), 'key' => 'Twin'],
            ['uuid' => (string) Str::uuid(), 'key' => 'Solo'],
            ['uuid' => (string) Str::uuid(), 'key' => 'Solo'],
        ], false);

        $this->assertSame([3, 0, $before], [$result['ambiguous'], $result['linked'], Author::query()->pluck('sync_uuid')->all()]);
    }

    public function testDryRunChangesNothingAndLinkingMovesClocksToTheNewUuid(): void
    {
        config(['cluster.enabled' => true]);
        $author = Author::factory()->create(['name' => 'Moved']);
        $old = (string) $author->sync_uuid;
        $new = (string) Str::uuid();
        $records = [['uuid' => $new, 'key' => 'Moved']];

        $dry = app(RecordLinker::class)->link('authors', $records, true);
        $afterDry = $author->fresh()->getAttribute('sync_uuid');
        app(RecordLinker::class)->link('authors', $records, false);

        $this->assertSame(
            [1, $old, $new, 0, true],
            [
                $dry['linked'], $afterDry, $author->fresh()->getAttribute('sync_uuid'),
                DB::table('sync_field_clocks')->where('record_uuid', $old)->count(),
                SyncChange::query()->where('record_uuid', $new)->exists(),
            ]
        );
    }

    public function testIdentitiesEndpointPagesThroughEveryRecordWithItsMatchKey(): void
    {
        config(['cluster.enabled' => true]);
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => self::SECRET]);
        $authors = Author::factory()->count(3)->create();
        $path = '/api/v1/cluster/identities?cursor=0&entity=authors&limit=2';
        $headers = (new PeerSignature())->headers(self::SECRET, 'peer', 'GET', $path, '');

        $response = $this->withHeaders($headers + ['Accept' => 'application/json'])->get($path);

        $response->assertOk();
        $this->assertSame(
            [[$authors[0]->sync_uuid, $authors[0]->name], [$authors[1]->sync_uuid, $authors[1]->name], true],
            [
                [$response->json('records.0.uuid'), $response->json('records.0.key')],
                [$response->json('records.1.uuid'), $response->json('records.1.key')],
                $response->json('has_more'),
            ]
        );
    }

    public function testCommandLinksFromThePeerAndRefusesOnceChangesWereCaptured(): void
    {
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => self::SECRET]);
        $author = Author::factory()->create(['name' => 'Paired']);
        $uuid = (string) Str::uuid();
        Http::fake(['lyra.example/*' => Http::response(['records' => [['uuid' => $uuid, 'key' => 'Paired']], 'next_cursor' => 1, 'has_more' => false])]);

        $this->artisan('cluster:link-records', ['peer' => 'lyra', '--entity' => ['authors']])
            ->expectsOutputToContain('authors: Linked 1')->assertExitCode(0);
        $linked = $author->fresh()->getAttribute('sync_uuid');
        SyncChange::query()->create(['change_uuid' => (string) Str::uuid(), 'entity' => 'authors', 'record_uuid' => $uuid, 'op' => 'upsert', 'hlc' => '1700000000000-00000-x', 'origin' => 'x', 'payload' => []]);
        $this->artisan('cluster:link-records', ['peer' => 'lyra', '--entity' => ['authors']])->assertExitCode(1);

        $this->assertSame($uuid, $linked);
    }

    public function testUnknownEntitiesAreRejected(): void
    {
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => self::SECRET]);

        $this->artisan('cluster:link-records', ['peer' => 'lyra', '--entity' => ['listening_events']])->assertExitCode(1);
    }
}
