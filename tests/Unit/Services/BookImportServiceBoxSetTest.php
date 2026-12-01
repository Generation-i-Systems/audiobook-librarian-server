<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Book;
use App\Services\BookImportService;
use App\Services\GenreMappingService;
use App\Services\SourceTrashService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookImportServiceBoxSetTest extends TestCase
{
    use RefreshDatabase;

    private BookImportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new BookImportService(
            $this->app->make(GenreMappingService::class),
            $this->app->make(SourceTrashService::class)
        );
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function pathCases(): array
    {
        return [
            'single number unchanged' => [3, '03 Dungeon Core'],
            'range' => ['1-3', '01-03 Dungeon Core'],
            'list' => ['1,3,5', '01,03,05 Dungeon Core'],
            'run and loose' => ['1-3,5', '01-03,05 Dungeon Core'],
            'decimal single unchanged' => ['0.5', '00.5 Dungeon Core'],
            'text yields no prefix' => ['n/a', 'Dungeon Core'],
        ];
    }

    #[DataProvider('pathCases')]
    public function testTheDirectoryNameListsTheBookNumbersIncluded(mixed $seriesNumber, string $expectedLeaf): void
    {
        $path = $this->service->generateDirectoryPath([
            'title' => 'Dungeon Core',
            'author' => ['Ann Author'],
            'genre' => 'Fantasy',
            'series' => 'Guardians',
            'series_number' => $seriesNumber,
        ], ['include_title' => true]);

        $this->assertSame('Fantasy/Ann Author/Guardians/' . $expectedLeaf, $path);
    }

    private function persistedSeriesNumber(array $extra): ?string
    {
        $confirmed = \App\Support\ConfirmedBookMetadata::fromConfirmed(array_merge([
            'title' => 'Box Set',
            'author' => ['Ann Author'],
            'genre' => 'Fantasy',
            'series' => 'Guardians',
            'custom_directory_path' => 'Fantasy/Ann Author/Guardians/Box Set',
        ], $extra));

        $book = $this->service->persistConfirmedBook($confirmed, ['path' => '/src/box', 'files' => []]);
        $this->assertInstanceOf(Book::class, $book);

        return $book->series()->first()?->pivot->series_number;
    }

    public function testAConfirmedRangeIsStoredWholeOnTheSeriesRow(): void
    {
        $this->assertSame('1-3', $this->persistedSeriesNumber(['series_number' => '1-3']));
    }

    public function testMultiBookNumbersAreStoredAsTheFullRangeNotJustTheFirstNumber(): void
    {
        $this->assertSame('1-3', $this->persistedSeriesNumber(['multi_book_numbers' => [1, 2, 3]]));
    }

    public function testASingleNumberStillStoresJustThatNumber(): void
    {
        $this->assertSame('2', $this->persistedSeriesNumber(['series_number' => 2]));
    }

    /**
     * @return array<string, array{string, mixed, mixed}>
     */
    public static function detectCases(): array
    {
        return [
            'omnibus folder, no number from AI' => ['Sovereign in Exile Omnibus- Books 1-3', null, '1-3'],
            'AI said book 1, within the range' => ['Sovereign in Exile Omnibus- Books 1-3', 1, '1-3'],
            'bundle of two' => ['The Hate Love Duet- A Bundle of Books 1 & 2', '', '1-2'],
            'AI number outside the range is left alone' => ['Series Books 1-3', 7, 7],
            'a list is put in canonical form' => ['Series Books 1-3', '1,2,3', '1-3'],
            'no keyword, no box set' => ['Dimension Space Box Set 1', null, null],
            'plain book' => ['The Hunger Games', 1, 1],
        ];
    }

    #[DataProvider('detectCases')]
    public function testBoxSetNumbersComeFromTheFolderName(string $folderName, mixed $aiNumber, mixed $expected): void
    {
        $metadata = ['title' => 'x', 'series' => 'Guardians', 'series_number' => $aiNumber];

        $this->service->applyBoxSetNumbers(['name' => $folderName, 'path' => '/dl/' . $folderName], $metadata);

        $this->assertSame($expected, $metadata['series_number']);
    }

    public function testNothingIsAppliedWithoutASeriesToAttachTheNumbersTo(): void
    {
        $metadata = ['title' => 'x'];

        $this->service->applyBoxSetNumbers(['name' => 'Omnibus Books 1-3', 'path' => '/dl/x'], $metadata);

        $this->assertArrayNotHasKey('series_number', $metadata);
    }

    public function testTheBoxSetRangeIsAlsoFoundInTheTitle(): void
    {
        $metadata = ['title' => 'Wild Heart Mountain Books 1-3', 'series' => 'Wild Riders MC'];

        $this->service->applyBoxSetNumbers(['name' => 'wild', 'path' => '/dl/wild'], $metadata);

        $this->assertSame('1-3', $metadata['series_number']);
    }
}
