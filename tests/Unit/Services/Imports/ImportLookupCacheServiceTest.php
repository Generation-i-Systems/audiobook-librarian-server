<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Imports;

use App\Models\Imports\ImportLookupCacheEntry;
use App\Services\Imports\ImportLookupCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ImportLookupCacheServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/lookup_cache_' . uniqid();
        File::makeDirectory($this->root . '/Book One', 0775, true);
        file_put_contents($this->root . '/Book One/a.mp3', 'aaaa');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function cache(): ImportLookupCacheService
    {
        return app(ImportLookupCacheService::class);
    }

    public function testPutThenGetRoundTripsResultIncludingBinaryValues(): void
    {
        $result = ['title' => 'Dune', 'cover' => "\xFF\xD8\x00binary", 'nested' => ['authors' => ['Frank Herbert']]];
        $path = $this->root . '/Book One';

        $this->cache()->put($path, 'v1', $result);

        $this->assertSame($result, $this->cache()->get($path, 'v1'));
    }

    public function testPutTwiceKeepsOneEntryPerPath(): void
    {
        $path = $this->root . '/Book One';

        $this->cache()->put($path, 'v1', ['title' => 'First']);
        $this->cache()->put($path . '/', 'v1', ['title' => 'Second']);

        $this->assertSame(1, ImportLookupCacheEntry::count());
        $this->assertSame(['title' => 'Second'], $this->cache()->get($path, 'v1'));
    }

    public function testGetMissesWhenVariantDiffers(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->put($path, 'v1', ['title' => 'x']);

        $this->assertNull($this->cache()->get($path, 'v2'));
    }

    public function testGetMissesWhenFilesChanged(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->put($path, 'v1', ['title' => 'x']);

        file_put_contents($path . '/b.mp3', 'new file');

        $this->assertNull($this->cache()->get($path, 'v1'));
    }

    public function testGetMissesWhenEntryIsOlderThanMaxAge(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->put($path, 'v1', ['title' => 'x']);

        ImportLookupCacheEntry::query()->update([
            'updated_at' => Carbon::now()->subDays(ImportLookupCacheService::MAX_AGE_DAYS + 1),
        ]);

        $this->assertNull($this->cache()->get($path, 'v1'));
    }

    public function testSingleFilePathsAreCachedAndInvalidatedBySizeChange(): void
    {
        $file = $this->root . '/solo.m4b';
        file_put_contents($file, '12345');
        $this->cache()->put($file, 'v1', ['title' => 'solo']);
        $this->assertSame(['title' => 'solo'], $this->cache()->get($file, 'v1'));

        file_put_contents($file, '1234567890');
        clearstatcache();

        $this->assertNull($this->cache()->get($file, 'v1'));
    }

    public function testForgetRemovesOnlyThatPath(): void
    {
        File::makeDirectory($this->root . '/Book Two');
        $this->cache()->put($this->root . '/Book One', 'v1', ['title' => 'one']);
        $this->cache()->put($this->root . '/Book Two', 'v1', ['title' => 'two']);

        $removed = $this->cache()->forget($this->root . '/Book One');

        $this->assertSame(1, $removed);
        $this->assertSame(
            [realpath($this->root . '/Book Two')],
            ImportLookupCacheEntry::pluck('path')->all()
        );
    }

    public function testPurgeMissingRemovesEntriesWhoseSourceIsGone(): void
    {
        File::makeDirectory($this->root . '/Gone');
        $this->cache()->put($this->root . '/Book One', 'v1', ['title' => 'keep']);
        $this->cache()->put($this->root . '/Gone', 'v1', ['title' => 'drop']);
        File::deleteDirectory($this->root . '/Gone');

        $removed = $this->cache()->purgeMissing();

        $this->assertSame(1, $removed);
        $this->assertSame(
            [realpath($this->root . '/Book One')],
            ImportLookupCacheEntry::pluck('path')->all()
        );
    }

    public function testPurgeMissingKeepsChangedButExistingSources(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->put($path, 'v1', ['title' => 'x']);
        file_put_contents($path . '/b.mp3', 'changed');

        $this->assertSame(0, $this->cache()->purgeMissing());
        $this->assertSame(1, ImportLookupCacheEntry::count());
    }

    public function testPrepareBatchQueuesPendingRowsAndKeepsValidCompleteOnes(): void
    {
        File::makeDirectory($this->root . '/Book Two');
        $this->cache()->put($this->root . '/Book One', 'v1', ['title' => 'done']);

        $this->cache()->prepareBatch([$this->root . '/Book One', $this->root . '/Book Two'], 'v1', 77);

        $this->assertSame('complete', $this->cache()->entry($this->root . '/Book One')->status);
        $pending = $this->cache()->entry($this->root . '/Book Two');
        $this->assertSame(['pending', 77, 0, null], [$pending->status, $pending->owner_pid, $pending->percent, $pending->result]);
        $this->assertNull($this->cache()->get($this->root . '/Book Two', 'v1'));
    }

    public function testPrepareBatchRequeuesAStaleCompleteRow(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->put($path, 'v1', ['title' => 'old']);
        file_put_contents($path . '/b.mp3', 'changed');

        $this->cache()->prepareBatch([$path], 'v1', 77);

        $this->assertSame('pending', $this->cache()->entry($path)->status);
    }

    public function testOnlyOneSideCanClaimAPendingBook(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->prepareBatch([$path], 'v1', 77);

        $this->assertTrue($this->cache()->claimForWorker($path, 'v1', getmypid()));
        $this->assertFalse($this->cache()->claimForWorker($path, 'v1', 502));
        $this->assertFalse($this->cache()->claimForForeground($path, 77));
        $this->assertSame(['running', getmypid()], [$this->cache()->entry($path)->status, $this->cache()->entry($path)->owner_pid]);
    }

    public function testForegroundCanTakeABookWhoseWorkerIsDeadButNotALiveOne(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->prepareBatch([$path], 'v1', 77);
        $this->cache()->claimForWorker($path, 'v1', getmypid());
        $this->assertFalse($this->cache()->claimForForeground($path, 77));

        ImportLookupCacheEntry::query()->update(['owner_pid' => 999999]);

        $this->assertTrue($this->cache()->claimForForeground($path, 77));
    }

    public function testWorkerCannotClaimABookOfAnotherVariant(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->prepareBatch([$path], 'v1', 77);

        $this->assertFalse($this->cache()->claimForWorker($path, 'v2', 501));
    }

    public function testReportProgressIsStoredOnlyForARunningRow(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->prepareBatch([$path], 'v1', 77);
        $this->cache()->reportProgress($path, 55, 'ai', 'ignored while pending');
        $this->assertSame(0, $this->cache()->entry($path)->percent);

        $this->cache()->claimForWorker($path, 'v1', 501);
        $this->cache()->reportProgress($path, 55, 'ai', 'Analyzing');

        $entry = $this->cache()->entry($path);
        $this->assertSame([55, 'ai', 'Analyzing'], [$entry->percent, $entry->stage, $entry->message]);
    }

    public function testReleaseAbandonedRemovesDeadAndOwnRowsButNotLiveWorkersOrCompleteOnes(): void
    {
        foreach (['Own', 'Dead', 'Live', 'Done'] as $name) {
            File::makeDirectory($this->root . '/' . $name);
        }
        $this->cache()->prepareBatch([$this->root . '/Own'], 'v1', 1234);
        $this->cache()->prepareBatch([$this->root . '/Dead'], 'v1', 999999);
        $this->cache()->prepareBatch([$this->root . '/Live'], 'v1', getmypid());
        $this->cache()->put($this->root . '/Done', 'v1', ['title' => 'x']);

        $removed = $this->cache()->releaseAbandoned(1234);

        $this->assertSame(2, $removed);
        $this->assertEqualsCanonicalizing(
            [realpath($this->root . '/Live'), realpath($this->root . '/Done')],
            ImportLookupCacheEntry::pluck('path')->all()
        );
    }

    public function testContextRoundTripsIncludingBinaryTagValues(): void
    {
        $path = $this->root . '/Book One';
        $context = ['tags' => ['title' => 'T', 'cover' => "\xFF\xD8\x00bin"]];

        $this->cache()->put($path, 'v1', ['title' => 'x'], $context);

        $this->assertSame($context, $this->cache()->context($this->cache()->entry($path)));
    }

    public function testContextIsNullWhenNotStored(): void
    {
        $path = $this->root . '/Book One';
        $this->cache()->put($path, 'v1', ['title' => 'x']);

        $this->assertNull($this->cache()->context($this->cache()->entry($path)));
    }
}
