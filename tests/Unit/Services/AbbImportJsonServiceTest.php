<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\PendingDownload;
use App\Services\AbbImportJsonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AbbImportJsonServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/abb_json_' . uniqid();
        File::makeDirectory($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function writeJson(string $name, array $overrides = []): void
    {
        $data = array_merge([
            'magnet_uri' => 'magnet:?xt=urn:btih:ABCDEF0123456789&dn=Some%20Release',
            'abb_url' => 'https://example.test/book/',
            'books' => [[
                'title' => 'Some Book',
                'authors' => ['Jane Doe'],
                'narrators' => ['A One', 'B Two'],
                'genre' => 'Fantasy',
                'tags' => ['x'],
                'series_name' => null,
                'series_number' => null,
            ]],
        ], $overrides);
        file_put_contents($this->dir . '/' . $name, json_encode($data));
    }

    public function testRegistersFilesAsPendingDownloadsOnceAndMapsFields(): void
    {
        $this->writeJson('a.abb-import.json');
        file_put_contents($this->dir . '/bad.abb-import.json', '{not json');
        file_put_contents($this->dir . '/ignored.json', '{}');
        $service = app(AbbImportJsonService::class);

        $first = $service->registerDirectory($this->dir, false, '*.abb-import.json');
        $second = $service->registerDirectory($this->dir, false, '*.abb-import.json');

        $this->assertSame(['registered' => 1, 'skipped' => 1, 'errors' => []], $first);
        $this->assertSame(1, $second['registered']);
        $this->assertSame(1, PendingDownload::count());
        $pending = PendingDownload::with('books')->first();
        $this->assertSame('Some Release', $pending->release_name);
        $this->assertSame('abcdef0123456789', $pending->magnet_infohash);
        $this->assertSame('A One, B Two', $pending->books->first()->narrator);
    }

    public function testDryRunWritesNothing(): void
    {
        $this->writeJson('a.abb-import.json');

        $result = app(AbbImportJsonService::class)->registerDirectory($this->dir, true, '*.abb-import.json');

        $this->assertSame(1, $result['registered']);
        $this->assertSame(0, PendingDownload::count());
    }

    public function testMissingOrEmptyDirectoryIsANoOp(): void
    {
        $service = app(AbbImportJsonService::class);

        $this->assertSame(0, $service->registerDirectory(null)['registered']);
        $this->assertSame(0, $service->registerDirectory($this->dir . '/nope')['registered']);
    }
}
