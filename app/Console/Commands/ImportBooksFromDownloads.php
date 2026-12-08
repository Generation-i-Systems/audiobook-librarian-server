<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\LibraryRepairIssue;
use App\Models\Narrator;
use App\Models\Series;
use App\Support\ConfirmedBookMetadata;
use App\Services\AIBookProcessor;
use App\Services\AudioFileAnalyzer;
use App\Services\AudibleService;
use App\Services\BookEnrichmentService;
use App\Services\BookImportService;
use App\Services\CoverImageAnalysisService;
use App\Services\ExternalCoverService;
use App\Services\GoogleBooksApiService;
use App\Services\GoogleImageSearchService;
use App\Contracts\ImportUIInterface;
use App\Services\ImportCacheService;
use App\Services\ImportUIService;
use App\Services\Imports\ImportLookupCacheService;
use App\Services\Imports\ImportLookupRunner;
use App\Services\PromptsUIService;
use App\Traits\GenreMapping;
use App\Traits\BookImportTrait;
use Illuminate\Console\Command;
use App\Traits\IsolatesErrorHandlers;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class ImportBooksFromDownloads extends Command
{
    use IsolatesErrorHandlers;
    use GenreMapping;
    use BookImportTrait;

    /**
     * The name and signature of the console command.
     */
    protected $signature = 'book:import
                            {path?* : Specific files or folders to process (default: scan directories)}
                            {--directory=* : Custom directories to scan (ignored if paths are provided)}
                            {--model=gemini-2.5-flash-lite : AI model to use for processing}
                            {--min-confidence=80 : Minimum AI confidence for auto-import}
                            {--auto : Fully automated mode - no manual review}
                            {--dry-run : Show what would be imported without making changes}
                            {--limit=0 : Maximum number of books to process per run (0 = no limit)}
                            {--force : Skip confirmation prompts}
                            {--force-include : Force inclusion of files that would otherwise be skipped (e.g., too small)}
                            {--skip-enrichment : Skip external data enrichment (Audible, Google Books)}
                            {--copy-files : Copy files after successful import instead of moving (default is move)}
                            {--no-backup : Skip automatic database backup}
                            {--no-cache : Disable background processing cache}
                            {--clear-cache : Clear background processing cache before starting}
                            {--no-prefetch : Do not pre-compute lookup data in a background worker, and ignore the lookup cache}
                            {--prefetch-generate : Generate the lookup cache for the given path(s) instead of importing}
                            {--prefetch-status : Show the prefetch queue and a one-line summary per book (all entries if no path) instead of importing}
                            {--prefetch-show : Show the lookup cache for the given path(s) (all entries if none) instead of importing}
                            {--prefetch-clear : Clear the lookup cache for the given path(s) (all entries if none) instead of importing}
                            {--force-audio : Force audio transcription even when AI confidence is high}
                            {--include-narrator : Include narrator in generated directory paths}
                             {--include-old : Include OpenAudible books_old directory when scanning}
                            {--collection= : Add all imported items to this collection}
                            {--genre= : Set a default genre for all imported items}
                            {--author= : Set a default author for all imported items}
                            {--narrator= : Set a default narrator for all imported items}
                            {--series= : Set a default series for all imported items}
                            {--tags=* : Add these tags to all imported items (comma-separated or repeatable)}
                             {--pattern= : Alternate storage pattern, e.g., "[genre]/VA/[series]/[title] ([author])"}
                            {--repair-title-mismatch-date= : Re-import title-mismatch review records from this creation date, preserving IDs and files}
                            {--repair-expected=2071 : Required record count for title-mismatch repair mode}
                            {--ui=hybrid : UI layer (prompts|ncurses|plain|hybrid)}';

    /**
     * The console command description.
     */
    protected $description = 'Import audiobooks from downloads using AI + enrichment ' .
        '(creates a database backup by default)';

    protected ?AIBookProcessor $aiProcessor = null;
    protected ?AudioFileAnalyzer $audioAnalyzer = null;
    protected ?AudibleService $audibleService = null;
    protected ?CoverImageAnalysisService $coverAnalysisService = null;
    protected ?ExternalCoverService $coverService = null;
    protected ?GoogleBooksApiService $googleBooksService = null;
    protected ?GoogleImageSearchService $googleImageService = null;
    protected ?ImportUIInterface $uiService = null;

    // New services
    protected ?BookEnrichmentService $enrichmentService = null;
    protected ?BookImportService $importService = null;
    protected ?ImportCacheService $cacheService = null;

    // Background processing
    protected array $backgroundTasks = [];
    protected array $preloadedData = [];
    protected bool $backgroundProcessingEnabled = false;
    protected array $taskQueue = [];
    protected int $maxConcurrentTasks = 3;
    protected int $runningTaskCount = 0;
    protected $audioProcessor;

    protected ?Process $databaseBackupProcess = null;
    protected bool $databaseBackupCompleted = false;
    protected ?Process $prefetchProcess = null;
    protected ?string $prefetchPathsFile = null;
    protected bool $prefetchFinished = false;
    protected bool $prefetchArmed = false;
    protected ?ImportLookupCacheService $lookupCache = null;
    protected ?Process $pendingNextBookLookupProcess = null;
    protected ?string $pendingNextBookLookupPath = null;
    protected array $currentAudiobooks = [];
    protected int $currentIndex = 0;

    protected bool $inputInterrupted = false;

    protected ?string $embeddedCoverTempFile = null;

    // Persistent cache
    protected string $cacheDirectory = 'path/to/cache/directory';
    protected ?string $cacheFilePath = null;
    protected array $backgroundCache = [];
    protected int $cacheVersion = 2; // Increment when cache structure changes
    protected bool $cacheEnabled = true;

    // User interruption handling
    protected bool $userRequestedQuit = false;
    protected array $processedBooks = [];
    protected array $failedBooks = [];
    protected array $skippedBooks = [];
    // Unified chronological history of all processed books (imported + skipped), used by fix-previous feature
    protected array $bookHistory = [];
    // Tracks how far back the user has navigated with "fix previous import" (0 = most recent)
    protected int $fixHistoryIndex = 0;
    protected int $totalFound = 0;

    /** Books beyond one-per-source-folder added to the progress total by multi-book splits. */
    protected int $progressSplitExtra = 0;

    /** Source folders (1-based) reached so far in the main import loop. */
    protected int $progressSourceNumber = 0;

    protected int $progressSourceTotal = 0;

    protected function getFileOperation(): string
    {
        return $this->getImportService()->getFileOperation(fn () => $this->option('copy-files'));
    }

    /**
     * Normalize the repeatable/comma-separated --tags option into a flat, deduplicated list.
     *
     * @param array<int, string> $rawTags
     * @return array<int, string>
     */
    protected function parseTagsOption(array $rawTags): array
    {
        $tags = [];
        foreach ($rawTags as $rawTag) {
            foreach (explode(',', (string) $rawTag) as $tag) {
                $tag = trim($tag);
                if ($tag !== '') {
                    $tags[] = $tag;
                }
            }
        }

        return array_values(array_unique($tags));
    }

    protected function extractMetadataFromFileTags(array $fileTags): array
    {
        return $this->getImportService()->extractMetadataFromFileTags($fileTags);
    }

    protected function mergeMetadataFillMissing(array $base, array $fill): array
    {
        return $this->getImportService()->mergeMetadataFillMissing($base, $fill);
    }

    protected function detectMultiBookPattern(string $title): ?array
    {
        $patterns = [
            '/^(.+?)\s*\[(\d+)\s*-\s*(\d+)\]$/i',
            '/^(.+?)\s*-\s*\[(\d+)\s*-\s*(\d+)\]$/i',
            '/^(.+?)\s*\((\d+)\s*-\s*(\d+)\)$/i',
            '/^(.+?)\s*-\s*\((\d+)\s*-\s*(\d+)\)$/i',
        ];

        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $title, $matches)) {
                continue;
            }

            $seriesName = trim($matches[1]);
            $start = (int) $matches[2];
            $end = (int) $matches[3];

            if ($end <= $start || ($end - $start) > 200) {
                continue;
            }

            return [
                'series_name' => $seriesName,
                'start_number' => $start,
                'end_number' => $end,
                'numbers' => range($start, $end),
            ];
        }

        return null;
    }

    protected function analyzeMultiBookFiles(array $audiobook, array $multiBookInfo): array
    {
        $files = $audiobook['files'] ?? [];
        $numbers = $multiBookInfo['numbers'] ?? [];
        $seriesName = $multiBookInfo['series_name'] ?? '';
        $splitGroups = [];

        foreach ($files as $filePath) {
            $filename = basename($filePath);
            $assigned = false;

            foreach ($numbers as $number) {
                $numberPattern = sprintf('/\b0*%d\b/', $number);

                if (preg_match($numberPattern, $filename)) {
                    $title = $this->extractBookTitleFromFilename($filename, $seriesName, $number);
                    $splitGroups[$number][] = [
                        'file' => $filePath,
                        'title' => $title,
                    ];
                    $assigned = true;
                    break;
                }
            }

            if (!$assigned) {
                $splitGroups['unmatched'][] = [
                    'file' => $filePath,
                    'title' => $this->extractBookTitleFromFilename($filename, $seriesName, 0),
                ];
            }
        }

        return $splitGroups;
    }

    protected function cleanSeriesName(string $seriesName, array $authors): string
    {
        $cleaned = trim($seriesName);

        foreach ($authors as $author) {
            $author = trim((string) $author);
            if ($author === '') {
                continue;
            }

            $patterns = [
                '/^' . preg_quote($author, '/') . '\s*[-:]\s*/i',
                '/\s*[-:]\s*' . preg_quote($author, '/') . '$/i',
                '/^' . preg_quote($author, '/') . '\s+/i',
                '/\s+' . preg_quote($author, '/') . '$/i',
            ];

            foreach ($patterns as $pattern) {
                $cleaned = preg_replace($pattern, '', $cleaned);
            }
        }

        $cleaned = preg_replace('/\s+/', ' ', $cleaned);
        $cleaned = trim($cleaned, ' -_');

        return $cleaned !== '' ? $cleaned : $seriesName;
    }

    protected function extractBookTitleFromFilename(string $filename, string $seriesName, int $bookNumber): string
    {
        $name = preg_replace('/\.[^.]+$/', '', $filename);
        $patterns = [
            '/^Book\s*\d+\s*[-_:]\s*/i',
            '/^Part\s*\d+\s*[-_:]\s*/i',
            '/^Track\s*\d+\s*[-_:]\s*/i',
            '/^Disc\s*\d+\s*[-_:]\s*/i',
            '/^\d+\s*[-_:]\s*/',
        ];

        foreach ($patterns as $pattern) {
            $name = preg_replace($pattern, '', $name);
        }

        if ($seriesName !== '') {
            $name = preg_replace('/^' . preg_quote($seriesName, '/') . '\s*[-_:]\s*/i', '', $name);
        }

        if ($bookNumber > 0) {
            $numberPattern = sprintf('/\b0*%d\b/', $bookNumber);
            $name = preg_replace($numberPattern, '', $name);
        }

        $name = preg_replace('/\s+/', ' ', $name);
        $name = trim($name, ' -_');

        if ($name === '') {
            $suffix = $bookNumber > 0 ? " Book {$bookNumber}" : '';
            return trim($seriesName . $suffix);
        }

        return $name;
    }

    public function __construct(?ImportUIInterface $uiService = null)
    {
        parent::__construct();
        $this->uiService = $uiService;
    }

    public function __destruct()
    {
        if ($this->embeddedCoverTempFile && file_exists($this->embeddedCoverTempFile)) {
            @unlink($this->embeddedCoverTempFile);
        }

        if ($this->databaseBackupProcess !== null && $this->databaseBackupProcess->isRunning()) {
            $this->databaseBackupProcess->wait();
        }

        // Reached on exit() paths (quit, Ctrl+C) that skip handle()'s finally block.
        try {
            $this->finishLookupPrefetch();
        } catch (\Throwable) {
            // At shutdown the container may already be torn down; the worker exits on its own.
        }
    }

    protected function handleLowConfidenceMetadata(array $audiobook, ?array &$aiMetadata): bool
    {
        $minConfidence = (int) $this->option('min-confidence');
        $tagMetadata = $this->getImportService()->extractTagMetadataFromAudiobook($audiobook, $this->aiProcessor);

        if (!empty($tagMetadata)) {
            $aiMetadata = $this->getImportService()->mergeMetadataFillMissing($aiMetadata ?? [], $tagMetadata);
        }

        $hasCriticalTagMetadata = $this->getImportService()->hasCriticalTagMetadata($tagMetadata);

        return $this->getImportService()->handleLowConfidenceMetadata($audiobook, $aiMetadata, $minConfidence, $hasCriticalTagMetadata);
    }


    protected function buildUiMetadata(array $metadata): array
    {
        return $this->getImportService()->buildUiMetadata(
            $metadata,
            fn ($coverData) => $this->getEmbeddedCoverTempPath($coverData),
            fn ($metadata, $options) => $this->getImportService()->generateDirectoryPath($metadata, array_merge($options, [
                'include_narrator' => (bool) $this->option('include-narrator'),
            ]))
        );
    }

    protected function logUiMessage(mixed $message, mixed $data = null): void
    {
        if (!$this->uiService) {
            $text = is_string($message) ? $message : (is_array($message) ? json_encode($message, JSON_UNESCAPED_UNICODE) : (string) $message);

            if ($data !== null) {
                $suffix = is_string($data) ? $data : (is_array($data) ? json_encode($data, JSON_UNESCAPED_UNICODE) : (string) $data);
                $text .= ' ' . $suffix;
            }

            parent::line($text);
            return;
        }

        if ($message === 'setCurrentBook' && is_array($data)) {
            $this->uiService->setCurrentBook($data);
            return;
        }

        $text = is_string($message) ? $message : (is_array($message) ? json_encode($message, JSON_UNESCAPED_UNICODE) : (string) $message);

        $this->uiService->logMessage($text);
    }

    public function line($string, $style = null, $verbosity = null)
    {
        if ($this->uiService) {
            $this->logUiMessage((string) $string);
            return;
        }

        parent::line($string, $style, $verbosity);
    }

    public function info($string, $verbosity = null)
    {
        if ($this->uiService) {
            $this->logUiMessage((string) $string);
            return;
        }

        parent::info($string, $verbosity);
    }

    public function warn($string, $verbosity = null)
    {
        if ($this->uiService) {
            $this->logUiMessage((string) $string);
            return;
        }

        parent::warn($string, $verbosity);
    }

    public function error($string, $verbosity = null)
    {
        if ($this->uiService) {
            $this->logUiMessage((string) $string);
            return;
        }

        parent::error($string, $verbosity);
    }

    public function newLine($count = 1)
    {
        if ($this->uiService) {
            return $this;
        }

        parent::newLine($count);

        return $this;
    }

    public function table($headers, $rows, $tableStyle = 'default', array $columnStyles = [])
    {
        if ($this->uiService) {
            $allRows = array_merge([$headers], $rows);
            $colWidths = [];

            // Calculate max width for each column
            foreach ($allRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (array_values($row) as $i => $value) {
                    $len = strlen((string) $value);
                    $colWidths[$i] = max($colWidths[$i] ?? 0, $len);
                }
            }

            // Print each row with padding
            foreach ($allRows as $index => $row) {
                if (is_array($row)) {
                    $paddedCells = [];
                    foreach (array_values($row) as $i => $value) {
                        $paddedCells[] = str_pad((string) $value, $colWidths[$i]);
                    }
                    $this->logUiMessage(implode(' | ', $paddedCells));

                    // Add a separator after header
                    if ($index === 0) {
                        $separatorParts = [];
                        foreach ($colWidths as $width) {
                            $separatorParts[] = str_repeat('-', $width);
                        }
                        $this->logUiMessage(implode('-|-', $separatorParts));
                    }
                } else {
                    $this->logUiMessage((string) $row);
                }
            }
            return;
        }

        parent::table($headers, $rows, $tableStyle, $columnStyles);
    }

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if ($this->lookupFlag('prefetch-generate') || $this->lookupFlag('prefetch-show') || $this->lookupFlag('prefetch-status') || $this->lookupFlag('prefetch-clear')) {
            return $this->handleLookupCacheMode();
        }

        $this->prefetchArmed = true;

        $uiMode = (string) ($this->option('ui') ?? 'hybrid');

        if (!$this->uiService) {
            $this->uiService = match ($uiMode) {
                'prompts' => app(PromptsUIService::class),
                'ncurses' => app(ImportUIService::class),
                'hybrid' => app(\App\Services\HybridUIService::class),
                'plain' => $this->createPlainUiService(),
                default => app(\App\Services\HybridUIService::class),
            };
        }

        if ($uiMode === 'plain') {
            $this->uiService->setPlainMode(true);
        }

        [$width, $height] = $this->getTerminalDimensions();
        $this->uiService->initialize($width, $height);

        // Initialize import service config
        $this->getImportService()->setConfig([
            'include_narrator' => (bool) $this->option('include-narrator'),
            'collection' => $this->option('collection'),
            'genre' => $this->option('genre'),
            'author' => $this->option('author'),
            'narrator' => $this->option('narrator'),
            'series' => $this->option('series'),
            'tags' => $this->parseTagsOption($this->option('tags')),
            'directory_pattern' => $this->option('pattern'),
        ]);

        try {
            $this->uiService->drawInitialLayout();

            // Set up signal handlers for graceful interruption
            $this->setupSignalHandlers();

            // Initialize persistent cache system
            $this->initializeCache();

            $this->registerPendingDownloadJson();

            $repairDate = trim((string) $this->option('repair-title-mismatch-date'));
            if ($repairDate !== '' && ! $this->hasExpectedRepairTargetCount($repairDate)) {
                return Command::FAILURE;
            }

            // Start database backup in the background (unless --no-backup or recent backup)
            // and wire callback to ensure it finishes before any DB modification.
            $this->startDatabaseBackupInBackground();
            $this->getImportService()->setEnsureDatabaseBackupCallback(fn () => $this->ensureDatabaseBackupComplete());
            $this->getImportService()->setOnCopyStartCallback(fn (array $audiobook) => $this->handleCopyStart());

            $this->uiService->logMessage("🚀 Starting automated audiobook import from download directories...");

            // Check for readline extension and warn if not available (unless in auto mode)
            if (!$this->option('auto') && !extension_loaded('readline')) {
                $this->uiService->logMessage(
                    '❌ PHP readline extension is not enabled. Advanced line editing will not be available.'
                );
            }

            // Initialize AI processor
            $model = $this->option('model');
            try {
                $this->aiProcessor = new AIBookProcessor($model, true);
                $this->uiService->logMessage("✅ AI processor initialized with model: {$model}");
            } catch (\Exception $e) {
                $this->uiService->logMessage("❌ Failed to initialize AI processor: " . $e->getMessage());
                return Command::FAILURE;
            }

            if ($repairDate !== '') {
                return $this->repairTitleMismatchImports($repairDate);
            }

            // Check for specific paths first (files or folders)
            $specificPaths = $this->argument('path');
            if (!empty($specificPaths)) {
                // Ensure it's an array (Laravel may return string for single argument)
                $specificPaths = (array) $specificPaths;
                $this->uiService->logMessage("📁 Processing specific paths: " . implode(', ', $specificPaths));
                $audiobooks = $this->processSpecificPaths($specificPaths);
            } else {
                // Get directories to scan
                $directories = $this->getDirectoriesToScan();
                if (empty($directories)) {
                    $this->uiService->logMessage("❌ No valid directories found to scan");
                    return Command::FAILURE;
                }

                $this->uiService->logMessage("📁 Scanning directories: " . implode(', ', $directories));

                // Scan for audiobooks
                $audiobooks = $this->scanForAudiobooks($directories);
            }
            $this->totalFound = count($audiobooks);

            if (empty($audiobooks)) {
                $this->uiService->logMessage("ℹ️  No audiobooks found to process.");
                return Command::SUCCESS;
            }

            $totalFound = count($audiobooks);
            $this->uiService->logMessage("📚 Found {$totalFound} potential audiobooks to import");

            // Apply limit
            $limit = $this->option('limit');
            if ($limit && $limit > 0 && $totalFound > (int) $limit) {
                $audiobooks = array_slice($audiobooks, 0, (int) $limit);
                $this->uiService->logMessage(
                    "⚠️  Processing limited to {$limit}/{$totalFound} books (--limit=0 for no limit)"
                );
            } else {
                $this->uiService->logMessage("📋 Will process all {$totalFound} books");
            }

            // Show cost estimate for AI processing
            $this->showCostEstimate(count($audiobooks));

            $this->startLookupPrefetch($audiobooks);

            // Process each audiobook
            $this->currentAudiobooks = $audiobooks;
            foreach ($audiobooks as $index => $audiobook) {
                $this->currentIndex = $index;
                $this->applyCachedLookup($audiobook);
                $this->resolveNextBookLookup($audiobook);
                $this->progressSourceNumber = $index + 1;
                $this->progressSourceTotal = count($audiobooks);
                $this->uiService->updateProgress(
                    $this->progressSourceNumber + $this->progressSplitExtra,
                    $this->progressSourceTotal + $this->progressSplitExtra
                );
                $this->uiService->logMessage('Processing: ' . $audiobook['name']);
                try {
                    // Start background processing for upcoming books
                    $this->startBackgroundProcessing($audiobooks, $index);

                    $this->uiService->logMessage("Debug: Calling processAudiobook for: " . $audiobook['name']);
                    $importedBefore = count($this->processedBooks);
                    $this->processAudiobook($audiobook);
                    if (count($this->processedBooks) > $importedBefore) {
                        $this->forgetCachedLookup($audiobook['path']);
                    }
                } catch (\Exception $e) {
                    $errorMessage = $e->getMessage();

                    // Handle user interruption specially
                    if (str_contains($errorMessage, '[Request interrupted by user]')) {
                        $this->skippedBooks[] = [
                            'path' => $audiobook['path'],
                            'reason' => 'User interruption - skipped current book',
                        ];
                        $skippedPath = basename($audiobook['path']);
                        $this->uiService->logMessage('⏭️  Skipped due to user interruption: ' . $skippedPath);
                    } else {
                        // Regular error handling with detailed stack trace for debugging
                        $stackTrace = $e->getTraceAsString();
                        $fullError = $errorMessage . "\n\nStack trace:\n" . $stackTrace;

                        $this->failedBooks[] = [
                            'path' => $audiobook['path'],
                            'error' => $errorMessage,
                        ];
                        Log::error("Import failed for {$audiobook['path']}: " . $fullError);

                        // Also output to console for debugging
                        if ($this->output->isVerbose()) {
                            $this->uiService->logMessage("Full error trace: " . $fullError);
                        }
                    }
                }
                $this->processBackgroundTasks();
            }

            $this->fileConfiguredEbooks();

            // Show summary
            $this->displaySummary();

            Log::channel('import')->info('Import run summary', [
                'total_found' => $this->totalFound,
                'processed' => $this->processedBooks,
                'failed' => $this->failedBooks,
                'skipped' => $this->skippedBooks,
            ]);

            // Save cache before exit and show cache statistics
        } finally {
            if ($this->uiService) {
                $this->uiService->clear();
            }
            $this->finishLookupPrefetch();
            $this->outputFinalSummary();
        }

        return Command::SUCCESS;
    }

    // ---------------------------------------------------------------------------------------------
    // Lookup cache: a background worker pre-computes the initial import data ahead of the UI.
    // ---------------------------------------------------------------------------------------------

    protected function getLookupCache(): ImportLookupCacheService
    {
        return $this->lookupCache ??= app(ImportLookupCacheService::class);
    }

    protected function lookupCacheVariant(): string
    {
        $model = $this->input->hasOption('model') ? $this->option('model') : null;

        return $this->getLookupCache()->variant(
            is_string($model) && $model !== '' ? $model : null,
            $this->lookupFlag('skip-enrichment')
        );
    }

    /**
     * The cache is read and written only for real imports that did not opt out.
     */
    protected function lookupCacheActive(): bool
    {
        return !$this->lookupFlag('no-prefetch') && !$this->lookupFlag('dry-run');
    }

    /**
     * Option lookup that tolerates subclasses with their own signature (the prefetch is optional everywhere).
     */
    protected function lookupFlag(string $name): bool
    {
        return $this->input->hasOption($name) && (bool) $this->input->getOption($name);
    }

    /**
     * May the interactive import look this book up itself? Claims it so the prefetch worker skips it,
     * and defers (false) when the worker already has it running or finished.
     */
    protected function foregroundMayLookUp(string $path): bool
    {
        try {
            $cache = $this->getLookupCache();
            $entry = $cache->entry($path);
            if ($entry === null || $entry->status === ImportLookupCacheService::STATUS_FOREGROUND) {
                return true;
            }
            if ($entry->status === ImportLookupCacheService::STATUS_COMPLETE) {
                return !$cache->isValid($entry, $this->lookupCacheVariant());
            }

            return $cache->claimForForeground($path, (int) getmypid());
        } catch (\Throwable $e) {
            Log::channel('import')->warning('Lookup cache claim failed', ['path' => $path, 'error' => $e->getMessage()]);

            return true;
        }
    }

    /**
     * Hand a prefetched lookup result to the importer as a preloaded lookup. If the worker is mid-way
     * through this book, wait for it (showing its progress) instead of doing the work twice. If it has
     * not started the book, claim it and return false so the normal inline lookup runs. A miss is normal.
     */
    protected function applyCachedLookup(array $audiobook): bool
    {
        $path = (string) ($audiobook['path'] ?? '');
        if ($path === '' || !$this->lookupCacheActive()) {
            return false;
        }

        try {
            $cache = $this->getLookupCache();
            $variant = $this->lookupCacheVariant();

            for ($attempt = 0; $attempt < 3; $attempt++) {
                $entry = $cache->entry($path);
                if ($entry === null) {
                    return false;
                }
                if ($cache->isValid($entry, $variant)) {
                    $result = $cache->decode($entry);
                    if ($result === null) {
                        return false;
                    }
                    $this->getImportService()->setPreloadedLookup($path, [
                        'percent' => 100,
                        'stage' => BookImportService::LOOKUP_STAGE_FINALIZING,
                        'result' => $result,
                    ]);
                    // The worker already read the file tags; priming them spares re-reading large audio files.
                    $tags = $cache->context($entry)['tags'] ?? null;
                    if (is_array($tags) && $tags !== []) {
                        $this->getImportService()->primeTagMetadata($audiobook, $tags);
                    }
                    $this->uiService?->logMessage('⚡ Using prefetched lookup data');

                    return true;
                }
                if ($entry->status === ImportLookupCacheService::STATUS_RUNNING && $cache->isOwnerAlive($entry)) {
                    $this->waitForPrefetchedLookup($path);

                    continue;
                }
                if ($this->foregroundMayLookUp($path)) {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            Log::channel('import')->warning('Lookup cache read failed', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return false;
    }

    /**
     * Block until the worker finishes (or abandons) this book, rendering its stored progress like an inline lookup.
     */
    protected function waitForPrefetchedLookup(string $path): void
    {
        $cache = $this->getLookupCache();
        $start = microtime(true);
        $spinner = 0;
        while (microtime(true) - $start < 1800) {
            $entry = $cache->entry($path);
            if ($entry === null || $entry->status !== ImportLookupCacheService::STATUS_RUNNING || !$cache->isOwnerAlive($entry)) {
                return;
            }
            $this->uiService?->logMessage($this->gatheringProgressLine(
                max(1, (int) $entry->percent),
                $entry->message ?? 'Prefetch in progress...',
                (int) (microtime(true) - $start),
                $spinner++
            ));
            usleep(150000);
        }
    }

    protected function forgetCachedLookup(string $path): void
    {
        if (!$this->lookupCacheActive()) {
            return;
        }
        try {
            $this->getLookupCache()->forget($path);
        } catch (\Throwable $e) {
            Log::channel('import')->warning('Lookup cache clear failed', ['path' => $path, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Start the worker that generates lookup data for the rest of the batch while the user reviews book 1.
     */
    protected function startLookupPrefetch(array $audiobooks): void
    {
        $paths = array_values(array_filter(array_map(
            static fn (array $book): string => (string) ($book['path'] ?? ''),
            $audiobooks
        )));
        if (!$this->lookupCacheActive() || count($paths) < 2) {
            return;
        }

        try {
            // Queue every book first so the import knows a worker is responsible for it (and can claim
            // book 1 itself before the worker has even booted). Without rows it simply looks up inline.
            $this->getLookupCache()->prepareBatch($paths, $this->lookupCacheVariant(), (int) getmypid());

            $dir = storage_path('app/audiobook-cache');
            File::ensureDirectoryExists($dir);
            $this->prefetchPathsFile = $dir . '/prefetch-paths-' . getmypid() . '.json';
            file_put_contents($this->prefetchPathsFile, json_encode($paths, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

            $this->prefetchProcess = $this->createPrefetchProcess($this->prefetchPathsFile);
            $this->prefetchProcess->start();
            $this->uiService?->logMessage('🧠 Prefetching lookup data for ' . count($paths) . ' book(s) in the background');
        } catch (\Throwable $e) {
            $this->prefetchProcess = null;
            $this->uiService?->logMessage('⚠️  Could not start lookup prefetch: ' . $e->getMessage());
        }
    }

    /**
     * Factory for the prefetch worker process (allows test mocking)
     */
    protected function createPrefetchProcess(string $pathsFile): Process
    {
        $command = [
            PHP_BINARY,
            base_path('artisan'),
            'book:prefetch-lookups',
            '--paths-file=' . $pathsFile,
            '--parent-pid=' . getmypid(),
        ];
        $model = $this->input->hasOption('model') ? $this->option('model') : null;
        if (is_string($model) && $model !== '') {
            $command[] = '--model=' . $model;
        }
        if ($this->lookupFlag('skip-enrichment')) {
            $command[] = '--skip-enrichment';
        }

        $process = new Process($command, base_path());
        $process->setTimeout(null);
        // Nothing reads this process's pipes; once they fill (~64 KB, about 80 books of chatter) the worker
        // would block in write() forever. Failures are logged to the import log by the worker itself.
        $process->disableOutput();

        return $process;
    }

    /**
     * On import exit: stop the worker, then verify the cache and drop entries whose source no longer exists.
     */
    protected function finishLookupPrefetch(): void
    {
        // Not armed when the command object was only constructed (e.g. `artisan list`) or ran a cache mode.
        if ($this->prefetchFinished || !$this->prefetchArmed) {
            return;
        }
        $this->prefetchFinished = true;

        try {
            if ($this->prefetchProcess !== null && $this->prefetchProcess->isRunning()) {
                $this->prefetchProcess->stop(5);
            }
        } catch (\Throwable) {
            // Worker also exits by itself once this process is gone.
        }
        $this->prefetchProcess = null;
        if ($this->prefetchPathsFile !== null) {
            @unlink($this->prefetchPathsFile);
            $this->prefetchPathsFile = null;
        }

        if (!$this->lookupCacheActive()) {
            return;
        }
        try {
            // Rows this run queued or claimed but never finished (and any left by dead runs) must not linger.
            $this->getLookupCache()->releaseAbandoned((int) getmypid());
            $removed = $this->getLookupCache()->purgeMissing();
            if ($removed > 0) {
                $this->info("🧹 Removed {$removed} lookup cache entr" . ($removed === 1 ? 'y' : 'ies') . ' for files that no longer exist');
            }
        } catch (\Throwable $e) {
            Log::channel('import')->warning('Lookup cache verification failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * --prefetch-generate / --prefetch-show / --prefetch-clear: operate on the lookup cache instead of importing.
     */
    protected function handleLookupCacheMode(): int
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('import_lookup_cache')) {
            $this->error('The lookup cache table does not exist yet - run "php artisan migrate" (prefetch is skipped until then).');

            return Command::FAILURE;
        }

        $paths = array_values(array_filter((array) $this->argument('path'), 'is_string'));
        $cache = $this->getLookupCache();

        if ($this->lookupFlag('prefetch-generate')) {
            if ($paths === []) {
                $this->error('--prefetch-generate needs at least one file or folder path.');

                return Command::FAILURE;
            }

            return $this->generateLookupCache($paths);
        }

        $entries = $cache->all($this->lookupFlag('prefetch-status'));
        if ($paths !== []) {
            $roots = array_map(fn (string $path): string => $cache->normalizePath($path), $paths);
            $entries = $entries->filter(static function ($entry) use ($roots): bool {
                foreach ($roots as $root) {
                    if ($entry->path === $root || str_starts_with($entry->path, $root . '/')) {
                        return true;
                    }
                }

                return false;
            })->values();
        }

        if ($this->lookupFlag('prefetch-clear')) {
            if ($paths === [] && $entries->isNotEmpty() && !$this->lookupFlag('force')
                && !$this->confirm('Clear ALL ' . $entries->count() . ' lookup cache entries?', false)) {
                return Command::SUCCESS;
            }
            foreach ($entries as $entry) {
                $cache->forget($entry->path);
            }
            $this->info('Cleared ' . $entries->count() . ' lookup cache entr' . ($entries->count() === 1 ? 'y' : 'ies') . '.');

            return Command::SUCCESS;
        }

        if ($this->lookupFlag('prefetch-status')) {
            return $this->showLookupQueue($entries);
        }

        return $this->showLookupCache($entries);
    }

    /**
     * Queue order, one line per book, plus a count summary.
     *
     * @param \Illuminate\Support\Collection<int, \App\Models\Imports\ImportLookupCacheEntry> $entries
     */
    protected function showLookupQueue($entries): int
    {
        if ($entries->isEmpty()) {
            $this->info('The prefetch queue is empty.');

            return Command::SUCCESS;
        }

        $cache = $this->getLookupCache();
        $counts = [];
        foreach ($entries as $position => $entry) {
            $entry = $cache->entry($entry->path) ?? $entry; // the listing omits the (large) result column
            $label = $this->lookupCacheStateLabel($entry, $cache->isValid($entry));
            $counts[explode(' ', $label)[0]] = ($counts[explode(' ', $label)[0]] ?? 0) + 1;

            $detail = $entry->message ?? '';
            if ($entry->status === ImportLookupCacheService::STATUS_COMPLETE) {
                $result = $cache->decode($entry) ?? [];
                $authors = $this->cachedAuthorsLabel($result);
                $detail = trim(($result['title'] ?? '?') . ($authors !== '' ? ' - ' . $authors : '')
                    . (isset($result['confidence']) ? ' (conf ' . $result['confidence'] . ')' : ''));
            }
            $this->line(sprintf('%3d. %-14s %s  [%s]', $position + 1, $label, $detail, basename($entry->path)));
        }

        $parts = [];
        foreach ($counts as $state => $count) {
            $parts[] = $count . ' ' . $state;
        }
        $this->info($entries->count() . ' book(s): ' . implode(', ', $parts));

        return Command::SUCCESS;
    }

    /**
     * @param array<int, string> $paths
     */
    protected function generateLookupCache(array $paths): int
    {
        $cache = $this->getLookupCache();
        $runner = app(ImportLookupRunner::class);
        $skipEnrichment = $this->lookupFlag('skip-enrichment');
        $model = $this->input->hasOption('model') ? $this->option('model') : null;
        $model = is_string($model) && $model !== '' ? $model : null;
        $variant = $cache->variant($model, $skipEnrichment);

        $audiobooks = $this->processSpecificPaths($paths);
        if ($audiobooks === []) {
            $this->warn('No audiobooks found at the given path(s).');

            return Command::FAILURE;
        }

        $failed = 0;
        foreach ($audiobooks as $audiobook) {
            $path = (string) $audiobook['path'];
            $this->info('Generating lookup data: ' . $path);
            try {
                $run = $runner->runWithContext($path, $skipEnrichment, false, $model);
                $cache->put($path, $variant, $run['result'], $run['context']);
            } catch (\Throwable $e) {
                $failed++;
                $this->error('  failed: ' . $e->getMessage());
            }
        }
        $this->info('Cached ' . (count($audiobooks) - $failed) . ' of ' . count($audiobooks) . ' book(s).');

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param \Illuminate\Support\Collection<int, \App\Models\Imports\ImportLookupCacheEntry> $entries
     */
    protected function showLookupCache($entries): int
    {
        if ($entries->isEmpty()) {
            $this->info('The lookup cache has no matching entries.');

            return Command::SUCCESS;
        }

        $cache = $this->getLookupCache();
        $rows = [];
        foreach ($entries as $entry) {
            $entry = $cache->entry($entry->path) ?? $entry; // the listing omits the (large) result column
            $result = $cache->decode($entry) ?? [];
            $valid = $cache->isValid($entry);
            $rows[] = [
                $entry->path,
                $this->lookupCacheStateLabel($entry, $valid),
                (string) $entry->updated_at,
                (string) ($result['title'] ?? ''),
                $this->cachedAuthorsLabel($result),
                (string) ($result['confidence'] ?? ''),
            ];
            if ($this->output->isVerbose()) {
                $rows[count($rows) - 1][] = json_encode($this->abbreviateForDisplay($result), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }
        $headers = ['Path', 'State', 'Updated', 'Title', 'Author', 'Conf.'];
        if ($this->output->isVerbose()) {
            $headers[] = 'Data';
        }
        $this->table($headers, $rows);

        return Command::SUCCESS;
    }

    /**
     * Author(s) of a cached lookup result for display; `authors` or `author` may be a string or a list.
     */
    protected function cachedAuthorsLabel(array $result): string
    {
        $value = $result['authors'] ?? $result['author'] ?? '';
        $names = array_map(
            static fn ($name): string => is_scalar($name) ? trim((string) $name) : '',
            is_array($value) ? array_values($value) : [$value]
        );

        return implode(', ', array_filter($names, static fn (string $name): bool => $name !== ''));
    }

    protected function lookupCacheStateLabel(\App\Models\Imports\ImportLookupCacheEntry $entry, bool $valid): string
    {
        if ($entry->status !== ImportLookupCacheService::STATUS_COMPLETE) {
            return $entry->status . ' ' . $entry->percent . '%';
        }

        return $valid ? 'valid' : (file_exists($entry->path) ? 'stale' : 'missing');
    }

    protected function abbreviateForDisplay(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->abbreviateForDisplay($value);
            } elseif (is_string($value) && strlen($value) > 300) {
                $data[$key] = '[' . strlen($value) . ' bytes]';
            }
        }

        return $data;
    }

    /**
     * Register pending-download JSON files from the configured directory so this run can match them.
     */
    protected function registerPendingDownloadJson(): void
    {
        $directory = (string) config('import.abb_json_path');
        if ($directory === '' || $this->option('dry-run')) {
            return;
        }
        try {
            $result = app(\App\Services\AbbImportJsonService::class)->registerDirectory($directory);
            if ($result['registered'] > 0) {
                $this->uiService->logMessage("📥 Registered {$result['registered']} pending download file(s) from {$directory}");
            }
        } catch (\Throwable $e) {
            Log::warning('Pending download JSON registration failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * File ebooks from the configured directory next to their audiobooks (confident matches only).
     */
    protected function fileConfiguredEbooks(): void
    {
        $source = (string) config('import.ebooks_path');
        $library = (string) (config('filesystems.disks.books.root') ?? config('app.book_root'));
        if ($source === '' || $library === '') {
            return;
        }
        try {
            $report = app(\App\Services\EbookImportService::class)
                ->importDirectory($source, $library, (bool) $this->option('dry-run'));
            foreach ($report as $row) {
                if (in_array($row['status'], ['moved', 'preview'], true)) {
                    $this->uiService->logMessage('📚 Ebook ' . $row['status'] . ': ' . basename($row['file']) . ' -> ' . $row['target']);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Ebook filing failed', ['error' => $e->getMessage()]);
        }
    }

    private function outputFinalSummary(): void
    {
        // Show summary
        $this->displaySummary();

        // Save cache before exit and show cache statistics
        if ($this->cacheEnabled) {
            $this->saveCacheBeforeExit();
            $this->displayCacheStatistics();
        }
    }

    private function getTerminalDimensions(): array
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            return [120, 40]; // Default for Windows
        }

        try {
            $size = @shell_exec('stty size 2>/dev/null');
            if ($size) {
                $dimensions = explode(' ', trim($size));
                if (count($dimensions) === 2) {
                    return [intval($dimensions[1]), intval($dimensions[0])];
                }
            }
        } catch (\Exception $e) {
            // stty might not be available
        }

        return [120, 40]; // Default
    }

    /**
     * Get directories to scan for audiobooks
     */
    protected function getDirectoriesToScan(): array
    {
        $customDirs = $this->option('directory');
        $includeOld = $this->option('include-old');

        return $this->getImportService()->getDirectoriesToScan(
            $customDirs,
            fn ($message) => $this->warn($message),
            $includeOld
        );
    }

    /**
     * Process specific files or folders provided as arguments
     */
    protected function processSpecificPaths(array $paths): array
    {
        return $this->getImportService()->processSpecificPaths(
            $paths,
            fn ($path) => $this->processSingleAudioFile($path),
            fn ($path) => $this->processAudiobookDirectory($path),
            fn ($msg) => $this->warn($msg),
            (bool) $this->option('force-include')
        );
    }

    /**
     * Process a single audio file as an individual audiobook
     */
    protected function processSingleAudioFile(string $filePath): ?array
    {
        return $this->getImportService()->processSingleAudioFile($filePath);
    }

    /**
     * Process a single directory as an audiobook
     */
    protected function processAudiobookDirectory(string $directory): ?array
    {
        return $this->getImportService()->processAudiobookDirectory($directory);
    }

    /**
     * Re-run the normal metadata proposal, enrichment, and interactive confirmation
     * flow for the affected import batch without creating records or moving audio.
     */
    protected function repairTitleMismatchImports(string $date): int
    {
        $expected = (int) $this->option('repair-expected');
        $books = Book::withTrashed()
            ->whereDate('created_at', $date)
            ->where('needs_review', true)
            ->where('needs_review_reasons', 'like', '%directoryPath title mismatch%')
            ->orderBy('id')
            ->get();

        if ($expected < 1 || $books->isEmpty() || $books->count() > $expected) {
            $this->uiService?->logMessage(sprintf(
                'Refusing title-mismatch repair: expected %d records, found %d.',
                $expected,
                $books->count()
            ));

            return Command::FAILURE;
        }

        $this->uiService?->logMessage(sprintf(
            'Re-importing %d existing records from %s. Audio files will not be moved or deleted.',
            $books->count(),
            $date
        ));
        if ($books->count() < $expected) {
            $this->uiService?->logMessage(sprintf(
                'Continuing a prior repair pass: %d of the original %d records remain.',
                $books->count(),
                $expected
            ));
        }
        $this->totalFound = $books->count();
        $this->uiService?->updateProgress(0, $this->totalFound);
        $current = 0;

        foreach ($books as $book) {
            if ($this->userRequestedQuit) {
                break;
            }

            $this->repairExistingBookFromImportFlow($book);
            $current++;
            $this->uiService?->updateProgress($current, $this->totalFound);
        }

        $this->uiService?->logMessage(sprintf(
            'Remaining title-mismatch repairs for %s: %d.',
            $date,
            $this->remainingTitleMismatchRepairCount($date)
        ));

        return Command::SUCCESS;
    }

    private function hasExpectedRepairTargetCount(string $date): bool
    {
        $expected = (int) $this->option('repair-expected');
        $actual = Book::withTrashed()
            ->whereDate('created_at', $date)
            ->where('needs_review', true)
            ->where('needs_review_reasons', 'like', '%directoryPath title mismatch%')
            ->count();

        if ($expected >= 1 && $actual >= 1 && $actual <= $expected) {
            if ($actual < $expected) {
                $this->info("Continuing a prior repair pass: {$actual} of the original {$expected} records remain.");
            }

            return true;
        }

        $this->error("Refusing title-mismatch repair: expected {$expected} records, found {$actual}.");

        return false;
    }

    private function repairExistingBookFromImportFlow(Book $book): void
    {
        $directoryPath = trim((string) $book->directory_path, '/');
        if ($directoryPath === '' || ! Storage::disk('books')->exists($directoryPath)) {
            $this->warn("Skipping book {$book->id}: its library directory is unavailable.");

            return;
        }

        $audiobook = $this->processAudiobookDirectory(Storage::disk('books')->path($directoryPath));
        if ($audiobook === null) {
            $this->warn("Skipping book {$book->id}: no qualifying audio files were found.");

            return;
        }

        $audiobook['files'] = $this->sortRepairAudioFiles($audiobook['files']);
        // Keep the absolute path for local tags/NFO/cover access, but send the full
        // meaningful library hierarchy to AI: genre/author/series/title.
        $audiobook['ai_directory_context'] = $directoryPath;
        $metadata = $this->getImportService()->processWithAI($audiobook, $this->aiProcessor);
        if ($metadata === null) {
            $this->warn("Skipping book {$book->id}: the import proposal could not be generated.");

            return;
        }
        $metadata = $this->applyRepairDirectoryFallbacks($metadata, $directoryPath);

        if ($this->titlesMatchForRepair((string) $book->title, (string) ($metadata['title'] ?? ''))) {
            $this->resolveTitleMismatchReview($book);
            $this->info("Skipping book {$book->id}: its title already matches the re-import proposal.");

            return;
        }

        $enriched = $this->enrichWithExternalData($metadata);
        if ($enriched !== [] && $this->getEnrichmentService()->isValidEnrichment($metadata, $enriched)) {
            $metadata = array_merge($metadata, $enriched);
        }

        // Begin review at the existing location. A user can still confirm a different
        // directory, in which case the files must move after the confirmed database
        // update; unchanged source/destination remains metadata-only.
        $metadata['source_path'] = $audiobook['path'];
        $metadata['custom_directory_path'] = $book->directory_path;

        $this->info("Reviewing existing book {$book->id}: {$book->title}");
        $reviewAudiobook = $audiobook;
        $reviewAudiobook['path'] = $book->directory_path;
        if (! $this->reviewAndApprove($metadata, $reviewAudiobook)) {
            $this->info("No changes saved for book {$book->id}.");

            return;
        }

        $originalDirectoryPath = $book->directory_path;
        $this->getImportService()->persistConfirmedBookUpdate(
            $book,
            ConfirmedBookMetadata::fromConfirmed($metadata),
            $audiobook
        );

        if ($this->repairDirectoryChanged($originalDirectoryPath, $book->directory_path)) {
            $moved = $this->getImportService()->moveFilesToLibrary($audiobook, $book, [
                'storage_path' => Storage::disk('books')->path(''),
                'target_directory' => Storage::disk('books')->path((string) $book->directory_path),
                'operation' => 'move',
            ]);

            if (! $moved) {
                $book->directory_path = $originalDirectoryPath;
                $book->save();

                throw new \RuntimeException(
                    "Could not move book {$book->id} to its confirmed directory; restored its previous database directory path."
                );
            }
        }

        $this->getImportService()->processCoverImage($book, $metadata);
        $this->resolveTitleMismatchReview($book);
        $this->info("Updated existing book {$book->id}: " . ($book->fresh()->title ?? $book->title));
    }

    /**
     * @param array<int, string> $files
     * @return array<int, string>
     */
    private function sortRepairAudioFiles(array $files): array
    {
        usort($files, static function (string $left, string $right): int {
            $priority = static function (string $path): int {
                return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                    'm4b' => 0,
                    'mp3' => 1,
                    default => 2,
                };
            };

            $priorityComparison = $priority($left) <=> $priority($right);

            return $priorityComparison !== 0 ? $priorityComparison : strnatcasecmp($left, $right);
        });

        return $files;
    }

    private function titlesMatchForRepair(string $currentTitle, string $proposedTitle): bool
    {
        $normalize = static fn (string $title): string => preg_replace('/[^a-z0-9]+/', '', strtolower($title)) ?? '';

        return $normalize($currentTitle) !== '' && $normalize($currentTitle) === $normalize($proposedTitle);
    }

    private function repairDirectoryChanged(?string $originalDirectoryPath, ?string $confirmedDirectoryPath): bool
    {
        return trim((string) $originalDirectoryPath, '/') !== trim((string) $confirmedDirectoryPath, '/');
    }

    /**
     * The repair input already lives in the library, where the normal path layout is
     * genre/author/series/title. File tags and a title-only AI proposal may omit the
     * author, so use that path context only to fill missing values before review.
     *
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function applyRepairDirectoryFallbacks(array $metadata, string $directoryPath): array
    {
        $authors = $metadata['author'] ?? [];
        if (is_string($authors)) {
            $authors = trim($authors) === '' ? [] : [$authors];
        }

        if (!is_array($authors) || $authors === []) {
            $parts = array_values(array_filter(explode('/', trim($directoryPath, '/'))));
            if (count($parts) >= 4) {
                $directoryAuthor = trim($parts[count($parts) - 3]);
                if ($directoryAuthor !== '') {
                    $metadata['author'] = [$directoryAuthor];
                }
            }
        }

        return $metadata;
    }

    private function resolveTitleMismatchReview(Book $book): void
    {
        $reasons = array_values(array_filter(
            (array) $book->needs_review_reasons,
            static fn (string $reason): bool => ! str_starts_with($reason, 'directoryPath title mismatch')
                && $reason !== 'title_directory_mismatch'
        ));

        if ($reasons === (array) $book->needs_review_reasons) {
            return;
        }

        $this->ensureDatabaseBackupComplete();

        $book->needs_review_reasons = $reasons === [] ? null : $reasons;
        $book->needs_review = $reasons !== [];
        $book->save();

        LibraryRepairIssue::query()
            ->where('book_id', $book->id)
            ->where('issue_type', 'title_directory_mismatch')
            ->where('status', '!=', 'resolved')
            ->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolution_notes' => 'Resolved by confirmed title-mismatch import repair.',
            ]);
    }

    private function remainingTitleMismatchRepairCount(string $date): int
    {
        return Book::withTrashed()
            ->whereDate('created_at', $date)
            ->where('needs_review', true)
            ->where('needs_review_reasons', 'like', '%directoryPath title mismatch%')
            ->count();
    }

    /**
     * Scan directories for audiobook folders/files
     */
    protected function scanForAudiobooks(array $directories): array
    {
        return $this->getImportService()->scanForAudiobooks(
            $directories,
            fn ($path) => $this->isAlreadyImported($path),
            fn ($message) => $this->info($message)
        );
    }

    /**
     * Start background processing tasks while waiting for user input (enhanced)
     */
    protected function startBackgroundProcessing(array $audiobooks, int $currentIndex = 0): void
    {
        if (!$this->backgroundProcessingEnabled) {
            return;
        }

        $this->getImportService()->startBackgroundProcessing(
            $audiobooks,
            $currentIndex,
            fn ($type, $data, $priority) => $this->queueBackgroundTask($type, $data, $priority),
            fn () => $this->processBackgroundTasks(),
            fn () => $this->showEnhancedBackgroundStatus()
        );
    }

    /**
     * Execute a specific background task (with caching)
     */
    protected function executeBackgroundTask(array $task): array
    {
        return $this->getImportService()->executeBackgroundTask(
            $task,
            fn ($audiobook, $taskType) => $this->getCachedResult($audiobook, $taskType),
            fn ($taskType, $audiobook) => $this->executeBackgroundTaskInternal($taskType, $audiobook),
            fn ($audiobook, $taskType, $result) => $this->setCachedResult($audiobook, $taskType, $result)
        );
    }

    /**
     * Internal task execution without caching
     */
    protected function executeBackgroundTaskInternal(string $taskType, array $audiobook): array
    {
        return $this->getImportService()->executeBackgroundTaskInternal(
            $taskType,
            $audiobook,
            fn ($data) => $this->preprocessMetadataInBackground($data),
            fn ($data) => $this->scanDirectoryInBackground($data),
            fn ($data) => $this->checkDuplicatesInBackground($data),
            fn ($data) => $this->extractMetadataInBackground($data),
            fn ($data) => $this->analyzeAudioFilesInBackground($data),
            fn ($data) => $this->prepareCoverImageInBackground($data)
        );
    }

    /**
     * Start the database backup asynchronously in the background so scanning, AI processing,
     * and metadata review can proceed immediately without waiting for backup completion.
     */
    public function startDatabaseBackupInBackground(): void
    {
        if ($this->option('no-backup')) {
            $this->databaseBackupCompleted = true;
            return;
        }

        $hoursSinceLastBackup = BackupDatabase::hoursSinceLastBackup();
        $minInterval = BackupDatabase::AUTO_BACKUP_MIN_INTERVAL_HOURS;
        if ($hoursSinceLastBackup !== null && $hoursSinceLastBackup < $minInterval) {
            $this->uiService?->logMessage(sprintf(
                'Skipping automatic database backup - last backup was created ' .
                '%.1f hour(s) ago (threshold: %.0f hours).',
                $hoursSinceLastBackup,
                $minInterval
            ));
            $this->databaseBackupCompleted = true;
            return;
        }

        $this->uiService?->logMessage('🚀 Starting background database backup before import...');

        try {
            $this->databaseBackupProcess = $this->createDatabaseBackupProcess();
            $this->databaseBackupProcess->start();
        } catch (\Throwable $e) {
            $this->uiService?->logMessage('⚠️  Could not start background database backup: ' . $e->getMessage());
            $this->databaseBackupCompleted = true;
        }
    }

    /**
     * Factory method for creating the database backup process (allows test mocking)
     */
    protected function createDatabaseBackupProcess(): Process
    {
        $command = [PHP_BINARY, base_path('artisan'), 'backup:database', '--suffix=import-books'];
        $process = new Process($command, base_path());
        $process->setTimeout(600);
        return $process;
    }

    /**
     * Ensure the background database backup has completed before the first data change (insert/update).
     */
    public function ensureDatabaseBackupComplete(): void
    {
        if ($this->databaseBackupCompleted) {
            return;
        }

        if ($this->databaseBackupProcess === null) {
            $this->databaseBackupCompleted = true;
            return;
        }

        if ($this->databaseBackupProcess->isRunning()) {
            $this->uiService?->logMessage('⏳ Waiting for background database backup to complete before saving changes...');
            $this->databaseBackupProcess->wait();
        }

        if ($this->databaseBackupProcess->isSuccessful()) {
            $this->uiService?->logMessage('✓ Database backup created successfully.');
        } else {
            $error = trim($this->databaseBackupProcess->getErrorOutput() ?: $this->databaseBackupProcess->getOutput());
            $this->uiService?->logMessage('⚠️  Database backup failed: ' . ($error ?: 'unknown error'));
        }

        $this->databaseBackupCompleted = true;
        $this->databaseBackupProcess = null;
    }

    /**
     * Non-blocking check for background database backup completion.
     */
    protected function checkBackgroundDatabaseBackupStatus(): void
    {
        if ($this->databaseBackupProcess !== null && !$this->databaseBackupProcess->isRunning() && !$this->databaseBackupCompleted) {
            if ($this->databaseBackupProcess->isSuccessful()) {
                $this->uiService?->logMessage('✓ Database backup created successfully.');
            } else {
                $error = trim($this->databaseBackupProcess->getErrorOutput() ?: $this->databaseBackupProcess->getOutput());
                $this->uiService?->logMessage('⚠️  Database backup failed: ' . ($error ?: 'unknown error'));
            }
            $this->databaseBackupCompleted = true;
            $this->databaseBackupProcess = null;
        }
    }

    /**
     * Triggered when file copy starts for current book: start data lookup in the background for the next book.
     */
    protected function handleCopyStart(): void
    {
        $nextIndex = $this->currentIndex + 1;
        if (isset($this->currentAudiobooks[$nextIndex])) {
            $nextAudiobook = $this->currentAudiobooks[$nextIndex];
            $this->startNextBookLookupInBackground($nextAudiobook);
        }
    }

    /**
     * Start background data lookup for the next audiobook.
     */
    public function startNextBookLookupInBackground(?array $nextAudiobook): void
    {
        if ($nextAudiobook === null || empty($nextAudiobook['path'])) {
            return;
        }

        if ($this->option('dry-run')) {
            return;
        }

        // The prefetch worker has (or is producing) this book's lookup; the main loop will use it.
        if ($this->lookupCacheActive() && !$this->foregroundMayLookUp($nextAudiobook['path'])) {
            return;
        }

        // Don't start another process if one is already running for this path
        if ($this->pendingNextBookLookupProcess !== null && $this->pendingNextBookLookupPath === $nextAudiobook['path']) {
            return;
        }

        try {
            $this->pendingNextBookLookupProcess = $this->createBookLookupProcess($nextAudiobook);
            $this->pendingNextBookLookupPath = $nextAudiobook['path'];
            $this->pendingNextBookLookupProcess->start();
        } catch (\Throwable $e) {
            $this->pendingNextBookLookupProcess = null;
            $this->pendingNextBookLookupPath = null;
        }
    }

    /**
     * Factory method for creating the book lookup process (allows test mocking)
     */
    protected function createBookLookupProcess(array $nextAudiobook): Process
    {
        $command = [
            PHP_BINARY,
            base_path('artisan'),
            'book:lookup',
            $nextAudiobook['path'],
        ];

        if ($this->option('skip-enrichment')) {
            $command[] = '--skip-enrichment';
        }

        $process = new Process($command, base_path());
        $process->setTimeout(300);
        return $process;
    }

    /**
     * Resolve preloaded lookup for the active audiobook if background lookup was running.
     */
    public function resolveNextBookLookup(array $audiobook, bool $waitIfRunning = true): ?array
    {
        $path = $audiobook['path'] ?? '';
        if ($this->pendingNextBookLookupProcess === null || $this->pendingNextBookLookupPath !== $path) {
            return null;
        }

        $process = $this->pendingNextBookLookupProcess;

        // If process is running and $waitIfRunning is true, stream progress and wait
        if ($waitIfRunning) {
            $startTime = microtime(true);
            $lastPercent = 10;
            $lastStageDesc = 'Analyzing metadata with AI...';
            $spinnerIdx = 0;

            while ($process->isRunning()) {
                $incremental = $process->getIncrementalOutput();
                if ($incremental !== '') {
                    $lines = array_filter(explode("\n", trim($incremental)));
                    foreach ($lines as $line) {
                        $data = json_decode(trim($line), true);
                        if (is_array($data) && isset($data['percent'])) {
                            $lastPercent = (int) $data['percent'];
                            if (isset($data['message'])) {
                                $lastStageDesc = $data['message'];
                            }
                        }
                    }
                }

                $line = $this->gatheringProgressLine($lastPercent, $lastStageDesc, (int) (microtime(true) - $startTime), $spinnerIdx);
                $spinnerIdx++;
                $this->uiService?->logMessage($line);

                usleep(100000); // 100ms
            }
        }

        // If process is still running but $waitIfRunning is false (e.g. non-blocking inspection):
        if ($process->isRunning()) {
            $output = $process->getOutput();
            $lastStage = null;
            $lastPercent = 0;
            $lastAiMetadata = null;

            $lines = array_filter(explode("\n", trim($output)));
            foreach ($lines as $line) {
                $data = json_decode(trim($line), true);
                if (is_array($data) && isset($data['percent'])) {
                    $lastPercent = (int) $data['percent'];
                    $lastStage = $data['stage'] ?? null;
                    if (isset($data['ai_metadata'])) {
                        $lastAiMetadata = $data['ai_metadata'];
                    }
                }
            }

            if ($lastStage !== null && $lastPercent > 0) {
                $partial = [
                    'percent' => $lastPercent,
                    'stage' => $lastStage,
                ];
                if ($lastAiMetadata !== null) {
                    $partial['ai_metadata'] = $lastAiMetadata;
                }
                $this->getImportService()->setPreloadedLookup($path, $partial);
                return $partial;
            }
            return null;
        }

        // Process finished
        $this->pendingNextBookLookupProcess = null;
        $this->pendingNextBookLookupPath = null;

        if ($process->isSuccessful()) {
            $output = $process->getOutput();
            $lines = array_filter(explode("\n", trim($output)));
            foreach (array_reverse($lines) as $line) {
                $data = json_decode(trim($line), true);
                if (is_array($data) && isset($data['result'])) {
                    $result = $this->getImportService()->decodeLookupResultFromTransport($data['result']);
                    $result['percent'] = $data['percent'] ?? 100;
                    $result['stage'] = $data['stage'] ?? BookImportService::LOOKUP_STAGE_FINALIZING;
                    $this->getImportService()->setPreloadedLookup($path, [
                        'percent' => $result['percent'],
                        'stage' => $result['stage'],
                        'result' => $result,
                    ]);
                    $this->uiService?->logMessage("\e[1;32m✅ Data gathering complete: [\e[32m" . str_repeat('█', 20) . "\e[1;32m] 100%\e[0m");
                    return $result;
                }
            }
        }

        return null;
    }

    /**
     * One in-place "Gathering data" progress line, shared by the pipelined lookup and the prefetch wait.
     */
    protected function gatheringProgressLine(int $percent, string $description, int $elapsedSeconds, int $spinnerIndex): string
    {
        $spinnerChars = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
        $barWidth = 20;
        $filled = max(0, min($barWidth, (int) round($barWidth * ($percent / 100))));
        $bar = str_repeat('█', $filled) . str_repeat('░', $barWidth - $filled);

        return sprintf(
            "\e[1;35m%s Gathering data\e[0m: [\e[1;36m%s\e[1;35m] \e[1;33m%d%%\e[0m \e[1;37m%s\e[0m \e[90m(%ds)\e[0m",
            $spinnerChars[$spinnerIndex % count($spinnerChars)],
            $bar,
            $percent,
            $description,
            $elapsedSeconds
        );
    }

    /**
     * Process pending background tasks (enhanced with concurrent task management)
     */
    protected function processBackgroundTasks(): void
    {
        $this->checkBackgroundDatabaseBackupStatus();

        $this->getImportService()->processBackgroundTasks(
            $this->backgroundTasks,
            fn () => $this->maintainConcurrentTasks(),
            fn ($task) => $this->executeBackgroundTask($task),
            $this->runningTaskCount
        );
    }

    /**
     * Maintain at least 3 concurrent background tasks
     */
    protected function maintainConcurrentTasks(): int
    {
        $this->runningTaskCount = $this->getImportService()->maintainConcurrentTasks(
            $this->backgroundTasks,
            $this->taskQueue,
            $this->maxConcurrentTasks,
            fn ($task) => $this->startBackgroundTask($task)
        );

        return $this->runningTaskCount;
    }

    /**
     * Start a background task immediately
     */
    protected function startBackgroundTask(array $taskInfo): void
    {
        $this->getImportService()->startBackgroundTask($taskInfo, $this->backgroundTasks);
        $this->runningTaskCount++;
    }

    /**
     * Queue a background task with priority
     */
    protected function queueBackgroundTask(string $type, array $data, string $priority = 'normal'): void
    {
        $this->getImportService()->queueBackgroundTask($type, $data, $this->taskQueue, $priority);
    }

    /**
     * Get result from background task if available
     */
    protected function getBackgroundResult(string $taskId): ?array
    {
        return $this->getImportService()->getBackgroundResult($this->backgroundTasks, $taskId);
    }

    /**
     * Preprocess metadata in background (enhanced)
     */
    protected function preprocessMetadataInBackground(array $audiobook): array
    {
        return $this->getImportService()->preprocessMetadataInBackground(
            $audiobook,
            fn ($data) => $this->getImportService()->extractBasicMetadata($data),
            fn ($path) => $this->getImportService()->hasCdDirectories($path),
            fn ($files) => $this->getImportService()->analyzeFileTypes($files),
            fn ($name) => $this->getImportService()->analyzeDirectoryName($name),
            fn ($path) => $this->getImportService()->isMultiBookDirectory($path),
            fn ($path) => $this->findCoverImageCandidate($path)[0]
        );
    }

    /**
     * Scan directory structure in background
     */
    protected function scanDirectoryInBackground(array $data): array
    {
        return $this->getImportService()->scanDirectoryInBackground($data);
    }

    /**
     * Check for duplicates in background
     */
    protected function checkDuplicatesInBackground(array $audiobook): array
    {
        return $this->getImportService()->checkDuplicatesInBackground(
            $audiobook,
            fn ($data) => $this->getImportService()->findSimilarBooks($data)
        );
    }

    /**
     * Extract detailed metadata in background
     */
    protected function extractMetadataInBackground(array $audiobook): array
    {
        return $this->getImportService()->extractMetadataInBackground(
            $audiobook,
            fn ($data) => $this->getImportService()->extractTagMetadataFromAudiobook($data, $this->aiProcessor),
            fn ($path) => $this->extractNfoData($path)
        );
    }

    /**
     * Analyze audio files in background
     */
    protected function analyzeAudioFilesInBackground(array $audiobook): array
    {
        return $this->getImportService()->analyzeAudioFilesInBackground($audiobook);
    }

    /**
     * Prepare cover image in background
     */
    protected function prepareCoverImageInBackground(array $audiobook): array
    {
        return $this->getImportService()->prepareCoverImageInBackground(
            $audiobook,
            fn ($path) => $this->findCoverImageCandidate($path)[0]
        );
    }

    protected function getCachedResult(array $audiobook, string $taskType): ?array
    {
        return $this->getImportService()->getCachedResult($this->backgroundCache, $audiobook, $taskType, $this->cacheEnabled);
    }

    /**
     * Show enhanced background processing status
     */
    protected function showEnhancedBackgroundStatus(): void
    {
        $this->getImportService()->showEnhancedBackgroundStatus(
            $this->backgroundTasks,
            count($this->taskQueue),
            fn ($message) => $this->line($message)
        );
    }

    /**
     * Initialize persistent cache system
     */
    protected function initializeCache(): void
    {
        $cacheFilePath = storage_path('app/audiobook-cache/background-processing-cache.json');
        $this->backgroundCache = $this->getImportService()->initializeCache(
            $this->option('no-cache'),
            $this->option('clear-cache'),
            fn ($message) => $this->info($message),
            fn () => $this->getImportService()->loadCache(
                $this->cacheEnabled,
                $cacheFilePath,
                $this->cacheVersion,
                fn ($message) => $this->info($message),
                fn ($message) => $this->warn($message)
            ),
            fn (&$cache) => $this->getImportService()->cleanupCache(
                $cache,
                fn ($path) => $this->getDirectoryModificationTime($path),
                fn ($message) => $this->info($message)
            )
        );
    }

    /**
     * Store result in cache
     */
    protected function setCachedResult(array $audiobook, string $taskType, array $result): void
    {
        $this->getImportService()->setCachedResult(
            $this->backgroundCache,
            $audiobook,
            $taskType,
            $result,
            $this->cacheEnabled,
            fn ($data) => $this->getImportService()->getCacheKey($data),
            fn ($path) => $this->getDirectoryModificationTime($path)
        );
    }

    /**
     * Get directory modification time
     */
    protected function getDirectoryModificationTime(string $path): int
    {
        return $this->getImportService()->getDirectoryModificationTime($path);
    }

    /**
     * Display cache statistics
     */
    protected function displayCacheStatistics(): void
    {
        $this->getImportService()->displayCacheStatistics(
            $this->backgroundCache,
            $this->backgroundTasks,
            fn ($message) => $this->info($message),
            fn ($message) => $this->line($message),
            fn ($bytes) => $this->formatBytes($bytes)
        );
    }

    /**
     * Format bytes to human readable format
     */
    protected function formatBytes(int $bytes, int $precision = 2): string
    {
        return $this->getImportService()->formatBytes($bytes, $precision);
    }

    /**
     * Save cache before application exit
     */
    protected function saveCacheBeforeExit(): void
    {
        if ($this->cacheEnabled && $this->cacheService) {
            $cacheFilePath = storage_path('app/audiobook-cache/background-processing-cache.json');
            $this->getImportService()->saveCache($this->backgroundCache, true, $cacheFilePath, $this->cacheVersion);
        }
    }

    /**
     * Enhanced ask method with background processing and quit handling
     */
    protected function askWithBackground(string $question, string $default = null, array $backgroundData = []): string
    {
        return $this->getImportService()->askWithBackground(
            $question,
            $default,
            $backgroundData,
            fn ($type, $data, $priority) => $this->queueBackgroundTask($type, $data, $priority),
            fn () => $this->startContinuousBackgroundProcessing(),
            fn ($question, $default) => $this->askWithImmediateInterrupt($question, $default),
            fn () => $this->handleUserQuit()
        );
    }

    /**
     * Start continuous background processing to maintain at least 3 running tasks
     */
    protected function startContinuousBackgroundProcessing(): void
    {
        $this->getImportService()->startContinuousBackgroundProcessing(
            fn () => $this->processBackgroundTasks()
        );
    }

    /**
     * Enhanced ask method for regular prompts with quit handling
     */
    public function ask($question, $default = null)
    {
        $response = $this->askWithImmediateInterrupt($question, $default);

        return $response;
    }

    /**
     * Handle user quit request
     */
    protected function handleUserQuit(): void
    {
        $this->userRequestedQuit = true;

        if ($this->uiService) {
            $this->uiService->clear();
        }

        $this->warn("⚠️  User requested to quit - aborting current task...");

        // Show current progress
        $this->displayPartialSummary();

        // Clean exit
        $this->info("👋 Import process aborted by user. Goodbye!");
        exit(0);
    }

    /**
     * Display partial summary when quitting mid-process
     */
    protected function displayPartialSummary(): void
    {
        $this->getImportService()->displayPartialSummary(
            $this->totalFound,
            $this->processedBooks,
            $this->failedBooks,
            $this->skippedBooks,
            fn () => $this->newLine(),
            fn ($message) => $this->info($message),
            fn ($message) => $this->warn($message),
            fn ($message) => $this->line($message)
        );
    }

    /**
     * Set up signal handlers for graceful interruption
     */
    protected function setupSignalHandlers(): void
    {
        if (extension_loaded('pcntl') && !app()->runningUnitTests()) {
            // Handle Ctrl+C (SIGINT) and SIGTERM with restart_syscalls = false
            // so blocking system calls (read, write, poll, copy) are interrupted
            // immediately with EINTR instead of being silently auto-resumed by glibc's SA_RESTART.
            pcntl_signal(SIGINT, function () {
                $this->handleUserInterruption();
            }, false);

            pcntl_signal(SIGTERM, function () {
                $this->handleUserInterruption();
            }, false);

            // Terminal window resized — re-read dimensions and redraw at the new size
            // instead of staying stretched/clipped to whatever size we started at.
            if (defined('SIGWINCH')) {
                pcntl_signal(SIGWINCH, function () {
                    if ($this->uiService) {
                        [$width, $height] = $this->getTerminalDimensions();
                        $this->uiService->resize($width, $height);
                    }
                });
            }

            // Enable signal handling
            pcntl_async_signals(true);
        }
    }

    /**
     * Handle user interruption (Ctrl+C)
     */
    protected function handleUserInterruption(): void
    {
        $this->inputInterrupted = true;

        // Set interrupted flag on UI service to break out of input loops
        if ($this->uiService) {
            $this->uiService->requestInterrupt();
        }

        // Exit after setting flags - this should work with the interrupt checks in loops
        exit(130);
    }

    protected function getEmbeddedCoverTempPath(string $coverData): ?string
    {
        // Always create a new temp file for each call to avoid caching issues
        // The BookImportService already handles unique naming with content hash
        return $this->getImportService()->getEmbeddedCoverTempPath($coverData);
    }

    /**
     * Ask for input with immediate interruption capability
     */
    protected function askWithImmediateInterrupt(string $question, ?string $default = null): string
    {
        $response = $this->uiService->ask($question, $default ?? '');

        /** @var string $response */
        return $response;
    }

    protected function selectWithImmediateInterrupt(string $question, array $options, string $default = ''): string
    {
        $response = $this->uiService->select($question, $options, $default);

        /** @var string $response */
        if (strtolower(trim($response)) === 'q') {
            $this->handleUserQuit();
        }

        return $response;
    }

    protected function selectFilteredWithImmediateInterrupt(
        string $question,
        array $options,
        string $default = ''
    ): string {
        $response = $this->uiService->selectFiltered($question, $options, $default);

        /** @var string $response */
        if (strtolower(trim($response)) === 'q') {
            $this->handleUserQuit();
        }

        return $response;
    }

    /**
     * Helper methods for background processing
     */
    protected function hasCdDirectories(string $path): bool
    {
        return $this->getImportService()->hasCdDirectories($path);
    }

    /**
     * Group CD directories under their parent directory to treat multi-disc books as single audiobooks
     */
    protected function groupCdDirectories(array $potentialBooks): array
    {
        return $this->getImportService()->groupCdDirectories(
            $potentialBooks,
            fn ($message) => $this->line($message)
        );
    }

    /**
     * Check if audiobook is already imported
     */
    protected function isAlreadyImported(string $path, array $metadata = []): bool
    {
        return $this->getImportService()->isAlreadyImported($path, $metadata);
    }

    /**
     * Process a single audiobook with AI and external enrichment
     */
    protected function processAudiobook(array $audiobook): void
    {
        $skippedBooks = &$this->skippedBooks;
        $processedBooks = &$this->processedBooks;

        $this->getImportService()->processAudiobook(
            $audiobook,
            $this->aiProcessor,
            fn ($metadata) => $this->getImportService()->buildUiMetadata($metadata),
            fn ($message, $data = null) => $this->logUiMessage($message, $data),
            fn ($message) => $this->info($message),
            fn ($message) => $this->line($message),
            fn () => $this->newLine(),
            fn ($message) => $this->warn($message),
            fn (&$metadata) => $this->displayEnrichedMetadata($metadata),
            fn (&$metadata, $audiobook) => $this->reviewAndApprove($metadata, $audiobook),
            fn ($metadata) => $this->getImportService()->hasEnrichmentData($metadata),
            fn () => $this->getImportService()->getFileOperation(fn () => $this->option('copy-files')),
            fn ($metadata) => $this->getEnrichmentService()->enrichWithExternalData($metadata),
            fn () => $this->getEnrichmentService(),
            fn ($path, $metadata) => $this->getImportService()->findExistingBook($path, $metadata),
            fn ($dir1, $dir2) => $this->getImportService()->compareDirectories($dir1, $dir2),
            fn ($comparison) => $this->displayDirectoryComparison($comparison),
            fn ($audiobook, $existingBook) => $this->promptForDuplicateAction($audiobook, $existingBook),
            fn ($audiobook, $force) => $this->cleanupSourceDirectory($audiobook, $force),
            fn ($bytes) => $this->getImportService()->formatBytes($bytes),
            fn (&$metadata) => $this->getImportService()->extractSeriesNumberFromTitle($metadata),
            fn ($title) => $this->getImportService()->detectMultiBookPattern($title),
            fn ($audiobook, $multiBookInfo) => $this->getImportService()->analyzeMultiBookFiles($audiobook, $multiBookInfo),
            fn ($audiobook, $multiBookInfo, $splitGroups, $aiMetadata) => $this->getImportService()->processMultiBookSplit(
                $audiobook,
                $multiBookInfo,
                $splitGroups,
                $aiMetadata,
                fn ($message) => $this->info($message),
                $this->splitProgressCallback(count($splitGroups)),
                $this->aiProcessor
            ),
            fn ($audiobook, $aiMetadata) => $this->handleLowConfidenceMetadata($audiobook, $aiMetadata),
            fn ($audiobook) => $this->getImportService()->processWithAI($audiobook, $this->aiProcessor),
            $skippedBooks,
            $processedBooks,
            (bool) $this->option('auto'),
            (bool) $this->option('dry-run'),
            (bool) $this->option('skip-enrichment'),
            $this->uiService ?? null,
            function (string $type, array $audiobook, array $aiMetadata, ?int $bookId = null, ?string $bookTitle = null): void {
                if ($type === 'imported') {
                    $this->bookHistory[] = [
                        'type' => 'imported',
                        'title' => $bookTitle ?? '',
                        'book_id' => $bookId,
                        'path' => $audiobook['path'] ?? '',
                    ];
                } else {
                    $this->bookHistory[] = [
                        'type' => 'skipped',
                        'title' => $aiMetadata['title'] ?? ($audiobook['name'] ?? ''),
                        'path' => $audiobook['path'] ?? '',
                        'audiobook' => $audiobook,
                        'aiMetadata' => $aiMetadata,
                    ];
                }
            }
        );
    }

    /**
     * Display enriched metadata (AI + external data) for review
     */
    protected function displayEnrichedMetadata(array &$metadata): void
    {
        if ($this->uiService) {
            $this->uiService->setCurrentBook($this->buildUiMetadata($metadata));
            // Offer cover selection when there are multiple sources to choose from
            $coverSources = $metadata['cover_sources'] ?? [];
            if (count($coverSources) > 1) {
                $this->handleCoverSelectionForUiService($metadata);
                $this->uiService->setCurrentBook($this->buildUiMetadata($metadata));
            }
            return;
        }

        $this->getImportService()->displayEnrichedMetadata(
            $metadata,
            fn ($headers, $data) => $this->table($headers, $data),
            fn ($metadata) => $this->getImportService()->handleCoverSelection(
                $metadata,
                fn ($path) => $this->isTextOnWhiteCover($path),
                fn ($metadata, $limit) => $this->searchAlternativeCovers($metadata, $limit),
                fn ($message) => $this->warn($message),
                fn ($message) => $this->line($message),
                fn ($message) => $this->info($message),
                fn ($message) => $this->comment($message),
                fn ($coverOptions, $metadata) => $this->displayCoverOptions($coverOptions, $metadata),
                fn ($coverOptions) => $this->promptForCoverSelection($coverOptions),
                !$this->option('auto'),
                fn ($coverData) => $this->getEmbeddedCoverTempPath($coverData)
            ),
            fn ($coverUrl) => $this->displayCoverImage($coverUrl)
        );
    }

    /**
     * Run cover source selection using the UIService inline preview.
     */
    protected function handleCoverSelectionForUiService(array &$metadata): void
    {
        $this->getImportService()->handleCoverSelection(
            $metadata,
            fn ($path) => $this->isTextOnWhiteCover($path),
            fn ($metadata, $limit) => $this->searchAlternativeCovers($metadata, $limit),
            fn ($message) => $this->warn($message),
            fn ($message) => $this->line($message),
            fn ($message) => $this->info($message),
            fn ($message) => $this->comment($message),
            fn ($coverOptions, $metadata) => null,
            fn ($coverOptions) => $this->promptForCoverSelectionWithPreview($coverOptions),
            true,
            fn ($coverData) => $this->getEmbeddedCoverTempPath($coverData)
        );
    }

    /**
     * Prompt the user to select a cover source, showing an inline preview of each option
     * as they navigate using the UIService's selectCoverWithPreview.
     */
    protected function promptForCoverSelectionWithPreview(array $coverOptions): ?string
    {
        if (empty($coverOptions)) {
            return null;
        }

        if ($this->uiService instanceof \App\Services\ImportUIService) {
            $choices = [];
            $previewPaths = [];
            foreach ($coverOptions as $index => $option) {
                $key = (string) ($index + 1);
                $choices[$key] = (string) ($option['label'] ?? '');
                $previewPaths[$key] = ($option['url'] ?? '') !== '' ? (string) $option['url'] : null;
            }
            $choices['0'] = 'None - skip cover';

            $result = $this->uiService->selectCoverWithPreview(
                'Select cover source',
                $choices,
                '1',
                $previewPaths
            );

            if ($result === '0') {
                return '';
            }

            $index = (int) $result - 1;
            return $coverOptions[$index]['url'] ?? null;
        }

        return $this->promptForCoverSelection($coverOptions);
    }

    /**
     * Ask for input with prompt on the same line
     */
    protected function askInline(string $question, ?string $default = ''): string
    {
        return $this->askWithImmediateInterrupt($question, $default ?? '');
    }

    protected function getFirstNonEmptyMetadataValue(array $metadata, array $keys): mixed
    {
        return $this->getImportService()->getFirstNonEmptyMetadataValue($metadata, $keys);
    }

    /**
     * Prompt for cover URL
     * CLI-specific implementation
     */
    protected function promptForCoverUrl(string $currentCoverUrl): string
    {
        $newCoverUrl = $this->askInline('Cover URL', $currentCoverUrl);

        if ($this->inputInterrupted) {
            return $currentCoverUrl;
        }

        return $newCoverUrl ?: $currentCoverUrl;
    }

    /**
     * Display cover image if terminal supports it (like Ghostty with Kitty protocol)
     */
    protected function displayCoverImage(string $imageUrl): void
    {
        if ($this->uiService) {
            return;
        }

        $this->getImportService()->displayCoverImage(
            $imageUrl,
            fn ($message) => $this->line($message),
            fn ($imageData) => $this->displayKittyImage($imageData)
        );
    }

    /**
     * Display image using Kitty graphics protocol or kitten icat
     */
    protected function displayKittyImage(string $imageData): void
    {
        $this->getImportService()->displayKittyImage(
            $imageData,
            fn ($message) => $this->line($message),
            fn ($command) => system($command)
        );
    }

    /**
     * Create thumbnail image
     */
    protected function createThumbnail(string $imagePath, int $width, int $height)
    {
        return $this->getImportService()->createThumbnail($imagePath, $width, $height);
    }

    /**
     * Manual review and approval
     */
    protected function reviewAndApprove(array &$metadata, array $audiobook = []): bool
    {
        return $this->getImportService()->reviewAndApprove(
            $metadata,
            $audiobook,
            fn ($metadata) => $this->buildUiMetadata($metadata),
            fn ($message, $data = null) => $this->logUiMessage($message, $data),
            fn ($question, $options, $default) => $this->selectWithImmediateInterrupt($question, $options, $default),
            fn ($question, $default) => $this->askInline($question, $default ?? ''),
            fn ($currentCoverUrl, $currentGenre, $currentDirectoryPath, $isFinalConfirmation, $fileCount = 0, $previousImport = null) => $this->buildReviewOptions($currentCoverUrl, $currentGenre, $currentDirectoryPath, $isFinalConfirmation, !empty($audiobook['is_multi_book_part']), $fileCount, $previousImport),
            fn ($metadata, $sequential = false) => $this->getImportService()->editMetadataFields(
                $metadata,
                $audiobook,
                fn ($question, $default) => $this->askInline($question, $default ?? ''),
                fn ($question, $options, $default) => $this->selectWithImmediateInterrupt($question, $options, $default),
                fn ($metadata, $keys) => $this->getImportService()->getFirstNonEmptyMetadataValue($metadata, $keys),
                fn (&$metadata) => $this->getImportService()->extractSeriesNumberFromTitle($metadata),
                fn () => $this->getValidGenres(),
                fn ($message, $data = null) => $this->logUiMessage($message, $data),
                fn ($metadata) => $this->buildUiMetadata($metadata),
                $sequential,
                fn ($metadata, $ab, $enrichmentService) => $this->getImportService()->manualEnrichmentWithComparison(
                    $metadata,
                    $ab,
                    $enrichmentService,
                    fn ($headers, $rows) => $this->table($headers, $rows)
                ),
                fn () => $this->getEnrichmentService(),
                fn ($metadata, $options) => $this->getImportService()->generateDirectoryPath($metadata, array_merge($options, [
                    'include_narrator' => (bool) $this->option('include-narrator'),
                ])),
                fn ($question, $options, $default) => $this->selectFilteredWithImmediateInterrupt(
                    $question,
                    $options,
                    $default
                ),
                fn (&$metadata, $audiobook) => $this->selectCoverForEdit($metadata, $audiobook)
            ),
            fn ($metadata, $audiobook, $enrichmentService) => $this->getImportService()->manualEnrichmentWithComparison(
                $metadata,
                $audiobook,
                $enrichmentService,
                fn ($headers, $rows) => $this->table($headers, $rows)
            ),
            fn () => $this->getEnrichmentService(),
            fn () => $this->getValidGenres(),
            fn ($metadata) => $this->getImportService()->hasEnrichmentData($metadata),
            fn ($metadata, $options) => $this->getImportService()->generateDirectoryPath($metadata, array_merge($options, [
                'include_narrator' => (bool) $this->option('include-narrator'),
            ])),
            $this->inputInterrupted,
            fn ($previousImport) => $this->fixPreviousImport($previousImport),
            $this->getLastHistoryEntry()
        );
    }

    protected function buildReviewOptions(
        string $currentCoverUrl,
        string $currentGenre,
        string $currentDirectoryPath,
        bool $isFinalConfirmation,
        bool $isMultiBookPart = false,
        int $fileCount = 0,
        ?array $previousImport = null
    ): array {
        return $this->getImportService()->buildReviewOptions(
            $currentCoverUrl,
            $currentGenre,
            $currentDirectoryPath,
            $isFinalConfirmation,
            fn () => $this->getValidGenres(),
            $isMultiBookPart,
            $fileCount,
            $previousImport
        );
    }

    /**
     * Return the history entry to fix based on current navigation index.
     * Index 0 = most recent, 1 = one before that, etc.
     * Includes both imported and skipped books.
     */
    protected function getLastHistoryEntry(): ?array
    {
        $count = count($this->bookHistory);
        if ($count === 0) {
            return null;
        }
        $this->fixHistoryIndex = min($this->fixHistoryIndex, $count - 1);
        $targetIndex = $count - 1 - $this->fixHistoryIndex;
        return $this->bookHistory[$targetIndex] ?? null;
    }

    /**
     * Re-open a previously processed book (imported or skipped) for editing or retry.
     * For imported books: opens the edit/review loop to update saved metadata.
     * For skipped books: re-runs the full import flow from the review step.
     */
    protected function fixPreviousImport(array $previousImport): void
    {
        $this->fixHistoryIndex++;

        if (($previousImport['type'] ?? 'imported') === 'skipped') {
            $this->retrySkippedBook($previousImport);
            $this->fixHistoryIndex = 0;
            return;
        }

        $bookId = $previousImport['book_id'] ?? null;
        if (!$bookId) {
            $this->warn("Cannot fix previous import: no book ID available.");
            $this->fixHistoryIndex = 0;
            return;
        }

        $book = \App\Models\Book::find($bookId);
        if (!$book) {
            $this->warn("Cannot fix previous import: book ID {$bookId} not found.");
            $this->fixHistoryIndex = 0;
            return;
        }

        $this->info("📝 Editing previously imported book: {$book->title} (ID: {$bookId})");

        $metadata = $this->getImportService()->buildMetadataFromBook($book);

        $this->getImportService()->displayEnrichedMetadata(
            $metadata,
            fn ($headers, $rows) => $this->table($headers, $rows),
            null,
            null,
            fn () => false
        );

        $localInterrupted = false;
        $fakeAudiobook = ['path' => $book->directory_path ?? '', 'files' => [], 'is_multi_book_part' => false];
        $approved = $this->getImportService()->reviewAndApprove(
            $metadata,
            $fakeAudiobook,
            fn ($metadata) => $this->buildUiMetadata($metadata),
            fn ($message, $data = null) => $this->logUiMessage($message, $data),
            fn ($question, $options, $default) => $this->selectWithImmediateInterrupt($question, $options, $default),
            fn ($question, $default) => $this->askInline($question, $default ?? ''),
            fn ($currentCoverUrl, $currentGenre, $currentDirectoryPath, $isFinalConfirmation, $fileCount = 0, $prev = null) => $this->buildReviewOptions($currentCoverUrl, $currentGenre, $currentDirectoryPath, $isFinalConfirmation, false, $fileCount, $prev),
            fn ($metadata, $sequential = false) => $this->getImportService()->editMetadataFields(
                $metadata,
                $fakeAudiobook,
                fn ($question, $default) => $this->askInline($question, $default ?? ''),
                fn ($question, $options, $default) => $this->selectWithImmediateInterrupt($question, $options, $default),
                fn ($metadata, $keys) => $this->getImportService()->getFirstNonEmptyMetadataValue($metadata, $keys),
                fn (&$metadata) => $this->getImportService()->extractSeriesNumberFromTitle($metadata),
                fn () => $this->getValidGenres(),
                fn ($message, $data = null) => $this->logUiMessage($message, $data),
                fn ($metadata) => $this->buildUiMetadata($metadata),
                $sequential,
                fn ($metadata, $ab, $enrichmentService) => $this->getImportService()->manualEnrichmentWithComparison(
                    $metadata,
                    $ab,
                    $enrichmentService,
                    fn ($headers, $rows) => $this->table($headers, $rows)
                ),
                fn () => $this->getEnrichmentService(),
                fn ($metadata, $options) => $this->getImportService()->generateDirectoryPath($metadata, array_merge($options, [
                    'include_narrator' => (bool) $this->option('include-narrator'),
                ])),
                fn ($question, $options, $default) => $this->selectFilteredWithImmediateInterrupt(
                    $question,
                    $options,
                    $default
                ),
                fn (&$metadata, $audiobook) => $this->selectCoverForEdit($metadata, $audiobook)
            ),
            fn ($metadata, $audiobook, $enrichmentService) => $this->getImportService()->manualEnrichmentWithComparison(
                $metadata,
                $audiobook,
                $enrichmentService,
                fn ($headers, $rows) => $this->table($headers, $rows)
            ),
            fn () => $this->getEnrichmentService(),
            fn () => $this->getValidGenres(),
            fn ($metadata) => $this->getImportService()->hasEnrichmentData($metadata),
            fn ($metadata, $options) => $this->getImportService()->generateDirectoryPath($metadata, array_merge($options, [
                'include_narrator' => (bool) $this->option('include-narrator'),
            ])),
            $localInterrupted,
            fn ($prev) => $this->fixPreviousImport($prev),
            $this->getLastHistoryEntry()
        );

        if ($approved) {
            // Move the folder first; never record a path the files are not at.
            $moveError = $this->getImportService()->moveLibraryDirectoryForConfirmedPath(
                $book,
                (string) ($metadata['custom_directory_path'] ?? '')
            );
            if ($moveError !== null) {
                $this->error("❌ Not saved — could not move folder: {$moveError}");
                $this->fixHistoryIndex = 0;
                return;
            }

            $this->getImportService()->persistConfirmedBookUpdate(
                $book,
                ConfirmedBookMetadata::fromConfirmed($metadata),
                $fakeAudiobook
            );
            // No files are moved by this "fix a previous import" flow — the book's
            // directory already exists, so there's no premature-directory-creation
            // risk in processing the cover right away.
            $this->getImportService()->processCoverImage($book, $metadata);
            $freshTitle = $book->fresh()->title ?? $book->title;
            $this->info("✅ Updated: {$freshTitle}");

            // Sync updated title back into the history log entry
            $count = count($this->bookHistory);
            $targetIndex = $count - $this->fixHistoryIndex;
            if (isset($this->bookHistory[$targetIndex]) && ($this->bookHistory[$targetIndex]['book_id'] ?? null) === $bookId) {
                $this->bookHistory[$targetIndex]['title'] = $freshTitle;
            }
        } else {
            $this->info("↩ No changes saved for: {$book->title}");
        }

        $this->fixHistoryIndex = 0;
    }

    /**
     * Re-run the import review+create flow for a previously skipped book using its saved metadata.
     */
    protected function retrySkippedBook(array $historyEntry): void
    {
        $title = $historyEntry['title'] ?? 'Unknown';
        $audiobook = $historyEntry['audiobook'] ?? [];
        $aiMetadata = $historyEntry['aiMetadata'] ?? [];

        $this->info("🔄 Retrying skipped book: {$title}");

        $this->processSingleBook($audiobook, $aiMetadata);
    }

    /**
     * Edit metadata fields interactively
     */
    protected function editMetadataFields(array $metadata, array $audiobook, bool $sequential = false): array
    {
        return $this->getImportService()->editMetadataFields(
            $metadata,
            $audiobook,
            fn ($question, $default) => $this->askInline($question, $default ?? ''),
            fn ($question, $options, $default) => $this->selectWithImmediateInterrupt($question, $options, $default),
            fn ($metadata, $keys) => $this->getFirstNonEmptyMetadataValue($metadata, $keys),
            fn (&$metadata) => $this->extractSeriesNumberFromTitle($metadata),
            fn () => $this->getValidGenres(),
            fn ($message, $data = null) => $this->logUiMessage($message, $data),
            fn ($metadata) => $this->buildUiMetadata($metadata),
            $sequential,
            fn ($metadata, $ab, $enrichmentService) => $this->getImportService()->manualEnrichmentWithComparison(
                $metadata,
                $ab,
                $enrichmentService,
                fn ($headers, $rows) => $this->table($headers, $rows)
            ),
            fn () => $this->getEnrichmentService(),
            fn ($metadata, $options) => $this->getImportService()->generateDirectoryPath($metadata, array_merge($options, [
                'include_narrator' => (bool) $this->option('include-narrator'),
            ])),
            fn ($question, $options, $default) => $this->selectFilteredWithImmediateInterrupt(
                $question,
                $options,
                $default
            ),
            fn (&$metadata, $audiobook) => $this->selectCoverForEdit($metadata, $audiobook)
        );
    }

    /** @param array<mixed> $metadata */
    protected function selectCoverForEdit(array &$metadata, array $audiobook): void
    {
        $this->getImportService()->prepareCoverSourcesForSelection($metadata, $audiobook);

        if ($this->uiService) {
            $this->handleCoverSelectionForUiService($metadata);
            return;
        }

        $this->getImportService()->handleCoverSelection(
            $metadata,
            fn ($path) => $this->isTextOnWhiteCover($path),
            fn ($metadata, $limit) => $this->searchAlternativeCovers($metadata, $limit),
            fn ($message) => $this->warn($message),
            fn ($message) => $this->line($message),
            fn ($message) => $this->info($message),
            fn ($message) => $this->comment($message),
            fn ($coverOptions, $metadata) => $this->displayCoverOptions($coverOptions, $metadata),
            fn ($coverOptions) => $this->promptForCoverSelection($coverOptions),
            true,
            fn ($coverData) => $this->getEmbeddedCoverTempPath($coverData)
        );
    }


    /**
     * Wrap the per-part callback so a split folder counts as N books in the progress bar
     * instead of 1: the total grows by N-1 and the bar advances as each part is handled.
     */
    protected function splitProgressCallback(int $partCount): callable
    {
        $this->progressSplitExtra += max(0, $partCount - 1);
        $partsDone = 0;
        $before = $this->progressSplitExtra - max(0, $partCount - 1);

        return function ($virtualAudiobook, $bookMetadata) use (&$partsDone, $before) {
            $partsDone++;
            $this->uiService?->updateProgress(
                max(0, $this->progressSourceNumber - 1) + $before + $partsDone,
                $this->progressSourceTotal + $this->progressSplitExtra
            );
            $this->processSingleBook($virtualAudiobook, $bookMetadata);
        };
    }

    /**
     * Process multi-book directory by splitting into individual books
     */
    protected function processMultiBookSplit(
        array $audiobook,
        array $multiBookInfo,
        array $splitGroups,
        array $aiMetadata
    ): void {
        $this->getImportService()->processMultiBookSplit(
            $audiobook,
            $multiBookInfo,
            $splitGroups,
            $aiMetadata,
            fn ($message) => $this->info($message),
            $this->splitProgressCallback(count($splitGroups)),
            $this->aiProcessor
        );
    }

    /**
     * Process a single book (used for both regular books and split multi-books)
     */
    protected function processSingleBook(array $audiobook, array $metadata): void
    {
        $this->getImportService()->processSingleBook(
            $audiobook,
            $metadata,
            fn ($metadata) => $this->enrichWithExternalData($metadata),
            fn ($metadata, $enrichedData) => $this->getEnrichmentService()->isValidEnrichment($metadata, $enrichedData),
            fn ($metadata) => $this->getImportService()->generateDirectoryPath($metadata),
            fn ($metadata, $audiobook) => $this->getImportService()->createBookFromMetadata($metadata, $audiobook),
            fn ($audiobook, $book, $options) => $this->getImportService()->moveFilesToLibrary(
                $audiobook,
                $book,
                $options,
                null,
                null,
                fn ($audiobook, $targetDir, $book) => $this->handleDirectoryConflict($audiobook, $targetDir),
                fn ($sourcePath, $targetPath, $type) => $this->handleFileConflict($sourcePath, $targetPath, $type)
            ),
            fn () => $this->getFileOperation(),
            fn ($message) => $this->info($message),
            fn (&$metadata) => $this->displayEnrichedMetadata($metadata),
            function (&$metadata, $audiobook = []) {
                return $this->reviewAndApprove($metadata, $audiobook);
            },
            fn ($metadata) => $this->hasEnrichmentData($metadata),
            (bool) $this->option('skip-enrichment'),
            (bool) $this->option('auto'),
            (bool) $this->option('dry-run'),
            $this->skippedBooks,
            $this->processedBooks
        );
    }

    /**
     * Extract series number from title and clean the title
     */
    protected function extractSeriesNumberFromTitle(array &$metadata): void
    {
        $this->getImportService()->extractSeriesNumberFromTitle($metadata);
        if (isset($metadata['series_number'])) {
            return;
        }
    }

    protected function getValidGenres(): array
    {
        return $this->getImportService()->getValidGenres();
    }

    /**
     * Enrich metadata with external data sources
     */
    protected function enrichWithExternalData(array $metadata, array $options = []): array
    {
        return $this->getEnrichmentService()->enrichWithExternalData($metadata, $options);
    }

    /**
     * Search for alternative book covers using Google Image Search
     */
    protected function searchAlternativeCovers(array $metadata, int $limit = 3): array
    {
        return $this->getImportService()->searchAlternativeCovers($metadata, $this->googleImageService, $limit);
    }

    /**
     * Handle cover selection - analyze current cover and offer alternatives if needed
     */
    protected function handleCoverSelection(array &$metadata): void
    {
        $isInteractive = !$this->option('auto');

        $this->getImportService()->handleCoverSelection(
            $metadata,
            fn ($path) => $this->isTextOnWhiteCover($path),
            fn ($metadata, $limit) => $this->searchAlternativeCovers($metadata, $limit),
            fn ($message) => $this->warn($message),
            fn ($message) => $this->line($message),
            fn ($message) => $this->info($message),
            fn ($message) => $this->comment($message),
            fn ($coverOptions, $metadata) => $this->displayCoverOptions($coverOptions, $metadata),
            fn ($coverOptions) => $this->promptForCoverSelection($coverOptions),
            $isInteractive
        );
    }

    /**
     * Display available cover options
     */
    protected function displayCoverOptions(array $coverOptions, array $metadata): void
    {
        $this->getImportService()->displayCoverOptions(
            $coverOptions,
            fn ($url) => $this->displayCoverImage($url),
            fn () => $this->newLine(),
            fn ($message) => $this->line($message)
        );
    }

    /**
     * Prompt user to select a cover from available options
     * CLI-specific implementation
     */
    protected function promptForCoverSelection(array $coverOptions): ?string
    {
        if (empty($coverOptions)) {
            return null;
        }

        $choices = [];
        foreach ($coverOptions as $index => $option) {
            $choices[(string) ($index + 1)] = $option['label'];
        }
        $choices['0'] = 'None - skip cover';
        $choices['u'] = 'Enter custom URL';

        $selection = $this->choice('Select a cover image', $choices, '1');

        if ($selection === '0' || $selection === 'None - skip cover') {
            return '';
        }

        if ($selection === 'u' || $selection === 'Enter custom URL') {
            $customUrl = $this->ask('Enter cover URL');
            return $customUrl ? trim($customUrl) : null;
        }

        foreach ($coverOptions as $index => $option) {
            if ($option['label'] === $selection || (string) ($index + 1) === $selection) {
                return $option['url'];
            }
        }

        return null;
    }

    /**
     * Format file types for display
     */
    protected function formatFileTypes(array $fileTypes): string
    {
        return $this->getImportService()->formatFileTypes($fileTypes);
    }

    protected function isTextOnWhiteCover(string $imagePath): bool
    {
        return $this->getImportService()->isTextOnWhiteCover($imagePath, $this->coverAnalysisService);
    }

    /**
     * Show cost estimate for AI processing
     */
    protected function showCostEstimate(int $bookCount): void
    {
        $this->getImportService()->showCostEstimate(
            $bookCount,
            fn ($count) => $this->aiProcessor->estimateBatchCost($count),
            fn ($message) => $this->warn($message),
            fn ($message) => $this->error($message),
            fn ($message) => $this->info($message),
            fn ($option) => $this->option($option)
        );
    }

    /**
     * Display processing summary
     */
    protected function displaySummary(): void
    {
        $this->getImportService()->displaySummary(
            $this->totalFound,
            $this->processedBooks,
            $this->failedBooks,
            $this->skippedBooks,
            fn ($message) => $this->info($message),
            fn ($message) => $this->warn($message),
            fn ($message) => $this->line($message),
            fn () => $this->aiProcessor ? $this->aiProcessor->getTotalCost() : 0.0,
            fn ($headers, $rows) => $this->table($headers, $rows)
        );
    }


    /**
     * Extract metadata from .nfo files if present
     */
    protected function extractNfoData(string $directoryPath): ?array
    {
        return $this->getImportService()->extractNfoData(
            $directoryPath,
            fn ($message) => $this->info($message)
        );
    }

    protected function parseXmlNfo(string $content): array
    {
        return $this->getImportService()->parseXmlNfo($content);
    }

    /**
     * Parse plain text NFO files
     */
    protected function parsePlainTextNfo(string $content): array
    {
        return $this->getImportService()->parsePlainTextNfo($content);
    }

    /**
     * Handle a file-level conflict where an individual file already exists at the destination.
     * Returns 'keep', 'replace', or 'rename:<newname>'.
     */
    protected function handleFileConflict(string $sourcePath, string $targetPath, string $type): string
    {
        return $this->getImportService()->handleFileConflict(
            $sourcePath,
            $targetPath,
            $type,
            fn ($message) => $this->line($message),
            fn ($question, $options, $default) => $this->uiService->select($question, $options, $default),
            fn ($question, $default) => $this->uiService->ask($question, $default),
            fn ($imagePath) => $this->displayLocalImage($imagePath)
        );
    }

    /**
     * Display a local image file using the terminal image protocol.
     */
    protected function displayLocalImage(string $imagePath): void
    {
        if (!file_exists($imagePath)) {
            $this->line("    (file not found: {$imagePath})");
            return;
        }
        $imageData = file_get_contents($imagePath);
        if ($imageData) {
            $this->displayKittyImage($imageData);
        } else {
            $this->line("    (could not read image: {$imagePath})");
        }
    }

    /**
     * Handle directory conflicts when target already exists
     */
    protected function handleDirectoryConflict(array $audiobook, string $targetDir): string
    {
        return $this->getImportService()->handleDirectoryConflict(
            $audiobook,
            $targetDir,
            fn ($sourcePath, $targetPath) => $this->compareDirectories($sourcePath, $targetPath),
            fn ($comparison) => $this->displayDirectoryComparison($comparison),
            fn ($message) => $this->uiService->logMessage($message),
            fn ($question, $options, $default) => $this->uiService->select($question, $options, $default),
            fn ($option) => $this->option($option)
        );
    }

    /**
     * Rename both directories by narrator format: "title (narrator)"
     */
    protected function renameBothDirectoriesByNarrator(array $audiobook, string $targetDir, Book $book): void
    {
        $bookStoragePath = config('filesystems.disks.books.root') ?? config('app.book_root');
        $this->getImportService()->renameBothDirectoriesByNarrator($audiobook, $targetDir, $book, $bookStoragePath);
        $this->info("📁 Imported new files to: " . basename($targetDir));
    }

    /**
     * Create directory name in format "title (narrator)"
     */
    protected function createNarratorDirectoryName(string $title, string $narrator): string
    {
        return $this->getImportService()->createNarratorDirectoryName($title, $narrator);
    }

    /**
     * Remove series names from title when they contain colons
     */
    protected function removeSeriesFromTitle(string $title): string
    {
        return $this->getImportService()->removeSeriesFromTitle($title);
    }

    /**
     * Get narrator information from audiobook metadata
     */
    protected function getNarratorFromMetadata(array $audiobook): string
    {
        return $this->getImportService()->getNarratorFromMetadata($audiobook);
    }

    /**
     * Get narrator information from existing directory/book
     */
    protected function getNarratorFromDirectory(string $targetDir, ?Book $existingBook): string
    {
        return $this->getImportService()->getNarratorFromDirectory($targetDir, $existingBook);
    }

    /**
     * Move files to narrator-named directory
     */
    protected function moveFilesToNarratorDirectory(array $audiobook, string $targetDir, Book $book): void
    {
        $copyFiles = $this->option('copy-files');
        $this->getImportService()->moveFilesToNarratorDirectory($audiobook, $targetDir, $copyFiles);
    }

    /**
     * Compare two directories for content differences
     */
    protected function compareDirectories(string $sourcePath, string $targetPath): array
    {
        return $this->getImportService()->compareDirectories($sourcePath, $targetPath);
    }

    /**
     * Get detailed information about files in a directory
     */
    protected function getDirectoryInfo(string $path): array
    {
        return $this->getImportService()->getDirectoryInfo($path);
    }

    /**
     * Check if two directories have identical content
     */
    protected function areDirectoriesIdentical(array $sourceFiles, array $targetFiles): bool
    {
        return $this->getImportService()->areDirectoriesIdentical($sourceFiles, $targetFiles);
    }

    /**
     * Display directory comparison information
     */
    protected function displayDirectoryComparison(array $comparison): void
    {
        $this->getImportService()->displayDirectoryComparison(
            $comparison,
            fn ($bytes) => $this->formatBytes($bytes),
            fn ($fileTypes) => $this->formatFileTypes($fileTypes),
            fn ($message) => $this->line($message),
            fn ($headers, $rows) => $this->table($headers, $rows)
        );
    }

    /**
     * Prompt user for action when duplicate is detected but can't be compared
     * Returns true if import should continue, false if it should be skipped
     */
    protected function promptForDuplicateAction(array $audiobook, $existingBook): bool
    {
        // Check if it's a file by looking at the path structure (has audio extension)
        $audioExtensions = ['mp3', 'm4a', 'm4b', 'flac', 'ogg', 'wma', 'aac'];
        $extension = strtolower(pathinfo($audiobook['path'] ?? '', PATHINFO_EXTENSION));
        $isFile = in_array($extension, $audioExtensions);
        $sourceType = $isFile ? 'file' : 'directory';

        $options = [
            '1' => 'Skip import (keep both)',
            '2' => "Delete source {$sourceType}",
            '3' => 'Continue with import anyway',
        ];

        $action = $this->getImportService()->promptForDuplicateAction(
            $options,
            fn ($question, $options, $default) => $this->uiService->select($question, $options, $default),
            fn ($message) => $this->uiService->logMessage($message),
            fn ($audiobook, $force) => $this->cleanupSourceDirectory($audiobook, $force),
            $audiobook,
            $this->skippedBooks,
            $existingBook
        );

        return $action === 'continue';
    }

    /**
     * Clean up source directory after successful operations
     */
    protected function cleanupSourceDirectory(array $audiobook, bool $filesAlreadyExist = false): void
    {
        $isCopyOperation = (bool) $this->option('copy-files');
        $this->getImportService()->cleanupSourceDirectory(
            $audiobook,
            $filesAlreadyExist,
            $isCopyOperation,
            fn ($message) => $this->info($message),
            fn ($path) => File::isDirectory($path),
            fn ($path) => File::files($path)
        );
    }

    /**
     * Check if metadata contains enrichment data from external sources
     */
    protected function hasEnrichmentData(array $metadata): bool
    {
        return $this->getImportService()->hasEnrichmentData($metadata);
    }

    protected function mapToValidGenre(string $genre): string
    {
        return $this->getImportService()->mapToValidGenre($genre);
    }

    /**
     * Get enrichment service instance
     */
    protected function getEnrichmentService(): BookEnrichmentService
    {
        if (!$this->enrichmentService) {
            $this->enrichmentService = app(BookEnrichmentService::class);
        }
        return $this->enrichmentService;
    }

    /**
     * Get import service instance
     */
    protected function getImportService(): BookImportService
    {
        if (!$this->importService) {
            $this->importService = app(BookImportService::class);
        }
        return $this->importService;
    }

    /**
     * Get cache service instance
     */
    protected function getCacheService(): ImportCacheService
    {
        if (!$this->cacheService) {
            $options = [
                'enabled' => $this->cacheEnabled,
                'cache_file' => $this->cacheFilePath ?? storage_path('app/import_cache.json'),
                'max_age' => 86400,
                'max_size_mb' => 100,
            ];
            $this->cacheService = new ImportCacheService(app(\Illuminate\Filesystem\Filesystem::class), $options);
        }
        return $this->cacheService;
    }

    /**
     * Create a plain mode UI service instance
     */
    protected function createPlainUiService(): ImportUIInterface
    {
        $service = app(PromptsUIService::class);
        $service->setPlainMode(true);
        return $service;
    }
}
