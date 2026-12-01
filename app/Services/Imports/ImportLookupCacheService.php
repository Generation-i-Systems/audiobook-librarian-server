<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Models\Imports\ImportLookupCacheEntry;
use App\Services\BookImportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Temporary, database-backed store of pre-computed import lookup results keyed on the source path.
 *
 * It lives outside the importing process so a cancelled import can be restarted without losing work.
 * Every row has a lifecycle: pending (queued) -> running (prefetch worker) | foreground (the import
 * took it) -> complete. Claims are atomic, so the worker and the interactive import never both do the
 * same book, and the progress columns let the import show a running prefetch like an inline lookup.
 * A hit needs the same path, the same source fingerprint (changed files are never served stale), the
 * same lookup variant (model / enrichment), and must be recent.
 */
class ImportLookupCacheService
{
    public const MAX_AGE_DAYS = 14;

    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_FOREGROUND = 'foreground';

    public const STATUS_COMPLETE = 'complete';

    public function __construct(private readonly BookImportService $importService)
    {
    }

    public function normalizePath(string $path): string
    {
        $real = realpath($path);

        return $real !== false ? $real : rtrim($path, '/');
    }

    public function variant(?string $model, bool $skipEnrichment): string
    {
        return ($model ?? 'default') . '|' . ($skipEnrichment ? 'noenrich' : 'enrich');
    }

    /**
     * Digest of every file under the path (relative name, size, mtime). Empty string when it does not exist.
     */
    public function fingerprint(string $path): string
    {
        if (is_file($path)) {
            return sha1(basename($path) . '|' . (int) filesize($path) . '|' . (int) filemtime($path));
        }
        if (!is_dir($path)) {
            return '';
        }

        $parts = [];
        $root = rtrim($path, '/') . '/';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $parts[] = substr($file->getPathname(), strlen($root)) . '|' . $file->getSize() . '|' . $file->getMTime();
            }
        }
        sort($parts);

        return sha1(implode("\n", $parts));
    }

    private function hash(string $path): string
    {
        return hash('sha256', $this->normalizePath($path));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<ImportLookupCacheEntry>
     */
    private function query(string $path): \Illuminate\Database\Eloquent\Builder
    {
        return ImportLookupCacheEntry::query()->where('path_hash', $this->hash($path));
    }

    /**
     * Queue the batch: every path without a valid complete result becomes a pending row owned by $ownerPid,
     * which tells the importer a prefetch is responsible for it.
     *
     * @param array<int, string> $paths
     */
    public function prepareBatch(array $paths, string $variant, int $ownerPid): void
    {
        foreach ($paths as $path) {
            $existing = $this->entry($path);
            if ($existing !== null && $existing->status === self::STATUS_COMPLETE && $this->isValid($existing, $variant)) {
                continue;
            }
            $normalized = $this->normalizePath($path);
            ImportLookupCacheEntry::updateOrCreate(['path_hash' => $this->hash($path)], [
                'path' => $normalized,
                'fingerprint' => $this->fingerprint($normalized),
                'variant' => $variant,
                'status' => self::STATUS_PENDING,
                'percent' => 0,
                'stage' => null,
                'message' => null,
                'owner_pid' => $ownerPid,
                'result' => null,
            ]);
        }
    }

    /**
     * Worker takes a pending book. False when the importer (or another worker) already has it.
     */
    public function claimForWorker(string $path, string $variant, int $pid): bool
    {
        return $this->query($path)
            ->where('status', self::STATUS_PENDING)
            ->where('variant', $variant)
            ->update(['status' => self::STATUS_RUNNING, 'owner_pid' => $pid, 'percent' => 0, 'updated_at' => Carbon::now()]) === 1;
    }

    /**
     * The interactive import takes a pending (or abandoned) book to look up inline; the worker will skip it.
     */
    public function claimForForeground(string $path, int $pid): bool
    {
        $entry = $this->entry($path);
        if ($entry === null) {
            return false;
        }
        $claimable = $entry->status === self::STATUS_PENDING
            || ($entry->status === self::STATUS_RUNNING && !$this->isOwnerAlive($entry));

        return $claimable && $this->query($path)
            ->where('status', $entry->status)
            ->update(['status' => self::STATUS_FOREGROUND, 'owner_pid' => $pid, 'updated_at' => Carbon::now()]) === 1;
    }

    public function reportProgress(string $path, int $percent, string $stage, string $message): void
    {
        $this->query($path)->where('status', self::STATUS_RUNNING)->update([
            'percent' => max(0, min(100, $percent)),
            'stage' => $stage,
            'message' => mb_substr($message, 0, 255),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Store (or replace) a finished lookup result for a path.
     */
    public function put(string $path, string $variant, array $result, ?array $context = null): void
    {
        $path = $this->normalizePath($path);
        $json = json_encode(
            $this->importService->encodeLookupResultForTransport($result),
            JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            throw new \RuntimeException('Lookup result could not be JSON-encoded for ' . $path);
        }

        $contextJson = $context === null ? null : json_encode(
            $this->importService->encodeLookupResultForTransport($context),
            JSON_INVALID_UTF8_SUBSTITUTE
        );

        ImportLookupCacheEntry::updateOrCreate(
            ['path_hash' => $this->hash($path)],
            [
                'path' => $path,
                'fingerprint' => $this->fingerprint($path),
                'variant' => $variant,
                'context' => $contextJson === false ? null : $contextJson,
                'status' => self::STATUS_COMPLETE,
                'percent' => 100,
                'stage' => BookImportService::LOOKUP_STAGE_FINALIZING,
                'message' => null,
                'owner_pid' => null,
                'result' => $json,
            ]
        );
    }

    /**
     * Valid complete result for the path, or null on miss, stale files, other variant or old entry.
     */
    public function get(string $path, string $variant): ?array
    {
        $entry = $this->entry($path);
        if ($entry === null || !$this->isValid($entry, $variant)) {
            return null;
        }

        return $this->decode($entry);
    }

    public function has(string $path, string $variant): bool
    {
        $entry = $this->entry($path);

        return $entry !== null && $this->isValid($entry, $variant);
    }

    public function entry(string $path): ?ImportLookupCacheEntry
    {
        return $this->query($path)->first();
    }

    /**
     * True for a complete, fresh entry whose source files are unchanged (and, when given, of that variant).
     */
    public function isValid(ImportLookupCacheEntry $entry, ?string $variant = null): bool
    {
        if ($entry->status !== self::STATUS_COMPLETE || $entry->result === null) {
            return false;
        }
        if ($variant !== null && $entry->variant !== $variant) {
            return false;
        }
        if ($entry->updated_at !== null && $entry->updated_at->lt(Carbon::now()->subDays(self::MAX_AGE_DAYS))) {
            return false;
        }

        return hash_equals($entry->fingerprint, $this->fingerprint($entry->path));
    }

    public function isOwnerAlive(ImportLookupCacheEntry $entry): bool
    {
        $pid = (int) $entry->owner_pid;
        if ($pid < 1) {
            return false;
        }
        if (function_exists('posix_kill')) {
            return posix_kill($pid, 0);
        }

        // No way to probe the process: trust a recent heartbeat.
        return $entry->updated_at !== null && $entry->updated_at->gt(Carbon::now()->subMinutes(10));
    }

    public function decode(ImportLookupCacheEntry $entry): ?array
    {
        $data = json_decode((string) $entry->result, true);

        return is_array($data) ? $this->importService->decodeLookupResultFromTransport($data) : null;
    }

    /**
     * What the lookup read from the files (currently the tag metadata), or null when not stored.
     */
    public function context(ImportLookupCacheEntry $entry): ?array
    {
        $data = $entry->context === null ? null : json_decode($entry->context, true);

        return is_array($data) ? $this->importService->decodeLookupResultFromTransport($data) : null;
    }

    public function forget(string $path): int
    {
        return $this->query($path)->delete();
    }

    public function forgetAll(): int
    {
        return ImportLookupCacheEntry::query()->delete();
    }

    /**
     * Drop unfinished rows left by a cancelled or killed run: those owned by $ownerPid (this process,
     * on exit) or by any process that no longer exists.
     *
     * @return int Number of rows removed
     */
    public function releaseAbandoned(?int $ownerPid = null): int
    {
        $removed = 0;
        ImportLookupCacheEntry::query()
            ->where('status', '!=', self::STATUS_COMPLETE)
            ->select(['id', 'owner_pid', 'updated_at', 'status'])
            ->chunkById(200, function ($entries) use (&$removed, $ownerPid): void {
                foreach ($entries as $entry) {
                    if (($ownerPid !== null && (int) $entry->owner_pid === $ownerPid) || !$this->isOwnerAlive($entry)) {
                        $removed += ImportLookupCacheEntry::whereKey($entry->id)->delete();
                    }
                }
            });

        return $removed;
    }

    /**
     * Verification pass: drop entries whose source path no longer exists.
     *
     * @return int Number of entries removed
     */
    public function purgeMissing(): int
    {
        $removed = 0;
        ImportLookupCacheEntry::query()->select(['id', 'path'])->chunkById(200, function ($entries) use (&$removed): void {
            foreach ($entries as $entry) {
                if (!file_exists($entry->path)) {
                    ImportLookupCacheEntry::whereKey($entry->id)->delete();
                    $removed++;
                }
            }
        });
        if ($removed > 0) {
            Log::channel('import')->info('Import lookup cache: removed entries for missing paths', ['count' => $removed]);
        }

        return $removed;
    }

    /**
     * @return \Illuminate\Support\Collection<int, ImportLookupCacheEntry>
     */
    public function all(bool $queueOrder = false): \Illuminate\Support\Collection
    {
        return ImportLookupCacheEntry::query()->orderBy($queueOrder ? 'id' : 'path')
            ->get(['id', 'path', 'variant', 'fingerprint', 'status', 'percent', 'owner_pid', 'updated_at']);
    }
}
