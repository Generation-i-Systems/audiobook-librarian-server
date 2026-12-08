<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\AIBookProcessor;
use App\Services\AudioFileAnalyzer;
use App\Services\BookAudioDurationRefresh;
use App\Services\BookChapterService;
use App\Services\BookFileRescan\BookCoverReview;
use App\Services\BookFileRescan\ZeroRunScanner;
use App\Services\ChapterDetectionService;
use App\Traits\HandlesLibraryJson;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * Forces a fresh look at the audio files on disk for selected books. In one pass it:
 *  - flags incomplete downloads (zero-filled runs) and skips every change for such books,
 *  - records whether the folder exists and holds audio,
 *  - re-reads duration and audio file count (bypassing the fingerprint cache) and warns about big jumps,
 *  - re-detects chapters (embedded, else one per file for plain multi-file sets),
 *  - refreshes the stored file tags,
 *  - fills a missing cover, but never replaces an existing one: a different embedded cover is staged for
 *    `--review-covers`, which shows both images and lets a person choose,
 *  - rewrites librarian.json.
 */
class RescanBookFiles extends Command
{
    use HandlesLibraryJson;

    private const AUDIO_EXTENSIONS = ['mp3', 'm4a', 'm4b', 'm4p', 'mp4', 'aac', 'ogg', 'oga', 'wav', 'flac', 'wma'];

    private const DURATION_WARN_RATIO = 0.03;

    protected $signature = 'books:rescan-files
        {books?* : Book ids to rescan}
        {--book=* : Book id or inclusive id range (e.g. 100-120); may be used more than once}
        {--directory= : Rescan books whose directory path contains this text}
        {--all : Rescan every local book (slow: reads every audio file)}
        {--skip-verify : Do not scan audio files for zero-filled (incomplete download) runs}
        {--skip-directory-status : Do not update directory_exists / directory_last_checked}
        {--skip-duration : Do not refresh duration and audio file count}
        {--skip-chapters : Do not refresh chapters}
        {--skip-tags : Do not refresh stored file tags}
        {--skip-covers : Do not fill missing covers or look for cover conflicts}
        {--list-covers : List pending cover conflicts and exit}
        {--review-covers : Show pending cover conflicts side by side and choose for each}
        {--open : With --review-covers, open both images with xdg-open}
        {--dry-run : Show what would change without saving anything}';

    protected $description = 'Force a rescan of duration, file counts, chapters, tags and covers from the files on disk';

    public function __construct(
        private readonly BookAudioDurationRefresh $durationRefresh,
        private readonly ChapterDetectionService $chapterDetectionService,
        private readonly BookChapterService $bookChapterService,
        private readonly AudioFileAnalyzer $audioFileAnalyzer,
        private readonly ZeroRunScanner $zeroRunScanner,
        private readonly BookCoverReview $coverReview
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $ids = $this->selectedBookIds();

        if ($this->option('list-covers') || $this->option('review-covers')) {
            return $this->reviewCovers($ids);
        }

        $directory = $this->option('directory');
        $directory = is_string($directory) && trim($directory) !== '' ? trim($directory) : null;

        if ($ids === [] && $directory === null && ! $this->option('all')) {
            $this->error('Select books with book ids, --book, --directory, or --all.');

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->warn('DRY RUN - nothing will be saved');
        }

        $stats = [
            'books' => 0, 'duration_updated' => 0, 'chapters_changed' => 0, 'tags_updated' => 0, 'covers_filled' => 0,
            'cover_conflicts' => 0, 'unavailable' => 0, 'no_audio' => 0, 'flagged' => 0, 'errors' => 0,
        ];

        foreach ($this->buildQuery($ids, $directory)->cursor() as $book) {
            $stats['books']++;
            $this->rescanBook($book, $dryRun, $stats);
        }

        $this->info(sprintf(
            '%s %d books: %d durations updated, %d chapter sets changed, %d tag sets updated, %d covers filled, '
            . '%d cover conflicts, %d folders missing, %d without audio, %d incomplete, %d errors.',
            $dryRun ? 'Would rescan' : 'Rescanned',
            $stats['books'],
            $stats['duration_updated'],
            $stats['chapters_changed'],
            $stats['tags_updated'],
            $stats['covers_filled'],
            $stats['cover_conflicts'],
            $stats['unavailable'],
            $stats['no_audio'],
            $stats['flagged'],
            $stats['errors']
        ));
        if ($stats['cover_conflicts'] > 0 && ! $dryRun) {
            $this->line('Covers differ from the embedded picture for some books: run books:rescan-files --review-covers to choose.');
        }

        $problems = $stats['errors'] + $stats['flagged'] + $stats['no_audio'];

        return $problems > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param array<string, int> $stats
     */
    private function rescanBook(Book $book, bool $dryRun, array &$stats): void
    {
        $label = sprintf('Book %d - %s', $book->id, $book->title ?: 'Untitled');
        $directoryPath = trim((string) $book->directory_path, '/');
        $absolute = Storage::disk('books')->path($directoryPath);
        $exists = is_dir($absolute);

        $this->recordDirectoryStatus($book, $exists, $dryRun);

        if (! $exists) {
            $this->line(sprintf('%s: folder is missing', $label));
            $stats['unavailable']++;

            return;
        }

        $audio = $this->audioFiles($absolute);
        if ($audio === []) {
            $this->warn(sprintf('%s: no audio files in folder', $label));
            $stats['no_audio']++;

            return;
        }

        if (! $this->option('skip-verify')) {
            foreach ($audio as $file) {
                $reason = $this->zeroRunScanner->inspect($file);
                if ($reason !== null) {
                    $this->warn(sprintf(
                        '%s: incomplete download suspected - %s: %s. Skipping all changes for this book.',
                        $label,
                        substr($file, strlen($absolute) + 1),
                        $reason
                    ));
                    $stats['flagged']++;

                    return;
                }
            }
        }

        if (! $this->option('skip-duration') && ! $this->refreshDuration($book, $directoryPath, $label, $dryRun, $stats)) {
            return;
        }

        if (! $this->option('skip-chapters')) {
            $stats['chapters_changed'] += $this->rescanChapters($book, $directoryPath, $audio, $absolute, $label, $dryRun);
        }

        if (! $this->option('skip-tags') || ! $this->option('skip-covers')) {
            $this->rescanTagsAndCover($book, $audio[0], $label, $dryRun, $stats);
        }

        if (! $dryRun && ! $this->updateLibraryJson($book)) {
            $this->error(sprintf('%s: could not rewrite librarian.json', $label));
            $stats['errors']++;
        }
    }

    private function recordDirectoryStatus(Book $book, bool $exists, bool $dryRun): void
    {
        if ($dryRun || $this->option('skip-directory-status')) {
            return;
        }

        $book->directory_exists = $exists;
        $book->directory_last_checked = now();
        $book->save();
    }

    /**
     * @param array<string, int> $stats
     * @return bool false when the folder turned out to be unavailable and later steps should be skipped
     */
    private function refreshDuration(Book $book, string $directoryPath, string $label, bool $dryRun, array &$stats): bool
    {
        try {
            $before = [(int) $book->duration, (int) $book->audio_file_count];
            // Passing a current duration of 0 bypasses the fingerprint cache: this is a forced refresh.
            $result = $this->durationRefresh->refresh((string) $book->id, $directoryPath, 0, 0, $dryRun);
        } catch (\Throwable $e) {
            $this->error(sprintf('%s: length refresh failed: %s', $label, $e->getMessage()));
            $stats['errors']++;

            return true;
        }

        if ($result === 'unavailable') {
            $this->line(sprintf('%s: directory or audio files unavailable', $label));
            $stats['unavailable']++;

            return false;
        }

        if ($dryRun) {
            $this->line(sprintf('%s: length would be re-read (currently %s, %d files)', $label, gmdate('H:i:s', $before[0]), $before[1]));

            return true;
        }

        $book->refresh();
        $after = [(int) $book->duration, (int) $book->audio_file_count];
        if ($after !== $before) {
            $stats['duration_updated']++;
        }
        $this->line(sprintf(
            '%s: length %s -> %s, files %d -> %d%s',
            $label,
            gmdate('H:i:s', $before[0]),
            gmdate('H:i:s', $after[0]),
            $before[1],
            $after[1],
            $after === $before ? ' (unchanged)' : ''
        ));

        if ($before[0] > 0 && abs($after[0] - $before[0]) / $before[0] > self::DURATION_WARN_RATIO) {
            $this->warn(sprintf(
                '%s: new length differs from the old one by %.1f%% - check that the right files are in the folder',
                $label,
                abs($after[0] - $before[0]) / $before[0] * 100
            ));
        }

        return true;
    }

    /**
     * @param array<int, string> $audio absolute paths, natural order
     */
    private function rescanChapters(Book $book, string $directoryPath, array $audio, string $absolute, string $label, bool $dryRun): int
    {
        $detected = $this->chapterDetectionService->detectForDirectory($directoryPath);

        if ($detected !== []) {
            $this->line(sprintf('%s: %d embedded chapters%s', $label, count($detected), $dryRun ? ' (not saved)' : ''));
            if (! $dryRun) {
                $this->bookChapterService->replaceBookChapters($book, $detected, 'embedded');
            }
            $distinct = count(array_unique(array_column($detected, 'file')));
            if (count($audio) > 1 && $distinct !== count($audio)) {
                $this->warn(sprintf('%s: chapters cover %d of %d audio files', $label, $distinct, count($audio)));
            }

            return 1;
        }

        $stale = false;
        foreach ($book->chapters()->pluck('file_name') as $fileName) {
            if (! Storage::disk('books')->exists($directoryPath . '/' . ltrim((string) $fileName, '/'))) {
                $stale = true;
                break;
            }
        }
        $hasCustom = $book->chapters()->whereNotIn('source', ['embedded', 'files'])->exists();

        if (count($audio) > 1 && ! ($hasCustom && ! $stale)) {
            return $this->fileChapters($book, $audio, $absolute, $label, $dryRun);
        }

        if (! $stale) {
            return 0;
        }

        $this->line(sprintf('%s: chapters reference missing files, clearing%s', $label, $dryRun ? ' (not saved)' : ''));
        if (! $dryRun) {
            $this->bookChapterService->replaceBookChapters($book, [], 'embedded');
            $this->dropJsonChapters($directoryPath);
        }

        return 1;
    }

    /**
     * updateLibraryJson() re-imports chapters from an existing librarian.json when the database has none, which
     * would resurrect the rows just cleared; remove the stale list first.
     */
    private function dropJsonChapters(string $directoryPath): void
    {
        $path = $directoryPath . '/librarian.json';
        if (! Storage::disk('books')->exists($path)) {
            return;
        }

        $decoded = json_decode((string) Storage::disk('books')->get($path), true);
        if (is_array($decoded) && array_key_exists('chapters', $decoded)) {
            unset($decoded['chapters']);
            Storage::disk('books')->put($path, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * One chapter per audio file, for plain multi-file sets that carry no embedded chapters.
     *
     * @param array<int, string> $audio
     */
    private function fileChapters(Book $book, array $audio, string $absolute, string $label, bool $dryRun): int
    {
        $chapters = [];
        $start = 0.0;
        foreach ($audio as $file) {
            $duration = $this->audioFileAnalyzer->getAudioDuration($file);
            if ($duration === null) {
                $this->warn(sprintf('%s: could not read the length of %s, not generating per-file chapters', $label, basename($file)));

                return 0;
            }
            $chapters[] = [
                'title' => pathinfo($file, PATHINFO_FILENAME),
                'start' => $start,
                'duration' => $duration,
                'file' => substr($file, strlen($absolute) + 1),
            ];
            $start += $duration;
        }

        $existing = $book->chapters()->orderBy('chapter_number')->get(['file_name', 'source']);
        if ($existing->pluck('source')->unique()->values()->all() === ['files'] && $existing->pluck('file_name')->all() === array_column($chapters, 'file')) {
            return 0;
        }

        $this->line(sprintf('%s: %d per-file chapters%s', $label, count($chapters), $dryRun ? ' (not saved)' : ''));
        if (! $dryRun) {
            $this->bookChapterService->replaceBookChapters($book, $chapters, 'files');
        }

        return 1;
    }

    /**
     * @param array<string, int> $stats
     */
    private function rescanTagsAndCover(Book $book, string $firstFile, string $label, bool $dryRun, array &$stats): void
    {
        $tags = app(AIBookProcessor::class)->extractFileTags($firstFile);
        $picture = is_array($tags['picture'] ?? null) ? $tags['picture'] : null;
        unset($tags['picture']);

        if (! $this->option('skip-tags')) {
            $clean = array_filter($tags, fn ($value): bool => json_encode($value) !== false);
            if ($clean !== [] && $clean !== $book->file_tags) {
                $this->line(sprintf('%s: file tags %s', $label, $dryRun ? 'would be updated' : 'updated'));
                $stats['tags_updated']++;
                if (! $dryRun) {
                    $book->file_tags = $clean;
                    $book->save();
                }
            }
        }

        if (! $this->option('skip-covers')) {
            $result = $this->coverReview->evaluate($book, $picture, $dryRun);
            if ($result === 'filled') {
                $this->line(sprintf('%s: missing cover %s', $label, $dryRun ? 'would be filled' : 'filled in'));
                $stats['covers_filled']++;
            } elseif ($result === 'conflict') {
                $this->warn(sprintf('%s: the audio carries a different cover than the current one; kept the current cover (see --review-covers)', $label));
                $stats['cover_conflicts']++;
            }
        }
    }

    /**
     * @param array<int, int> $ids
     */
    private function reviewCovers(array $ids): int
    {
        $pending = array_values(array_filter(
            $this->coverReview->pending(),
            fn (array $entry): bool => $ids === [] || in_array((int) $entry['book_id'], $ids, true)
        ));

        if ($pending === []) {
            $this->info('No cover conflicts pending.');

            return self::SUCCESS;
        }

        foreach ($pending as $entry) {
            $bookId = (int) $entry['book_id'];
            $facts = $this->coverReview->describe($entry);
            $this->newLine();
            $this->line(sprintf('Book %d - %s', $bookId, $entry['title'] ?? 'Untitled'));
            foreach (['current' => 'Current        ', 'candidate' => 'New (embedded) '] as $key => $name) {
                $this->line(sprintf(
                    '  %s %s  %s bytes, %s',
                    $name,
                    $facts[$key]['path'],
                    number_format($facts[$key]['bytes']),
                    $facts[$key]['width'] !== null ? $facts[$key]['width'] . 'x' . $facts[$key]['height'] : 'unknown size'
                ));
            }

            if ($this->option('list-covers')) {
                continue;
            }

            if ($this->option('open')) {
                foreach ($facts as $fact) {
                    exec('xdg-open ' . escapeshellarg($fact['path']) . ' >/dev/null 2>&1 &');
                }
            }

            $choice = $this->choice(sprintf('Which cover should book %d use?', $bookId), ['keep', 'use_new', 'later'], 2);
            if ($choice === 'later') {
                continue;
            }

            $this->coverReview->resolve($bookId, $choice);
            if ($choice === 'use_new') {
                $book = Book::query()->find($bookId);
                if ($book !== null) {
                    $this->updateLibraryJson($book);
                }
            }
            $this->line($choice === 'keep'
                ? '  Kept the current cover (this candidate will not be offered again).'
                : '  Switched to the new cover; the old image file was left in the folder.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, string> absolute paths in natural order
     */
    private function audioFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), self::AUDIO_EXTENSIONS, true)) {
                $files[] = $file->getPathname();
            }
        }
        natsort($files);

        return array_values($files);
    }

    /**
     * @param array<int, int> $ids
     * @return Builder<Book>
     */
    private function buildQuery(array $ids, ?string $directory): Builder
    {
        $query = Book::query()
            ->whereNotNull('directory_path')
            ->where(function (Builder $query): void {
                $query->whereNull('source')->orWhere('source', '!=', 'librivox');
            })
            ->orderBy('id');

        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }
        if ($directory !== null) {
            $query->where('directory_path', 'like', '%' . addcslashes($directory, '%_\\') . '%');
        }

        return $query;
    }

    /**
     * @return array<int, int>
     */
    private function selectedBookIds(): array
    {
        $ids = [];

        foreach (array_merge($this->argument('books'), $this->option('book')) as $selection) {
            $value = trim((string) $selection);
            if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $value, $matches) === 1) {
                foreach (range(min((int) $matches[1], (int) $matches[2]), max((int) $matches[1], (int) $matches[2])) as $id) {
                    if ($id > 0) {
                        $ids[] = $id;
                    }
                }
            } elseif (is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }
}
