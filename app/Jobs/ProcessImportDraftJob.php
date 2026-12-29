<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Http\Middleware\ResolveLibraryProfileFromHost;
use App\Services\Imports\ImportExecutionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Adds a verified imports.v1 upload to the library.
 * Runs once; a failure is recorded on the draft for a person to look at instead of retried.
 */
class ProcessImportDraftJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout;

    /**
     * Library profile (database + book root) active when the upload was verified, so
     * a worker writes to the same library the request used.
     */
    public readonly ?string $libraryProfile;

    public function __construct(public readonly int $draftId)
    {
        $profile = config('library_profiles.active_profile');
        $this->libraryProfile = is_string($profile) && $profile !== '' ? $profile : null;
        $this->timeout = (int) config('import_drafts.execution.timeout_seconds');

        $queue = config('import_drafts.execution.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(ImportExecutionService $execution): void
    {
        $this->activateLibraryProfile();
        $execution->run($this->draftId);
    }

    public function failed(?Throwable $exception): void
    {
        $this->activateLibraryProfile();
        app(ImportExecutionService::class)->markInterrupted($this->draftId);
    }

    private function activateLibraryProfile(): void
    {
        if ($this->libraryProfile !== null && config('library_profiles.active_profile') !== $this->libraryProfile) {
            app(ResolveLibraryProfileFromHost::class)->activateProfile($this->libraryProfile);
        }
    }
}
