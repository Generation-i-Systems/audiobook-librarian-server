<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Services\AIBookProcessor;
use App\Services\BookEnrichmentService;
use App\Services\BookImportService;
use Illuminate\Support\Facades\File;

/**
 * Runs the pre-review metadata lookup (tags, AI, enrichment, series/duplicate checks) for one source path.
 * Shared by `book:lookup`, the prefetch worker and the `book:import --prefetch-generate` mode.
 */
class ImportLookupRunner
{
    public function __construct(private readonly BookImportService $importService)
    {
    }

    /**
     * @param (callable(string, int, string): void)|null $progress
     * @throws \InvalidArgumentException when the path does not exist
     */
    public function run(
        string $path,
        bool $skipEnrichment,
        bool $noAi = false,
        ?string $model = null,
        ?callable $progress = null
    ): array {
        return $this->runWithContext($path, $skipEnrichment, $noAi, $model, $progress)['result'];
    }

    /**
     * Like run(), also returning what was read from the files (tag metadata) so a later import can skip re-reading them.
     *
     * @param (callable(string, int, string): void)|null $progress
     * @return array{result: array, context: array}
     */
    public function runWithContext(
        string $path,
        bool $skipEnrichment,
        bool $noAi = false,
        ?string $model = null,
        ?callable $progress = null
    ): array {
        if (!File::exists($path)) {
            throw new \InvalidArgumentException("Directory does not exist: {$path}");
        }

        $audiobook = $this->buildAudiobook($path);
        $result = $this->importService->lookupBookMetadata(
            $audiobook,
            $this->makeAiProcessor($noAi, $model),
            $progress,
            [
                'skip_enrichment' => $skipEnrichment,
                'mock_ai' => $noAi,
                // Same validated enrichment the foreground import performs; the importer skips
                // enrichment for preloaded results, so it has to happen here.
                'enrichment_callback' => function (array $metadata): array {
                    $enrichment = app(BookEnrichmentService::class);
                    $enriched = $enrichment->enrichWithExternalData($metadata);
                    if (!$enriched || !$enrichment->isValidEnrichment($metadata, $enriched)) {
                        return [];
                    }

                    return $enriched;
                },
            ]
        );

        return [
            'result' => $result,
            'context' => ['tags' => $this->importService->tagMetadataFor($audiobook) ?? []],
        ];
    }

    public function buildAudiobook(string $path): array
    {
        // The importer also queues single audio files (e.g. "Book 3.m4b") as audiobooks.
        // Treating one as a directory yields an empty file list: no tags, no cover, poor enrichment.
        $audiobook = is_file($path)
            ? $this->importService->processSingleAudioFile($path)
            : $this->importService->processAudiobookDirectory($path);
        if ($audiobook === null && is_file($path)) {
            return [
                'name' => pathinfo($path, PATHINFO_FILENAME),
                'path' => $path,
                'files' => [$path],
                'total_size' => (int) filesize($path),
            ];
        }

        return $audiobook ?? [
            'name' => basename($path),
            'path' => $path,
            'files' => [],
            'total_size' => 0,
        ];
    }

    private function makeAiProcessor(bool $noAi, ?string $model): ?AIBookProcessor
    {
        if ($noAi) {
            return null;
        }
        try {
            return new AIBookProcessor($model, true);
        } catch (\Throwable) {
            return null;
        }
    }
}
