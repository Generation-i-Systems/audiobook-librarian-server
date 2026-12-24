<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\ListeningGoal;
use App\Models\SyncChange;
use App\Models\User;
use App\Models\UserList;
use App\Models\UserListInvite;
use App\Models\UserListItem;
use App\Models\UserListMember;
use App\Services\Cluster\ChangeApplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ListSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true]);
        $this->owner = User::factory()->create();
        $this->book = Book::factory()->create();
    }

    private function list(string $name = 'To read'): UserList
    {
        return UserList::query()->create([
            'user_id' => $this->owner->id,
            'string_id' => (string) Str::uuid(),
            'name' => $name,
            'sort_mode' => UserList::SORT_MANUAL,
            'is_default' => false,
            'created_at' => 1_700_000_000_000,
            'updated_at' => 1_700_000_000_000,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function packets(): array
    {
        return SyncChange::query()->orderBy('id')->get()->map->toPacket()->all();
    }

    /**
     * @param array<int, array<string, mixed>> $packets
     */
    private function replay(array $packets): void
    {
        foreach ($packets as $packet) {
            app(ChangeApplier::class)->apply($packet);
        }
    }

    private function wipeLocalCopies(): void
    {
        DB::table('user_lists')->delete();
        DB::table('listening_goals')->delete();
        DB::table('sync_field_clocks')->whereIn('entity', [
            'user_lists', 'user_list_items', 'user_list_members', 'user_list_invites', 'listening_goals',
        ])->delete();
    }

    public function testAListWithItsItemsMembersAndInvitesRoundTripsToAnotherDatabase(): void
    {
        $list = $this->list();
        $editor = User::factory()->create();
        UserListItem::query()->create([
            'user_list_id' => $list->id, 'book_id' => $this->book->id, 'added_at' => 5, 'position' => 2,
            'added_by' => $editor->id, 'note' => 'soon', 'updated_at' => 6,
        ]);
        UserListMember::query()->create([
            'user_list_id' => $list->id, 'user_id' => $editor->id, 'role' => 'editor', 'status' => 'accepted',
            'invited_by' => $this->owner->id, 'invited_via' => 'code', 'created_at' => 7, 'accepted_at' => 8,
        ]);
        UserListInvite::query()->create([
            'user_list_id' => $list->id, 'code' => 'ABC123', 'role' => 'viewer', 'created_by' => $this->owner->id,
            'expires_at' => 99, 'use_count' => 3, 'created_at' => 9,
        ]);
        $uuid = (string) $list->getAttribute('sync_uuid');
        $packets = $this->packets();
        DB::table('user_lists')->delete();
        DB::table('sync_field_clocks')->where('entity', 'like', 'user_list%')->delete();

        $this->replay($packets);

        $restored = UserList::query()->where('sync_uuid', $uuid)->firstOrFail();
        $this->assertSame(
            [
                'To read', $this->owner->id, [$this->book->id, 2, $editor->id, 'soon'],
                ['editor', 'accepted', $this->owner->id], ['viewer', 3, $this->owner->id],
            ],
            [
                $restored->name,
                $restored->user_id,
                [
                    $restored->items()->firstOrFail()->book_id,
                    $restored->items()->firstOrFail()->position,
                    $restored->items()->firstOrFail()->added_by,
                    $restored->items()->firstOrFail()->note,
                ],
                [
                    $restored->members()->firstOrFail()->role,
                    $restored->members()->firstOrFail()->status,
                    $restored->members()->firstOrFail()->invited_by,
                ],
                [
                    $restored->invites()->firstOrFail()->role,
                    $restored->invites()->firstOrFail()->use_count,
                    $restored->invites()->firstOrFail()->created_by,
                ],
            ]
        );
    }

    public function testDeletingAListRemovesItAndItsItemsOnThePeerAndAStaleCreateDoesNotBringItBack(): void
    {
        $list = $this->list();
        UserListItem::query()->create([
            'user_list_id' => $list->id, 'book_id' => $this->book->id, 'added_at' => 5, 'position' => 0, 'updated_at' => 6,
        ]);
        $created = $this->packets();
        $list->delete();
        $deleted = array_slice($this->packets(), count($created));

        $this->replay($deleted);
        $afterDelete = [DB::table('user_lists')->count(), DB::table('user_list_items')->count()];
        $this->replay($created);

        $this->assertSame(
            [[0, 0], [0, 0]],
            [$afterDelete, [DB::table('user_lists')->count(), DB::table('user_list_items')->count()]]
        );
    }

    public function testDeletionOfAListThisServerNeverSawStillBlocksOlderWrites(): void
    {
        $list = $this->list();
        $created = $this->packets();
        $list->delete();
        $deleted = array_slice($this->packets(), count($created));
        DB::table('sync_field_clocks')->where('entity', 'user_lists')->delete();

        $this->replay($deleted);
        $this->replay($created);

        $this->assertSame(0, DB::table('user_lists')->count());
    }

    public function testItemRemovalSyncsAsAHardDelete(): void
    {
        $list = $this->list();
        $item = UserListItem::query()->create([
            'user_list_id' => $list->id, 'book_id' => $this->book->id, 'added_at' => 5, 'position' => 0, 'updated_at' => 6,
        ]);
        $created = $this->packets();
        $item->delete();
        $deleted = array_slice($this->packets(), count($created));
        DB::table('user_list_items')->delete();
        DB::table('sync_field_clocks')->where('entity', 'user_list_items')->delete();

        $this->replay($created);
        $afterCreate = DB::table('user_list_items')->count();
        $this->replay($deleted);

        $this->assertSame([1, 0], [$afterCreate, DB::table('user_list_items')->count()]);
    }

    public function testAGoalSyncsWithItsUserGenreAndAuthorRelations(): void
    {
        $author = Author::factory()->create();
        $goal = ListeningGoal::query()->create([
            'user_id' => $this->owner->id, 'period_type' => 'week', 'metric' => 'author_hours', 'target_minutes' => 300,
            'author_id' => $author->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'is_active' => true,
        ]);
        $uuid = (string) $goal->getAttribute('sync_uuid');
        $packets = $this->packets();
        $this->wipeLocalCopies();

        $this->replay($packets);

        $restored = ListeningGoal::query()->where('sync_uuid', $uuid)->firstOrFail();
        $this->assertSame(
            [$this->owner->id, $author->id, 'week', 'author_hours', 300, '2026-12-01', '2026-12-31', true],
            [
                $restored->user_id, $restored->author_id, $restored->period_type, $restored->metric,
                $restored->target_minutes, $restored->start_date?->toDateString(), $restored->end_date?->toDateString(),
                $restored->is_active,
            ]
        );
    }

    public function testAGoalForAnUnknownUserIsSkippedWithoutError(): void
    {
        ListeningGoal::query()->create([
            'user_id' => $this->owner->id, 'period_type' => 'day', 'metric' => 'total_hours', 'target_minutes' => 30,
            'is_active' => true,
        ]);
        $packet = $this->packets()[count($this->packets()) - 1];
        $this->wipeLocalCopies();
        $packet['relations']['user'][0] = (string) Str::uuid();

        $changed = app(ChangeApplier::class)->apply($packet);

        $this->assertSame([[], 0], [$changed, DB::table('listening_goals')->count()]);
    }

    public function testRescanRecordsExistingListsAndGoalsOnce(): void
    {
        config(['cluster.enabled' => false]);
        $this->list();
        ListeningGoal::query()->create([
            'user_id' => $this->owner->id, 'period_type' => 'day', 'metric' => 'total_hours', 'target_minutes' => 30,
            'is_active' => true,
        ]);
        config(['cluster.enabled' => true]);

        $this->artisan('cluster:rescan')->assertExitCode(0);
        $first = SyncChange::query()->whereIn('entity', ['user_lists', 'listening_goals'])->count();
        $this->artisan('cluster:rescan')->assertExitCode(0);

        $this->assertSame(
            [2, 2],
            [$first, SyncChange::query()->whereIn('entity', ['user_lists', 'listening_goals'])->count()]
        );
    }

    public function testRescanRecordsDeletionsMadeWithoutModelEventsOnceAndWithTheirKeys(): void
    {
        $list = $this->list();
        UserListItem::query()->create([
            'user_list_id' => $list->id, 'book_id' => $this->book->id, 'added_at' => 5, 'position' => 0, 'updated_at' => 6,
        ]);
        $itemKeys = SyncChange::query()->where('entity', 'user_list_items')->firstOrFail()->payload['keys'];
        DB::table('user_list_items')->delete();
        DB::table('user_lists')->delete();

        $this->artisan('cluster:rescan', ['--dry-run' => true])->assertExitCode(0);
        $this->artisan('cluster:rescan')->assertExitCode(0);
        $this->artisan('cluster:rescan')->assertExitCode(0);

        $deletions = SyncChange::query()->whereIn('entity', ['user_lists', 'user_list_items'])
            ->get()->filter(fn (SyncChange $change): bool => isset($change->payload['fields']['_deleted']));
        $this->assertSame(
            [2, $itemKeys],
            [$deletions->count(), $deletions->firstWhere('entity', 'user_list_items')->payload['keys']]
        );
    }
}
