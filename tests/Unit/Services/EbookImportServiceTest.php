<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\EbookImportService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class EbookImportServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/ebook_svc_' . uniqid();
        File::makeDirectory($this->root . '/library/Fantasy/Jane Doe/Dragon Saga/01 Dragon Rising', 0775, true);
        File::makeDirectory($this->root . '/library/Fantasy/Jane Doe/Standalone Tale', 0775, true);
        File::makeDirectory($this->root . '/in', 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function testParseSourceHonoursPrefixAndSplitsTitleFromAuthor(): void
    {
        $service = new EbookImportService('pre_');

        $this->assertSame(
            ['title' => 'Standalone Tale', 'author' => 'Jane Doe'],
            $service->parseSource('/x/pre_Standalone_Tale_-_Jane_Doe.epub')
        );
        $this->assertNull($service->parseSource('/x/Standalone_Tale_-_Jane_Doe.epub'));
        $this->assertNull($service->parseSource('/x/pre_Standalone_Tale_-_Jane_Doe.txt'));
        $this->assertNull($service->parseSource('/x/pre_NoAuthorHere.epub'));
    }

    public function testNumberedSeriesBookMatchesSeriesFolder(): void
    {
        $service = new EbookImportService('');
        file_put_contents($this->root . '/in/Dragon_Rising_Book_1_-_Jane_Doe.epub', 'x');

        $plan = $service->plan($this->root . '/in/Dragon_Rising_Book_1_-_Jane_Doe.epub', $this->root . '/library');

        $this->assertSame($this->root . '/library/Fantasy/Jane Doe/Dragon Saga/01 Dragon Rising', $plan['folder']);
    }

    public function testImportDirectoryMovesConfidentMatchAndLeavesUnknownAuthor(): void
    {
        $service = new EbookImportService('');
        file_put_contents($this->root . '/in/Standalone_Tale_-_Jane_Doe.epub', 'book-bytes');
        file_put_contents($this->root . '/in/Mystery_Book_-_Nobody_Known.epub', 'other');

        $report = $service->importDirectory($this->root . '/in', $this->root . '/library');

        $this->assertSame(['left', 'moved'], array_column($report, 'status'));
        $this->assertSame('book-bytes', file_get_contents($this->root . '/library/Fantasy/Jane Doe/Standalone Tale/Standalone Tale - Jane Doe.epub'));
        $this->assertFileDoesNotExist($this->root . '/in/Standalone_Tale_-_Jane_Doe.epub');
        $this->assertFileExists($this->root . '/in/Mystery_Book_-_Nobody_Known.epub');
    }

    public function testCopyKeepsTheSourceFileAndReportsCopied(): void
    {
        $service = new EbookImportService('');
        file_put_contents($this->root . '/in/Standalone_Tale_-_Jane_Doe.epub', 'book-bytes');

        $report = $service->importDirectory($this->root . '/in', $this->root . '/library', false, null, false, true);

        $this->assertSame(['copied'], array_column($report, 'status'));
        $this->assertSame('book-bytes', file_get_contents($this->root . '/library/Fantasy/Jane Doe/Standalone Tale/Standalone Tale - Jane Doe.epub'));
        $this->assertSame('book-bytes', file_get_contents($this->root . '/in/Standalone_Tale_-_Jane_Doe.epub'));
    }

    public function testDryRunChangesNothingAndExistingDestinationIsNeverReplaced(): void
    {
        $service = new EbookImportService('');
        $source = $this->root . '/in/Standalone_Tale_-_Jane_Doe.epub';
        file_put_contents($source, 'new');

        $preview = $service->importDirectory($this->root . '/in', $this->root . '/library', true);
        $this->assertSame('preview', $preview[0]['status']);
        $this->assertFileExists($source);

        $target = $this->root . '/library/Fantasy/Jane Doe/Standalone Tale/Standalone Tale - Jane Doe.epub';
        file_put_contents($target, 'old');
        $report = (new EbookImportService(''))->importDirectory($this->root . '/in', $this->root . '/library');
        $this->assertSame('skipped', $report[0]['status']);
        $this->assertSame('old', file_get_contents($target));
        $this->assertFileExists($source);
    }

    /**
     * @return array<string, array{0: string, 1: list<array{title: string, author: string}>}>
     */
    public static function looseNameProvider(): array
    {
        return [
            'author first with series tag' => ['Jane Doe - [Dragon Saga 01] - Dragon Rising (epub).epub', [
                ['author' => 'Jane Doe', 'title' => 'Dragon Rising'],
                ['author' => 'Dragon Rising', 'title' => 'Jane Doe'],
            ]],
            'numbered title then author' => ['3. Standalone Tale - Jane Doe.epub', [
                ['author' => 'Standalone Tale', 'title' => 'Jane Doe'],
                ['author' => 'Jane Doe', 'title' => 'Standalone Tale'],
            ]],
            'title by author' => ['Standalone Tale by Jane Doe.mobi', [['title' => 'Standalone Tale', 'author' => 'Jane Doe']]],
            'underscores become spaces' => ['Jane Doe - Standalone_Tale.azw3', [
                ['author' => 'Jane Doe', 'title' => 'Standalone Tale'],
                ['author' => 'Standalone Tale', 'title' => 'Jane Doe'],
            ]],
            'no author information' => ['1. Standalone Tale.pdf', []],
            'not an ebook' => ['Jane Doe - Standalone Tale.txt', []],
        ];
    }

    /**
     * @param list<array{title: string, author: string}> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('looseNameProvider')]
    public function testParseLooseSourceListsTitleAuthorGuesses(string $name, array $expected): void
    {
        $this->assertSame($expected, (new EbookImportService(''))->parseLooseSource('/x/' . $name));
    }

    public function testLooseImportScansSubfoldersAndPicksTheSideThatIsALibraryAuthor(): void
    {
        $service = new EbookImportService('');
        File::makeDirectory($this->root . '/in/pack', 0775, true);
        file_put_contents($this->root . '/in/pack/Jane Doe - [Dragon Saga 01] - Dragon Rising.epub', 'a');
        file_put_contents($this->root . '/in/Standalone Tale - Jane Doe.mobi', 'b');
        file_put_contents($this->root . '/in/pack/readme.txt', 'c');

        $report = $service->importDirectory($this->root . '/in', $this->root . '/library', false, null, true);

        $this->assertSame(['moved', 'moved'], array_column($report, 'status'));
        $this->assertFileExists($this->root . '/library/Fantasy/Jane Doe/Dragon Saga/01 Dragon Rising/Jane Doe - [Dragon Saga 01] - Dragon Rising.epub');
        $this->assertFileExists($this->root . '/library/Fantasy/Jane Doe/Standalone Tale/Standalone Tale - Jane Doe.mobi');
        $this->assertFileExists($this->root . '/in/pack/readme.txt');
    }
}
