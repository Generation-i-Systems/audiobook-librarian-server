<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Imports\ImportDraftExecutionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Adds a queued imports.v1 draft to the library (imports.v1 phase 6). Runs once: a retry of a
 * draft that already left the queued state changes nothing.
 */
class ProcessImportDraftJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly int $draftId)
    {
    }

    public function handle(ImportDraftExecutionService $execution): void
    {
        $execution->execute($this->draftId);
    }

    /**
     * @return array<int, string>
     */
    public function tags(): array
    {
        return ['import', 'import-draft', 'import-draft:' . $this->draftId];
    }
}
