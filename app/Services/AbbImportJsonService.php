<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Registers exported import-metadata JSON files as pending downloads, so the importer can match a
 * downloaded folder back to the metadata that was captured when the magnet was queued.
 */
class AbbImportJsonService
{
    public function __construct(protected PendingDownloadService $pendingDownloadService)
    {
    }

    /**
     * @return array{registered: int, skipped: int, errors: array<string, string>}
     */
    public function registerDirectory(?string $directory, bool $dryRun = false, ?string $pattern = null): array
    {
        $result = ['registered' => 0, 'skipped' => 0, 'errors' => []];

        if ($directory === null || trim($directory) === '' || !is_dir($directory)) {
            return $result;
        }

        $files = glob(rtrim($directory, '/') . '/' . ($pattern ?? (string) config('import.abb_json_pattern', '*.abb-import.json'))) ?: [];
        sort($files);

        foreach ($files as $file) {
            try {
                $payload = $this->payloadFromFile($file);
                if ($payload === null) {
                    $result['skipped']++;
                    continue;
                }
                if (!$dryRun) {
                    $this->pendingDownloadService->createFromRequest($payload, $payload, null);
                }
                $result['registered']++;
            } catch (\Throwable $e) {
                Log::warning('Failed to register ABB import json', ['file' => $file, 'error' => $e->getMessage()]);
                $result['errors'][basename($file)] = $e->getMessage();
            }
        }

        return $result;
    }

    /**
     * Map the JSON file format to the pending-download request payload, or null when unusable.
     *
     * @return array<string, mixed>|null
     */
    public function payloadFromFile(string $file): ?array
    {
        $data = json_decode((string) File::get($file), true);
        if (!is_array($data) || !str_starts_with((string) ($data['magnet_uri'] ?? ''), 'magnet:?')) {
            return null;
        }

        $rawBooks = is_array($data['books'] ?? null) ? $data['books'] : [];
        $books = [];
        foreach ($rawBooks as $book) {
            if (!is_array($book) || trim((string) ($book['title'] ?? '')) === '') {
                continue;
            }
            $narrators = array_values(array_filter(array_map('strval', (array) ($book['narrators'] ?? []))));
            $books[] = [
                'title' => (string) $book['title'],
                'authors' => array_values(array_map('strval', (array) ($book['authors'] ?? []))),
                'genre' => $book['genre'] ?? null,
                'tags' => array_values(array_map('strval', (array) ($book['tags'] ?? []))),
                'description' => $book['description'] ?? null,
                'cover_url' => $book['cover_url'] ?? null,
                'series_name' => $book['series_name'] ?? null,
                'series_number' => isset($book['series_number']) ? (string) $book['series_number'] : null,
                'abb_url' => $book['abb_url'] ?? ($data['abb_url'] ?? null),
                'narrator' => $narrators === [] ? ($book['narrator'] ?? null) : implode(', ', $narrators),
            ];
        }

        if ($books === []) {
            return null;
        }

        // The magnet's display name is the torrent folder name, which is what the downloaded directory is called.
        parse_str((string) parse_url((string) $data['magnet_uri'], PHP_URL_QUERY), $query);
        $releaseName = isset($query['dn']) && trim((string) $query['dn']) !== '' ? (string) $query['dn'] : null;

        return [
            'magnet_uri' => (string) $data['magnet_uri'],
            'abb_url' => (string) ($data['abb_url'] ?? ($books[0]['abb_url'] ?? '')),
            'abb_category' => $data['abb_category'] ?? null,
            'release_name' => $releaseName,
            'books' => $books,
        ];
    }
}
