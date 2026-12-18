<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\Genre;
use App\Models\Narrator;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\ListeningGoal;
use App\Models\User;
use App\Models\UserList;
use App\Services\Cluster\SyncedTables;
use App\Services\Cluster\SyncUuidBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SyncUuidTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: class-string<\Illuminate\Database\Eloquent\Model>}>
     */
    public static function syncedModels(): array
    {
        $cases = [];
        foreach (SyncedTables::models() as $table => $class) {
            $cases[$table] = [$class];
        }

        return $cases;
    }

    public function testEverySyncedTableHasAUniqueNullableSyncUuidColumn(): void
    {
        $columns = [];
        foreach (SyncedTables::names() as $table) {
            $columns[$table] = Schema::hasColumn($table, 'sync_uuid');
        }

        $this->assertSame(array_fill_keys(SyncedTables::names(), true), $columns);
    }

    #[DataProvider('syncedModels')]
    public function testCreatingARecordAssignsAUuid(string $class): void
    {
        $model = $this->createRecord($class);

        $this->assertTrue(Str::isUuid((string) $model->fresh()->getAttribute('sync_uuid')));
    }

    /**
     * @param class-string<\Illuminate\Database\Eloquent\Model> $class
     */
    private function createRecord(string $class): \Illuminate\Database\Eloquent\Model
    {
        $owner = User::factory()->create();

        return match ($class) {
            UserList::class => UserList::query()->create([
                'user_id' => $owner->id, 'string_id' => (string) Str::uuid(), 'name' => 'List', 'sort_mode' => 'added',
                'is_default' => false, 'created_at' => 1, 'updated_at' => 1,
            ]),
            ListeningGoal::class => ListeningGoal::query()->create([
                'user_id' => $owner->id, 'period_type' => 'day', 'metric' => 'total_hours', 'target_minutes' => 30,
                'is_active' => true,
            ]),
            default => \Illuminate\Database\Eloquent\Factories\Factory::factoryForModel($class)->create(),
        };
    }

    public function testAnExplicitUuidIsKept(): void
    {
        $uuid = (string) Str::uuid();

        $author = Author::factory()->create(['sync_uuid' => $uuid]);

        $this->assertSame($uuid, $author->fresh()->sync_uuid);
    }

    public function testBackfillFillsOnlyMissingUuidsAndLeavesTimestampsAlone(): void
    {
        $keptUuid = (string) Str::uuid();
        $kept = Genre::factory()->create(['sync_uuid' => $keptUuid]);
        $missing = Genre::factory()->count(3)->create();
        Genre::query()->whereIn('id', $missing->pluck('id'))->update(['sync_uuid' => null]);
        $updatedAt = Genre::query()->whereIn('id', $missing->pluck('id'))->pluck('updated_at', 'id')->all();

        $assigned = (new SyncUuidBackfill())->backfill('genres', 2, false);

        $after = Genre::query()->whereIn('id', $missing->pluck('id'))->get();
        $this->assertSame(3, $assigned);
        $this->assertSame($keptUuid, $kept->fresh()->sync_uuid);
        $this->assertSame(3, $after->pluck('sync_uuid')->filter(fn ($uuid) => Str::isUuid((string) $uuid))->unique()->count());
        $this->assertEquals($updatedAt, $after->pluck('updated_at', 'id')->all());
    }

    public function testBackfillIncludesSoftDeletedBooks(): void
    {
        $book = Book::factory()->create();
        $book->delete();
        Book::withTrashed()->where('id', $book->id)->update(['sync_uuid' => null]);

        $assigned = (new SyncUuidBackfill())->backfill('books', 10, false);

        $this->assertSame(1, $assigned);
        $this->assertTrue(Str::isUuid((string) Book::withTrashed()->find($book->id)->sync_uuid));
    }

    public function testDryRunReportsTheCountWithoutWriting(): void
    {
        $users = User::factory()->count(2)->create();
        User::query()->update(['sync_uuid' => null]);

        $counted = (new SyncUuidBackfill())->backfill('users', 10, true);

        $this->assertSame(2, $counted);
        $this->assertSame(0, User::query()->whereNotNull('sync_uuid')->count());
        $this->assertCount(2, $users);
    }

    public function testBackfillRejectsAnUnknownTable(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new SyncUuidBackfill())->backfill('listening_events', 10, false);
    }

    public function testCommandBackfillsEveryTableAndIsIdempotent(): void
    {
        Author::factory()->count(2)->create();
        Narrator::factory()->create();
        Series::factory()->create();
        Publisher::factory()->create();
        foreach (SyncedTables::models() as $class) {
            $class::query()->update(['sync_uuid' => null]);
        }
        $expected = [];
        foreach (SyncedTables::models() as $table => $class) {
            $expected[$table] = $class::query()->count();
        }

        $this->artisan('cluster:backfill-uuids')->assertExitCode(0);
        $this->artisan('cluster:backfill-uuids')->assertExitCode(0);

        $filled = [];
        foreach (SyncedTables::models() as $table => $class) {
            $filled[$table] = $class::query()->whereNotNull('sync_uuid')->count();
        }
        $this->assertSame($expected, $filled);
    }

    public function testCommandRejectsAnUnknownTable(): void
    {
        $this->artisan('cluster:backfill-uuids', ['--table' => 'listening_events'])->assertExitCode(1);
    }
}
