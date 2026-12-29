<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Imports;

use App\Models\Imports\ImportDraftFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Takes a draft through approval and resumable upload with a throwaway staging root.
 */
trait UploadsImportDrafts
{
    use BuildsImportObservations;

    private const CHUNK = 64;

    private string $stagingRoot = '';

    /** @var array<string, string> file_id => content */
    private array $contents = [];

    protected function setUpUploads(): void
    {
        $this->setUpImportDrafts();
        $this->stagingRoot = sys_get_temp_dir() . '/import-staging-test-' . Str::random(8);
        config([
            'import_drafts.staging_root' => $this->stagingRoot,
            'import_drafts.max_upload_chunk_bytes' => self::CHUNK,
        ]);
        $this->contents = [
            'f_01' => random_bytes(200),
            'f_02' => str_repeat('liner notes ', 3),
        ];
    }

    protected function tearDownUploads(): void
    {
        if (File::isDirectory($this->stagingRoot)) {
            File::deleteDirectory($this->stagingRoot);
        }
        $this->tearDownImportDrafts();
    }

    /**
     * @return array{0: string, 1: int, 2: int} draft id, current revision, plan revision
     */
    private function approvedDraft(): array
    {
        $observation = $this->dustRoadObservation();
        $observation['source']['files'][0]['bytes'] = strlen($this->contents['f_01']);
        $observation['source']['files'][] = [
            'file_id' => 'f_02', 'relative_path' => 'notes.txt', 'role' => 'other', 'bytes' => strlen($this->contents['f_02']),
        ];
        $observation['source']['files'][] = [
            'file_id' => 'f_03', 'relative_path' => '.nomedia', 'role' => 'other', 'bytes' => 0,
        ];
        $draft = $this->createInterpretedDraft($observation);
        $approved = (array) $this->approve((string) $draft['id'], $this->approvalFromDefaults($draft))
            ->assertOk()->json('draft');

        return [(string) $approved['id'], (int) $approved['revision'], (int) $approved['plan_revision']];
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private function draftWithSessions(): array
    {
        [$draftId, $revision, $planRevision] = $this->approvedDraft();
        $this->createUploads($draftId, $revision, $this->sessionFiles($planRevision))->assertCreated();

        return [$draftId, $revision + 1, $planRevision];
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private function uploadedDraft(): array
    {
        $draft = $this->draftWithSessions();
        foreach ($this->contents as $fileId => $content) {
            $this->uploadAll($draft[0], $fileId, $content);
        }

        return $draft;
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionFiles(int $planRevision): array
    {
        $files = [];
        foreach ($this->contents as $fileId => $content) {
            $files[] = ['file_id' => $fileId, 'sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }

        return ['plan_revision' => $planRevision, 'files' => $files];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createUploads(string $draftId, int $revision, array $body): TestResponse
    {
        return $this->withDraftHeaders(['Idempotency-Key' => (string) Str::uuid(), 'If-Match' => '"' . $revision . '"'])
            ->postJson($this->draftUrl($draftId) . '/uploads', $body);
    }

    private function verify(string $draftId, int $revision): TestResponse
    {
        return $this->withDraftHeaders(['Idempotency-Key' => (string) Str::uuid(), 'If-Match' => '"' . $revision . '"'])
            ->postJson($this->draftUrl($draftId) . '/verify', []);
    }

    private function uploadAll(string $draftId, string $fileId, string $content): void
    {
        for ($offset = 0; $offset < strlen($content); $offset += self::CHUNK) {
            $this->patchChunk($draftId, $fileId, $offset, substr($content, $offset, self::CHUNK))
                ->assertNoContent()
                ->assertHeader('Upload-Offset', (string) min(strlen($content), $offset + self::CHUNK));
        }
    }

    private function patchChunk(
        string $draftId,
        string $fileId,
        int $offset,
        string $bytes,
        string $contentType = 'application/offset+octet-stream'
    ): TestResponse {
        return $this->call('PATCH', $this->uploadUrl($draftId, $fileId), [], [], [], [
            'CONTENT_TYPE' => $contentType,
            'CONTENT_LENGTH' => (string) strlen($bytes),
            'HTTP_UPLOAD_OFFSET' => (string) $offset,
            'HTTP_ACCEPT' => 'application/json',
        ], $bytes);
    }

    /**
     * @return array<string, mixed>
     */
    private function draftJson(string $draftId): array
    {
        return (array) $this->withDraftHeaders([])->getJson($this->draftUrl($draftId))->assertOk()->json('draft');
    }

    private function draftUrl(string $draftId): string
    {
        return self::DRAFTS_URL . '/' . $draftId;
    }

    private function uploadUrl(string $draftId, string $fileId): string
    {
        return '/api/v1/imports/drafts/' . $draftId . '/uploads/' . $fileId;
    }

    private function file(string $fileId): ImportDraftFile
    {
        return ImportDraftFile::query()->where('file_id', $fileId)->latest('id')->firstOrFail();
    }

    private function stagedPath(string $fileId): string
    {
        $file = $this->file($fileId);

        return $this->stagingRoot . '/' . $file->draft->public_id . '/' . $file->id . '.part';
    }
}
