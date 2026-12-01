<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Imports\ImportLookupCacheService;
use App\Services\Imports\ImportLookupRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Background worker started by `book:import`: generates the initial lookup data for every
 * book in the batch, in import order, so the interactive import finds it already cached.
 */
class PrefetchImportLookups extends Command
{
    protected $signature = 'book:prefetch-lookups
                            {--paths-file= : JSON file holding the ordered list of source paths}
                            {--model= : AI model to use}
                            {--skip-enrichment : Skip external enrichment}
                            {--parent-pid=0 : Exit when this process is gone}';

    protected $description = 'Pre-compute and cache import lookup data for a batch of books (used by book:import)';

    protected $hidden = true;

    public function handle(ImportLookupCacheService $cache, ImportLookupRunner $runner): int
    {
        $file = (string) $this->option('paths-file');
        $paths = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($paths)) {
            $this->error('Unreadable --paths-file: ' . $file);

            return Command::FAILURE;
        }

        $model = $this->option('model') !== null && $this->option('model') !== '' ? (string) $this->option('model') : null;
        $skipEnrichment = (bool) $this->option('skip-enrichment');
        $variant = $cache->variant($model, $skipEnrichment);
        $parentPid = (int) $this->option('parent-pid');

        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            if ($parentPid > 0 && function_exists('posix_kill') && !posix_kill($parentPid, 0)) {
                return Command::SUCCESS;
            }
            if (!file_exists($path) || $cache->has($path, $variant)) {
                continue;
            }
            // Atomic: the interactive import may already have taken this book (e.g. the first one).
            if (!$cache->claimForWorker($path, $variant, (int) getmypid())) {
                continue;
            }

            try {
                $run = $runner->runWithContext(
                    $path,
                    $skipEnrichment,
                    false,
                    $model,
                    static function (string $stage, int $percent, string $message) use ($cache, $path): void {
                        $cache->reportProgress($path, $percent, $stage, $message);
                    }
                );
                $cache->put($path, $variant, $run['result'], $run['context']);
                $this->line('cached: ' . $path);
            } catch (\Throwable $e) {
                // Not a 100% hit rate by design: dropping the row sends the import back to a normal inline lookup.
                $cache->forget($path);
                Log::channel('import')->warning('Import lookup prefetch failed', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }

        return Command::SUCCESS;
    }
}
