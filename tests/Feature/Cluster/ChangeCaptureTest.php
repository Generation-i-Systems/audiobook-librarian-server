<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\Genre;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\SyncChange;
use App\Traits\HasSyncUuid;
use App\Services\Cluster\ClusterClock;
use App\Services\Cluster\SyncContext;
use App\Services\Cluster\SyncSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChangeCaptureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true]);
    }

    public function testCreatingAnAuthorRecordsEveryFieldWithOneSharedClock(): void
    {
        $author = Author::factory()->create(['name' => 'Ursula Le Guin']);

        $change = SyncChange::query()->firstOrFail();

        $this->assertSame(
            [
                'entity' => 'authors',
                'record_uuid' => $author->sync_uuid,
                'op' => 'upsert',
                'origin' => (new ClusterClock())->serverId(),
                'payload' => [
                    'keys' => [],
                    'fields' => ['name' => ['Ursula Le Guin', $change->hlc], 'deleted_at' => [null, $change->hlc]],
                    'relations' => [],
                ],
            ],
            [
                'entity' => $change->entity,
                'record_uuid' => $change->record_uuid,
                'op' => $change->op,
                'origin' => $change->origin,
                'payload' => $change->payload,
            ]
        );
    }

    public function testNothingIsCapturedUnlessClusterIsEnabled(): void
    {
        config(['cluster.enabled' => false]);

        Author::factory()->create();

        $this->assertSame(0, SyncChange::query()->count());
    }

    public function testWritesMadeWhileApplyingARemoteChangeAreNotCaptured(): void
    {
        app(SyncContext::class)->applying(fn () => Author::factory()->create());

        $this->assertSame(0, SyncChange::query()->count());
    }

    public function testUpdatingOneFieldRecordsOnlyThatField(): void
    {
        $genre = Genre::factory()->create(['name' => 'Fantasy']);
        SyncChange::query()->delete();

        $genre->update(['name' => 'Epic Fantasy']);

        $change = SyncChange::query()->firstOrFail();
        $this->assertSame(['name' => ['Epic Fantasy', $change->hlc]], $change->payload['fields']);
    }

    public function testASaveThatChangesNoSyncedFieldRecordsNothing(): void
    {
        $author = Author::factory()->create();
        SyncChange::query()->delete();

        $author->touch();

        $this->assertSame(0, SyncChange::query()->count());
    }

    public function testSoftDeleteAndRestoreRecordTheDeletedAtField(): void
    {
        $author = Author::factory()->create();
        SyncChange::query()->delete();

        $author->delete();
        $author->restore();

        $changes = SyncChange::query()->orderBy('id')->get();
        $this->assertSame(
            [true, true, true, false],
            [
                $changes->count() === 2,
                array_keys($changes[0]->payload['fields']) === ['deleted_at'],
                $changes[0]->payload['fields']['deleted_at'][0] !== null,
                $changes[1]->payload['fields']['deleted_at'][0] !== null,
            ]
        );
    }

    public function testHardDeleteIsNotRecorded(): void
    {
        $author = Author::factory()->create();
        SyncChange::query()->delete();

        $author->forceDelete();

        $this->assertSame(0, SyncChange::query()->count());
    }

    public function testClocksOnLaterChangesAreStrictlyGreater(): void
    {
        $author = Author::factory()->create(['name' => 'A']);
        $author->update(['name' => 'B']);
        $author->update(['name' => 'C']);

        $stamps = SyncChange::query()->orderBy('id')->pluck('hlc')->all();
        $sorted = $stamps;
        sort($sorted, SORT_STRING);

        $this->assertSame([3, true], [count($stamps), $stamps === $sorted && count(array_unique($stamps)) === 3]);
    }

    public function testBookRelationsAreRecordedAsUuidsAfterTheirRelatedRecords(): void
    {
        $authors = Author::factory()->count(2)->create();
        $publisher = Publisher::factory()->create();
        $series = Series::factory()->create();
        $book = Book::factory()->create(['publisher_id' => $publisher->getKey()]);
        $book->authors()->attach($authors->pluck('id'));
        $book->series()->attach($series->getKey(), ['series_number' => '3']);
        SyncChange::query()->delete();
        app('db')->table('sync_field_clocks')->delete();

        $book->update(['title' => 'Changed']);

        $changes = SyncChange::query()->orderBy('id')->get();
        $bookChange = $changes->last();
        $expectedAuthors = $authors->map(fn (Author $author): ?string => $author->sync_uuid)->sort()->values()->all();
        $seriesUuid = (string) $series->getAttribute('sync_uuid');
        $publisherUuid = (string) $publisher->getAttribute('sync_uuid');

        $this->assertSame(
            [
                'order' => ['authors', 'authors', 'series', 'publishers', 'books'],
                'authors' => $expectedAuthors,
                'series' => [['uuid' => $seriesUuid, 'number' => '3']],
                'publisher' => $publisherUuid,
                'title' => 'Changed',
            ],
            [
                'order' => $changes->pluck('entity')->all(),
                'authors' => $bookChange->payload['relations']['authors'][0],
                'series' => $bookChange->payload['relations']['series'][0],
                'publisher' => $bookChange->payload['relations']['publisher'][0],
                'title' => $bookChange->payload['fields']['title'][0],
            ]
        );
    }

    public function testUnchangedRelationsAreNotRecordedAgain(): void
    {
        $author = Author::factory()->create();
        $book = Book::factory()->create();
        $book->authors()->attach($author->id);
        $book->update(['title' => 'First']);
        SyncChange::query()->delete();

        $book->update(['title' => 'Second']);

        $change = SyncChange::query()->firstOrFail();
        $this->assertSame([], $change->payload['relations']);
    }

    public function testEveryUuidEntityMapsToItsOwnTableAndUsesTheSyncUuidTrait(): void
    {
        $actual = [];
        foreach (array_filter(SyncSchema::names(), fn (string $name): bool => ! SyncSchema::isKeyed($name)) as $entity) {
            $class = SyncSchema::model($entity);
            $actual[$entity] = (new $class())->getTable() === $entity
                && in_array(HasSyncUuid::class, class_uses_recursive($class), true);
        }

        $this->assertSame(array_fill_keys(array_keys($actual), true), $actual);
        $this->assertContains('books', array_keys($actual));
    }
}
