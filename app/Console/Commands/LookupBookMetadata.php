<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AIBookProcessor;
use App\Services\BookImportService;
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
        protected BookImportService $importService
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

        $audiobook = $this->importService->processAudiobookDirectory($path);
        if ($audiobook === null) {
            $audiobook = [
                'name' => basename($path),
                'path' => $path,
                'files' => [],
                'total_size' => 0,
            ];
        }

        $aiProcessor = null;
        if (!$this->option('no-ai')) {
            try {
                $aiProcessor = new AIBookProcessor(null, true);
            } catch (\Throwable) {
                $aiProcessor = null;
            }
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

        $options = [
            'skip_enrichment' => (bool) $this->option('skip-enrichment'),
            'mock_ai' => (bool) $this->option('no-ai'),
        ];

        try {
            $result = $this->importService->lookupBookMetadata(
                $audiobook,
                $aiProcessor,
                $progressCallback,
                $options
            );

            $this->line(json_encode([
                'stage' => BookImportService::LOOKUP_STAGE_FINALIZING,
                'percent' => 100,
                'message' => 'Metadata lookup complete',
                'result' => $result,
            ]));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return Command::FAILURE;
        }
    }
}
