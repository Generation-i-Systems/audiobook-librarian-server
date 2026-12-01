<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Series numbers for books that contain several books of a series (box sets, omnibuses).
 *
 * `book_series.series_number` stays a single string per series. A box set holds every number it
 * covers in one canonical form: "1-3" (a run), "1,4" (a list), "1-3,5" (both). Single values such as
 * "3" or "0.5" are unchanged, so existing data and single books are not affected.
 */
final class SeriesNumbers
{
    /** Longest range a "1-N" span may expand to; anything larger is more likely a year or a typo. */
    public const MAX_SPAN = 50;

    private const NUMBER = '\d+(?:\.\d+)?';

    private const RANGE_SEPARATOR = '(?:-|–|—|to)';

    private const LIST_SEPARATOR = '(?:,|&|and)';

    /**
     * Every number a value covers, ascending and unique, as normalised strings.
     * Empty when the value is not a number, range or list of numbers.
     *
     * @return array<int, string>
     */
    public static function parse(mixed $value): array
    {
        if (is_int($value) || is_float($value)) {
            return [self::normalizeNumber((string) $value)];
        }
        if (!is_string($value)) {
            return [];
        }
        $text = trim($value);
        $sep = self::RANGE_SEPARATOR . '|' . self::LIST_SEPARATOR;
        if ($text === '' || preg_match('/^' . self::NUMBER . '(?:\s*(?:' . $sep . ')\s*' . self::NUMBER . ')*$/iu', $text) !== 1) {
            return [];
        }

        preg_match_all('/(' . self::NUMBER . ')|(' . $sep . ')/iu', $text, $tokens, PREG_SET_ORDER);

        $numbers = [];
        $previous = null;
        $pendingRange = false;
        foreach ($tokens as $token) {
            if (($token[1] ?? '') !== '') {
                $current = $token[1];
                if ($pendingRange) {
                    $expanded = self::expandRange((string) $previous, $current);
                    if ($expanded === null) {
                        return [];
                    }
                    array_push($numbers, ...$expanded);
                } else {
                    $numbers[] = self::normalizeNumber($current);
                }
                $previous = $current;
                $pendingRange = false;
            } else {
                $pendingRange = preg_match('/^' . self::RANGE_SEPARATOR . '$/iu', $token[2]) === 1;
            }
        }

        $numbers = array_values(array_unique($numbers));
        usort($numbers, static fn (string $a, string $b): int => (float) $a <=> (float) $b);

        return $numbers;
    }

    /**
     * @param array<int, string> $numbers
     * @param (callable(string): string)|null $label Applied to every number written (e.g. zero padding for paths)
     */
    public static function format(array $numbers, ?callable $label = null): string
    {
        $label ??= static fn (string $n): string => $n;
        $numbers = array_values(array_unique(array_map(self::normalizeNumber(...), $numbers)));
        usort($numbers, static fn (string $a, string $b): int => (float) $a <=> (float) $b);

        // Group consecutive whole numbers into [start, end] runs; anything else stands alone.
        $runs = [];
        foreach ($numbers as $number) {
            $last = count($runs) - 1;
            if (ctype_digit($number) && $last >= 0 && is_int($runs[$last][1]) && (int) $number === $runs[$last][1] + 1) {
                $runs[$last][1] = (int) $number;

                continue;
            }
            $runs[] = ctype_digit($number) ? [(int) $number, (int) $number] : [$number, $number];
        }

        $parts = [];
        foreach ($runs as [$start, $end]) {
            $parts[] = $start === $end
                ? $label((string) $start)
                : $label((string) $start) . '-' . $label((string) $end);
        }

        return implode(',', $parts);
    }

    public static function isMulti(mixed $value): bool
    {
        return count(self::parse($value)) > 1;
    }

    /**
     * The canonical form for a multi-number value; anything else (single numbers, text, null) is returned untouched.
     */
    public static function canonical(mixed $value): mixed
    {
        $numbers = self::parse($value);

        return count($numbers) > 1 ? self::format($numbers) : $value;
    }

    /**
     * Directory-name prefix for a series number string: a single number is zero padded ("4" -> "04"),
     * a box set lists its books ("1-3" -> "01-03"), anything else is used as typed.
     */
    public static function pathPrefix(string $value): string
    {
        $pad = static fn (string $n): string => str_pad($n, 2, '0', STR_PAD_LEFT);
        $numbers = self::parse($value);
        if (count($numbers) > 1) {
            return self::format($numbers, $pad);
        }

        return is_numeric($value) ? $pad($value) : $value;
    }

    public static function first(mixed $value): ?string
    {
        return self::parse($value)[0] ?? null;
    }

    /**
     * The books a title or folder name says it contains ("Books 1-3", "Vol. 2-4", "[1-3]"), canonical,
     * or null. A keyword or brackets are required so ordinary numbers and years are never read as books.
     */
    public static function detectInText(string $text): ?string
    {
        $list = '(' . self::NUMBER . '(?:\s*(?:' . self::RANGE_SEPARATOR . '|' . self::LIST_SEPARATOR . ')\s*' . self::NUMBER . ')+)';
        $patterns = [
            '/\b(?:books?|volumes?|vols?\.?)\s*#?\s*' . $list . '/iu',
            '/#\s*' . $list . '/iu',
            '/[\[(]\s*' . $list . '\s*[\])]/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches) !== 1) {
                continue;
            }
            $numbers = self::parse($matches[1]);
            if (count($numbers) > 1 && (float) $numbers[0] < 1900 && ctype_digit($numbers[0])) {
                return self::format($numbers);
            }
        }

        return null;
    }

    /**
     * @return array<int, string>|null null when the endpoints are not an ascending whole-number span within MAX_SPAN
     */
    private static function expandRange(string $from, string $to): ?array
    {
        if (!ctype_digit($from) || !ctype_digit($to)) {
            return null;
        }
        $start = (int) $from;
        $end = (int) $to;
        if ($end <= $start || ($end - $start) > self::MAX_SPAN) {
            return null;
        }

        return array_map('strval', range($start, $end));
    }

    private static function normalizeNumber(string $number): string
    {
        if (!str_contains($number, '.')) {
            return (string) (int) $number;
        }
        [$int, $decimal] = explode('.', $number, 2);
        $decimal = rtrim($decimal, '0');

        return $decimal === '' ? (string) (int) $int : (int) $int . '.' . $decimal;
    }
}
