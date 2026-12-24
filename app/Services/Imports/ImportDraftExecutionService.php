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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * imports.v1 final execution (phase 6): turns a verified upload into a library book.
 *
 * Only a new book is imported. Every other outcome that would change something the user
 * did not confirm here (a taken destination, merge, replace) stops in needs_attention with
 * nothing moved. The book folder is exactly the plan's confirmed relative_directory; nothing
 * here derives, suffixes or substitutes another one.
 */
class ImportDraftExecutionService
{
    public const OUTCOME_IMPORTED = 'imported';
    public const OUTCOME_SKIPPED = 'skipped';
    public const OUTCOME_NEEDS_ATTENTION = 'needs_attention';
    public const OUTCOME_FAILED = 'failed';

    public function __construct(
        private readonly ImportDraftService $draftService,
        private readonly ImportStagingStore $staging,
        private readonly ImportRecommendationPolicy $policy,
        private readonly BookImportService $importService,
    ) {
    }

    /**
     * Queues a locked, verified draft for import when execution is enabled. The caller holds
     * the draft row lock inside a transaction; the job is dispatched once that commits.
     */
    public function queue(ImportDraft $locked): bool
    {
        if (
            !config('import_drafts.execute')
            || $locked->state !== ImportDraftState::VERIFYING
            || $locked->plan_revision === null
            || $locked->transfer_verified_plan_revision !== $locked->plan_revision
        ) {
            return false;
        }

        $locked->queued_at = now();
        $this->transition($locked, ImportDraftState::QUEUED);
        $draftId = (int) $locked->id;
        DB::afterCommit(static function () use ($draftId): void {
            ProcessImportDraftJob::dispatch($draftId)->onQueue(config('import_drafts.execution_queue'));
        });

        return true;
    }

    /**
     * Runs a queued draft once. A draft in any other state is left exactly as it is, so a
     * repeated or late job changes nothing.
     */
    public function execute(int $draftId): void
    {
        $draft = DB::transaction(function () use ($draftId): ?ImportDraft {
            /** @var ImportDraft|null $locked */
            $locked = ImportDraft::query()->whereKey($draftId)->lockForUpdate()->first();
            if ($locked === null || $locked->state !== ImportDraftState::QUEUED) {
                return null;
            }
            $this->transition($locked, ImportDraftState::IMPORTING);

            return $locked;
        });
        if ($draft === null) {
            Log::info('Import draft execution skipped: draft is not queued', ['draft_row_id' => $draftId]);

            return;
        }

        try {
            $plan = $this->verifiedPlan($draft);
            $result = match ($plan->duplicate_action) {
                'skip' => $this->skip($draft),
                'create_new' => $this->importNewBook($draft, $plan),
                default => $this->needsAttention('duplicate_action_not_supported'),
            };
        } catch (Throwable $exception) {
            Log::error('Import draft execution failed', [
                'draft_id' => $draft->public_id,
                'plan_revision' => $draft->plan_revision,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);
            $result = ['outcome' => self::OUTCOME_FAILED, 'reason' => 'import_failed'];
        }

        $this->finish($draft, $result);
    }

    private function verifiedPlan(ImportDraft $draft): ImportPlan
    {
        if ($draft->plan_revision === null || $draft->transfer_verified_plan_revision !== $draft->plan_revision) {
            throw new RuntimeException('Import draft ' . $draft->public_id . ' has no verified transfer for its plan.');
        }

        /** @var ImportPlan $plan */
        $plan = ImportPlan::query()
            ->where('draft_id', $draft->id)
            ->where('revision', $draft->plan_revision)
            ->firstOrFail();

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function skip(ImportDraft $draft): array
    {
        $this->staging->deleteDraft($draft->public_id);

        return ['outcome' => self::OUTCOME_SKIPPED];
    }

    /**
     * @return array<string, mixed>
     */
    private function importNewBook(ImportDraft $draft, ImportPlan $plan): array
    {
        $relative = trim((string) ($plan->target['relative_directory'] ?? ''), '/');
        if ($relative === '') {
            throw new RuntimeException('Import plan ' . $plan->id . ' has no confirmed destination folder.');
        }
        $segments = explode('/', $relative);
        $count = count($segments);
        // The library's file mover folds a trailing "X/X" into "X"; it would not be the confirmed folder.
        if ($count >= 2 && strcasecmp($segments[$count - 1], $segments[$count - 2]) === 0) {
            return $this->needsAttention('target_path_unsupported');
        }
        if ($this->importService->directoryPathHasRealConflict($relative)) {
            return $this->needsAttention('target_unavailable');
        }

        $files = $draft->files()->get();
        $bookDirectory = $this->staging->layOutBook($draft, $files);
        $audioFiles = $files->where('role', 'audio')
            ->map(static fn ($file): string => $bookDirectory . '/' . $file->relative_path)
            ->values()->all();

        $approved = (array) $plan->metadata;
        $metadata = $this->policy->toLegacyMetadata($approved) + array_filter([
            'description' => $approved['description'] ?? null,
            'tags' => $approved['tags'] ?? null,
            'language' => $approved['language'] ?? null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
        $metadata['custom_directory_path'] = $relative;
        // create_new: the user chose a new book, so an existing record is never reused.
        $metadata['_force_rename_directory'] = true;

        $audiobook = [
            'path' => $bookDirectory,
            'name' => basename($relative),
            'files' => $audioFiles,
            'is_multi_book_part' => false,
        ];
        $root = rtrim((string) (config('filesystems.disks.books.root') ?? config('app.book_root')), '/');

        // The book row only exists once its files are in the confirmed folder: a failed move rolls it back.
        $book = DB::transaction(function () use ($metadata, $audiobook, $relative, $root): Book {
            $book = $this->importService->persistConfirmedBook(
                ConfirmedBookMetadata::fromConfirmed($metadata),
                $audiobook
            );
            if (!$book instanceof Book || $book->directory_path !== $relative) {
                throw new RuntimeException(
                    'Persisted book folder does not match the confirmed folder ' . $relative . '.'
                );
            }
            $moved = $this->importService->moveFilesToLibrary($audiobook, $book, [
                'operation' => 'move',
                'storage_path' => $root,
                'target_directory' => $root . '/' . $relative,
            ]);
            if (!$moved) {
                throw new RuntimeException('Moving the book files into ' . $relative . ' failed.');
            }

            return $book;
        });

        $this->importService->processCoverImage($book, $metadata);
        $this->staging->deleteDraft($draft->public_id);

        Log::info('Import draft imported a new book', [
            'draft_id' => $draft->public_id,
            'book_id' => $book->id,
            'directory_path' => $relative,
        ]);

        return ['outcome' => self::OUTCOME_IMPORTED, 'book_id' => (int) $book->id, 'directory_path' => $relative];
    }

    /**
     * @return array<string, mixed>
     */
    private function needsAttention(string $reason): array
    {
        return ['outcome' => self::OUTCOME_NEEDS_ATTENTION, 'reason' => $reason];
    }

    /**
     * @param array<string, mixed> $result
     */
    private function finish(ImportDraft $draft, array $result): void
    {
        DB::transaction(function () use ($draft, $result): void {
            /** @var ImportDraft $locked */
            $locked = ImportDraft::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $state = match ($result['outcome']) {
                self::OUTCOME_IMPORTED, self::OUTCOME_SKIPPED => ImportDraftState::COMPLETED,
                self::OUTCOME_NEEDS_ATTENTION => ImportDraftState::NEEDS_ATTENTION,
                default => ImportDraftState::FAILED,
            };
            $locked->import_result = $result;
            if ($state === ImportDraftState::COMPLETED) {
                $locked->completed_at = now();
            }
            $this->draftService->recordEvent($locked, 'import_' . $this->eventSuffix($result['outcome']), $result);
            $this->transition($locked, $state);
        });
    }

    private function eventSuffix(string $outcome): string
    {
        return match ($outcome) {
            self::OUTCOME_IMPORTED, self::OUTCOME_SKIPPED => 'completed',
            default => $outcome,
        };
    }

    private function transition(ImportDraft $locked, ImportDraftState $state): void
    {
        $locked->state = $state;
        $locked->revision++;
        $locked->save();
        $this->draftService->recordEvent($locked, 'state_changed', [
            'state' => $state->value,
            'plan_revision' => $locked->plan_revision,
        ]);
    }
}
