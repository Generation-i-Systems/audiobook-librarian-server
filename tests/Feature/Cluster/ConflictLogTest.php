<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\Author;
use App\Models\SyncConflict;
use App\Services\Cluster\ChangeApplier;
use App\Services\Cluster\ConflictLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConflictLogTest extends TestCase
{
    use RefreshDatabase;

    private const NEWER = '1700000009000-00000-server-b';

    private const OLDER = '1700000001000-00000-server-a';

    /**
     * @return array<string, mixed>
     */
    private function authorPacket(string $uuid, string $name, string $hlc): array
    {
        return [
            'entity' => 'authors',
            'uuid' => $uuid,
            'hlc' => $hlc,
            'fields' => ['name' => [$name, $hlc], 'deleted_at' => [null, $hlc]],
        ];
    }

    public function testAnOlderWriteFromAnotherServerThatLosesIsLoggedWithBothValues(): void
    {
        $uuid = 'aaaaaaaa-0000-4000-8000-000000000001';
        $applier = app(ChangeApplier::class);
        $applier->apply($this->authorPacket($uuid, 'Kept Name', self::NEWER));

        $applier->apply($this->authorPacket($uuid, 'Lost Name', self::OLDER));

        $conflict = SyncConflict::query()->firstOrFail();
        $this->assertSame(
            ['authors', $uuid, 'name', 'Kept Name', 'Lost Name', self::NEWER, self::OLDER],
            [$conflict->entity, $conflict->record_uuid, $conflict->field, $conflict->kept_value, $conflict->lost_value, $conflict->kept_hlc, $conflict->lost_hlc]
        );
    }

    public function testReplayingTheSameWriteOrAnOlderWriteFromTheSameServerIsNotAConflict(): void
    {
        $uuid = 'aaaaaaaa-0000-4000-8000-000000000002';
        $applier = app(ChangeApplier::class);
        $applier->apply($this->authorPacket($uuid, 'Second', '1700000009000-00000-server-a'));

        $applier->apply($this->authorPacket($uuid, 'Second', '1700000009000-00000-server-a'));
        $applier->apply($this->authorPacket($uuid, 'First', self::OLDER));

        $this->assertSame(0, SyncConflict::query()->count());
    }

    public function testALosingWriteWithTheSameValueIsNotAConflict(): void
    {
        $uuid = 'aaaaaaaa-0000-4000-8000-000000000003';
        $applier = app(ChangeApplier::class);
        $applier->apply($this->authorPacket($uuid, 'Same', self::NEWER));

        $applier->apply($this->authorPacket($uuid, 'Same', self::OLDER));

        $this->assertSame(0, SyncConflict::query()->count());
    }

    public function testTheOriginIsTheLastPartOfAClockStamp(): void
    {
        $this->assertSame(['server-b', 'a-b-c'], [ConflictLog::originOf(self::NEWER), ConflictLog::originOf('1700000001000-00001-a-b-c')]);
    }

    public function testConflictsCanBeListedAndPrunedByAge(): void
    {
        $uuid = 'aaaaaaaa-0000-4000-8000-000000000004';
        app(ChangeApplier::class)->apply($this->authorPacket($uuid, 'Kept', self::NEWER));
        app(ChangeApplier::class)->apply($this->authorPacket($uuid, 'Lost', self::OLDER));
        SyncConflict::query()->update(['created_at' => now()->subDays(100)]);

        $this->artisan('cluster:conflicts')->expectsOutputToContain('Lost')->assertExitCode(0);
        $this->artisan('cluster:conflicts', ['--prune' => 90, '--dry-run' => true])->expectsOutput('Would delete 1 conflicts older than 90 days')->assertExitCode(0);
        $this->artisan('cluster:conflicts', ['--prune' => 90])->assertExitCode(0);

        $this->assertSame([0, 1], [SyncConflict::query()->count(), Author::query()->count()]);
    }
}
