<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportDraftState;
use App\Jobs\ProcessImportDraftJob;
use App\Models\Book;
use App\Models\Imports\ImportDraft;
use App\Models\Imports\ImportPlan;
use App\Services\BookImportService;
use App\Support\ConfirmedBookMetadata;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hands a verified upload to the library, using the same persistence and file
 * placement as book:import. Nothing the person approved is changed here: if the
 * plan cannot be carried out exactly, the draft goes to needs_attention.
 */
class ImportExecutionService
{
    private const BOOK_DIRECTORY = 'book';

    public function __construct(
        private readonly ImportDraftService $draftService,
        private readonly ImportStagingStore $staging,
        private readonly ImportRelativePathNormalizer $pathNormalizer,
        private readonly ImportRecommendationPolicy $policy,
        private readonly BookImportService $importService,
    ) {
    }

    /**
     * Queues a draft whose upload has been verified. Does nothing unless execution
     * is enabled, or when the draft has already been queued.
     */
    public function queue(ImportDraft $draft): ImportDraft
    {
        if (!config('import_drafts.execution.enabled')) {
            return $draft;
        }

        $queued = DB::transaction(function () use ($draft): ?ImportDraft {
            $locked = $this->lock($draft->id);
            if (
                $locked->state !== ImportDraftState::VERIFYING
                || $locked->transfer_verified_plan_revision !== $locked->plan_revision
            ) {
                return null;
            }
            $locked->queued_at = now();
            $this->transition($locked, ImportDraftState::QUEUED);

            return $locked;
        });
        if ($queued === null) {
            return $draft;
        }
        ProcessImportDraftJob::dispatch($queued->id)->afterCommit();

        return $queued->refresh()->load('files');
    }

    public function run(int $draftId): void
    {
        $running = $this->executionLock($draftId);
        if (!$running->get()) {
            return;
        }
        try {
            $claimed = $this->claim($draftId);
            if ($claimed !== null) {
                $this->execute(...$claimed);
            }
        } finally {
            $running->release();
        }
    }

    /**
     * For a job the queue gave up on. A redelivery of a job that is still running
     * holds no lock of its own and leaves the draft alone.
     */
    public function markInterrupted(int $draftId): void
    {
        $running = $this->executionLock($draftId);
        if (!$running->get()) {
            return;
        }
        try {
            $this->needsAttention($draftId, new ImportExecutionException(
                'import_interrupted',
                'Adding this book stopped part way. Ask the library owner to check it.'
            ));
        } finally {
            $running->release();
        }
    }

    private function executionLock(int $draftId): Lock
    {
        $database = DB::connection()->getDatabaseName();

        return Cache::lock(
            'import-draft-execution:' . $database . ':' . $draftId,
            (int) config('import_drafts.execution.timeout_seconds')
        );
    }

    /**
     * @return array{0: ImportDraft, 1: ImportPlan}|null
     */
    private function claim(int $draftId): ?array
    {
        return DB::transaction(function () use ($draftId): ?array {
            $draft = $this->lock($draftId);
            if ($draft->state !== ImportDraftState::QUEUED) {
                return null;
            }
            $plan = ImportPlan::query()
                ->where('draft_id', $draft->id)
                ->where('revision', $draft->plan_revision)
                ->whereNull('invalidated_at')
                ->firstOrFail();
            $this->transition($draft, ImportDraftState::IMPORTING);

            return [$draft, $plan];
        });
    }

    private function execute(ImportDraft $draft, ImportPlan $plan): void
    {
        try {
            $book = match ($plan->duplicate_action) {
                'skip' => null,
                'create_new' => $this->addBook($draft, $plan),
                default => throw new ImportExecutionException(
                    'duplicate_action_unsupported',
                    'The library cannot replace or merge a book from an upload yet.'
                ),
            };
        } catch (ImportExecutionException $exception) {
            $this->needsAttention($draft->id, $exception);

            return;
        } catch (Throwable $exception) {
            Log::error('Import draft execution failed', [
                'draft_id' => $draft->public_id,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);
            $this->needsAttention($draft->id, $this->writeFailed());

            return;
        }
        $this->complete($draft, $book);
    }

    private function addBook(ImportDraft $draft, ImportPlan $plan): Book
    {
        $directory = (string) ($plan->target['relative_directory'] ?? '');
        $root = rtrim((string) (config('filesystems.disks.books.root') ?? config('app.book_root')), '/');
        $this->assertTargetFree($root, $directory);

        $source = $this->materialize($draft, $plan);
        $audiobook = [
            'path' => $source,
            'files' => array_values(array_map(
                static fn (array $entry): string => $source . '/' . $entry['relative_path'],
                array_filter($plan->manifest_snapshot, static fn (array $entry): bool => $entry['role'] === 'audio')
            )),
        ];
        $metadata = $this->confirmedMetadata($plan, $directory);

        $book = $this->importService->persistConfirmedBook(
            ConfirmedBookMetadata::fromConfirmed($metadata),
            $audiobook,
            ['data_source' => 'import']
        );
        if ($book === null) {
            throw $this->writeFailed();
        }

        try {
            if ($book->directory_path !== $directory) {
                throw $this->writeFailed();
            }
            $moved = $this->importService->moveFilesToLibrary($audiobook, $book, [
                'storage_path' => $root,
                'operation' => 'copy',
                'target_directory' => $root . '/' . $directory,
            ]);
            if (!$moved) {
                throw $this->writeFailed();
            }
        } catch (Throwable $exception) {
            // Without its files the record would be a phantom book.
            $book->delete();
            throw $exception;
        }

        try {
            $this->importService->processCoverImage($book, $metadata);
        } catch (Throwable $exception) {
            Log::warning('Imported book has no cover', ['book_id' => $book->id, 'error' => $exception->getMessage()]);
        }

        return $book;
    }

    private function assertTargetFree(string $root, string $directory): void
    {
        $segments = explode('/', $directory);
        $count = count($segments);
        // moveFilesToLibrary collapses a repeated last folder, which would not be the confirmed one.
        if ($count >= 2 && strcasecmp($segments[$count - 1], $segments[$count - 2]) === 0) {
            throw new ImportExecutionException(
                'target_unsupported',
                'The chosen folder repeats its last name. Choose a different folder.'
            );
        }
        $path = $root . '/' . $directory;
        $occupied = file_exists($path) && (!is_dir($path) || !File::isEmptyDirectory($path));
        if (
            $directory === ''
            || $occupied
            || $this->policy->isTargetOccupied($directory)
            || Book::query()->where('directory_path', $directory)->exists()
        ) {
            throw new ImportExecutionException('target_unavailable', 'The chosen folder is now in use.');
        }
    }

    /**
     * Lays the staged uploads out under their own names, checking each against the
     * checksum it was verified with. The .part files stay until the import succeeds.
     */
    private function materialize(ImportDraft $draft, ImportPlan $plan): string
    {
        $directory = $this->staging->root() . '/' . $draft->public_id . '/' . self::BOOK_DIRECTORY;
        File::deleteDirectory($directory);
        $files = $draft->files()->get()->keyBy('file_id');

        foreach ($plan->manifest_snapshot as $entry) {
            $file = $files[$entry['file_id']] ?? null;
            $staged = $file?->staged_relative_path;
            if (
                $file === null
                || $staged === null
                || $this->staging->size($staged) !== (int) $file->bytes
                || ($file->bytes > 0 && $this->staging->sha256($staged) !== $file->expected_sha256)
            ) {
                throw new ImportExecutionException(
                    'staged_files_changed',
                    'The uploaded files changed on the library server. Import this book again.'
                );
            }
            $target = $directory . '/' . $this->pathNormalizer->normalize((string) $entry['relative_path']);
            File::ensureDirectoryExists(dirname($target), 0750);
            if (!File::copy($this->staging->absolutePath($staged), $target)) {
                throw $this->writeFailed();
            }
        }

        return $directory;
    }

    /**
     * @return array<string, mixed>
     */
    private function confirmedMetadata(ImportPlan $plan, string $directory): array
    {
        $metadata = (array) $plan->metadata;
        $confirmed = $this->policy->toLegacyMetadata(
            $metadata,
            (array) ($plan->recommendation_snapshot['identifiers'] ?? [])
        );

        return $confirmed + array_filter([
            'description' => $metadata['description'] ?? null,
            'language' => $metadata['language'] ?? null,
            'tags' => $metadata['tags'] ?? [],
        ]) + [
            'custom_directory_path' => $directory,
            // create_new was confirmed, so an existing record must never be reused.
            '_force_rename_directory' => true,
        ];
    }

    private function writeFailed(): ImportExecutionException
    {
        return new ImportExecutionException(
            'library_write_failed',
            'The library could not save this book. Ask the library owner to check the server log.'
        );
    }

    private function complete(ImportDraft $draft, ?Book $book): void
    {
        DB::transaction(function () use ($draft, $book): void {
            $locked = $this->lock($draft->id);
            $locked->completed_at = now();
            $this->transition($locked, ImportDraftState::COMPLETED, ['book_id' => $book?->id]);
        });
        $this->staging->deleteDraft($draft->public_id);
        Log::info('Import draft completed', ['draft_id' => $draft->public_id, 'book_id' => $book?->id]);
    }

    private function needsAttention(int $draftId, ImportExecutionException $reason): void
    {
        DB::transaction(function () use ($draftId, $reason): void {
            $draft = $this->lock($draftId);
            if (!in_array($draft->state, [ImportDraftState::QUEUED, ImportDraftState::IMPORTING], true)) {
                return;
            }
            $draft->interpretation_error = ['code' => $reason->errorCode, 'message' => $reason->getMessage()];
            $this->transition($draft, ImportDraftState::NEEDS_ATTENTION, ['code' => $reason->errorCode]);
            Log::warning('Import draft needs attention', [
                'draft_id' => $draft->public_id,
                'code' => $reason->errorCode,
            ]);
        });
    }

    /**
     * @param array<string, mixed> $details
     */
    private function transition(ImportDraft $locked, ImportDraftState $state, array $details = []): void
    {
        $locked->state = $state;
        $locked->revision = $locked->revision + 1;
        $locked->save();
        $this->draftService->recordEvent($locked, 'state_changed', [
            'state' => $state->value,
            'plan_revision' => $locked->plan_revision,
        ] + $details);
    }

    private function lock(int $draftId): ImportDraft
    {
        /** @var ImportDraft $draft */
        $draft = ImportDraft::query()->whereKey($draftId)->lockForUpdate()->firstOrFail();

        return $draft;
    }
}
