<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Services\Cluster\ChangeApplier;
use App\Services\Cluster\PendingChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConvergenceTest extends TestCase
{
    use RefreshDatabase;

    private const UUID = 'cccccccc-0000-4000-8000-000000000001';

    /**
     * Partial updates from two servers touching the same fields at different times.
     *
     * @return array<int, array<string, mixed>>
     */
    private function packets(): array
    {
        $packet = fn (string $hlc, array $fields): array => [
            'entity' => 'authors',
            'uuid' => self::UUID,
            'hlc' => $hlc,
            'fields' => array_map(fn (mixed $value): array => [$value, $hlc], $fields),
        ];

        return [
            $packet('1700000001000-00000-a', ['name' => 'First', 'deleted_at' => null]),
            $packet('1700000002000-00000-b', ['name' => 'Second']),
            $packet('1700000003000-00000-a', ['deleted_at' => '2026-01-01 00:00:00']),
            $packet('1700000004000-00000-b', ['name' => 'Fourth']),
            $packet('1700000005000-00000-a', ['deleted_at' => null]),
        ];
    }

    private function reset(): void
    {
        Author::withTrashed()->forceDelete();
        DB::table('sync_field_clocks')->delete();
    }

    /**
     * @param array<int, array<string, mixed>> $packets
     * @return array{0: string|null, 1: mixed}
     */
    private function outcome(array $packets): array
    {
        $this->reset();
        foreach ($packets as $packet) {
            app(ChangeApplier::class)->apply($packet);
        }
        app(PendingChanges::class)->retry();
        $row = DB::table('authors')->where('sync_uuid', self::UUID)->first(['name', 'deleted_at']);

        return [$row?->name, $row?->deleted_at];
    }

    public function testApplyingTheSamePacketsInAnyOrderGivesTheNewestValueOfEveryField(): void
    {
        $packets = $this->packets();
        mt_srand(7);
        $outcomes = [];
        for ($run = 0; $run < 25; $run++) {
            shuffle($packets);
            $outcomes[] = $this->outcome($packets);
        }

        $this->assertSame(array_fill(0, 25, ['Fourth', null]), $outcomes);
    }

    public function testDuplicateDeliveryChangesNothing(): void
    {
        $packets = $this->packets();

        $this->assertSame($this->outcome($packets), $this->outcome(array_merge($packets, $packets, array_reverse($packets))));
    }

    public function testTwoServersThatSawDifferentHalvesConvergeAfterExchangingEverything(): void
    {
        $packets = $this->packets();
        $serverA = [$packets[0], $packets[2], $packets[3]];
        $serverB = [$packets[1], $packets[4]];

        $a = $this->outcome(array_merge($serverA, $serverB));
        $b = $this->outcome(array_merge($serverB, $serverA));

        $this->assertSame([['Fourth', null], ['Fourth', null]], [$a, $b]);
    }

    public function testAListItemArrivingBeforeItsListIsHeldAndAppliedWhenTheListArrives(): void
    {
        config(['cluster.enabled' => true]);
        $owner = \App\Models\User::factory()->create();
        $book = \App\Models\Book::factory()->create();
        $list = \App\Models\UserList::query()->create([
            'user_id' => $owner->id, 'string_id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'L', 'sort_mode' => 'added',
            'is_default' => false, 'created_at' => 1, 'updated_at' => 1,
        ]);
        \App\Models\UserListItem::query()->create(['user_list_id' => $list->id, 'book_id' => $book->id, 'added_at' => 1, 'position' => 0, 'updated_at' => 1]);
        $packets = \App\Models\SyncChange::query()->whereIn('entity', ['user_lists', 'user_list_items'])->orderBy('id')->get()
            ->map(fn (\App\Models\SyncChange $change): array => $change->toPacket())->all();
        DB::table('user_list_items')->delete();
        DB::table('user_lists')->delete();
        DB::table('sync_field_clocks')->whereIn('entity', ['user_lists', 'user_list_items'])->delete();

        foreach (array_reverse($packets) as $packet) {
            app(ChangeApplier::class)->apply($packet);
        }
        $held = app(PendingChanges::class)->count();
        app(PendingChanges::class)->retry();

        $this->assertSame([true, [1, 1], 0], [$held > 0, [DB::table('user_lists')->count(), DB::table('user_list_items')->count()], app(PendingChanges::class)->count()]);
    }

    public function testPendingCommandReportsRetriesAndPrunesHeldPackets(): void
    {
        app(ChangeApplier::class)->apply([
            'entity' => 'authors', 'uuid' => self::UUID, 'hlc' => '1700000002000-00000-b',
            'fields' => ['name' => ['Partial', '1700000002000-00000-b']],
        ]);

        $this->artisan('cluster:pending')->expectsOutput('1 packets are waiting for records that have not arrived')->assertExitCode(0);
        DB::table('sync_pending_changes')->update(['created_at' => now()->subDays(40)]);
        $this->artisan('cluster:pending', ['--prune' => 30, '--dry-run' => true])->expectsOutput('Would delete 1 held packets older than 30 days')->assertExitCode(0);
        $this->artisan('cluster:pending', ['--prune' => 30])->assertExitCode(0);

        $this->assertSame(0, app(PendingChanges::class)->count());
    }
}
