<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SeriesNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SeriesNumbersTest extends TestCase
{
    /**
     * @return array<string, array{mixed, array<int, string>}>
     */
    public static function parseCases(): array
    {
        return [
            'single int' => [3, ['3']],
            'single string' => ['3', ['3']],
            'leading zeros dropped' => ['03', ['3']],
            'decimal' => ['0.5', ['0.5']],
            'trailing decimal zero dropped' => ['1.50', ['1.5']],
            'range' => ['1-3', ['1', '2', '3']],
            'spaced range' => ['1 - 3', ['1', '2', '3']],
            'en dash range' => ['1–3', ['1', '2', '3']],
            'to range' => ['1 to 3', ['1', '2', '3']],
            'list' => ['1,3,5', ['1', '3', '5']],
            'ampersand' => ['1 & 2', ['1', '2']],
            'and' => ['1 and 2', ['1', '2']],
            'mixed range and list' => ['1-3, 5', ['1', '2', '3', '5']],
            'unsorted duplicates' => ['3,1,3,2', ['1', '2', '3']],
            'empty' => ['', []],
            'null' => [null, []],
            'text' => ['Book Three', []],
            'descending range is invalid' => ['3-1', []],
            'decimal range endpoint is invalid' => ['0.5-3', []],
            'absurd span is invalid' => ['1-5000', []],
        ];
    }

    /**
     * @param array<int, string> $expected
     */
    #[DataProvider('parseCases')]
    public function testParseListsTheNumbersAValueCovers(mixed $input, array $expected): void
    {
        $this->assertSame($expected, SeriesNumbers::parse($input));
    }

    /**
     * @return array<string, array{array<int, string>, string}>
     */
    public static function formatCases(): array
    {
        return [
            'single' => [['2'], '2'],
            'run' => [['1', '2', '3'], '1-3'],
            'pair is a range' => [['1', '2'], '1-2'],
            'gap' => [['1', '3'], '1,3'],
            'run and loose' => [['1', '2', '3', '5'], '1-3,5'],
            'decimal first' => [['0.5', '1', '2'], '0.5,1-2'],
            'two runs' => [['1', '2', '4', '5', '6'], '1-2,4-6'],
        ];
    }

    /**
     * @param array<int, string> $numbers
     */
    #[DataProvider('formatCases')]
    public function testFormatWritesTheCanonicalForm(array $numbers, string $expected): void
    {
        $this->assertSame($expected, SeriesNumbers::format($numbers));
    }

    public function testFormatAppliesALabelToEveryNumberForPathPrefixes(): void
    {
        $pad = static fn (string $n): string => str_pad($n, 2, '0', STR_PAD_LEFT);

        $this->assertSame('01-03,05', SeriesNumbers::format(['1', '2', '3', '5'], $pad));
    }

    public function testParseAndFormatRoundTripAnyCanonicalValue(): void
    {
        foreach (['1', '1-3', '1-3,5', '0.5,1-2', '2,4,6', '10-12'] as $canonical) {
            $this->assertSame($canonical, SeriesNumbers::format(SeriesNumbers::parse($canonical)));
        }
    }

    public function testCanonicalRewritesMultiValuesOnlyAndLeavesEverythingElseAlone(): void
    {
        $this->assertSame('1-3', SeriesNumbers::canonical('1,2,3'));
        $this->assertSame('1-2', SeriesNumbers::canonical('1 & 2'));
        $this->assertSame('03', SeriesNumbers::canonical('03'));
        $this->assertSame(3, SeriesNumbers::canonical(3));
        $this->assertSame('Book Three', SeriesNumbers::canonical('Book Three'));
        $this->assertNull(SeriesNumbers::canonical(null));
    }

    public function testFirstIsTheLowestNumberCovered(): void
    {
        $this->assertSame('2', SeriesNumbers::first('2-4'));
        $this->assertSame('0.5', SeriesNumbers::first('0.5,1'));
        $this->assertNull(SeriesNumbers::first('n/a'));
    }

    public function testIsMultiIsTrueOnlyForMoreThanOneNumber(): void
    {
        $this->assertTrue(SeriesNumbers::isMulti('1-3'));
        $this->assertTrue(SeriesNumbers::isMulti('1,5'));
        $this->assertFalse(SeriesNumbers::isMulti('3'));
        $this->assertFalse(SeriesNumbers::isMulti(3));
        $this->assertFalse(SeriesNumbers::isMulti(''));
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function detectCases(): array
    {
        return [
            'books range' => ['Sovereign in Exile Omnibus- Books 1-3', '1-3'],
            'book singular range' => ['Wild Heart Book 1-3', '1-3'],
            'spaced' => ['Men of Inked Heatwave - Books 1 - 3', '1-3'],
            'to' => ['Series Books 1 to 4', '1-4'],
            'ampersand' => ['The Hate Love Duet- A Bundle of Books 1 & 2', '1-2'],
            'list with and' => ['Saga Books 1, 2 and 3', '1-3'],
            'volumes' => ['Dimension Space Volumes 1-3', '1-3'],
            'vol abbreviation' => ['Cycle Vol. 2-4', '2-4'],
            'hash' => ['Series #1-3', '1-3'],
            'brackets' => ['Series [2-3]', '2-3'],
            'parens' => ['Series (1-3)', '1-3'],
            'single book is not a box set' => ['Series Book 3', null],
            'plain title' => ['The Hunger Games', null],
            'year range is not books' => ['History 1914-1918', null],
            'bare number range without keyword' => ['Seven 1-3 Days', null],
            'box set with one number' => ['Dimension Space Box Set 1', null],
        ];
    }

    #[DataProvider('detectCases')]
    public function testDetectInTextFindsTheBooksNamedInATitleOrFolderName(string $text, ?string $expected): void
    {
        $this->assertSame($expected, SeriesNumbers::detectInText($text));
    }
}
