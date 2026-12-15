<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\Series;
use App\Models\SyncChange;
use App\Services\Cluster\ChangeApplier;
use App\Services\Cluster\ClusterClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChangeApplierTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = '1700000000000-00000-peer';

    private const MID = '1700000005000-00000-peer';

    private const NEW = '1700000009000-00000-peer';

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $relations
     * @return array<string, mixed>
     */
    private function packet(string $entity, string $uuid, array $fields, array $relations = [], string $hlc = self::NEW): array
    {
        return [
            'id' => (string) Str::uuid(),
            'entity' => $entity,
            'uuid' => $uuid,
            'op' => 'upsert',
            'hlc' => $hlc,
            'origin' => 'peer',
            'fields' => $fields,
            'relations' => $relations,
        ];
    }

    private function applier(): ChangeApplier
    {
        return app(ChangeApplier::class);
    }

    public function testAppliesANewRecordWithItsUuidAndDoesNotCaptureItAgain(): void
    {
        config(['cluster.enabled' => true]);
        $uuid = (string) Str::uuid();

        $changed = $this->applier()->apply($this->packet('authors', $uuid, [
            'name' => ['Octavia Butler', self::OLD],
            'deleted_at' => [null, self::OLD],
        ]));

        $this->assertSame(
            [['name', 'deleted_at'], 'Octavia Butler', 0],
            [$changed, Author::query()->where('sync_uuid', $uuid)->value('name'), SyncChange::query()->count()]
        );
    }

    public function testApplyingTheSamePacketTwiceChangesNothingTheSecondTime(): void
    {
        $uuid = (string) Str::uuid();
        $packet = $this->packet('authors', $uuid, ['name' => ['Once', self::OLD], 'deleted_at' => [null, self::OLD]]);

        $this->applier()->apply($packet);
        $second = $this->applier()->apply($packet);

        $this->assertSame([[], 1], [$second, Author::query()->where('sync_uuid', $uuid)->count()]);
    }

    public function testMergesPerFieldSoANewerFieldWinsWhileAnOlderOneLoses(): void
    {
        $uuid = (string) Str::uuid();
        $this->applier()->apply($this->packet('genres', $uuid, [
            'name' => ['Local name', self::NEW],
            'emoji' => ['A', self::OLD],
            'icon_path' => [null, self::OLD],
            'is_fiction' => [true, self::OLD],
            'deleted_at' => [null, self::OLD],
        ]));

        $changed = $this->applier()->apply($this->packet('genres', $uuid, [
            'name' => ['Stale name', self::MID],
            'emoji' => ['B', self::MID],
        ]));

        $genre = DB::table('genres')->where('sync_uuid', $uuid)->first();
        $this->assertSame([['emoji'], 'Local name', 'B'], [$changed, $genre->name, $genre->emoji]);
    }

    public function testASoftDeleteLosesToANewerRestoreAndWinsOverAnOlderOne(): void
    {
        $uuid = (string) Str::uuid();
        $this->applier()->apply($this->packet('authors', $uuid, ['name' => ['X', self::OLD], 'deleted_at' => [null, self::OLD]]));

        $this->applier()->apply($this->packet('authors', $uuid, ['deleted_at' => ['2026-12-01T00:00:00.000000Z', self::MID]]));
        $afterDelete = Author::withTrashed()->where('sync_uuid', $uuid)->firstOrFail()->trashed();
        $this->applier()->apply($this->packet('authors', $uuid, ['deleted_at' => [null, self::NEW]]));
        $afterRestore = Author::withTrashed()->where('sync_uuid', $uuid)->firstOrFail()->trashed();
        $this->applier()->apply($this->packet('authors', $uuid, ['deleted_at' => ['2026-12-02T00:00:00.000000Z', self::MID]]));
        $afterStaleDelete = Author::withTrashed()->where('sync_uuid', $uuid)->firstOrFail()->trashed();

        $this->assertSame([true, false, false], [$afterDelete, $afterRestore, $afterStaleDelete]);
    }

    public function testObservingAFutureClockMovesTheLocalClockPastIt(): void
    {
        $future = sprintf('%013d-%05d-peer', (int) (microtime(true) * 1000) + 7_200_000, 4);
        $this->applier()->apply($this->packet('authors', (string) Str::uuid(), [
            'name' => ['Future', $future],
            'deleted_at' => [null, $future],
        ], [], $future));

        $this->assertGreaterThan($future, (new ClusterClock())->nextStamp());
    }

    public function testPartialChangeForAnUnknownRecordIsSkipped(): void
    {
        $changed = $this->applier()->apply($this->packet('authors', (string) Str::uuid(), ['name' => ['Ghost', self::OLD]]));

        $this->assertSame([[], 0], [$changed, Author::query()->count()]);
    }

    public function testUnknownEntityIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->applier()->apply($this->packet('passwords', (string) Str::uuid(), ['x' => [1, self::OLD]]));
    }

    public function testRecordedChangesRebuildTheSameLibraryWhenAppliedInOrder(): void
    {
        config(['cluster.enabled' => true]);
        $authors = Author::factory()->count(2)->create();
        $series = Series::factory()->create();
        $book = Book::factory()->create(['title' => 'Round trip']);
        $book->authors()->attach($authors->pluck('id'));
        $book->series()->attach($series->getKey(), ['series_number' => '2']);
        $book->update(['description' => 'Updated']);

        $packets = SyncChange::query()->orderBy('id')->get()->map->toPacket()->all();
        $expected = [
            'title' => 'Round trip',
            'authors' => $authors->map(fn (Author $a): ?string => $a->sync_uuid)->sort()->values()->all(),
            'series' => [[(string) $series->getAttribute('sync_uuid'), '2']],
        ];
        $bookUuid = (string) $book->getAttribute('sync_uuid');

        DB::table('author_book')->delete();
        DB::table('book_series')->delete();
        Book::withTrashed()->forceDelete();
        Author::withTrashed()->forceDelete();
        Series::withTrashed()->forceDelete();
        DB::table('sync_field_clocks')->delete();
        SyncChange::query()->delete();
        foreach ($packets as $packet) {
            $this->applier()->apply($packet);
        }

        $rebuilt = Book::query()->where('sync_uuid', $bookUuid)->with(['authors', 'series'])->firstOrFail();
        $this->assertSame(
            $expected + ['description' => 'Updated', 'captured' => 0],
            [
                'title' => $rebuilt->title,
                'authors' => $rebuilt->authors->map(fn (Author $a): ?string => $a->sync_uuid)->sort()->values()->all(),
                'series' => $rebuilt->series->map(fn (Series $s): array => [$s->sync_uuid, $s->getRelation('pivot')->getAttribute('series_number')])->all(),
                'description' => $rebuilt->description,
                'captured' => SyncChange::query()->count(),
            ]
        );
    }
}
