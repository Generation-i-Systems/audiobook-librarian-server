<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Book;
use App\Models\BookPosition;
use App\Models\Bookmark;
use App\Models\FavoriteAuthor;
use App\Models\ListeningEvent;
use App\Models\SyncChange;
use App\Models\User;
use App\Models\UserBookStatus;
use App\Services\Cluster\ChangeApplier;
use App\Services\Cluster\RecordIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class KeyedSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true]);
        $this->user = User::factory()->create();
        $this->book = Book::factory()->create();
    }

    private function position(array $overrides = []): BookPosition
    {
        return BookPosition::query()->create($overrides + [
            'user_id' => $this->user->id,
            'book_id' => $this->book->id,
            'device_id' => 'phone',
            'position_ms' => 60_000,
            'progress_percentage' => 12.5,
            'completed' => false,
            'last_event_timestamp_ms' => 1_700_000_000_000,
            'last_event_id' => 'event-1',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function packetsFor(string $entity): array
    {
        return SyncChange::query()->where('entity', $entity)->orderBy('id')->get()->map->toPacket()->all();
    }

    public function testAPositionIsRecordedUnderAnIdentityDerivedFromItsKeyValues(): void
    {
        $this->position();

        $change = SyncChange::query()->where('entity', 'book_positions')->firstOrFail();

        $keys = ['user' => $this->user->sync_uuid, 'book' => $this->book->sync_uuid, 'device_id' => 'phone'];
        $this->assertSame(
            [$keys, RecordIdentity::derive('book_positions', $keys), 60_000],
            [$change->payload['keys'], $change->record_uuid, $change->payload['fields']['position_ms'][0]]
        );
    }

    public function testTheSameKeyValuesGiveTheSameIdentityOnAnyServer(): void
    {
        $keys = ['user' => 'u-1', 'book' => 'b-1', 'device_id' => 'phone'];

        $this->assertSame(
            [RecordIdentity::derive('book_positions', $keys), true],
            [RecordIdentity::derive('book_positions', $keys), RecordIdentity::derive('book_progress', $keys) !== RecordIdentity::derive('book_positions', $keys)]
        );
    }

    public function testUsersAndBooksAreRecordedBeforeTheRowThatPointsAtThem(): void
    {
        $this->position();

        $this->assertSame(['users', 'books', 'book_positions'], SyncChange::query()->orderBy('id')->pluck('entity')->unique()->values()->all());
    }

    public function testARowWithAnIncompleteKeyIsNotRecorded(): void
    {
        BookPosition::query()->create([
            'user_id' => $this->user->id,
            'book_id' => $this->book->id,
            'device_id' => '',
            'position_ms' => 1,
            'progress_percentage' => 0,
            'completed' => false,
            'last_event_timestamp_ms' => 1,
            'last_event_id' => 'event-1',
        ]);

        $this->assertSame(0, SyncChange::query()->where('entity', 'book_positions')->count());
    }

    public function testAPositionRoundTripsThroughAnotherDatabaseAndKeepsNewerLocalFields(): void
    {
        $position = $this->position();
        $position->update(['position_ms' => 90_000]);
        $packets = $this->packetsFor('book_positions');
        BookPosition::query()->delete();
        DB::table('sync_field_clocks')->where('entity', 'book_positions')->delete();

        foreach ($packets as $packet) {
            app(ChangeApplier::class)->apply($packet);
        }

        $row = DB::table('book_positions')->first();
        $this->assertSame([1, 90_000, 'phone'], [DB::table('book_positions')->count(), $row->position_ms, $row->device_id]);
    }

    public function testAHardDeleteRemovesTheRowOnThePeerAndANewerWriteBringsItBack(): void
    {
        $favorite = FavoriteAuthor::query()->create(['user_id' => $this->user->id, 'author_name' => 'Iain Banks']);
        $created = $this->packetsFor('favorite_authors');
        $favorite->delete();
        $deleted = array_slice($this->packetsFor('favorite_authors'), 1);
        $apply = fn (array $packets) => array_map(fn (array $packet) => app(ChangeApplier::class)->apply($packet), $packets);

        $apply($deleted);
        $afterDelete = DB::table('favorite_authors')->count();
        $apply($created);
        $afterStaleCreate = DB::table('favorite_authors')->count();
        FavoriteAuthor::query()->create(['user_id' => $this->user->id, 'author_name' => 'Iain Banks']);
        $apply(array_slice($this->packetsFor('favorite_authors'), 2));

        $this->assertSame([0, 0, 1], [$afterDelete, $afterStaleCreate, DB::table('favorite_authors')->count()]);
    }

    public function testPacketsForUnknownUsersOrBooksAreSkippedWithoutError(): void
    {
        $this->position();
        $packet = $this->packetsFor('book_positions')[0];
        BookPosition::query()->delete();
        $packet['keys']['book'] = (string) Str::uuid();

        $changed = app(ChangeApplier::class)->apply($packet);

        $this->assertSame([[], 0], [$changed, DB::table('book_positions')->count()]);
    }

    public function testBookmarksSyncTheirBookAsARelationAndSoftDeletes(): void
    {
        $bookmark = Bookmark::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->book->id, 'string_id' => 'bm-1']);
        $bookmark->delete();
        $packets = $this->packetsFor('bookmarks');
        Bookmark::withTrashed()->forceDelete();
        DB::table('sync_field_clocks')->where('entity', 'bookmarks')->delete();

        foreach ($packets as $packet) {
            app(ChangeApplier::class)->apply($packet);
        }

        $restored = Bookmark::withTrashed()->firstOrFail();
        $this->assertSame([$this->book->id, 'bm-1', true], [$restored->book_id, $restored->string_id, $restored->trashed()]);
    }

    public function testStatusesAndFavoriteAuthorsSyncByTheirNaturalKeys(): void
    {
        UserBookStatus::factory()->create(['user_id' => $this->user->id, 'book_id' => $this->book->id, 'status' => 'READ']);
        FavoriteAuthor::query()->create(['user_id' => $this->user->id, 'author_name' => 'Terry Pratchett']);
        $packets = array_merge($this->packetsFor('user_book_status'), $this->packetsFor('favorite_authors'));
        DB::table('user_book_status')->delete();
        DB::table('favorite_authors')->delete();
        DB::table('sync_field_clocks')->whereIn('entity', ['user_book_status', 'favorite_authors'])->delete();

        foreach ($packets as $packet) {
            app(ChangeApplier::class)->apply($packet);
        }

        $this->assertSame(
            ['READ', 'Terry Pratchett'],
            [DB::table('user_book_status')->value('status'), DB::table('favorite_authors')->value('author_name')]
        );
    }

    public function testListeningEventsSyncImmutablyWithTheirUserAndBook(): void
    {
        $event = \Database\Factories\ListeningEventFactory::new()->create([
            'user_id' => $this->user->id,
            'book_id' => $this->book->id,
            'metadata' => ['speed' => 1.25],
        ]);
        $packets = $this->packetsFor('listening_events');
        DB::table('listening_events')->delete();
        DB::table('sync_field_clocks')->where('entity', 'listening_events')->delete();

        foreach ($packets as $packet) {
            app(ChangeApplier::class)->apply($packet);
            app(ChangeApplier::class)->apply($packet);
        }

        $rebuilt = ListeningEvent::query()->findOrFail($event->id);
        $this->assertSame(
            [1, $this->user->id, $this->book->id, ['speed' => 1.25]],
            [ListeningEvent::query()->count(), $rebuilt->user_id, $rebuilt->book_id, $rebuilt->metadata]
        );
    }

    public function testRescanRecordsExistingKeyedRowsOnceWithoutAPrimaryKey(): void
    {
        config(['cluster.enabled' => false]);
        $this->position();
        config(['cluster.enabled' => true]);

        $this->artisan('cluster:rescan', ['--table' => 'book_positions'])->expectsOutput('Recorded 1 changes for book_positions')->assertSuccessful();
        $this->artisan('cluster:rescan', ['--table' => 'book_positions'])->expectsOutput('Recorded 0 changes for book_positions')->assertSuccessful();
    }
}
