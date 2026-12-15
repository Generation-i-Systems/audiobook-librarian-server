<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\SyncChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClusterRescanTest extends TestCase
{
    use RefreshDatabase;

    private function seedUnrecordedLibrary(): Book
    {
        $author = Author::factory()->create();
        $book = Book::factory()->create();
        $book->authors()->attach($author->getKey());
        SyncChange::query()->delete();
        app('db')->table('sync_field_clocks')->delete();

        return $book;
    }

    public function testDryRunCountsUnrecordedRecordsWithoutWriting(): void
    {
        $this->seedUnrecordedLibrary();

        $this->artisan('cluster:rescan', ['--dry-run' => true, '--table' => 'authors'])
            ->expectsOutput('Would record 1 changes for authors')
            ->assertSuccessful();

        $this->assertSame(0, SyncChange::query()->count());
    }

    public function testRescanRecordsEveryRecordOnceAndIsRepeatable(): void
    {
        config(['cluster.enabled' => true]);
        $this->seedUnrecordedLibrary();

        $this->artisan('cluster:rescan')->assertSuccessful();
        $afterFirst = SyncChange::query()->orderBy('id')->pluck('entity')->all();
        $this->artisan('cluster:rescan')->assertSuccessful();

        $this->assertSame(
            [['authors', 'books'], $afterFirst],
            [$afterFirst, SyncChange::query()->orderBy('id')->pluck('entity')->all()]
        );
    }

    public function testRescanRefusesToRunWhileCaptureIsOff(): void
    {
        $this->seedUnrecordedLibrary();

        $this->artisan('cluster:rescan')->assertFailed();

        $this->assertSame(0, SyncChange::query()->count());
    }

    public function testUnknownTableIsRejected(): void
    {
        $this->artisan('cluster:rescan', ['--table' => 'passwords', '--dry-run' => true])->assertFailed();

        $this->assertSame(0, SyncChange::query()->count());
    }
}
