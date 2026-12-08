<?php

declare(strict_types=1);

namespace App\Services\BookFileRescan;

use App\Models\Book;
use Illuminate\Support\Facades\Storage;

/**
 * Cover handling for rescans. A book's existing cover is never changed automatically: when the audio
 * carries a different embedded picture, the candidate is staged (local disk, `cover-conflicts/`) together
 * with a ledger entry so both images can be shown and a person can choose. Covers are only filled in
 * automatically when a book has no usable cover at all.
 */
class BookCoverReview
{
    private const LEDGER = 'cover-conflicts/index.json';

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * @param array{data: string, mime?: string}|null $embedded picture found in the audio tags
     * @return string 'ok' (nothing to do), 'filled' (a missing cover was set) or 'conflict' (staged for review)
     */
    public function evaluate(Book $book, ?array $embedded, bool $dryRun): string
    {
        $directory = trim((string) $book->directory_path, '/');
        $current = $this->currentCoverPath($book, $directory);
        $embeddedData = $embedded !== null && $embedded['data'] !== '' ? $embedded['data'] : null;

        if ($current === null) {
            return $this->fillMissing($book, $directory, $embeddedData, $embedded['mime'] ?? 'image/jpeg', $dryRun);
        }

        if ($embeddedData === null) {
            return 'ok';
        }

        $candidateHash = hash('sha256', $embeddedData);
        if ($candidateHash === hash('sha256', (string) Storage::disk('books')->get($current))) {
            return 'ok';
        }

        $ledger = $this->readLedger();
        if (in_array($candidateHash, $ledger['dismissed'][(string) $book->id] ?? [], true)) {
            return 'ok';
        }

        if (! $dryRun) {
            $this->stage($book, $current, $embeddedData, $embedded['mime'] ?? 'image/jpeg', $candidateHash, $ledger);
        }

        return 'conflict';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function pending(): array
    {
        return array_values($this->readLedger()['pending']);
    }

    /**
     * @param 'keep'|'use_new' $decision
     */
    public function resolve(int $bookId, string $decision): bool
    {
        $ledger = $this->readLedger();
        $entry = $ledger['pending'][(string) $bookId] ?? null;
        $book = Book::query()->find($bookId);
        if ($entry === null || $book === null) {
            return false;
        }

        if ($decision === 'use_new') {
            $bytes = Storage::disk('local')->get($entry['candidate_file']);
            if ($bytes === null) {
                return false;
            }
            $name = sprintf('cover_%s.%s', substr($entry['candidate_hash'], 0, 8), $entry['extension']);
            Storage::disk('books')->put(trim((string) $book->directory_path, '/') . '/' . $name, $bytes);
            $book->cover_image = $name;
            $book->save();
        } else {
            $ledger['dismissed'][(string) $bookId][] = $entry['candidate_hash'];
        }

        Storage::disk('local')->delete($entry['candidate_file']);
        unset($ledger['pending'][(string) $bookId]);
        $this->writeLedger($ledger);

        return true;
    }

    /**
     * Facts needed to compare the current cover and the staged candidate side by side.
     *
     * @param array<string, mixed> $entry
     * @return array{current: array<string, mixed>, candidate: array<string, mixed>}
     */
    public function describe(array $entry): array
    {
        $currentBytes = (string) Storage::disk('books')->get($entry['current']);
        $candidateBytes = (string) Storage::disk('local')->get($entry['candidate_file']);

        return [
            'current' => $this->imageFacts(Storage::disk('books')->path($entry['current']), $currentBytes),
            'candidate' => $this->imageFacts(Storage::disk('local')->path($entry['candidate_file']), $candidateBytes),
        ];
    }

    /**
     * @return array{path: string, bytes: int, width: int|null, height: int|null}
     */
    private function imageFacts(string $path, string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);

        return [
            'path' => $path,
            'bytes' => strlen($bytes),
            'width' => $size[0] ?? null,
            'height' => $size[1] ?? null,
        ];
    }

    private function currentCoverPath(Book $book, string $directory): ?string
    {
        $cover = trim((string) $book->cover_image);
        if ($cover === '' || str_starts_with($cover, 'http')) {
            return null;
        }

        foreach ([$directory . '/' . ltrim($cover, '/'), ltrim($cover, '/')] as $candidate) {
            if (Storage::disk('books')->exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function fillMissing(Book $book, string $directory, ?string $embeddedData, string $mime, bool $dryRun): string
    {
        $images = array_values(array_filter(
            Storage::disk('books')->files($directory),
            fn (string $file): bool => in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)
        ));
        natsort($images);
        $named = array_values(array_filter($images, fn (string $file): bool => str_contains(strtolower(basename($file)), 'cover')));
        $pick = $named[0] ?? ($images !== [] ? array_values($images)[0] : null);

        if ($pick !== null) {
            if (! $dryRun) {
                $book->cover_image = basename($pick);
                $book->save();
            }

            return 'filled';
        }

        if ($embeddedData === null) {
            return 'ok';
        }

        if (! $dryRun) {
            $extension = $this->extensionFor($mime);
            $name = 'cover.' . $extension;
            if (Storage::disk('books')->exists($directory . '/' . $name)) {
                $name = sprintf('cover_%s.%s', substr(hash('sha256', $embeddedData), 0, 8), $extension);
            }
            Storage::disk('books')->put($directory . '/' . $name, $embeddedData);
            $book->cover_image = $name;
            $book->save();
        }

        return 'filled';
    }

    /**
     * @param array{pending: array<array-key, array<string, mixed>>, dismissed: array<array-key, array<int, string>>} $ledger
     */
    private function stage(Book $book, string $current, string $data, string $mime, string $hash, array $ledger): void
    {
        $extension = $this->extensionFor($mime);
        $file = sprintf('cover-conflicts/%d.%s', $book->id, $extension);

        $previous = $ledger['pending'][(string) $book->id]['candidate_file'] ?? null;
        if (is_string($previous) && $previous !== $file) {
            Storage::disk('local')->delete($previous);
        }

        Storage::disk('local')->put($file, $data);
        $ledger['pending'][(string) $book->id] = [
            'book_id' => $book->id,
            'title' => $book->title,
            'current' => $current,
            'candidate_file' => $file,
            'candidate_hash' => $hash,
            'extension' => $extension,
            'found_at' => now()->toIso8601String(),
        ];
        $this->writeLedger($ledger);
    }

    private function extensionFor(string $mime): string
    {
        return match (strtolower($mime)) {
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    /**
     * @return array{pending: array<array-key, array<string, mixed>>, dismissed: array<array-key, array<int, string>>}
     */
    private function readLedger(): array
    {
        $decoded = Storage::disk('local')->exists(self::LEDGER)
            ? json_decode((string) Storage::disk('local')->get(self::LEDGER), true)
            : null;

        return [
            'pending' => is_array($decoded['pending'] ?? null) ? $decoded['pending'] : [],
            'dismissed' => is_array($decoded['dismissed'] ?? null) ? $decoded['dismissed'] : [],
        ];
    }

    /**
     * @param array{pending: array<array-key, array<string, mixed>>, dismissed: array<array-key, array<int, string>>} $ledger
     */
    private function writeLedger(array $ledger): void
    {
        Storage::disk('local')->put(self::LEDGER, json_encode($ledger, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
