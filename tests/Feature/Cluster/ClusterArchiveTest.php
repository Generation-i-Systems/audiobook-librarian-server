<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Jobs\FetchBookArchive;
use App\Models\Book;
use App\Models\ClusterPeer;
use App\Services\Cluster\ArchiveFetcher;
use App\Services\Cluster\BookArchive;
use App\Services\Cluster\PeerSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ClusterArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'archive-test-secret';

    private string $sandbox;

    private ClusterPeer $peer;

    private Book $book;

    private ?string $requestRootBook = null;

    /** @var array<string, string> */
    private array $remoteFiles = [
        'part-1.mp3' => 'first part audio bytes',
        'extras/cover art.jpg' => 'a cover with spaces in its name',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true, 'cluster.archive_min_free_gb' => 0]);
        $this->sandbox = sys_get_temp_dir() . '/cluster-archive-' . uniqid();
        $this->useRoot('remote');
        $this->useRoot('local');
        $this->peer = ClusterPeer::query()->create([
            'name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => self::SECRET, 'mode' => ClusterPeer::MODE_ARCHIVES,
        ])->refresh();
        $this->book = Book::factory()->create(['directory_path' => 'Author/Title']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sandbox);
        if ($this->requestRootBook !== null) {
            File::deleteDirectory($this->requestRootBook);
        }
        parent::tearDown();
    }

    private function useRoot(string $name): string
    {
        $root = $this->sandbox . '/' . $name;
        File::ensureDirectoryExists($root);
        config(['filesystems.disks.books.root' => $root, 'app.book_root' => $root]);

        return $root;
    }

    private function writeRemote(?string $root = null): void
    {
        $root ??= $this->useRoot('remote');
        foreach ($this->remoteFiles as $path => $content) {
            File::ensureDirectoryExists(dirname($root . '/Author/Title/' . $path));
            file_put_contents($root . '/Author/Title/' . $path, $content);
        }
    }

    /**
     * Serve the remote files over a faked HTTP peer and switch back to the local root.
     *
     * @param array<string, string>|null $files
     */
    private function fakeRemote(?array $files = null, bool $corrupt = false): void
    {
        $this->writeRemote();
        $manifest = app(BookArchive::class)->manifest($this->book);
        $files ??= $this->remoteFiles;
        Http::fake(function (Request $request) use ($manifest, $files, $corrupt) {
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/manifest')) {
                return Http::response($manifest);
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $content = $files[$query['path']] ?? '';
            $range = $request->header('Range')[0] ?? null;
            if ($range !== null) {
                $offset = (int) substr($range, 6);

                return Http::response(substr($content, $offset), 206);
            }

            return Http::response($corrupt ? strrev($content) : $content);
        });
        $this->useRoot('local');
    }

    private function localPath(string $path): string
    {
        return $this->sandbox . '/local/Author/Title/' . $path;
    }

    public function testFetchDownloadsEveryFileIncludingNestedOnesAndVerifiesThem(): void
    {
        $this->fakeRemote();

        $result = app(ArchiveFetcher::class)->fetch($this->peer, $this->book);

        $this->assertSame(
            [['files' => 2, 'bytes' => array_sum(array_map('strlen', $this->remoteFiles))], $this->remoteFiles],
            [$result, array_map(fn (string $path): string => (string) file_get_contents($this->localPath($path)), array_combine(array_keys($this->remoteFiles), array_keys($this->remoteFiles)))]
        );
    }

    public function testFilesAlreadyHereWithTheSameSizeAreNotDownloadedAgain(): void
    {
        $this->fakeRemote();
        File::ensureDirectoryExists(dirname($this->localPath('part-1.mp3')));
        file_put_contents($this->localPath('part-1.mp3'), $this->remoteFiles['part-1.mp3']);

        $result = app(ArchiveFetcher::class)->fetch($this->peer, $this->book);

        $this->assertSame(1, $result['files']);
    }

    public function testAnInterruptedDownloadResumesFromThePartialFile(): void
    {
        $this->fakeRemote();
        $content = $this->remoteFiles['part-1.mp3'];
        File::ensureDirectoryExists(dirname($this->localPath('part-1.mp3')));
        file_put_contents($this->localPath('part-1.mp3') . '.part', substr($content, 0, 5));

        app(ArchiveFetcher::class)->fetch($this->peer, $this->book);

        $this->assertSame(
            [$content, false],
            [file_get_contents($this->localPath('part-1.mp3')), file_exists($this->localPath('part-1.mp3') . '.part')]
        );
    }

    public function testAFileThatFailsItsChecksumIsDiscardedAndReported(): void
    {
        $this->fakeRemote(null, true);

        try {
            app(ArchiveFetcher::class)->fetch($this->peer, $this->book);
            $this->fail('Expected verification to fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('failed verification', $e->getMessage());
        }

        $this->assertSame([false, false], [is_file($this->localPath('part-1.mp3')), is_file($this->localPath('part-1.mp3.part'))]);
    }

    public function testFetchRefusesWhenTheDiskReserveCannotBeKept(): void
    {
        $this->fakeRemote();
        config(['cluster.archive_min_free_gb' => 1_000_000]);

        $this->expectExceptionMessage('Not enough free disk space');

        app(ArchiveFetcher::class)->fetch($this->peer, $this->book);
    }

    public function testDryRunReportsWithoutWritingAnything(): void
    {
        $this->fakeRemote();

        $result = app(ArchiveFetcher::class)->fetch($this->peer, $this->book, true);

        $this->assertSame([2, false], [$result['files'], is_dir($this->localPath(''))]);
    }

    public function testFetchReturnsNullWhenThePeerHasNoFilesForTheBook(): void
    {
        Http::fake(['lyra.example/*' => Http::response(['error' => 'none'], 404)]);

        $this->assertNull(app(ArchiveFetcher::class)->fetch($this->peer, $this->book));
    }

    public function testAPeerManifestWithAnEscapingPathIsRejected(): void
    {
        Http::fake(['lyra.example/*' => Http::response(['files' => [['path' => '../../etc/passwd', 'size' => 1, 'sha256' => 'x']]])]);

        $this->expectExceptionMessage('unsafe file path');

        app(ArchiveFetcher::class)->fetch($this->peer, $this->book);
    }

    public function testManifestListsFilesWithSizesAndChecksums(): void
    {
        $this->writeRemote();

        $manifest = app(BookArchive::class)->manifest($this->book);

        $this->assertSame(
            [
                ['extras/cover art.jpg', strlen($this->remoteFiles['extras/cover art.jpg']), hash('sha256', $this->remoteFiles['extras/cover art.jpg'])],
                ['part-1.mp3', strlen($this->remoteFiles['part-1.mp3']), hash('sha256', $this->remoteFiles['part-1.mp3'])],
            ],
            array_map(fn (array $file): array => [$file['path'], $file['size'], $file['sha256']], $manifest['files'])
        );
    }

    public function testUnsafeRelativePathsAreRecognised(): void
    {
        $this->assertSame(
            [false, false, false, false, true, true],
            array_map(BookArchive::isSafeRelativePath(...), ['../x', '/etc/passwd', 'a/../../b', 'a\\b', 'a/b.mp3', 'cover art.jpg'])
        );
    }

    private function writeIntoRequestRoot(): void
    {
        $this->signedGet('/api/v1/cluster/identity');
        $root = (string) config('filesystems.disks.books.root');
        $this->requestRootBook = $root . '/Author';
        $this->writeRemote($root);
    }

    public function testEndpointsServeManifestAndFilesWithRangeSupportToArchivePeers(): void
    {
        $this->writeIntoRequestRoot();
        $base = '/api/v1/cluster/books/' . $this->book->sync_uuid;

        $manifest = $this->signedGet($base . '/manifest');
        $file = $this->signedGet($base . '/file?path=part-1.mp3', ['Range' => 'bytes=6-10']);
        $escape = $this->signedGet($base . '/file?path=..%2F..%2Fsecret');

        $this->assertSame(
            [200, 2, 206, 'first part audio bytes'[6] . substr('first part audio bytes', 7, 4), 404],
            [$manifest->getStatusCode(), count($manifest->json('files')), $file->getStatusCode(), $file->streamedContent(), $escape->getStatusCode()]
        );
    }

    public function testMetadataOnlyPeersAreRefusedArchiveAccess(): void
    {
        $this->writeIntoRequestRoot();
        $this->peer->forceFill(['mode' => ClusterPeer::MODE_METADATA])->save();

        $this->signedGet('/api/v1/cluster/books/' . $this->book->sync_uuid . '/manifest')->assertStatus(403);
    }

    public function testAskingAPeerToFetchQueuesTheDownload(): void
    {
        Queue::fake();
        $path = '/api/v1/cluster/books/' . $this->book->sync_uuid . '/fetch';
        $headers = (new PeerSignature())->headers(self::SECRET, 'peer-server', 'POST', $path, '');

        $this->withHeaders($headers + ['Accept' => 'application/json'])->post($path)->assertStatus(202);

        Queue::assertPushed(FetchBookArchive::class, fn (FetchBookArchive $job): bool => $job->peerId === $this->peer->id && $job->bookId === $this->book->id);
    }

    public function testSendCommandAsksThePeerToDownloadTheBook(): void
    {
        Http::fake(['lyra.example/*' => Http::response(['queued' => true], 202)]);

        $this->artisan('cluster:archive', ['action' => 'send', 'peer' => 'lyra', '--book' => $this->book->sync_uuid])->assertExitCode(0);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://lyra.example/api/v1/cluster/books/' . $this->book->sync_uuid . '/fetch');
    }

    public function testMissingListsOnlyBooksWithoutLocalFilesAndFetchDownloadsThem(): void
    {
        $this->fakeRemote();
        $withFiles = Book::factory()->create(['directory_path' => 'Other/Book']);
        File::ensureDirectoryExists($this->sandbox . '/local/Other/Book');
        file_put_contents($this->sandbox . '/local/Other/Book/a.mp3', 'x');

        $this->artisan('cluster:archive', ['action' => 'missing'])
            ->expectsOutputToContain((string) $this->book->sync_uuid)
            ->doesntExpectOutputToContain((string) $withFiles->sync_uuid)
            ->assertExitCode(0);
        $this->artisan('cluster:archive', ['action' => 'fetch', '--max-books' => 1])->assertExitCode(0);

        $this->assertSame($this->remoteFiles['part-1.mp3'], file_get_contents($this->localPath('part-1.mp3')));
    }

    /**
     * @param array<string, string> $extra
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function signedGet(string $path, array $extra = [])
    {
        $headers = (new PeerSignature())->headers(self::SECRET, 'peer-server', 'GET', $path, '');

        return $this->withHeaders($headers + $extra + ['Accept' => 'application/json'])->get($path);
    }
}
