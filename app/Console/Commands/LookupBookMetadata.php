<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\BookImportService;
use App\Services\Imports\ImportLookupRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class LookupBookMetadata extends Command
{
    protected $signature = 'book:lookup
                            {path : Path to audiobook directory}
                            {--skip-enrichment : Skip external enrichment}
                            {--no-ai : Skip AI metadata analysis}';

    protected $description = 'Perform metadata lookup for an audiobook with progressive stage progress';

    public function __construct(
        protected BookImportService $importService,
        protected ImportLookupRunner $runner
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        if (!File::exists($path)) {
            $this->error("Directory does not exist: {$path}");
            return Command::FAILURE;
        }

        $progressCallback = function (string $stage, int $percent, string $message, ?array $extra = null) {
            $payload = [
                'stage' => $stage,
                'percent' => $percent,
                'message' => $message,
            ];
            if ($extra !== null) {
                $payload = array_merge($payload, $extra);
            }
            $this->line(json_encode($payload));
        };

        try {
            $result = $this->runner->run(
                $path,
                (bool) $this->option('skip-enrichment'),
                (bool) $this->option('no-ai'),
                null,
                $progressCallback
            );

            $this->line(json_encode([
                'stage' => BookImportService::LOOKUP_STAGE_FINALIZING,
                'percent' => 100,
                'message' => 'Metadata lookup complete',
                'result' => $this->importService->encodeLookupResultForTransport($result),
            ], JSON_INVALID_UTF8_SUBSTITUTE));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return Command::FAILURE;
        }
    }
}
