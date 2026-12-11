<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Files ebooks named `<prefix>Title_-_Author.<ext>` next to the matching audiobook folder
 * (library layout: genre/author/[series]/title). Only confident matches are moved automatically;
 * anything that needs a human decision is reported and left where it is.
 */
class EbookImportService
{
    public const EXTENSIONS = ['epub', 'pdf', 'mobi', 'azw3'];

    private const NUMBER = '\d+|I|II|III|IV|V|VI|VII|VIII|IX|X';

    private const ROMAN = ['i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4, 'v' => 5, 'vi' => 6, 'vii' => 7, 'viii' => 8, 'ix' => 9, 'x' => 10];

    public function __construct(private ?string $prefix = null)
    {
    }

    private function prefix(): string
    {
        return $this->prefix ?? (string) config('import.ebooks_filename_prefix', '');
    }

    /** @var array<string, list<array{path: string, author: string, title: string}>> */
    private array $exactCache = [];

    /** @var array<string, list<array{path: string, author: string, title: string}>> */
    private array $fuzzyCache = [];

    public function norm(string $value): string
    {
        $value = \Normalizer::normalize($value, \Normalizer::FORM_KD) ?: $value;
        $value = mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', $value));
        preg_match_all('/[a-z0-9]+/', $value, $found);

        return implode(' ', $found[0]);
    }

    public function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }
        similar_text($a, $b, $percent);
        $wordsA = array_unique(explode(' ', $a));
        $wordsB = array_unique(explode(' ', $b));
        $union = count(array_unique(array_merge($wordsA, $wordsB)));
        $jaccard = count(array_intersect($wordsA, $wordsB)) / $union;

        return max($percent / 100, $jaccard);
    }

    public function titleSimilarity(string $source, string $target): float
    {
        if ($source === $target) {
            return 1.0;
        }
        if (
            str_starts_with($source, $target . ' ') || str_ends_with($source, ' ' . $target)
            || str_starts_with($target, $source . ' ') || str_ends_with($target, ' ' . $source)
        ) {
            return 0.84;
        }

        return $this->similarity($source, $target);
    }

    public function authorSimilarity(string $source, string $target): float
    {
        $a = $this->norm($source);
        $b = $this->norm($target);
        $sortWords = static function (string $v): string {
            $w = explode(' ', $v);
            sort($w);

            return implode(' ', $w);
        };
        if ($a === $b || $sortWords($a) === $sortWords($b)) {
            return 1.0;
        }
        foreach (preg_split('/\s+(?:&|and)\s+|,/', $target) ?: [] as $part) {
            if ($this->norm($part) === $a) {
                return 0.85;
            }
        }

        return max($this->similarity($a, $b), $this->similarity($sortWords($a), $sortWords($b)));
    }

    /**
     * @return array{0: int|null, 1: string}
     */
    public function numberAndTitle(string $value, bool $filename = false): array
    {
        $number = null;
        if ($filename) {
            if (preg_match('/\bbook\s+(' . self::NUMBER . ')\b/i', $value, $m, PREG_OFFSET_CAPTURE)) {
                $number = $this->parseNumber($m[1][0]);
                $value = trim(substr($value, 0, $m[0][1]), " -_:.");
            }
        } else {
            if (preg_match('/^\s*(\d+)(?:\.\d+)?\s*[-.]?\s*/', $value, $m)) {
                $number = (int) $m[1];
                $value = substr($value, strlen($m[0]));
            }
            if (preg_match('/(?:\b(?:book|volume|vol|part)\s+|#)?\b(' . self::NUMBER . ')\s*$/i', $value, $m, PREG_OFFSET_CAPTURE)) {
                $suffix = $this->parseNumber($m[1][0]);
                if ($number === null || $suffix === $number) {
                    $number = $suffix;
                    $value = trim(substr($value, 0, $m[0][1]), " -_.,");
                }
            }
        }

        return [$number, $this->norm($value)];
    }

    private function parseNumber(string $value): int
    {
        return ctype_digit($value) ? (int) $value : self::ROMAN[strtolower($value)];
    }

    /**
     * @return array{title: string, author: string}|null
     */
    public function parseSource(string $path): ?array
    {
        $name = basename($path);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!str_starts_with($name, $this->prefix()) || !in_array($extension, self::EXTENSIONS, true)) {
            return null;
        }
        $stem = substr(pathinfo($name, PATHINFO_FILENAME), strlen($this->prefix()));
        $split = strrpos($stem, '_-_');
        if ($split === false) {
            return null;
        }
        $title = substr($stem, 0, $split);
        $author = substr($stem, $split + 3);
        if ($title === '' || $author === '') {
            return null;
        }

        return ['title' => str_replace('_', ' ', $title), 'author' => str_replace('_', ' ', $author)];
    }

    /**
     * Title/author guesses for free-form names such as `Author - [Series 01] - Title`, `3. Title - Author` or `Title by Author`.
     *
     * @return list<array{title: string, author: string}>
     */
    public function parseLooseSource(string $path): array
    {
        $name = basename($path);
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            return [];
        }
        $stem = str_replace('_', ' ', pathinfo($name, PATHINFO_FILENAME));
        $stem = (string) preg_replace(['/\[[^\]]*\]/', '/\([^)]*\)/', '/^\s*\d+(?:\.\d+)?\.?\s+(?=\D)/'], '', $stem);
        $segments = array_values(array_filter(array_map('trim', explode(' - ', $stem)), static fn (string $s): bool => $s !== ''));
        $count = count($segments);

        if ($count === 1 && preg_match('/^(.+?)\s+by\s+(.+)$/i', $segments[0], $m)) {
            return [['title' => trim($m[1]), 'author' => trim($m[2])]];
        }
        if ($count < 2) {
            return [];
        }

        return [
            ['author' => $segments[0], 'title' => implode(' - ', $count === 2 ? [$segments[1]] : array_slice($segments, 1, $count - 2))],
            ['author' => $segments[$count - 1], 'title' => implode(' - ', $count === 2 ? [$segments[0]] : array_slice($segments, 1, $count - 2))],
        ];
    }

    public function destinationName(string $path): string
    {
        return str_replace('_', ' ', substr(basename($path), strlen($this->prefix())));
    }

    /**
     * Existing genre/author/[series]/title folders for authors under $root that match $author.
     *
     * @return list<array{path: string, author: string, title: string}>
     */
    public function booksForAuthor(string $root, string $author, bool $exact): array
    {
        $books = [];
        foreach ($this->subdirectories($root) as $genre) {
            foreach ($this->subdirectories($genre) as $authorDir) {
                $name = basename($authorDir);
                $matches = $exact ? $this->norm($author) === $this->norm($name) : $this->authorSimilarity($author, $name) >= 0.72;
                if (!$matches) {
                    continue;
                }
                foreach ($this->subdirectories($authorDir) as $child) {
                    $nested = $this->subdirectories($child);
                    if ($nested !== []) {
                        foreach ($nested as $book) {
                            $books[] = ['path' => $book, 'author' => $name, 'title' => basename($book)];
                        }
                    } else {
                        $books[] = ['path' => $child, 'author' => $name, 'title' => basename($child)];
                    }
                }
            }
        }

        return $books;
    }

    /**
     * @return list<string>
     */
    private function subdirectories(string $dir): array
    {
        $result = [];
        foreach (scandir($dir) ?: [] as $entry) {
            $full = $dir . '/' . $entry;
            if ($entry[0] !== '.' && is_dir($full) && !is_link($full)) {
                $result[] = $full;
            }
        }

        return $result;
    }

    /**
     * @param list<array{path: string, author: string, title: string}> $books
     * @return list<array{0: float, 1: float, 2: float, 3: array{path: string, author: string, title: string}}>
     */
    public function exactMatches(string $title, string $author, array $books): array
    {
        [$sourceNumber, $sourceTitle] = $this->numberAndTitle($title, true);
        $results = [];
        foreach ($books as $book) {
            if ($this->norm($author) !== $this->norm($book['author'])) {
                continue;
            }
            [$targetNumber, $targetTitle] = $this->numberAndTitle($book['title']);
            if ($sourceNumber !== null && $sourceNumber !== $targetNumber) {
                continue;
            }
            $series = $this->norm(basename(dirname($book['path'])));
            $comparison = $sourceTitle;
            if ($series !== $this->norm($book['author']) && str_ends_with($comparison, ' ' . $series)) {
                $comparison = substr($comparison, 0, -(strlen($series) + 1));
            }
            if ($comparison === $targetTitle) {
                $results[] = [1.0, 1.0, 1.0, $book];
            }
        }
        usort($results, static fn ($x, $y) => strcmp($x[3]['path'], $y[3]['path']));

        return $results;
    }

    /**
     * @param list<array{path: string, author: string, title: string}> $books
     * @return list<array{0: float, 1: float, 2: float, 3: array{path: string, author: string, title: string}}>
     */
    public function candidates(string $title, string $author, array $books): array
    {
        [$sourceNumber, $sourceTitle] = $this->numberAndTitle($title, true);
        $results = [];
        foreach ($books as $book) {
            $a = $this->authorSimilarity($author, $book['author']);
            if ($a < 0.72) {
                continue;
            }
            [$targetNumber, $targetTitle] = $this->numberAndTitle($book['title']);
            if ($sourceNumber !== null && $targetNumber !== null && $sourceNumber !== $targetNumber) {
                continue;
            }
            $comparison = $sourceTitle;
            $series = $this->norm(basename(dirname($book['path'])));
            if ($series !== '' && str_ends_with($comparison, ' ' . $series)) {
                $comparison = substr($comparison, 0, -(strlen($series) + 1));
            }
            $edition = array_intersect(['spanish', 'edition'], explode(' ', $comparison)) !== [];
            if ($edition) {
                $comparison = implode(' ', array_diff(explode(' ', $comparison), ['spanish', 'edition']));
            }
            $t = $this->titleSimilarity($comparison, $targetTitle);
            if ($edition && ($comparison !== $targetTitle || $sourceTitle !== $targetTitle)) {
                $t = min($t, 0.85);
            }
            $score = 0.7 * $t + 0.3 * $a;
            if ($sourceNumber !== null && $targetNumber === null) {
                $score -= 0.08;
            }
            if ($t >= 0.72 && $score >= 0.75) {
                $results[] = [$score, $t, $a, $book];
            }
        }
        usort($results, static fn ($x, $y) => [$y[0], $x[3]['path']] <=> [$x[0], $y[3]['path']]);

        return $results;
    }

    /**
     * Decide where one ebook goes.
     *
     * @return array{folder: ?string, reason: string, matches: list<array{0: float, 1: float, 2: float, 3: array{path: string, author: string, title: string}}>}
     */
    public function plan(string $ebookPath, string $library, bool $loose = false): array
    {
        $strict = $this->parseSource($ebookPath);
        $guesses = $strict !== null ? [$strict] : ($loose ? $this->parseLooseSource($ebookPath) : []);
        if ($guesses === []) {
            return ['folder' => null, 'reason' => 'expected Title_-_Author in filename', 'matches' => []];
        }

        $plan = null;
        foreach ($guesses as $guess) {
            $plan = $this->planFor($guess['title'], $guess['author'], $library);
            if ($plan['folder'] !== null) {
                break;
            }
        }

        return $plan;
    }

    /**
     * @return array{folder: ?string, reason: string, matches: list<array{0: float, 1: float, 2: float, 3: array{path: string, author: string, title: string}}>}
     */
    private function planFor(string $title, string $author, string $library): array
    {
        $key = $library . "\0" . $author;
        $this->exactCache[$key] ??= $this->booksForAuthor($library, $author, true);
        $matches = $this->exactMatches($title, $author, $this->exactCache[$key]);
        $exact = $matches !== [];
        if (!$exact) {
            $this->fuzzyCache[$key] ??= $this->booksForAuthor($library, $author, false);
            $matches = $this->candidates($title, $author, $this->fuzzyCache[$key]);
        }

        $top = $matches[0] ?? null;
        if ($top !== null && count($matches) === 1 && $top[1] >= 0.96 && $top[2] >= 0.97 && $top[0] >= 0.97) {
            return ['folder' => $top[3]['path'], 'reason' => $exact ? 'exact' : 'very strong', 'matches' => $matches];
        }

        return ['folder' => null, 'reason' => $matches !== [] ? 'needs confirmation' : 'no plausible match', 'matches' => $matches];
    }

    /**
     * Plan and (unless $dryRun) move (or, with $keepSource, copy) every ebook in $source into its matching audiobook folder.
     *
     * @return list<array{file: string, status: string, target: ?string, detail: string}>
     */
    public function importDirectory(string $source, string $library, bool $dryRun = false, ?callable $log = null, bool $loose = false, bool $keepSource = false): array
    {
        $report = [];
        if (!is_dir($source) || !is_dir($library)) {
            return $report;
        }

        $files = $loose ? $this->ebookFilesUnder($source) : (glob(rtrim($source, '/') . '/' . $this->prefix() . '*') ?: []);
        sort($files);
        foreach ($files as $file) {
            if (!is_file($file) || ($this->parseSource($file) === null && (!$loose || $this->parseLooseSource($file) === []))) {
                continue;
            }
            $plan = $this->plan($file, $library, $loose);
            if ($plan['folder'] === null) {
                $report[] = ['file' => $file, 'status' => 'left', 'target' => null, 'detail' => $plan['reason']];
                continue;
            }
            $target = $plan['folder'] . '/' . ($this->parseSource($file) === null ? basename($file) : $this->destinationName($file));
            if (file_exists($target)) {
                $report[] = ['file' => $file, 'status' => 'skipped', 'target' => $target, 'detail' => 'destination already exists'];
                continue;
            }
            if ($dryRun) {
                $report[] = ['file' => $file, 'status' => 'preview', 'target' => $target, 'detail' => $plan['reason']];
                continue;
            }
            try {
                $this->moveEbook($file, $target, $keepSource);
                $report[] = ['file' => $file, 'status' => $keepSource ? 'copied' : 'moved', 'target' => $target, 'detail' => $plan['reason']];
            } catch (\Throwable $e) {
                Log::warning('Failed to move ebook', ['file' => $file, 'target' => $target, 'error' => $e->getMessage()]);
                $report[] = ['file' => $file, 'status' => 'error', 'target' => $target, 'detail' => $e->getMessage()];
            }
            if ($log !== null) {
                $log(end($report));
            }
        }

        return $report;
    }

    /**
     * @return list<string>
     */
    private function ebookFilesUnder(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Copy, verify, then delete the source unless $keepSource. Never replaces an existing target.
     */
    public function moveEbook(string $source, string $target, bool $keepSource = false): void
    {
        $in = fopen($source, 'rb');
        $out = $in === false ? false : @fopen($target, 'xb');
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            throw new \RuntimeException("Cannot open files for copy: {$target}");
        }

        try {
            while (!feof($in)) {
                $chunk = fread($in, 1024 * 1024);
                if ($chunk === false || ($chunk !== '' && fwrite($out, $chunk) === false)) {
                    throw new \RuntimeException("Copy failed: {$target}");
                }
            }
            fflush($out);
        } catch (\Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($target);
            throw $e;
        }
        fclose($in);
        fclose($out);

        if (filesize($target) !== filesize($source) || md5_file($target) !== md5_file($source)) {
            @unlink($target);
            throw new \RuntimeException('copied file differs from source');
        }

        @chmod($target, 0664);
        if (!$keepSource) {
            unlink($source);
        }
    }
}
