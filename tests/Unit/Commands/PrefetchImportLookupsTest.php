<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use App\Models\Imports\ImportLookupCacheEntry;
use App\Services\Imports\ImportLookupCacheService;
use App\Services\Imports\ImportLookupRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PrefetchImportLookupsTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/prefetch_worker_' . uniqid();
        foreach (['A', 'B', 'C'] as $name) {
            File::makeDirectory($this->root . '/' . $name, 0775, true);
            file_put_contents($this->root . '/' . $name . '/t.mp3', $name);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /**
     * @param array<int, string> $names
     */
    private function pathsFile(array $names): string
    {
        $file = $this->root . '/paths.json';
        file_put_contents($file, json_encode(array_map(fn (string $n): string => $this->root . '/' . $n, $names)));

        return $file;
    }

    public function testCachesEveryBookInOrderAndSkipsMissingPaths(): void
    {
        $seen = [];
        $this->mock(ImportLookupRunner::class, function ($mock) use (&$seen): void {
            $mock->shouldReceive('runWithContext')->andReturnUsing(function (string $path) use (&$seen): array {
                $seen[] = basename($path);

                return ['result' => ['title' => 'T-' . basename($path)], 'context' => ['tags' => ['title' => 'tag-' . basename($path)]]];
            });
        });
        $file = $this->pathsFile(['A', 'Nope', 'B']);
        app(ImportLookupCacheService::class)->prepareBatch(
            [$this->root . '/A', $this->root . '/B'],
            app(ImportLookupCacheService::class)->variant('m', false),
            getmypid()
        );

        $this->artisan('book:prefetch-lookups', ['--paths-file' => $file, '--model' => 'm'])->assertExitCode(0);

        $variant = app(ImportLookupCacheService::class)->variant('m', false);
        $this->assertSame(['A', 'B'], $seen);
        $this->assertSame(['title' => 'T-A'], app(ImportLookupCacheService::class)->get($this->root . '/A', $variant));
        $this->assertSame(['title' => 'T-B'], app(ImportLookupCacheService::class)->get($this->root . '/B', $variant));
    }

    public function testDoesNotRecomputeBooksAlreadyCached(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $cache->put($this->root . '/A', $cache->variant(null, true), ['title' => 'existing']);
        $cache->prepareBatch([$this->root . '/A', $this->root . '/B'], $cache->variant(null, true), getmypid());
        $this->mock(ImportLookupRunner::class, function ($mock): void {
            $mock->shouldReceive('runWithContext')->once()->andReturn(['result' => ['title' => 'fresh'], 'context' => []]);
        });
        $file = $this->pathsFile(['A', 'B']);

        $this->artisan('book:prefetch-lookups', ['--paths-file' => $file, '--skip-enrichment' => true])->assertExitCode(0);

        $this->assertSame(['title' => 'existing'], $cache->get($this->root . '/A', $cache->variant(null, true)));
        $this->assertSame(2, ImportLookupCacheEntry::count());
    }

    public function testOneFailingBookDoesNotStopTheRest(): void
    {
        $this->mock(ImportLookupRunner::class, function ($mock): void {
            $mock->shouldReceive('runWithContext')->andReturnUsing(function (string $path): array {
                if (basename($path) === 'A') {
                    throw new \RuntimeException('API down');
                }

                return ['result' => ['title' => basename($path)], 'context' => []];
            });
        });
        $file = $this->pathsFile(['A', 'B']);
        $cache = app(ImportLookupCacheService::class);
        $cache->prepareBatch([$this->root . '/A', $this->root . '/B'], $cache->variant(null, false), getmypid());

        $this->artisan('book:prefetch-lookups', ['--paths-file' => $file])->assertExitCode(0);

        $this->assertSame(
            [realpath($this->root . '/B')],
            ImportLookupCacheEntry::where('status', 'complete')->pluck('path')->all()
        );
        $this->assertNull($cache->entry($this->root . '/A'));
    }

    public function testSkipsBooksTheForegroundImportAlreadyClaimed(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $variant = $cache->variant(null, false);
        $cache->prepareBatch([$this->root . '/A', $this->root . '/B'], $variant, getmypid());
        $this->assertTrue($cache->claimForForeground($this->root . '/A', getmypid()));
        $seen = [];
        $this->mock(ImportLookupRunner::class, function ($mock) use (&$seen): void {
            $mock->shouldReceive('runWithContext')->andReturnUsing(function (string $path) use (&$seen): array {
                $seen[] = basename($path);

                return ['result' => ['title' => 'x'], 'context' => []];
            });
        });

        $this->artisan('book:prefetch-lookups', ['--paths-file' => $this->pathsFile(['A', 'B'])])->assertExitCode(0);

        $this->assertSame(['B'], $seen);
    }

    public function testStoresProgressWhileTheLookupRuns(): void
    {
        $cache = app(ImportLookupCacheService::class);
        $variant = $cache->variant(null, false);
        $cache->prepareBatch([$this->root . '/A'], $variant, getmypid());
        $midRun = null;
        $this->mock(ImportLookupRunner::class, function ($mock) use (&$midRun, $cache): void {
            $mock->shouldReceive('runWithContext')->andReturnUsing(
                function (string $path, bool $skip, bool $noAi, ?string $model, callable $progress) use (&$midRun, $cache): array {
                    $progress('ai', 55, 'Analyzing metadata with AI...');
                    $entry = $cache->entry($path);
                    $midRun = [$entry->status, $entry->percent, $entry->message];

                    return ['result' => ['title' => 'x'], 'context' => []];
                }
            );
        });

        $this->artisan('book:prefetch-lookups', ['--paths-file' => $this->pathsFile(['A'])])->assertExitCode(0);

        $this->assertSame(['running', 55, 'Analyzing metadata with AI...'], $midRun);
        $this->assertSame('complete', $cache->entry($this->root . '/A')->status);
    }

    public function testFailsWhenPathsFileIsUnreadable(): void
    {
        $this->artisan('book:prefetch-lookups', ['--paths-file' => $this->root . '/missing.json'])->assertExitCode(1);
    }
}
